<?php

namespace CustomCRM\Email;

/**
 * "Personal reply": a Personal email sent as a reply to the contact's last email from the same
 * automation. It gets the subject "Re: <that email's subject>", `In-Reply-To` and `References`,
 * and a quote of the earlier email, so mail apps show one conversation. Only emails from the
 * contact's current run of the automation count.
 *
 * SES and Mailgun replace the Message-ID WordPress writes, so each automation email's real one is
 * read from the provider's response and stored in `fc_meta`. In an automation with a Personal reply
 * step, the HTML each email was sent with is stored too and is what the reply quotes; FluentCRM
 * clears a sent email's body, and rendering it again would show today's prices, carts and copy.
 * With no earlier email, or no stored Message-ID, the email goes out as a plain Personal email
 * under its own subject. An earlier email with no stored HTML gets a reply with no quote.
 */
class PersonalReply {

	public const META_TYPE = 'gk_campaign_email';

	public const META_KEY = 'message_id';

	/**
	 * Marker header naming the FluentCRM email being sent. Removed before the email is built.
	 */
	public const HEADER = 'X-GK-Thread';

	private const QUOTE_MARK = '<!-- gk-reply-quote -->';

	/**
	 * Message-IDs kept in `References`. PHPMailer encodes a header over 982 characters, and an SES
	 * Message-ID runs to about 95.
	 */
	private const MAX_REFERENCES = 8;

	/**
	 * This request's marker token.
	 *
	 * @var string|null
	 */
	private static $token = null;

	/**
	 * The email FluentCRM is about to send: `email_id`, and `reply` (null for a non-reply email).
	 *
	 * @var array|null
	 */
	private static $pending = null;

	/**
	 * The same, once `wp_mail()` has seen its marker.
	 *
	 * @var array|null
	 */
	private static $active = null;

	/**
	 * Whether a reply switched PHPMailer from `mail` to `smtp`.
	 *
	 * @var bool
	 */
	private static $mailer_switched = false;

	/**
	 * Whether each automation (by ID) has a Personal reply step, for this request.
	 *
	 * @var array<int,bool>
	 */
	private static $reply_funnels = [];

	/**
	 * Adds the hooks.
	 */
	public static function register(): void {
		add_filter( 'fluent_crm/email_headers', [ self::class, 'prepare' ], 1000, 4 );
		add_filter( 'wp_mail', [ self::class, 'applyReply' ], 9990, 1 );
		add_filter( 'gravitysmtp_email_attribute_headers', [ self::class, 'keepReferences' ], 10, 1 );
		// After the gravitykit mu-plugin, which puts PHPMailer back in `mail` mode on this action.
		add_action( 'gravitysmtp_after_connector_init', [ self::class, 'afterConnectorInit' ], 20, 2 );
		add_action( 'http_api_debug', [ self::class, 'captureMessageId' ], 10, 5 );
		add_action( 'gravitysmtp_after_mail_updated', [ self::class, 'afterMailUpdated' ], 10, 2 );
	}

	/**
	 * Step 1: marks an automation email and, for a Personal reply, adds `In-Reply-To` and `References`.
	 *
	 * @param mixed $headers    Header lines FluentCRM passes to wp_mail().
	 * @param mixed $data       FluentCRM email data.
	 * @param mixed $subscriber Recipient.
	 * @param mixed $emailModel The CampaignEmail being sent.
	 * @return mixed
	 */
	public static function prepare( $headers, $data = null, $subscriber = null, $emailModel = null ) {
		self::$pending = null;

		// Runs inside FluentCRM's sender: an error must never stop sending.
		try {
			$email_id = self::automationEmailId( $emailModel );
			if ( ! is_array( $headers ) || 0 === $email_id ) {
				return $headers;
			}

			$is_reply = PersonalTemplate::REPLY_ID === ( $emailModel->campaign->design_template ?? '' );
			$reply    = $is_reply ? self::replyFor( $emailModel ) : null;

			if ( null !== $reply ) {
				$headers[] = 'In-Reply-To: ' . $reply['in_reply_to'];
				$headers[] = 'References: ' . $reply['references'];
			}

			$headers[]     = self::HEADER . ': ' . self::token();
			self::$pending = [
				'email_id'  => $email_id,
				'reply'     => $reply,
				// Only an automation that can reply needs the sent HTML kept.
				'keep_body' => self::hasReplyStep( (int) ( $emailModel->campaign->parent_id ?? 0 ) ),
			];
		} catch ( \Throwable $e ) {
			error_log( 'PersonalReply::prepare: ' . $e->getMessage() );
		}

		return $headers;
	}

