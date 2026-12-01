<?php
/**
 * EDD Software Licensing data for the upgrade merge tags.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

/**
 * Read-only access to customers, licenses, upgrade paths, prices and upgrade costs.
 */
class LicenseUpgradeRepository implements LicenseRepository {

	/**
	 * Whether EDD and Software Licensing are loaded.
	 *
	 * Same functions EddUpgradeCartDriver::isAvailable() needs, plus the lookups used here.
	 *
	 * @return bool
	 */
	public function isAvailable(): bool {
		$functions = [
			'edd_get_customer_by',
			'edd_software_licensing',
			'edd_sl_get_license_upgrades',
			'edd_sl_get_license_upgrade_url',
			'edd_sl_get_license_upgrade_cost',
			'edd_get_variable_prices',
			'edd_get_price_option_name',
			'edd_has_variable_prices',
			'edd_currency_filter',
			'edd_format_amount',
		];

		foreach ( $functions as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Customer by WordPress user ID, then by email.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $email   Contact email.
	 * @return int
	 */
	public function findCustomerId( int $user_id, string $email ): int {
		if ( $user_id > 0 ) {
			$customer = edd_get_customer_by( 'user_id', $user_id );

			if ( $customer && ! empty( $customer->id ) ) {
				return (int) $customer->id;
			}
		}

		$email = trim( $email );

		if ( '' === $email ) {
			return 0;
		}

		$customer = edd_get_customer_by( 'email', $email );

		return ( $customer && ! empty( $customer->id ) ) ? (int) $customer->id : 0;
	}

	/**
	 * Top-level licenses in one of the statuses.
	 *
	 * @param int      $customer_id EDD customer ID.
	 * @param string[] $statuses    License statuses.
	 * @return array<int,array{id:int,status:string,activation_limit:int,activation_count:int}>
	 */
	public function getLicenses( int $customer_id, array $statuses ): array {
		global $wpdb;

		$statuses = array_values( array_filter( array_map( 'strval', $statuses ) ) );

		if ( $customer_id <= 0 || ! $statuses ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$table        = $wpdb->prefix . 'edd_licenses';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE customer_id = %d AND parent = 0 AND status IN ({$placeholders}) ORDER BY id ASC", array_merge( [ $customer_id ], $statuses ) ) );

		$licenses = [];

		foreach ( (array) $ids as $id ) {
			$license = edd_software_licensing()->get_license( (int) $id );

			if ( ! $license ) {
				continue;
			}

			$licenses[] = [
				'id'               => (int) $license->ID,
				'download_id'      => (int) $license->download_id,
				'status'           => (string) $license->status,
				'activation_limit' => (int) $license->activation_limit,
				'activation_count' => (int) $license->activation_count,
			];
		}

		return $licenses;
	}

	/**
	 * Upgrade paths open to the license.
	 *
	 * @param int $license_id License ID.
	 * @return array<int|string,array<string,mixed>>
	 */
	public function getUpgradePaths( int $license_id ): array {
		$paths = edd_sl_get_license_upgrades( $license_id );

		return is_array( $paths ) ? $paths : [];
	}

	/**
	 * Variable prices of a download.
	 *
	 * @param int $download_id Download ID.
	 * @return array<int|string,array<string,mixed>>
	 */
	public function getPrices( int $download_id ): array {
		$prices = edd_get_variable_prices( $download_id );

		return is_array( $prices ) ? $prices : [];
	}

	/**
	 * Software Licensing's upgrade URL.
	 *
	 * @param int $license_id License ID.
	 * @param int $upgrade_id Upgrade path ID.
	 * @return string
	 */
	public function getUpgradeUrl( int $license_id, int $upgrade_id ): string {
		$url = edd_sl_get_license_upgrade_url( $license_id, $upgrade_id );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Download title plus price name.
	 *
	 * @param int $license_id License ID.
	 * @return string
	 */
	public function getProductName( int $license_id ): string {
		$license = edd_software_licensing()->get_license( $license_id );

		if ( ! $license ) {
			return '';
		}

		$download_id = (int) $license->download_id;
		$title       = (string) get_post_field( 'post_title', $download_id, 'raw' );
		$price_id    = $license->price_id;
		$has_price   = null !== $price_id && '' !== $price_id && false !== $price_id;
		$price_name  = '';

		if ( $has_price && edd_has_variable_prices( $download_id ) ) {
			$price_name = (string) edd_get_price_option_name( $download_id, (int) $price_id );
		}

		return '' === $price_name ? $title : $title . ' (' . $price_name . ')';
	}

	/**
	 * The upgrade price the cart charges before any discount code.
	 *
	 * Prefers the store's gk_upgrade_cost_shown() (mu-plugin upgrade-minimum.php), which applies the
	 * same $1 minimum the cart adds on top of Software Licensing's cost.
	 *
	 * @param int $license_id License ID.
	 * @param int $upgrade_id Upgrade path ID.
	 * @return float|null
	 */
	public function getUpgradeCost( int $license_id, int $upgrade_id ): ?float {
		$cost = function_exists( 'gk_upgrade_cost_shown' )
			? gk_upgrade_cost_shown( $license_id, $upgrade_id )
			: edd_sl_get_license_upgrade_cost( $license_id, $upgrade_id );

		return is_numeric( $cost ) ? (float) $cost : null;
	}

	/**
	 * Store-formatted amount.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public function formatAmount( float $amount ): string {
		return (string) edd_currency_filter( edd_format_amount( $amount ) );
	}

	/**
	 * The price after a discount code, using EDD's own checks and the cart's own discount amount.
	 *
	 * Checks run without a cart and without setting session errors. The product and category rules
	 * are checked against a one-item cart of this download and price, the way EDD keys cart items,
	 * and a once-per-customer code is refused when the recipient has already redeemed it.
	 *
	 * Not applied: the `edd_is_discount_valid` filter. Its hooks on this store read the checkout
	 * session, which a campaign send (often cron) does not have: EDD All Access and WP Fusion refuse
	 * any gated code when nobody is logged in, and the intro-pricing rule passes every code on an
	 * empty cart. Run here, they would answer for the sender, not the recipient. Gated codes are
	 * still refused at checkout; at worst the email quotes a discount checkout then declines.
	 *
	 * @param string $code        Discount code.
	 * @param int    $download_id Download.
	 * @param int    $price_id    Price option.
	 * @param float  $base        Price before the code.
	 * @param array  $context     customer_id, license_id, upgrade_id.
	 * @return array{price:float,type:string,amount:float}|null
	 */
	public function discountedPrice( string $code, int $download_id, int $price_id, float $base, array $context = [] ): ?array {
		$has_api = function_exists( 'edd_get_discount_by_code' ) && function_exists( 'edd_get_item_discount_amount' );

		if ( '' === $code || ! $has_api ) {
			return null;
		}

		$discount = edd_get_discount_by_code( $code );

		$exists = $discount instanceof \EDD_Discount && $discount->exists();

		if ( ! $exists ) {
			return null;
		}

		// is_active() also refuses expired and not-yet-started codes; false = do not write the status.
		$is_usable = $discount->is_active( false, false )
			&& ! $discount->is_expired( false )
			&& ! $discount->is_maxed_out( false )
			&& $discount->is_product_requirements_met( false, [ $download_id . '_' . $price_id ] )
			&& $discount->is_valid_for_categories( false, [ $download_id ] )
			&& ! $this->isUsedByCustomer( $discount, (int) ( $context['customer_id'] ?? 0 ) );

		$min_price = (float) $discount->get_min_price();
		$meets_min = $min_price <= 0 || $base >= $min_price;

		if ( ! $is_usable || ! $meets_min ) {
			return null;
		}

		// The cart's own per-item calculation, which rounds the discount (not the total) to the cent.
		// The item is shaped like the upgrade line Software Licensing puts in the cart. Both copies
		// share one hash: EDD otherwise gives each a random one, treats them as two items, and
		// splits a flat discount between them.
		$license_id = (int) ( $context['license_id'] ?? 0 );
		$upgrade_id = (int) ( $context['upgrade_id'] ?? 0 );
		$item       = [
			'id'       => $download_id,
			'quantity' => 1,
			'hash'     => md5( 'gk_upgrade:' . $download_id . ':' . $price_id . ':' . $license_id . ':' . $upgrade_id ),
			'options'  => [
				'price_id'   => $price_id,
				'is_upgrade' => true,
				'upgrade_id' => $upgrade_id,
				'license_id' => $license_id,
				'cost'       => $base,
			],
		];
		$amount     = (float) edd_get_item_discount_amount( $item, [ $item ], [ $discount ], $base );

		if ( $amount <= 0 ) {
			return null;
		}

		$price = max( 0.0, $base - $amount );

		// The store's cart keeps every discounted upgrade at its minimum (mu-plugin upgrade-minimum.php).
		if ( function_exists( 'gk_upgrade_discount_leaves_minimum' ) ) {
			$item  = [
				'options' => [
					'is_upgrade' => true,
					'upgrade_id' => 0,
				],
			];
			$price = (float) gk_upgrade_discount_leaves_minimum( $price, [ $code ], $item, $base );
		}

		if ( $price >= $base ) {
			return null;
		}

		return [
			'price'  => round( $price, 2 ),
			'type'   => 'flat' === $discount->get_type() ? 'flat' : 'percent',
			'amount' => (float) $discount->get_amount(),
		];
	}

	/**
	 * Whether a once-per-customer code was already redeemed by this customer. EDD's own check.
	 *
	 * @param \EDD_Discount $discount    Discount.
	 * @param int           $customer_id EDD customer ID; 0 when unknown.
	 * @return bool
	 */
	private function isUsedByCustomer( $discount, int $customer_id ): bool {
		if ( $customer_id <= 0 || ! function_exists( 'edd_get_customer' ) ) {
			return false;
		}

		$customer = edd_get_customer( $customer_id );
		$email    = $customer && ! empty( $customer->email ) ? (string) $customer->email : '';

		return '' !== $email && (bool) $discount->is_used( $email, false );
	}
}
