<?php
/**
 * One link for every recipient that opens each person's own upgrade checkout.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

/**
 * FluentCRM tracks a campaign link only when every recipient's copy has the same URL (it maps the
 * first recipient's hrefs once per campaign). link_code gives everyone one URL; this class sends
 * each click on to that contact's upgrade, and only for a click with the email's own token.
 *
 * The URL sits under /checkout/ because the live site caches the home URL for every visitor.
 */
class UpgradeLinkRouter {

	/** Query parameter naming the target. */
	const TARGET_PARAM = 'gk_upgrade';

	/** Query parameter with the discount code. */
	const CODE_PARAM = 'gk_code';

	/**
	 * Builds each contact's upgrade URL.
	 *
	 * @var UpgradeSmartCodes
	 */
	private $tags;

	/**
	 * Sets the tag handler used to resolve each contact's URL.
	 *
	 * @param UpgradeSmartCodes|null $tags Tag handler; a new one when null.
	 */
	public function __construct( ?UpgradeSmartCodes $tags = null ) {
		$this->tags = $tags ? $tags : new UpgradeSmartCodes();
	}

	/**
	 * Hooks the tracked-click and direct-visit handlers.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'fluentcrm_email_url_click', [ $this, 'onTrackedClick' ], 10, 3 );
		add_action( 'template_redirect', [ $this, 'onDirectVisit' ], 1 );
	}

	/**
	 * The same URL for every recipient.
	 *
	 * @param string $slug Target slug.
	 * @param string $code Discount code, already sanitized; empty for none.
	 * @return string
	 */
	public static function linkUrl( string $slug, string $code = '' ): string {
		$args = [ self::TARGET_PARAM => $slug ];

		if ( '' !== $code ) {
			$args[ self::CODE_PARAM ] = $code;
		}

		$base = function_exists( 'edd_get_checkout_uri' ) ? edd_get_checkout_uri() : home_url( '/checkout/' );

		return add_query_arg( $args, $base );
	}

	/**
	 * Target slug and code from a URL's query, sanitized. Null when it is not one of our links.
	 *
	 * @param array<string,mixed> $query Query arguments.
	 * @return array{0:string,1:string}|null
	 */
	public static function parseQuery( array $query ): ?array {
		$raw_slug = $query[ self::TARGET_PARAM ] ?? '';

		if ( ! is_string( $raw_slug ) || '' === $raw_slug ) {
			return null;
		}

		$slug = sanitize_key( $raw_slug );
		$code = isset( $query[ self::CODE_PARAM ] ) && is_string( $query[ self::CODE_PARAM ] ) ? UpgradeSmartCodes::sanitizeCode( $query[ self::CODE_PARAM ] ) : '';

		return '' === $slug ? null : [ $slug, $code ];
	}

	/**
	 * After FluentCRM records a click on one of our links, sends the contact to their upgrade.
	 *
	 * Any failure returns and lets FluentCRM redirect to the link itself, where onDirectVisit()
	 * takes over.
	 *
	 * @param string $redirect_url URL FluentCRM is about to redirect to.
	 * @param int    $mail_id      Campaign email row.
	 * @param object $url_data     FluentCRM URL row, with the click's url_token.
	 * @return void
	 */
	public function onTrackedClick( $redirect_url, $mail_id = 0, $url_data = null ): void {
		try {
			$destination = $this->trackedDestination( (string) $redirect_url, (int) $mail_id, $url_data );
		} catch ( \Throwable $e ) {
			self::logError( 'onTrackedClick', $e );
			return;
		}

		if ( null === $destination ) {
			return;
		}

		$this->redirect( $destination );
	}

	/**
	 * Destination for a tracked click, or null when the URL is not one of our links.
	 *
	 * @param string $redirect_url URL FluentCRM is about to redirect to.
	 * @param int    $mail_id      Campaign email row.
	 * @param object $url_data     FluentCRM URL row.
	 * @return string|null
	 */
	public function trackedDestination( string $redirect_url, int $mail_id, $url_data ): ?string {
		$query_string = (string) wp_parse_url( $redirect_url, PHP_URL_QUERY );
		parse_str( $query_string, $query );
		$parsed = self::parseQuery( $query );

		if ( ! $parsed ) {
			return null;
		}

		$subscriber = $this->verifiedSubscriber( $mail_id, $url_data );

		return $this->destination( $parsed[0], $parsed[1], $subscriber, $query );
	}