	/**
	 * Step 2: on each send attempt, removes the marker and, for a reply, sets the subject and quote.
	 *
	 * Gravity SMTP runs this filter twice per email, so it must give the same result twice.
	 *
	 * @param mixed $atts wp_mail() arguments.
	 * @return mixed
	 */
	public static function applyReply( $atts ) {
		self::$active = null;
		// Each send starts in the mode it had before any reply; afterConnectorInit() switches after both passes.
		self::restoreMailer();

		try {
			$split = is_array( $atts ) ? self::splitMarker( $atts['headers'] ?? '' ) : null;
			if ( null === $split ) {
				return $atts;
			}

			$atts['headers'] = $split['headers'];

			// prepare() creates the token before it sets $pending.
			$is_ours = null !== self::$pending && hash_equals( self::$token, $split['marker'] );
			if ( ! $is_ours ) {
				return $atts;
			}

			self::$active = self::$pending;
			$reply        = self::$active['reply'];
			if ( null !== $reply ) {
				$atts['subject'] = $reply['subject'];
				$atts['message'] = self::withQuote( (string) ( $atts['message'] ?? '' ), $reply['quote'] );
			}

			self::$active['body'] = self::$active['keep_body'] ? self::quotable( (string) ( $atts['message'] ?? '' ) ) : '';
		} catch ( \Throwable $e ) {
			self::$active = null;
			error_log( 'PersonalReply::applyReply: ' . $e->getMessage() );
		}

		return $atts;
	}

	/**
	 * Step 3: a reply sent through SES has PHPMailer write its headers in `smtp` mode.
	 *
	 * The SES connector only builds the email with PHPMailer. In `mail` mode PHPMailer encodes
	 * headers over 47 characters, and an encoded `In-Reply-To` matches nothing; `smtp` mode
	 * writes headers as they are. It also leaves `Bcc:` out of the built email, which SES would then
	 * not deliver, so an email with a Bcc keeps `mail` mode. `applyReply()` and `afterMailUpdated()`
	 * put `mail` back.
	 *
	 * @param mixed $email_id  Email log row ID.
	 * @param mixed $connector The Gravity SMTP connector sending the email.
	 */
	public static function afterConnectorInit( $email_id = 0, $connector = null ): void {
		$is_reply = self::isActiveReply();
		$is_ses   = is_a( $connector, 'Gravity_Forms\Gravity_SMTP\Connectors\Types\Connector_Amazon' );
		$headers  = $is_ses ? $connector->get_att( 'headers', [] ) : [];
		$has_bcc  = 1 === preg_match( '/(^|\n)\s*bcc\s*:/i', is_array( $headers ) ? implode( "\n", array_filter( $headers, 'is_string' ) ) : (string) $headers )
			|| ( is_array( $headers ) && isset( $headers['bcc'] ) );

		if ( $is_reply && $is_ses && ! $has_bcc ) {
			self::useLongHeaders();
		}
	}

	/**
	 * Keeps `References` when it equals `In-Reply-To`, as it does on a first reply.
	 *
	 * Gravity SMTP drops custom headers whose value repeats another's. A string-keyed header keeps
	 * its value untrimmed until it is written, so a leading space keeps the two apart and is
	 * trimmed off in the email.
	 *
	 * @param mixed $headers Headers Gravity SMTP is sending.
	 * @return mixed
	 */
	public static function keepReferences( $headers ) {
		if ( ! self::isActiveReply() || ! is_array( $headers ) ) {
			return $headers;
		}

		foreach ( $headers as $key => $line ) {
			$is_references = is_int( $key ) && is_string( $line ) && 0 === stripos( $line, 'References:' );
			if ( $is_references ) {
				unset( $headers[ $key ] );
				$headers['References'] = ' ' . trim( substr( $line, strlen( 'References:' ) ) );
			}
		}

		return $headers;
	}

