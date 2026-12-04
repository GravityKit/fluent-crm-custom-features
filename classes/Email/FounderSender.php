<?php

namespace CustomCRM\Email;

/**
 * Lets FluentCRM emails whose From is on an allowlist (zack@gravitykit.com) keep that From,
 * instead of the hello@gravitykit.com Gravity SMTP forces on every email.
 *
 * Other emails with an allowlisted From (Gravity Forms, EDD) stay on hello@: only FluentCRM's
 * sender adds the marker header with this request's token.
 *
 * Relies on Gravity SMTP 2.3.x reading `get_option( 'gravitysmtp_<name>' )` on each send and firing
 * `gravitysmtp_after_mail_updated`. A `GRAVITYSMTP_<CONNECTOR>_FROM_EMAIL` constant would win over this.
 */
class FounderSender {

	public const OPTION = 'customcrm_founder_senders';

	public const HEADER = 'X-GK-Founder-Sender';

	/**
	 * Added to every founder email. Gmail filters cannot match `X-` headers but can match this one:
	 * `list:founder-emails.gravitykit.com`.
	 *
	 * No display name: Gravity SMTP builds SES emails with PHPMailer's `mail` line limit, which
	 * encodes any custom header value over 47 characters, and an encoded `<id>` is not a valid List-Id.
	 */
	public const LIST_ID = '<founder-emails.gravitykit.com>';

	/**
	 * Founder emails must stay on the domain whose DMARC alignment was checked.
	 */
	private const ALLOWED_DOMAIN = 'gravitykit.com';

	private const MAX_NAME_LENGTH = 64;

	/**
	 * Connector settings swapped while armed. A settings save while armed must keep the stored values.
	 */
	private const SWAPPED_KEYS = [ 'from_email', 'force_from_email', 'from_name', 'force_from_name', 'reply_to_email', 'force_reply_to_email' ];

	/**
	 * Per-request secret that proves a marker came from FluentCRM's sender in this request.
	 *
	 * @var string|null
	 */
	private static $token = null;

	/**
	 * The sender to apply while a send attempt is armed: email, name, reply_to.
	 *
	 * @var array<string,string>|null
	 */
	private static $active = null;

	/**
	 * Adds the hooks. Adds none while the allowlist is empty.
	 */
	public static function register(): void {
		if ( empty( self::senders() ) ) {
			return;
		}

		add_filter( 'fluent_crm/email_headers', [ self::class, 'tagHeaders' ], 999, 2 );
		add_filter( 'wp_mail', [ self::class, 'armForMessage' ], 9999, 1 );
		add_action( 'gravitysmtp_after_mail_updated', [ self::class, 'afterMailUpdated' ], 10, 2 );
		// After Gravity SMTP's primary/backup (10) and conditional routing (11) handlers.
		add_filter( 'gravitysmtp_connector_for_sending', [ self::class, 'routeConnector' ], 99, 2 );
		add_filter( 'option_gravitysmtp_' . self::connector(), [ self::class, 'filterConnectorSettings' ], 999, 1 );
		// Gravity SMTP saves a setting by writing back the whole option as read, swapped values included.
		add_filter( 'pre_update_option_gravitysmtp_' . self::connector(), [ self::class, 'keepStoredSender' ], 999, 1 );
		// FluentCRM's spelling. A non-empty list turns its From Email box into a dropdown that still accepts typing.
		add_filter( 'fluent_crm/verfied_email_senders', [ self::class, 'addPickerSenders' ], 20, 1 );
	}

	/**
	 * Adds FluentCRM's default sender and the allowlisted founder addresses to its From Email picker.
	 *
	 * @param mixed $senders Addresses FluentCRM already offers (FluentSMTP's, when installed).
	 * @return array Lowercased and deduplicated, existing entries first.
	 */
	public static function addPickerSenders( $senders ) {
		$list = is_array( $senders ) ? $senders : [];

		try {
			$list[] = self::defaultSender();
			$list   = array_merge( $list, array_keys( self::senders() ) );
		} catch ( \Throwable $e ) {
			error_log( 'FounderSender::addPickerSenders: ' . $e->getMessage() );
		}

		$picker = [];
		foreach ( $list as $email ) {
			if ( ! is_string( $email ) ) {
				continue;
			}

			$email = strtolower( trim( $email ) );
			if ( is_email( $email ) && ! in_array( $email, $picker, true ) ) {
				$picker[] = $email;
			}
		}

		return $picker;
	}

