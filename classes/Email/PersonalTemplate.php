<?php

namespace CustomCRM\Email;

/**
 * A "Personal" design template: the email reads like a typed one. It is sent with no template
 * styling, no footer or "view in browser" link, no `List-Unsubscribe` header (so Gmail shows no
 * "Unsubscribe" link), and no open or click tracking.
 *
 * It has no unsubscribe link at all: use it for personal check-ins only.
 */
class PersonalTemplate {

	public const ID = 'gk_personal';

	/**
	 * Same email, sent as a reply to the contact's last email from the same automation. See PersonalReply.
	 */
	public const REPLY_ID = 'gk_personal_reply';

	/**
	 * Adds the hooks.
	 */
	public static function register(): void {
		add_filter( 'fluent_crm/email_design_templates', [ self::class, 'addTemplate' ], 20, 1 );
		add_filter( 'fluent_crm/email-design-template-' . self::ID, [ self::class, 'render' ], 10, 3 );
		add_filter( 'fluent_crm/email-design-template-' . self::REPLY_ID, [ self::class, 'render' ], 10, 3 );
		// Runs before FluentCRM adds click tracking and the open pixel (CampaignEmail::getEmailBody()).
		add_filter( 'fluentcrm_email_body_text', [ self::class, 'disableTracking' ], 999, 3 );
		add_filter( 'fluent_crm/enable_unsub_header', [ self::class, 'disableUnsubscribeHeader' ], 20, 4 );
	}

	/**
	 * Adds "Personal" and "Personal reply" to FluentCRM's template picker.
	 *
	 * @param mixed $templates Templates keyed by ID.
	 * @return mixed
	 */
	public static function addTemplate( $templates ) {
		if ( ! is_array( $templates ) ) {
			return $templates;
		}

		// The editor's style panel expects a config; "Plain Left" is the closest look.
		$config = $templates['classic']['config'] ?? [];

		$templates[ self::ID ] = [
			'id'            => self::ID,
			'label'         => __( 'Personal', 'fluent-crm-custom-features' ),
			'image'         => self::image( false ),
			'config'        => $config,
			'use_gutenberg' => true,
		];

		$templates[ self::REPLY_ID ] = [
			'id'            => self::REPLY_ID,
			'label'         => __( 'Personal reply', 'fluent-crm-custom-features' ),
			'image'         => self::image( true ),
			'config'        => $config,
			'use_gutenberg' => true,
		];

		return $templates;
	}

	/**
	 * The email's HTML: the body, and the preheader when one is set. Nothing else.
	 *
	 * @param string $emailBody    Body before the template.
	 * @param array  $templateData `email_body` (parsed blocks) and `preHeader`.
	 * @param mixed  $campaign     The campaign being sent; its open tracking is turned off.
	 * @return string
	 */
	public static function render( $emailBody, $templateData = [], $campaign = null ) {
		// FluentCRM adds the open pixel after this, from this campaign object's settings.
		self::turnOffTracking( $campaign );

		$body       = is_array( $templateData ) && isset( $templateData['email_body'] ) ? (string) $templateData['email_body'] : (string) $emailBody;
		// Automation emails get click tracking when queued, before any per-email filter runs.
		$body       = self::restoreTrackedLinks( $body );
		$pre_header = is_array( $templateData ) && isset( $templateData['preHeader'] ) ? trim( (string) $templateData['preHeader'] ) : '';

		$hidden_pre_header = '' === $pre_header
			? ''
			: '<span style="display:none;font-size:0;line-height:0;max-height:0;max-width:0;opacity:0;overflow:hidden;visibility:hidden;mso-hide:all;">' . esc_html( $pre_header ) . '</span>';

		return '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head><body>'
			. $hidden_pre_header
			. '<div dir="ltr">' . $body . '</div>'
			. '</body></html>';
	}

	/**
	 * Turns off open and click tracking for a Personal email, in memory, before FluentCRM applies it.
	 *
	 * @param string $emailBody  Parsed body.
	 * @param mixed  $subscriber Recipient.
	 * @param mixed  $emailModel The CampaignEmail being sent.
	 * @return string
	 */
	public static function disableTracking( $emailBody, $subscriber = null, $emailModel = null ) {
		try {
			self::turnOffTracking( self::campaignOf( $emailModel ) );
		} catch ( \Throwable $e ) {
			error_log( 'PersonalTemplate::disableTracking: ' . $e->getMessage() );
		}

		return $emailBody;
	}

	/**
	 * Leaves the `List-Unsubscribe` headers off a Personal email.
	 *
	 * @param mixed $enabled    Whether FluentCRM adds the headers.
	 * @param mixed $data       Email data.
	 * @param mixed $subscriber Recipient.
	 * @param mixed $emailModel The CampaignEmail being sent.
	 * @return mixed
	 */
	public static function disableUnsubscribeHeader( $enabled, $data = null, $subscriber = null, $emailModel = null ) {
		try {
			return null === self::campaignOf( $emailModel ) ? $enabled : false;
		} catch ( \Throwable $e ) {
			error_log( 'PersonalTemplate::disableUnsubscribeHeader: ' . $e->getMessage() );
			return $enabled;
		}
	}