	/**
	 * Step 4: stores the Message-ID from the provider's response to the email being sent.
	 *
	 * @param mixed  $response HTTP response or WP_Error.
	 * @param string $context  `response`.
	 * @param string $class    Transport class.
	 * @param mixed  $args     Request arguments.
	 * @param string $url      Request URL.
	 */
	public static function captureMessageId( $response, $context = '', $class = '', $args = [], $url = '' ): void {
		try {
			$email_id = (int) ( self::$active['email_id'] ?? 0 );
			if ( 0 === $email_id || 'response' !== $context ) {
				return;
			}

			$message_id = self::messageIdFromResponse( $response, $args, (string) $url );
			if ( null === $message_id ) {
				return;
			}

			self::$active['email_id'] = 0;
			self::store( $email_id, $message_id, self::$active['reply'], (string) ( self::$active['body'] ?? '' ) );
		} catch ( \Throwable $e ) {
			error_log( 'PersonalReply::captureMessageId: ' . $e->getMessage() );
		}
	}

	/**
	 * Gravity SMTP logged the send's result: the send is over.
	 *
	 * @param int   $id     Email log row ID.
	 * @param array $values Columns written.
	 */
	public static function afterMailUpdated( $id, $values = [] ): void {
		if ( is_array( $values ) && array_key_exists( 'status', $values ) ) {
			self::restoreMailer();
			self::$active = null;
		}
	}