	/**
	 * FluentCRM's global From address, or empty when unset.
	 */
	private static function defaultSender(): string {
		$settings = get_option( 'fluentcrm-global-settings', [] );
		$email    = is_array( $settings ) ? ( $settings['email_settings']['from_email'] ?? '' ) : '';

		return is_string( $email ) ? $email : '';
	}

	/**
	 * Sends founder emails through one connector only, with no backup retry.
	 *
	 * SES, the default: it signs as gravitykit.com and adds no `Sender:` header. Mailgun adds
	 * `Sender: <user>=gravitykit.com@mg.gravitykit.com`, which Outlook shows as "on behalf of".
	 * The SES user on production may send as hello@ and zack@ only, so a new founder address also
	 * needs adding to its IAM policy, or SES refuses its emails. `force` is Gravity SMTP's own form (its test-send button uses it); a plain connector name
	 * would retry the same connector after a failure instead of stopping.
	 *
	 * @param string|bool|array $current Connector chosen so far.
	 * @param array             $email   wp_mail() arguments with the original headers.
	 * @return string|bool|array
	 */
	public static function routeConnector( $current, $email = [] ) {
		try {
			$headers   = is_array( $email ) ? ( $email['headers'] ?? '' ) : '';
			$inspected = self::inspectHeaders( $headers );
			if ( null === $inspected || null === self::senderFromInspection( $inspected ) ) {
				return $current;
			}

			return [ 'force' => true, 'connector' => self::connector() ];
		} catch ( \Throwable $e ) {
			error_log( 'FounderSender::routeConnector: ' . $e->getMessage() );
			return $current;
		}
	}

	/**
	 * Step 1: marks a FluentCRM email whose From is allowlisted.
	 *
	 * @param array $headers Header lines FluentCRM passes to wp_mail().
	 * @param array $data    FluentCRM email data; `$data['headers']['From']` holds the From value.
	 * @return array
	 */
	public static function tagHeaders( $headers, $data = [] ) {
		// Runs inside FluentCRM's sender: an error must never stop sending.
		try {
			$from = is_array( $data ) && isset( $data['headers']['From'] ) ? (string) $data['headers']['From'] : '';
			if ( ! is_array( $headers ) || '' === $from ) {
				return $headers;
			}

			$is_allowed = null !== self::senderFor( self::parseAddress( $from ) );
			if ( ! $is_allowed ) {
				return $headers;
			}

			$headers[] = self::HEADER . ': ' . self::token();
		} catch ( \Throwable $e ) {
			error_log( 'FounderSender::tagHeaders: ' . $e->getMessage() );
		}

		return $headers;
	}

	/**
	 * Step 2: on every send attempt, disarm first, strip the marker, then arm for a valid one.
	 *
	 * @param array $atts wp_mail() arguments.
	 * @return array
	 */
	public static function armForMessage( $atts ) {
		self::$active = null;

		try {
			if ( ! is_array( $atts ) || empty( $atts['headers'] ) ) {
				return $atts;
			}

			$inspected = self::inspectHeaders( $atts['headers'] );
			if ( null === $inspected ) {
				return $atts;
			}

			$sender = self::senderFromInspection( $inspected );
			$kept   = $inspected['kept'];
			$from   = $inspected['from'];

			if ( null !== $sender && ! $inspected['has_list'] ) {
				$kept[] = 'List-Id: ' . self::LIST_ID;
			}

			$atts['headers'] = $inspected['was_string'] ? implode( "\r\n", $kept ) : $kept;

			if ( null !== $sender ) {
				$typed_name   = self::cleanName( self::parseName( $from ) );
				self::$active = [
					'email'    => $sender['email'],
					'name'     => '' !== $typed_name ? $typed_name : $sender['name'],
					'reply_to' => $sender['reply_to'],
				];
			}
		} catch ( \Throwable $e ) {
			self::$active = null;
			error_log( 'FounderSender::armForMessage: ' . $e->getMessage() );
		}

		return $atts;
	}

