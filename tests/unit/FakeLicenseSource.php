<?php

namespace CustomCRM\Tests;

use CustomCRM\Lifetime\LicenseSource;
use CustomCRM\Lifetime\LifetimeUpgradeLink;

/**
 * In-memory license data. Mirrors the live Lifetime price list and upgrade path IDs by default.
 */
class FakeLicenseSource implements LicenseSource {

	/** @var bool */
	public $available = true;

	/** @var array<int,int> user_id => customer_id */
	public $customers_by_user = [];

	/** @var array<string,int> email => customer_id */
	public $customers_by_email = [];

	/** @var array<int,array<int,array<string,mixed>>> customer_id => licenses */
	public $licenses = [];

	/** @var array<int,array<int,array<string,mixed>>> license_id => upgrades */
	public $upgrades = [];

	/** @var array<int,string> license_id => product name */
	public $products = [];

	/** @var array<int,float|null> license_id => cost */
	public $costs = [];

	/** @var array<int|string,array<string,mixed>> */
	public $prices;

	/** @var string|null Method name that throws. */
	public $throw_in = null;

	/** @var string|null Replaces every upgrade URL. */
	public $url_override = null;

	/** @var array<string,int> Calls per method. */
	public $calls = [];

	public function __construct() {
		$this->prices = self::livePrices();
	}

	/**
	 * Lifetime All Access Pass prices as on live (non-legacy 1, 2, 5, 6, 7; legacy 3, 4).
	 */
	public static function livePrices(): array {
		return [
			1 => [ 'name' => 'Lifetime Single Site', 'license_limit' => 1, 'amount' => '499.00' ],
			2 => [ 'name' => 'Lifetime Up to 3 Sites', 'license_limit' => 3, 'amount' => '699.00' ],
			3 => [ 'name' => 'Lifetime Unlimited Sites (Legacy)', 'license_limit' => 0, 'amount' => '1999.00' ],
			4 => [ 'name' => 'Lifetime Up to 1,000 Sites (Legacy)', 'license_limit' => 1000, 'amount' => '1499.00' ],
			5 => [ 'name' => 'Lifetime Up to 10 Sites', 'license_limit' => 10, 'amount' => '899.00' ],
			6 => [ 'name' => 'Lifetime Up to 25 Sites', 'license_limit' => 25, 'amount' => '1099.00' ],
			7 => [ 'name' => 'Lifetime Up to 100 Sites', 'license_limit' => 100, 'amount' => '1299.00' ],
		];
	}

	/**
	 * Upgrade paths from a license to every Lifetime price, upgrade_id = 100 + price_id.
	 */
	public static function allLifetimePaths(): array {
		$paths = [];
		foreach ( array_keys( self::livePrices() ) as $price_id ) {
			$paths[ 100 + $price_id ] = [ 'download_id' => LifetimeUpgradeLink::LIFETIME_DOWNLOAD_ID, 'price_id' => $price_id, 'discount' => 0, 'pro_rated' => 1 ];
		}
		return $paths;
	}

	/**
	 * Adds a customer with one license that can upgrade to every Lifetime option.
	 */
	public function addLicense( int $customer_id, int $license_id, string $status, int $limit, int $count = 0 ): void {
		$this->licenses[ $customer_id ][] = [
			'id'               => $license_id,
			'status'           => $status,
			'activation_limit' => $limit,
			'activation_count' => $count,
		];
		$this->upgrades[ $license_id ] = self::allLifetimePaths();
		$this->products[ $license_id ] = 'All Access Pass (Up to 3 Sites)';
		$this->costs[ $license_id ]    = 450.5;
	}

	private function track( string $method ): void {
		$this->calls[ $method ] = ( $this->calls[ $method ] ?? 0 ) + 1;
		if ( $this->throw_in === $method ) {
			throw new \RuntimeException( 'boom in ' . $method );
		}
	}

	public function isAvailable(): bool {
		$this->track( __FUNCTION__ );
		return $this->available;
	}

	public function findCustomerId( int $user_id, string $email ): int {
		$this->track( __FUNCTION__ );
		if ( $user_id > 0 && isset( $this->customers_by_user[ $user_id ] ) ) {
			return $this->customers_by_user[ $user_id ];
		}
		return $this->customers_by_email[ $email ] ?? 0;
	}

	public function getLicenses( int $customer_id ): array {
		$this->track( __FUNCTION__ );
		return $this->licenses[ $customer_id ] ?? [];
	}

	public function getUpgrades( int $license_id ): array {
		$this->track( __FUNCTION__ );
		return $this->upgrades[ $license_id ] ?? [];
	}

	public function getLifetimePrices(): array {
		$this->track( __FUNCTION__ );
		return $this->prices;
	}

	public function getUpgradeUrl( int $license_id, int $upgrade_id ): string {
		$this->track( __FUNCTION__ );
		if ( null !== $this->url_override ) {
			return $this->url_override;
		}
		return 'https://www.gravitykit.com/checkout/?edd_action=sl_license_upgrade&license_id=' . $license_id . '&upgrade_id=' . $upgrade_id;
	}

	public function getProductName( int $license_id ): string {
		$this->track( __FUNCTION__ );
		return $this->products[ $license_id ] ?? '';
	}

	public function getUpgradeCost( int $license_id, int $upgrade_id ): ?float {
		$this->track( __FUNCTION__ );
		return $this->costs[ $license_id ] ?? null;
	}

	public function formatAmount( float $amount ): string {
		$this->track( __FUNCTION__ );
		return '&#36;' . number_format( $amount, 2 );
	}
}
