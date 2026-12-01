<?php
/**
 * {{gk_lifetime.*}} merge tags: each contact's upgrade link to the Lifetime All Access Pass.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Lifetime;

/**
 * Picks the Lifetime All Access Pass option that fits a contact's license and gives FluentCRM the
 * Software Licensing upgrade URL for it.
 *
 * Usage: {{gk_lifetime.upgrade_url_code.BFPRO25|https://www.gravitykit.com/black-friday/#lifetime}}
 *
 * Runs inside campaign sends, so parseSmartCode() never throws: any error, or a store without
 * Software Licensing, gives the tag's default value.
 */
class LifetimeUpgradeLink {

	/** Merge tag group: {{gk_lifetime.<key>}}. */
	const GROUP = 'gk_lifetime';

	/** The Lifetime All Access Pass download. */
	const LIFETIME_DOWNLOAD_ID = 843058;

	/** License statuses that can be offered an upgrade. Disabled and revoked licenses cannot. */
	const ELIGIBLE_STATUSES = [ 'active', 'inactive', 'expired' ];

	/** Key prefix for the URL with a discount code: upgrade_url_code.<CODE>. */
	const CODE_PREFIX = 'upgrade_url_code.';

	/**
	 * License data.
	 *
	 * @var LicenseSource
	 */
	private $source;

	/**
	 * Chosen upgrade per subscriber ID for this request (false = none).
	 *
	 * @var array<int,array<string,mixed>|false>
	 */
	private $cache = [];

	/**
	 * Sets the data source.
	 *
	 * @param LicenseSource|null $source Data source; EDD Software Licensing when null.
	 */
	public function __construct( ?LicenseSource $source = null ) {
		$this->source = $source ? $source : new EddLicenseSource();
	}

	/**
	 * Adds the group to FluentCRM's merge tag list and handles its tags.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'fluent_crm/extended_smart_codes', [ $this, 'addSmartCodeGroup' ], 100 );
		add_filter( 'fluent_crm/smartcode_group_callback_' . self::GROUP, [ $this, 'parseSmartCode' ], 10, 4 );
	}

	/**
	 * Adds the group to the editor's merge tag list.
	 *
	 * @param array<int,array<string,mixed>> $groups Merge tag groups shown in the editor.
	 * @return array<int,array<string,mixed>>
	 */
	public function addSmartCodeGroup( $groups ) {
		if ( ! is_array( $groups ) ) {
			return $groups;
		}

		$group = self::GROUP;

		$groups[] = [
			'key'        => $group,
			'title'      => __( 'Lifetime All Access Upgrade', 'fluent-crm-custom-features' ),
			'shortcodes' => [
				'{{' . $group . '.upgrade_url}}'           => __( 'Upgrade URL to Lifetime All Access', 'fluent-crm-custom-features' ),
				'{{' . $group . '.upgrade_url_code.CODE}}' => __( 'Upgrade URL with a discount code (replace CODE)', 'fluent-crm-custom-features' ),
				'{{' . $group . '.option_name}}'           => __( 'Lifetime option name ("Lifetime Up to 3 Sites")', 'fluent-crm-custom-features' ),
				'{{' . $group . '.current_product}}'       => __( 'Current product and plan', 'fluent-crm-custom-features' ),
				'{{' . $group . '.upgrade_cost}}'          => __( 'Upgrade price before any discount code', 'fluent-crm-custom-features' ),
				'{{' . $group . '.intro}}'                 => __( 'Intro sentence for license holders (default for everyone else)', 'fluent-crm-custom-features' ),
			],
		];

		return $groups;
	}

	/**
	 * FluentCRM callback for {{gk_lifetime.*}}. Always returns a string and never throws.
	 *
	 * @param string $code          Full merge tag.
	 * @param string $value_key     Part after the group key, before the pipe.
	 * @param string $default_value Value after the pipe.
	 * @param mixed  $subscriber    FluentCRM Subscriber.
	 * @return string
	 */
	public function parseSmartCode( $code, $value_key, $default_value, $subscriber ) {
		$default = is_scalar( $default_value ) ? (string) $default_value : '';

		try {
			$value = $this->resolve( is_scalar( $value_key ) ? (string) $value_key : '', $default, $subscriber );
		} catch ( \Throwable $e ) {
			self::logError( $e );
			return $default;
		}

		if ( null !== $value ) {
			return $value;
		}

		$is_previewing = defined( 'FLUENTCRM_PREVIEWING_EMAIL' );

		return $is_previewing ? (string) __( 'Dynamic text will be available in the real email', 'fluent-crm-custom-features' ) : $default;
	}