	/**
	 * Step 3: while armed, the connector reads the founder sender as its forced From.
	 *
	 * Force stays on with new values: with force off, Gravity SMTP would run `wp_mail_from`
	 * filters and another plugin could change the address.
	 *
	 * @param mixed $value Stored option value: a JSON string.
	 * @return mixed
	 */
	public static function filterConnectorSettings( $value ) {
		if ( null === self::$active || ! is_string( $value ) ) {
			return $value;
		}

		$settings = json_decode( $value, true );
		if ( ! is_array( $settings ) ) {
			return $value;
		}

		$settings['from_email']           = self::$active['email'];
		$settings['force_from_email']     = true;
		$settings['from_name']            = self::$active['name'];
		$settings['force_from_name']      = true;
		$settings['reply_to_email']       = self::$active['reply_to'];
		$settings['force_reply_to_email'] = true;

		$encoded = wp_json_encode( $settings );

		return false === $encoded ? $value : $encoded;
	}

	/**
	 * Puts the stored From, name and Reply-To back into a connector settings write made while armed.
	 *
	 * Gravity SMTP's `Opts_Data_Store::save()` reads the option (swapped, while armed) and writes all of it
	 * back. That happens if an OAuth connector refreshes its token mid-send, or if a settings save runs
	 * after an attempt that never wrote its status.
	 *
	 * @param mixed $value Option value about to be written: a JSON string.
	 * @return mixed
	 */
	public static function keepStoredSender( $value ) {
		if ( null === self::$active || ! is_string( $value ) ) {
			return $value;
		}

		$armed = self::$active;

		try {
			self::$active = null;
			$stored_raw   = get_option( 'gravitysmtp_' . self::connector(), '' );
		} catch ( \Throwable $e ) {
			error_log( 'FounderSender::keepStoredSender: ' . $e->getMessage() );
			$stored_raw = '';
		} finally {
			self::$active = $armed;
		}

		$settings = json_decode( $value, true );
		if ( ! is_array( $settings ) ) {
			return $value;
		}

		$stored = is_string( $stored_raw ) ? json_decode( $stored_raw, true ) : null;
		$stored = is_array( $stored ) ? $stored : [];

		foreach ( self::SWAPPED_KEYS as $key ) {
			if ( array_key_exists( $key, $stored ) ) {
				$settings[ $key ] = $stored[ $key ];
			} else {
				unset( $settings[ $key ] );
			}
		}

		$encoded = wp_json_encode( $settings );

		return false === $encoded ? $value : $encoded;
	}

	/**
	 * Step 4: disarms once Gravity SMTP writes the attempt's status. Keeps the armed window inside
	 * one attempt, so a settings save can never write the founder address into the real option.
	 *
	 * @param int   $id     Email log row ID.
	 * @param array $values Columns written.
	 */
	public static function afterMailUpdated( $id, $values = [] ): void {
		if ( is_array( $values ) && array_key_exists( 'status', $values ) ) {
			self::$active = null;
		}
	}

	/**
	 * Allowlisted senders keyed by lowercase address. Entries outside gravitykit.com are dropped.
	 *
	 * @return array<string,array{email:string,name:string,reply_to:string}>
	 */
	public static function senders(): array {
		$raw = apply_filters( 'customcrm/founder_sender/senders', get_option( self::OPTION, [] ) );
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$senders = [];
		foreach ( $raw as $email => $entry ) {
			$email = strtolower( trim( (string) $email ) );
			if ( ! self::isAllowedAddress( $email ) ) {
				continue;
			}

			$entry    = is_array( $entry ) ? $entry : [];
			$reply_to = strtolower( trim( (string) ( $entry['reply_to'] ?? '' ) ) );

			$senders[ $email ] = [
				'email'    => $email,
				'name'     => self::cleanName( (string) ( $entry['name'] ?? '' ) ),
				'reply_to' => is_email( $reply_to ) ? $reply_to : $email,
			];
		}

		return $senders;
	}

	/**
	 * The Gravity SMTP connector founder emails are sent through.
	 */
	public static function connector(): string {
		$connector = apply_filters( 'customcrm/founder_sender/connector', 'amazon' );

		return is_string( $connector ) && '' !== $connector ? $connector : 'amazon';
	}

	/**
	 * Clears the static state. For tests.
	 */
	public static function reset(): void {
		self::$token  = null;
		self::$active = null;
	}