	/**
	 * Handles a visit that did not come through a tracked click: the logged-in user's contact, then
	 * the contact FluentCRM's fc_hash_secure cookie names, else the fallback page.
	 *
	 * @return void
	 */
	public function onDirectVisit(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link from an email; it only redirects.
		$parsed = self::parseQuery( wp_unslash( $_GET ) );

		if ( ! $parsed ) {
			return;
		}

		try {
			$destination = $this->destination( $parsed[0], $parsed[1], $this->currentSubscriber(), [] );
		} catch ( \Throwable $e ) {
			self::logError( 'onDirectVisit', $e );
			$destination = home_url( '/' );
		}

		$this->redirect( $destination );
	}

	/**
	 * Where a contact (or an unknown visitor) goes for this target and code.
	 *
	 * @param string              $slug       Target slug.
	 * @param string              $code       Discount code; empty for none.
	 * @param object|null         $subscriber FluentCRM contact, or null when unknown.
	 * @param array<string,mixed> $query      Query of the clicked URL; its utm_* values win.
	 * @return string
	 */
	public function destination( string $slug, string $code, $subscriber, array $query ): string {
		$target   = UpgradeTargets::get( $slug );
		$fallback = $target && ! empty( $target['fallback_url'] ) ? (string) $target['fallback_url'] : home_url( '/' );

		if ( ! $target || ! $subscriber ) {
			return $fallback;
		}

		$key = '' === $code ? $slug . '.url' : $slug . '.url_code.' . $code;
		$url = (string) $this->tags->parseSmartCode( '', $key, $fallback, $subscriber );

		$is_upgrade = '' !== $url && $url !== $fallback;

		if ( ! $is_upgrade ) {
			return $fallback;
		}

		// The campaign's own utm values (FluentCRM adds them to tracked links) beat the target's.
		$utm = [];

		foreach ( $query as $name => $value ) {
			$is_utm = is_string( $name ) && 0 === strpos( $name, 'utm_' ) && is_string( $value ) && '' !== $value;

			if ( $is_utm ) {
				$utm[ sanitize_key( $name ) ] = sanitize_text_field( $value );
			}
		}

		return $utm ? add_query_arg( array_map( 'rawurlencode', $utm ), $url ) : $url;
	}

	/**
	 * The campaign email's contact, only when the click has that email's token.
	 *
	 * @param int    $mail_id  Campaign email row.
	 * @param object $url_data FluentCRM URL row with the click's url_token.
	 * @return object|null
	 */
	private function verifiedSubscriber( int $mail_id, $url_data ) {
		$has_model = class_exists( '\FluentCrm\App\Models\CampaignEmail' );

		if ( $mail_id <= 0 || ! $has_model || ! is_object( $url_data ) || empty( $url_data->url_token ) ) {
			return null;
		}

		$campaign_email = \FluentCrm\App\Models\CampaignEmail::with( [ 'subscriber' ] )->find( $mail_id );

		if ( ! $campaign_email || ! $campaign_email->subscriber ) {
			return null;
		}

		$token_matches = hash_equals( substr( (string) $campaign_email->email_hash, 0, 8 ), (string) $url_data->url_token );

		return $token_matches ? $campaign_email->subscriber : null;
	}

	/**
	 * The visitor's contact: the logged-in user's, then the one FluentCRM's secure cookie names.
	 *
	 * @return object|null
	 */
	private function currentSubscriber() {
		if ( ! function_exists( 'FluentCrmApi' ) ) {
			return null;
		}

		$contact = FluentCrmApi( 'contacts' )->getCurrentContact( true, true );

		return $contact ? $contact : null;
	}

	/**
	 * Sends the visitor on and stops. Never cached: the destination is personal.
	 *
	 * @param string $url Destination.
	 * @return void
	 */
	protected function redirect( string $url ): void {
		nocache_headers();
		wp_redirect( esc_url_raw( $url ), 307 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- targets are set in code.
		exit;
	}

	/**
	 * Logs a swallowed error.
	 *
	 * @param string     $where Method.
	 * @param \Throwable $e     Error.
	 * @return void
	 */
	private static function logError( string $where, \Throwable $e ): void {
		error_log( sprintf( '[fluent-crm-custom-features] gk_upgrade %s: %s in %s:%d', $where, $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