	/**
	 * The Message-ID in an SES `SendRawEmail` or Mailgun `messages` response, or null.
	 *
	 * @param mixed  $response HTTP response array.
	 * @param mixed  $args     Request arguments.
	 * @param string $url      Request URL.
	 */
	public static function messageIdFromResponse( $response, $args, string $url ): ?string {
		$code = is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
		$body = is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
		if ( 200 !== $code || '' === $body ) {
			return null;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		$id = null;
		if ( preg_match( '/^email\.([a-z0-9-]+)\.amazonaws\.com$/', $host, $region ) ) {
			$request = is_array( $args ) ? ( $args['body'] ?? '' ) : '';
			$request = is_array( $request ) ? http_build_query( $request ) : (string) $request;
			$is_send = false !== strpos( $request, 'Action=SendRawEmail' );

			if ( $is_send && preg_match( '#<MessageId>\s*([^<\s]+)\s*</MessageId>#', $body, $found ) ) {
				// SES sets Message-ID to <id@email.amazonses.com> in us-east-1, <id@<region>.amazonses.com> elsewhere.
				$domain = 'us-east-1' === $region[1] ? 'email.amazonses.com' : $region[1] . '.amazonses.com';
				$id     = '<' . $found[1] . '@' . $domain . '>';
			}
		} elseif ( in_array( $host, [ 'api.mailgun.net', 'api.eu.mailgun.net' ], true ) && preg_match( '#/messages$#', $path ) ) {
			$json = json_decode( $body, true );
			$id   = is_array( $json ) && isset( $json['id'] ) ? '<' . trim( (string) $json['id'], '<> ' ) . '>' : null;
		}

		return null !== $id && self::isMessageId( $id ) ? $id : null;
	}

	/**
	 * "Re: <subject>", leaving a subject that already starts with "Re:" alone.
	 *
	 * @param string $subject Earlier email's subject.
	 */
	public static function replySubject( string $subject ): string {
		$subject = trim( preg_replace( '/[\r\n]+/', ' ', $subject ) );

		return preg_match( '/^re:/i', $subject ) ? $subject : 'Re: ' . $subject;
	}

	/**
	 * The `References` value: the earlier email's references, then its Message-ID.
	 *
	 * @param string $earlier_references Earlier email's `References`, space separated.
	 * @param string $earlier_id         Earlier email's Message-ID.
	 */
	public static function references( string $earlier_references, string $earlier_id ): string {
		$ids   = preg_split( '/\s+/', trim( $earlier_references ) );
		$ids[] = $earlier_id;
		$ids   = array_values( array_unique( array_filter( $ids, [ self::class, 'isMessageId' ] ) ) );

		return implode( ' ', array_slice( $ids, -self::MAX_REFERENCES ) );
	}

	/**
	 * The quoted earlier email, as Gmail writes it, so mail apps fold it away.
	 *
	 * @param string $sent_at Site-time "Y-m-d H:i:s" the earlier email was sent.
	 * @param string $from    Its From, "Name <address>".
	 * @param string $body    Its HTML body.
	 */
	public static function quoteHtml( string $sent_at, string $from, string $body ): string {
		$time = '' === $sent_at ? false : date_create_immutable( $sent_at, wp_timezone() );
		$when = false === $time ? '' : 'On ' . $time->format( 'D, M j, Y \a\t g:i A' ) . ' ';

		return self::QUOTE_MARK . '<br><div class="gmail_quote">'
			. '<div dir="ltr" class="gmail_attr">' . esc_html( $when . trim( $from ) . ' wrote:' ) . '<br></div>'
			. '<blockquote class="gmail_quote" style="margin:0px 0px 0px 0.8ex;border-left:1px solid rgb(204,204,204);padding-left:1ex">'
			. self::bodyContent( $body )
			. '</blockquote></div>';
	}

	/**
	 * The message with the quote added before `</body>`, once.
	 *
	 * @param string $message Email HTML.
	 * @param string $quote   Result of quoteHtml().
	 */
	public static function withQuote( string $message, string $quote ): string {
		if ( '' === $quote || false !== strpos( $message, self::QUOTE_MARK ) ) {
			return $message;
		}

		$end = strripos( $message, '</body>' );

		return false === $end ? $message . $quote : substr( $message, 0, $end ) . $quote . substr( $message, $end );
	}

	/**
	 * A sent email's HTML as a reply quotes it: the body only, with no open pixel and with
	 * click-tracking links pointing at their real URLs, so the quote counts no opens or clicks.
	 *
	 * @param string $html Email HTML as sent.
	 */
	public static function quotable( string $html ): string {
		$body = self::bodyContent( $html );
		$body = preg_replace( '#<img\b[^>]*route=open[^>]*>#i', '', $body );

		return PersonalTemplate::restoreTrackedLinks( (string) $body );
	}

	/**
	 * The contents of an HTML body: no head, styles, scripts, or comments.
	 *
	 * @param string $html Email HTML.
	 */
	public static function bodyContent( string $html ): string {
		if ( preg_match( '#<body[^>]*>(.*)</body>#is', $html, $inner ) ) {
			$html = $inner[1];
		}

		$html = preg_replace( '#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $html );
		$html = preg_replace( '#<!--.*?-->#s', '', (string) $html );

		return trim( (string) $html );
	}

	/**
	 * The stored Message-ID of an email, with the references and subject it was sent with, or null.
	 *
	 * @param int $email_id CampaignEmail ID.
	 * @return array{id:string,references:string,subject:string,body:string}|null
	 */
	public static function storedMessage( int $email_id ): ?array {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT `value` FROM {$wpdb->prefix}fc_meta WHERE object_type = %s AND object_id = %d AND `key` = %s ORDER BY id DESC LIMIT 1",
				self::META_TYPE,
				$email_id,
				self::META_KEY
			)
		);

		$stored = is_string( $value ) ? json_decode( $value, true ) : null;
		$id     = is_array( $stored ) ? (string) ( $stored['id'] ?? '' ) : '';

		if ( ! self::isMessageId( $id ) ) {
			return null;
		}

		return [
			'id'         => $id,
			'references' => (string) ( $stored['references'] ?? '' ),
			'subject'    => (string) ( $stored['subject'] ?? '' ),
			'body'       => (string) ( $stored['body'] ?? '' ),
		];
	}

	/**
	 * Clears the static state. For tests.
	 */
	public static function reset(): void {
		self::$token      = null;
		self::$pending    = null;
		self::$active          = null;
		self::$mailer_switched = false;
		self::$reply_funnels   = [];
	}

	/**
	 * The email being sent, once wp_mail() saw its marker. For tests.
	 */
	public static function active(): ?array {
		return self::$active;
	}