	/**
	 * Value for a key.
	 *
	 * @param string $value_key  Key after the group.
	 * @param string $fallback   Default value.
	 * @param mixed  $subscriber FluentCRM Subscriber.
	 * @return string|null Null when the contact has no upgrade to show.
	 */
	private function resolve( string $value_key, string $fallback, $subscriber ): ?string {
		$is_code_key = 0 === strpos( $value_key, self::CODE_PREFIX );
		$known_keys  = [ 'upgrade_url', 'option_name', 'current_product', 'upgrade_cost', 'intro' ];
		$is_known    = $is_code_key || in_array( $value_key, $known_keys, true );

		if ( ! $is_known ) {
			return $fallback;
		}

		$is_available = $this->source->isAvailable();

		if ( ! $is_available ) {
			return $fallback;
		}

		$choice = $this->choiceForSubscriber( $subscriber );

		if ( ! $choice ) {
			return null;
		}

		if ( $is_code_key ) {
			$code = self::sanitizeCode( substr( $value_key, strlen( self::CODE_PREFIX ) ) );

			return '' === $code ? $choice['url'] : add_query_arg( 'discount', $code, $choice['url'] );
		}

		switch ( $value_key ) {
			case 'upgrade_url':
				return $choice['url'];
			case 'option_name':
				return esc_html( $choice['option_name'] );
			case 'current_product':
				return '' === $choice['current_product'] ? null : esc_html( $choice['current_product'] );
			case 'upgrade_cost':
				return '' === $choice['upgrade_cost'] ? null : $choice['upgrade_cost'];
			case 'intro':
				return $this->intro( $choice );
		}

		return $fallback;
	}

	/**
	 * The license holder's intro. Null (so the default shows) when a part is missing.
	 *
	 * @param array<string,mixed> $choice Chosen upgrade.
	 * @return string|null
	 */
	private function intro( array $choice ): ?string {
		$has_parts = '' !== $choice['current_product'] && '' !== $choice['upgrade_cost'];

		if ( ! $has_parts ) {
			return null;
		}

		return sprintf(
			/* translators: 1: current product and plan, 2: Lifetime option name, 3: upgrade price. */
			__( 'You have %1$s. Upgrade it to %2$s and you pay only the difference: %3$s before your discount. Log in to your GravityKit account first so checkout shows this price.', 'fluent-crm-custom-features' ),
			esc_html( $choice['current_product'] ),
			esc_html( $choice['option_name'] ),
			$choice['upgrade_cost']
		);
	}

	/**
	 * The chosen upgrade for a subscriber, cached per subscriber ID for this request.
	 *
	 * @param mixed $subscriber FluentCRM Subscriber.
	 * @return array<string,mixed>|null
	 */
	private function choiceForSubscriber( $subscriber ): ?array {
		if ( ! is_object( $subscriber ) ) {
			return null;
		}

		$subscriber_id = isset( $subscriber->id ) ? (int) $subscriber->id : 0;

		if ( $subscriber_id > 0 && array_key_exists( $subscriber_id, $this->cache ) ) {
			$cached = $this->cache[ $subscriber_id ];
			return $cached ? $cached : null;
		}

		$choice = $this->findChoice( $subscriber );

		if ( $subscriber_id > 0 ) {
			$this->cache[ $subscriber_id ] = $choice ? $choice : false;
		}

		return $choice;
	}

	/**
	 * Looks up the chosen upgrade.
	 *
	 * @param object $subscriber FluentCRM Subscriber.
	 * @return array<string,mixed>|null
	 */
	private function findChoice( $subscriber ): ?array {
		$user_id = method_exists( $subscriber, 'getWpUserId' ) ? (int) $subscriber->getWpUserId() : 0;
		$email   = isset( $subscriber->email ) ? (string) $subscriber->email : '';

		$customer_id = $this->source->findCustomerId( $user_id, $email );

		if ( $customer_id <= 0 ) {
			return null;
		}

		$licenses = $this->source->getLicenses( $customer_id );

		if ( ! $licenses ) {
			return null;
		}

		$upgrades = [];

		foreach ( $licenses as $license ) {
			$upgrades[ (int) $license['id'] ] = $this->source->getUpgrades( (int) $license['id'] );
		}

		$choice = self::choose( $licenses, $upgrades, self::lifetimeOptions( $this->source->getLifetimePrices() ) );

		if ( ! $choice ) {
			return null;
		}

		$url = $this->source->getUpgradeUrl( $choice['license_id'], $choice['upgrade_id'] );

		// Software Licensing falls back to the home URL when the path is unknown; that link would do nothing.
		$is_upgrade_url = false !== strpos( $url, 'sl_license_upgrade' );

		if ( ! $is_upgrade_url ) {
			return null;
		}

		$cost = $this->source->getUpgradeCost( $choice['license_id'], $choice['upgrade_id'] );

		$choice['url']             = esc_url_raw( $url );
		$choice['current_product'] = self::cleanProductName( $this->source->getProductName( $choice['license_id'] ) );
		$choice['upgrade_cost']    = ( null !== $cost && 0 <= $cost ) ? $this->source->formatAmount( $cost ) : '';

		return $choice;
	}

