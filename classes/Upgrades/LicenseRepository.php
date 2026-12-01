<?php
/**
 * License data the upgrade merge tags read.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

/**
 * LicenseUpgradeRepository reads EDD and Software Licensing; tests pass an in-memory one.
 */
interface LicenseRepository {

	/**
	 * Whether EDD and Software Licensing are loaded.
	 *
	 * @return bool
	 */
	public function isAvailable(): bool;

	/**
	 * EDD customer ID by WordPress user ID, then by email. 0 when neither matches.
	 *
	 * @param int    $user_id WordPress user ID (0 for none).
	 * @param string $email   Contact email.
	 * @return int
	 */
	public function findCustomerId( int $user_id, string $email ): int;

	/**
	 * The customer's top-level licenses in one of these statuses.
	 *
	 * @param int      $customer_id EDD customer ID.
	 * @param string[] $statuses    License statuses.
	 * @return array<int,array{id:int,status:string,activation_limit:int,activation_count:int}>
	 */
	public function getLicenses( int $customer_id, array $statuses ): array;

	/**
	 * Upgrade paths open to a license: upgrade_id => [download_id, price_id, ...].
	 *
	 * @param int $license_id License ID.
	 * @return array<int|string,array<string,mixed>>
	 */
	public function getUpgradePaths( int $license_id ): array;

	/**
	 * Variable prices of a download: price_id => [name, license_limit, ...].
	 *
	 * @param int $download_id Download ID.
	 * @return array<int|string,array<string,mixed>>
	 */
	public function getPrices( int $download_id ): array;

	/**
	 * Software Licensing's checkout URL for an upgrade.
	 *
	 * @param int $license_id License ID.
	 * @param int $upgrade_id Upgrade path ID.
	 * @return string
	 */
	public function getUpgradeUrl( int $license_id, int $upgrade_id ): string;

	/**
	 * Download title, plus the price name when the download has variable prices.
	 *
	 * @param int $license_id License ID.
	 * @return string
	 */
	public function getProductName( int $license_id ): string;

	/**
	 * Software Licensing's upgrade price before any discount code. Null when unknown.
	 *
	 * @param int $license_id License ID.
	 * @param int $upgrade_id Upgrade path ID.
	 * @return float|null
	 */
	public function getUpgradeCost( int $license_id, int $upgrade_id ): ?float;

	/**
	 * An amount in the store's currency format.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public function formatAmount( float $amount ): string;
}