	/**
	 * Sets the campaign's open and click tracking to off, in memory only.
	 *
	 * @param mixed $campaign Campaign model, or null.
	 */
	private static function turnOffTracking( $campaign ): void {
		if ( ! is_object( $campaign ) ) {
			return;
		}

		$settings                  = is_array( $campaign->settings ) ? $campaign->settings : [];
		$settings['open_tracker']  = 'no';
		$settings['click_tracker'] = 'no';
		$campaign->settings        = $settings;
	}

	/**
	 * Swaps each click-tracking link (`<site>?ns_url=<short>&mid=…`) back to the URL it stands for.
	 *
	 * Smart Links stay tracked: they only work through FluentCRM's redirect.
	 *
	 * @param string $html Email body.
	 * @return string
	 */
	public static function restoreTrackedLinks( string $html ): string {
		if ( false === strpos( $html, 'ns_url=' ) ) {
			return $html;
		}

		$restored = preg_replace_callback(
			'/href=(["\'])([^"\']*ns_url=[^"\']*)\1/i',
			function ( $match ) {
				$query = (string) wp_parse_url( html_entity_decode( $match[2], ENT_QUOTES ), PHP_URL_QUERY );
				parse_str( $query, $args );
				$short    = isset( $args['ns_url'] ) && is_string( $args['ns_url'] ) ? $args['ns_url'] : '';
				$original = '' === $short ? null : self::originalUrl( $short );

				$keep_tracked = null === $original || false !== strpos( $original, 'smart_url' );

				return $keep_tracked ? $match[0] : 'href=' . $match[1] . esc_url( $original ) . $match[1];
			},
			$html
		);

		return is_string( $restored ) ? $restored : $html;
	}

	/**
	 * The URL FluentCRM stored for a click-tracking short code, or null.
	 *
	 * @param string $short Short code from `ns_url`.
	 */
	private static function originalUrl( string $short ): ?string {
		if ( ! class_exists( '\FluentCrm\App\Models\UrlStores' ) ) {
			return null;
		}

		$row = \FluentCrm\App\Models\UrlStores::getRowByShort( $short );
		$url = is_object( $row ) && isset( $row->url ) ? (string) $row->url : '';

		return '' === $url ? null : $url;
	}

	/**
	 * The email's campaign when it uses either Personal template, else null.
	 *
	 * @param mixed $emailModel A CampaignEmail.
	 * @return object|null
	 */
	private static function campaignOf( $emailModel ) {
		$campaign = is_object( $emailModel ) ? ( $emailModel->campaign ?? null ) : null;
		if ( ! is_object( $campaign ) ) {
			return null;
		}

		$uses_template = self::isPersonal( $campaign->design_template ?? '' );

		return $uses_template ? $campaign : null;
	}

	/**
	 * Whether a design template ID is one of the Personal templates.
	 *
	 * @param mixed $template Design template ID.
	 */
	public static function isPersonal( $template ): bool {
		return in_array( $template, [ self::ID, self::REPLY_ID ], true );
	}

	/**
	 * Picker thumbnail: a few lines of left-aligned text, like a typed email. The reply version
	 * has a quoted block under it.
	 *
	 * @param bool $reply Whether to draw the quoted block.
	 */
	private static function image( bool $reply ): string {
		$lines = $reply
			? '<rect x="12" y="12" width="40" height="5" rx="2" fill="#9ca3af"/>'
				. '<rect x="12" y="24" width="96" height="4" rx="2" fill="#d1d5db"/>'
				. '<rect x="12" y="34" width="70" height="4" rx="2" fill="#d1d5db"/>'
				. '<rect x="12" y="50" width="2" height="28" fill="#d1d5db"/>'
				. '<rect x="20" y="52" width="80" height="4" rx="2" fill="#e5e7eb"/>'
				. '<rect x="20" y="62" width="72" height="4" rx="2" fill="#e5e7eb"/>'
				. '<rect x="20" y="72" width="56" height="4" rx="2" fill="#e5e7eb"/>'
			: '<rect x="12" y="14" width="40" height="5" rx="2" fill="#9ca3af"/>'
				. '<rect x="12" y="28" width="96" height="4" rx="2" fill="#d1d5db"/>'
				. '<rect x="12" y="38" width="88" height="4" rx="2" fill="#d1d5db"/>'
				. '<rect x="12" y="48" width="70" height="4" rx="2" fill="#d1d5db"/>'
				. '<rect x="12" y="66" width="24" height="5" rx="2" fill="#9ca3af"/>';

		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 90"><rect width="120" height="90" fill="#fff"/>' . $lines . '</svg>';

		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
