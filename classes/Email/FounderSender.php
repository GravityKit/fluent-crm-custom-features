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
	 */
	public const LIST_ID = 'GravityKit founder emails <founder-emails.gravitykit.com>';

	/**
	 * Founder emails must stay on the domain whose DMARC alignment was checked.
	 */
	private const ALLOWED_DOMAIN = 'gravitykit.com';

	private const MAX_NAME_LENGTH = 64;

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

		foreach ( self::connectors() as $connector ) {
			add_filter( 'option_gravitysmtp_' . $connector, [ self::class, 'filterConnectorSettings' ], 999, 1 );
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

			$raw = is_string( $atts['headers'] ) ? $atts['headers'] : implode( "\n", array_filter( (array) $atts['headers'], 'is_string' ) );
			if ( false === stripos( $raw, self::HEADER ) ) {
				return $atts;
			}

			$was_string = is_string( $atts['headers'] );
			$lines      = $was_string ? preg_split( '/\r\n|\r|\n/', $atts['headers'] ) : (array) $atts['headers'];
			$marker     = null;
			$from       = '';
			$has_list   = false;
			$kept       = [];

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
				return $atts;
			}

			$token_matches = null !== self::$token && hash_equals( self::$token, $marker );
			$sender        = $token_matches ? self::senderFor( self::parseAddress( $from ) ) : null;

			if ( null !== $sender && ! $has_list ) {
				$kept[] = 'List-Id: ' . self::LIST_ID;
			}

			$atts['headers'] = $was_string ? implode( "\r\n", $kept ) : $kept;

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
	 * Gravity SMTP connectors whose settings are swapped. Covers both the primary and the backup,
	 * so a retry on the backup keeps the founder From.
	 *
	 * @return string[]
	 */
	public static function connectors(): array {
		$connectors = apply_filters( 'customcrm/founder_sender/connectors', [ 'amazon', 'mailgun' ] );

		return is_array( $connectors ) ? array_values( array_filter( array_map( 'strval', $connectors ) ) ) : [];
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