	/**
	 * Reply details for a Personal reply, or null to send it as a plain Personal email.
	 *
	 * @param object $emailModel The CampaignEmail being sent.
	 * @return array{subject:string,in_reply_to:string,references:string,quote:string}|null
	 */
	private static function replyFor( $emailModel ): ?array {
		global $wpdb;

		$funnel_id     = (int) ( $emailModel->campaign->parent_id ?? 0 );
		$subscriber_id = (int) ( $emailModel->subscriber_id ?? 0 );
		if ( 0 === $funnel_id || 0 === $subscriber_id ) {
			return null;
		}

		// The contact's last sent email from earlier in this automation.
		$earlier = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT ce.id, ce.email_subject, ce.email_headers, ce.scheduled_at, ce.updated_at
				FROM {$wpdb->prefix}fc_campaign_emails ce
				INNER JOIN {$wpdb->prefix}fc_campaigns c ON c.id = ce.campaign_id
				INNER JOIN {$wpdb->prefix}fc_funnel_subscribers fs ON fs.funnel_id = c.parent_id AND fs.subscriber_id = ce.subscriber_id
				WHERE c.parent_id = %d AND c.type = %s AND ce.subscriber_id = %d AND ce.status = %s AND ce.id < %d
					AND ce.created_at >= fs.created_at
				ORDER BY ce.id DESC LIMIT 1",
				$funnel_id,
				'funnel_email_campaign',
				$subscriber_id,
				'sent',
				(int) $emailModel->id
			)
		);

		if ( ! empty( $wpdb->last_error ) ) {
			error_log( 'PersonalReply::replyFor: ' . $wpdb->last_error );
			return null;
		}

		$stored = is_object( $earlier ) ? self::storedMessage( (int) $earlier->id ) : null;
		if ( null === $stored ) {
			if ( is_object( $earlier ) ) {
				error_log( sprintf( 'PersonalReply: email %d sent without replying: earlier email %d has no stored Message-ID.', (int) $emailModel->id, (int) $earlier->id ) );
			}
			return null;
		}

		// An earlier reply went out under "Re: …", not the subject saved on its row.
		$subject = '' !== $stored['subject'] ? $stored['subject'] : trim( (string) $earlier->email_subject );
		if ( '' === $subject ) {
			return null;
		}

		$sent_at = (string) ( $earlier->scheduled_at ?: $earlier->updated_at );

		return [
			'subject'     => self::replySubject( $subject ),
			'in_reply_to' => $stored['id'],
			'references'  => self::references( $stored['references'], $stored['id'] ),
			'quote'       => '' === $stored['body'] ? '' : self::quoteHtml( $sent_at, self::fromOf( $earlier->email_headers ), $stored['body'] ),
		];
	}

	/**
	 * Whether an automation has a step that uses the Personal reply template.
	 *
	 * @param int $funnel_id Automation ID.
	 */
	private static function hasReplyStep( int $funnel_id ): bool {
		global $wpdb;

		if ( 0 === $funnel_id ) {
			return false;
		}

		if ( ! isset( self::$reply_funnels[ $funnel_id ] ) ) {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}fc_campaigns WHERE parent_id = %d AND type = %s AND design_template = %s LIMIT 1",
					$funnel_id,
					'funnel_email_campaign',
					PersonalTemplate::REPLY_ID
				)
			);

			self::$reply_funnels[ $funnel_id ] = ! empty( $found );
		}

		return self::$reply_funnels[ $funnel_id ];
	}

	/**
	 * The From of the earlier email, falling back to FluentCRM's default sender.
	 *
	 * @param mixed $stored_headers The email row's `email_headers`.
	 */
	private static function fromOf( $stored_headers ): string {
		$headers = class_exists( '\FluentCrm\App\Services\Helper' )
			? \FluentCrm\App\Services\Helper::safeUnserialize( $stored_headers )
			: maybe_unserialize( $stored_headers );
		$from    = is_array( $headers ) ? (string) ( $headers['From'] ?? '' ) : '';

		if ( '' === $from && class_exists( '\FluentCrm\App\Services\Helper' ) ) {
			$default = \FluentCrm\App\Services\Helper::getMailHeader( [] );
			$from    = is_array( $default ) ? (string) ( $default['From'] ?? '' ) : '';
		}

		return $from;
	}

	/**
	 * The email ID when it is an automation email, else 0.
	 *
	 * @param mixed $emailModel A CampaignEmail.
	 */
	private static function automationEmailId( $emailModel ): int {
		$campaign = is_object( $emailModel ) ? ( $emailModel->campaign ?? null ) : null;
		$is_funnel = is_object( $campaign ) && 'funnel_email_campaign' === ( $campaign->type ?? '' );

		return $is_funnel ? (int) ( $emailModel->id ?? 0 ) : 0;
	}

	/**
	 * Saves an email's Message-ID, the HTML a reply would quote, and for a reply the references and
	 * subject it was sent with.
	 *
	 * @param int        $email_id   CampaignEmail ID.
	 * @param string     $message_id Message-ID.
	 * @param array|null $reply      The reply details, or null.
	 * @param string     $body       Result of quotable(), or '' when no reply can quote it.
	 */
	private static function store( int $email_id, string $message_id, ?array $reply, string $body ): void {
		global $wpdb;

		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'fc_meta',
			[
				'object_type' => self::META_TYPE,
				'object_id'   => $email_id,
				'key'         => self::META_KEY,
				'value'       => wp_json_encode(
					[
						'id'         => $message_id,
						'references' => (string) ( $reply['references'] ?? '' ),
						'subject'    => (string) ( $reply['subject'] ?? '' ),
						'body'       => $body,
					]
				),
				'created_at'  => $now,
				'updated_at'  => $now,
			]
		);

		if ( ! empty( $wpdb->last_error ) ) {
			error_log( 'PersonalReply::store: ' . $wpdb->last_error );
		}
	}

	/**
	 * Splits headers and pulls out the marker. Null when there is no marker.
	 *
	 * @param mixed $headers wp_mail() headers.
	 * @return array{headers:string|array,marker:string}|null
	 */
	private static function splitMarker( $headers ): ?array {
		// Runs for every email on the site, twice under Gravity SMTP.
		$raw = is_array( $headers ) ? implode( "\n", array_filter( $headers, 'is_string' ) ) : (string) $headers;
		if ( false === stripos( $raw, self::HEADER ) ) {
			return null;
		}

		$was_string = is_string( $headers );
		$lines      = $was_string ? preg_split( '/\r\n|\r|\n/', $headers ) : ( is_array( $headers ) ? $headers : [] );
		$marker     = null;
		$kept       = [];

		foreach ( $lines as $line ) {
			$is_marker = is_string( $line ) && 0 === stripos( ltrim( $line ), self::HEADER . ':' );
			if ( $is_marker ) {
				$marker = trim( substr( ltrim( $line ), strlen( self::HEADER ) + 1 ) );
				continue;
			}

			$kept[] = $line;
		}

		if ( null === $marker ) {
			return null;
		}

		return [
			'headers' => $was_string ? implode( "\r\n", $kept ) : $kept,
			'marker'  => $marker,
		];
	}

	/**
	 * Switches the shared PHPMailer to `smtp` mode so long headers are written as they are.
	 */
	private static function useLongHeaders(): void {
		global $phpmailer;

		if ( ! self::$mailer_switched && is_object( $phpmailer ) && 'mail' === ( $phpmailer->Mailer ?? null ) ) {
			self::$mailer_switched = true;
			$phpmailer->Mailer     = 'smtp';
		}
	}

	/**
	 * Puts PHPMailer back in the mode it had before a reply.
	 */
	private static function restoreMailer(): void {
		global $phpmailer;

		if ( self::$mailer_switched && is_object( $phpmailer ) ) {
			$phpmailer->Mailer = 'mail';
		}

		self::$mailer_switched = false;
	}

	/**
	 * Whether the email being sent is a reply.
	 */
	private static function isActiveReply(): bool {
		return null !== ( self::$active['reply'] ?? null );
	}

	/**
	 * Whether a value is one `<local@domain>` Message-ID with nothing that could break a header.
	 *
	 * @param mixed $id Candidate.
	 */
	private static function isMessageId( $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/^<[^<>\s@]+@[^<>\s@]+>$/', $id );
	}

	/**
	 * This request's marker token, created on first use.
	 */
	private static function token(): string {
		if ( null === self::$token ) {
			self::$token = bin2hex( random_bytes( 16 ) );
		}

		return self::$token;
	}
}