	/**
	 * The armed sender, or null. For tests.
	 *
	 * @return array<string,string>|null
	 */
	public static function active(): ?array {
		return self::$active;
	}

	/**
	 * Splits headers and pulls out the marker. Null when there is no marker.
	 *
	 * @param string|array $headers wp_mail() headers.
	 * @return array{kept:array,marker:string,from:string,has_list:bool,was_string:bool}|null
	 */
	private static function inspectHeaders( $headers ): ?array {
		if ( empty( $headers ) ) {
			return null;
		}

		$was_string = is_string( $headers );
		$raw        = $was_string ? $headers : implode( "\n", array_filter( (array) $headers, 'is_string' ) );
		if ( false === stripos( $raw, self::HEADER ) ) {
			return null;
		}

		$lines    = $was_string ? preg_split( '/\r\n|\r|\n/', $headers ) : (array) $headers;
		$marker   = null;
		$from     = '';
		$has_list = false;
		$kept     = [];

		foreach ( $lines as $line ) {
			if ( ! is_string( $line ) ) {
				$kept[] = $line;
				continue;
			}

			$colon = strpos( $line, ':' );
			$name  = false === $colon ? '' : strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = false === $colon ? '' : trim( substr( $line, $colon + 1 ) );

			if ( strtolower( self::HEADER ) === $name ) {
				$marker = $value;
				continue;
			}

			if ( 'from' === $name ) {
				$from = $value;
			}

			if ( 'list-id' === $name ) {
				$has_list = true;
			}

			$kept[] = $line;
		}

		if ( null === $marker ) {
			return null;
		}

		return compact( 'kept', 'marker', 'from', 'has_list', 'was_string' );
	}

	/**
	 * The allowlist entry, when the marker carries this request's token and From is allowlisted.
	 *
	 * @param array $inspected Result of inspectHeaders().
	 * @return array{email:string,name:string,reply_to:string}|null
	 */
	private static function senderFromInspection( array $inspected ): ?array {
		$token_matches = null !== self::$token && hash_equals( self::$token, $inspected['marker'] );

		return $token_matches ? self::senderFor( self::parseAddress( $inspected['from'] ) ) : null;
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

	/**
	 * The allowlist entry for an address.
	 *
	 * @param string $email Lowercase address.
	 * @return array{email:string,name:string,reply_to:string}|null
	 */
	private static function senderFor( string $email ): ?array {
		if ( '' === $email ) {
			return null;
		}

		$senders = self::senders();

		return $senders[ $email ] ?? null;
	}

	/**
	 * Whether an address is valid and on the allowed domain.
	 *
	 * @param string $email Lowercase address.
	 */
	private static function isAllowedAddress( string $email ): bool {
		$suffix = '@' . self::ALLOWED_DOMAIN;

		return (bool) is_email( $email ) && substr( $email, -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * The address in `Name <addr>` or a bare `addr`, lowercased.
	 *
	 * @param string $from From header value.
	 */
	public static function parseAddress( string $from ): string {
		$from = trim( $from );
		if ( preg_match( '/<([^<>]+)>\s*$/', $from, $match ) ) {
			$from = $match[1];
		}

		return strtolower( trim( $from ) );
	}

	/**
	 * The display name in `Name <addr>`, without surrounding quotes. Empty for a bare address.
	 *
	 * @param string $from From header value.
	 */
	private static function parseName( string $from ): string {
		$from = trim( $from );
		if ( ! preg_match( '/^(.*)<[^<>]+>\s*$/s', $from, $match ) ) {
			return '';
		}

		$name = trim( $match[1] );
		if ( strlen( $name ) >= 2 && '"' === $name[0] && '"' === substr( $name, -1 ) ) {
			$name = stripcslashes( substr( $name, 1, -1 ) );
		}

		return $name;
	}

	/**
	 * Removes line breaks, control characters and double quotes; trims; caps the length.
	 *
	 * @param string $name Display name.
	 */
	public static function cleanName( string $name ): string {
		$name = preg_replace( '/[\x00-\x1F\x7F"]+/u', ' ', $name );
		$name = trim( preg_replace( '/\s+/u', ' ', (string) $name ) );

		return trim( mb_substr( $name, 0, self::MAX_NAME_LENGTH ) );
	}
}
