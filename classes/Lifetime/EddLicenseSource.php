<?php
/**
 * EDD Software Licensing data for the Lifetime upgrade merge tag.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Lifetime;

/**
 * Reads customers, licenses and upgrade paths from EDD and Software Licensing. Read-only.
 */
class EddLicenseSource implements LicenseSource {

	/**
	 * Whether EDD and Software Licensing are loaded.
	 *
	 * @return bool
	 */
	public function isAvailable(): bool {
		$functions = [
			'edd_get_customer_by',
			'edd_software_licensing',
			'edd_sl_get_license_upgrades',
			'edd_sl_get_license_upgrade_url',
			'edd_get_variable_prices',
			'edd_get_price_option_name',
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
	 * Top-level licenses in an eligible status.
	 *
	 * @param int $customer_id EDD customer ID.
	 * @return array<int,array{id:int,status:string,activation_limit:int,activation_count:int}>
	 */
	public function getLicenses( int $customer_id ): array {
		global $wpdb;

		if ( $customer_id <= 0 ) {
			return [];
		}

		$statuses     = LifetimeUpgradeLink::ELIGIBLE_STATUSES;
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
	public function getUpgrades( int $license_id ): array {
		$upgrades = edd_sl_get_license_upgrades( $license_id );

		return is_array( $upgrades ) ? $upgrades : [];
	}

	/**
	 * Lifetime All Access Pass prices.
	 *
	 * @return array<int|string,array<string,mixed>>
	 */
	public function getLifetimePrices(): array {
		$prices = edd_get_variable_prices( LifetimeUpgradeLink::LIFETIME_DOWNLOAD_ID );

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

		if ( $has_price && function_exists( 'edd_has_variable_prices' ) && edd_has_variable_prices( $download_id ) ) {
			$price_name = (string) edd_get_price_option_name( $download_id, (int) $price_id );
		}

		return '' === $price_name ? $title : $title . ' (' . $price_name . ')';
	}

	/**
	 * Software Licensing's upgrade cost.
	 *
	 * @param int $license_id License ID.
	 * @param int $upgrade_id Upgrade path ID.
	 * @return float|null
	 */
	public function getUpgradeCost( int $license_id, int $upgrade_id ): ?float {
		if ( ! function_exists( 'edd_sl_get_license_upgrade_cost' ) ) {
			return null;
		}

		$cost = edd_sl_get_license_upgrade_cost( $license_id, $upgrade_id );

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
}