	/**
	 * Non-legacy Lifetime options with their site limits, smallest first.
	 *
	 * @param array<int|string,array<string,mixed>> $prices Variable prices of the Lifetime download.
	 * @return array<int,array{price_id:int,name:string,limit:int}>
	 */
	public static function lifetimeOptions( array $prices ): array {
		$options = [];

		foreach ( $prices as $price_id => $price ) {
			$name      = isset( $price['name'] ) ? (string) $price['name'] : '';
			$limit     = isset( $price['license_limit'] ) ? (int) $price['license_limit'] : 0;
			$is_legacy = false !== stripos( $name, 'legacy' );

			// Legacy options are not sold; a 0 limit (unlimited) is only on legacy options today.
			if ( $is_legacy || $limit <= 0 || '' === $name ) {
				continue;
			}

			$options[] = [
				'price_id' => (int) $price_id,
				'name'     => $name,
				'limit'    => $limit,
			];
		}

		usort(
			$options,
			function ( $a, $b ) {
				return $a['limit'] <=> $b['limit'];
			}
		);

		return $options;
	}

	/**
	 * The selection rule. Pure: no WordPress calls.
	 *
	 * Per license: sites needed is the activation limit, or for unlimited licenses the sites in use
	 * (at least 1); the smallest Lifetime option covering it wins. Across licenses: active first,
	 * then the largest chosen option, then the lowest license ID.
	 *
	 * @param array<int,array<string,mixed>>                       $licenses Licenses (id, status, activation_limit, activation_count).
	 * @param array<int,array<int|string,array<string,mixed>>>     $upgrades license_id => upgrade_id => path.
	 * @param array<int,array{price_id:int,name:string,limit:int}> $options  From lifetimeOptions().
	 * @return array{license_id:int,upgrade_id:int,price_id:int,option_name:string,limit:int,is_active:bool}|null
	 */
	public static function choose( array $licenses, array $upgrades, array $options ): ?array {
		$best = null;

		foreach ( $licenses as $license ) {
			$license_id = (int) $license['id'];
			$status     = (string) $license['status'];
			$is_allowed = in_array( $status, self::ELIGIBLE_STATUSES, true );

			if ( ! $is_allowed ) {
				continue;
			}

			$limit        = (int) $license['activation_limit'];
			$sites_needed = $limit > 0 ? $limit : max( 1, (int) $license['activation_count'] );

			// Lifetime price ID => upgrade ID, for paths this license can take.
			$paths = [];

			foreach ( (array) ( $upgrades[ $license_id ] ?? [] ) as $upgrade_id => $path ) {
				$is_lifetime = isset( $path['download_id'] ) && self::LIFETIME_DOWNLOAD_ID === (int) $path['download_id'];

				if ( $is_lifetime && isset( $path['price_id'] ) ) {
					$paths[ (int) $path['price_id'] ] = (int) $upgrade_id;
				}
			}

			$pick = null;

			foreach ( $options as $option ) {
				$fits = isset( $paths[ $option['price_id'] ] ) && $option['limit'] >= $sites_needed;

				if ( $fits ) {
					$pick = $option;
					break;
				}
			}

			if ( ! $pick ) {
				continue;
			}

			$candidate = [
				'license_id'  => $license_id,
				'upgrade_id'  => $paths[ $pick['price_id'] ],
				'price_id'    => $pick['price_id'],
				'option_name' => $pick['name'],
				'limit'       => $pick['limit'],
				'is_active'   => 'active' === $status,
			];

			$is_better = null === $best || self::compare( $candidate, $best ) > 0;

			if ( $is_better ) {
				$best = $candidate;
			}
		}

		return $best;
	}

	/**
	 * Positive when $a should win over $b.
	 *
	 * @param array<string,mixed> $a Candidate.
	 * @param array<string,mixed> $b Current best.
	 * @return int
	 */
	private static function compare( array $a, array $b ): int {
		if ( $a['is_active'] !== $b['is_active'] ) {
			return $a['is_active'] ? 1 : -1;
		}

		if ( $a['limit'] !== $b['limit'] ) {
			return $a['limit'] <=> $b['limit'];
		}

		return $b['license_id'] <=> $a['license_id'];
	}

	/**
	 * Drops "(Legacy)" from a product name; customers never see that word on their plan.
	 *
	 * @param string $name Product name.
	 * @return string
	 */
	public static function cleanProductName( string $name ): string {
		$name = (string) preg_replace( '/\s*\(\s*legacy\s*\)/i', '', $name );
		$name = (string) preg_replace( '/\s*\(\s*\)/', '', $name );

		return trim( (string) preg_replace( '/\s{2,}/', ' ', $name ) );
	}

	/**
	 * Keeps a discount code to letters, digits, underscores and hyphens.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	public static function sanitizeCode( string $code ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $code );
	}

	/**
	 * Logs a swallowed error.
	 *
	 * @param \Throwable $e Error.
	 * @return void
	 */
	private static function logError( \Throwable $e ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( '[gk_lifetime merge tag] ' . get_class( $e ) . ': ' . $e->getMessage() );
	}
}
