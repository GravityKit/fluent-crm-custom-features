<?php
/**
 * Where the Lifetime upgrade merge tag reads license data from.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Lifetime;

/**
 * Data the Lifetime upgrade link needs. The live implementation reads EDD Software Licensing;
 * tests pass their own so the selection rule runs without WordPress.
 */
interface LicenseSource {

	/**
	 * Whether every EDD and Software Licensing function the lookup needs is loaded.
	 *
	 * @return bool
	 */
	public function isAvailable(): bool;

	/**
	 * EDD customer ID for a WordPress user ID, then for an email address. 0 when neither matches.
	 *
	 * @param int    $user_id WordPress user ID (0 when the contact has none).
	 * @param string $email   Contact email.
	 * @return int
	 */
	public function findCustomerId( int $user_id, string $email ): int;

	/**
	 * The customer's top-level licenses in an eligible status.
	 *
	 * @param int $customer_id EDD customer ID.
	 * @return array<int,array{id:int,status:string,activation_limit:int,activation_count:int}>
	 */
	public function getLicenses( int $customer_id ): array;

	/**
	 * Software Licensing upgrade paths open to a license: upgrade_id => [download_id, price_id, ...].
	 *
	 * @param int $license_id License ID.
	 * @return array<int|string,array<string,mixed>>
	 */
	public function getUpgrades( int $license_id ): array;

	/**
	 * Price options of the Lifetime All Access Pass: price_id => [name, license_limit].
	 *
	 * @return array<int|string,array<string,mixed>>
	 */
	public function getLifetimePrices(): array;

	/**
	 * Software Licensing's checkout URL that puts this upgrade in the cart.
	 *
	 * @param int $license_id License ID.
	 * @param int $upgrade_id Upgrade path ID.
	 * @return string
	 */
	public function getUpgradeUrl( int $license_id, int $upgrade_id ): string;

	/**
	 * The license's product as customers see it: the download title, plus the price name when the
	 * download has variable prices. Not yet cleaned of "(Legacy)".
	 *
	 * @param int $license_id License ID.
	 * @return string
	 */
	public function getProductName( int $license_id ): string;

	/**
	 * What Software Licensing charges for this upgrade before any discount code. Null when unknown.
	 *
	 * @param int $license_id License ID.
	 * @param int $upgrade_id Upgrade path ID.
	 * @return float|null
	 */
	public function getUpgradeCost( int $license_id, int $upgrade_id ): ?float;

	/**
	 * An amount in the store's currency format, e.g. "$149.00".
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public function formatAmount( float $amount ): string;
}
