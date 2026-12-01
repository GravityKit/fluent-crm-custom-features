<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\LicenseRepository;

/**
 * In-memory license data. Lifetime prices match live on 2026-12-01.
 */
class FakeLicenseRepository implements LicenseRepository {

	const LIFETIME = 843058;

	public $available          = true;
	public $customers_by_user  = [];
	public $customers_by_email = [];
	public $licenses           = [];
	public $upgrades           = [];
	public $products           = [];
	public $costs              = [];
	public $prices;
	public $throw_in           = null;
	public $url_override       = null;
	public $calls              = [];
	public $statuses_asked     = [];

	/** @var array<string,array{type:string,amount:float}> Usable codes for the Lifetime download, uppercase. */
	public $discounts = [
		'BFPRO25' => [ 'type' => 'percent', 'amount' => 25.0 ],
		'FLAT100' => [ 'type' => 'flat', 'amount' => 100.0 ],
	];

	/** @var array<int,array> Arguments of each discountedPrice() call. */
	public $discount_calls = [];

	public function __construct() {
		$this->prices = [ self::LIFETIME => self::livePrices() ];
	}

	/**
	 * Lifetime All Access Pass prices as on live.
	 */
	public static function livePrices(): array {
		return [
			1 => [ 'name' => 'Lifetime Single Site', 'license_limit' => 1 ],
			2 => [ 'name' => 'Lifetime Up to 3 Sites', 'license_limit' => 3 ],
			5 => [ 'name' => 'Lifetime Up to 10 Sites', 'license_limit' => 10 ],
			6 => [ 'name' => 'Lifetime Up to 25 Sites', 'license_limit' => 25 ],
			7 => [ 'name' => 'Lifetime Up to 100 Sites', 'license_limit' => 100 ],
			3 => [ 'name' => 'Lifetime Up to 1,000 Sites (Legacy)', 'license_limit' => 1000 ],
			4 => [ 'name' => 'Lifetime Unlimited Sites (Legacy)', 'license_limit' => '' ],
		];
	}

	/**
	 * Paths from a license to every Lifetime price; upgrade_id = 100 + price_id.
	 */
	public static function allLifetimePaths(): array {
		$paths = [];
		foreach ( array_keys( self::livePrices() ) as $price_id ) {
			$paths[ 100 + $price_id ] = [ 'download_id' => self::LIFETIME, 'price_id' => $price_id, 'discount' => 0, 'pro_rated' => 1 ];
		}
		return $paths;
	}

	public function addLicense( int $customer_id, int $license_id, string $status, int $limit, int $count = 0 ): void {
		$this->licenses[ $customer_id ][] = [
			'id'               => $license_id,
			'download_id'      => 17,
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

	/**
	 * Filters by status the way the SQL query does.
	 */
	public function getLicenses( int $customer_id, array $statuses ): array {
		$this->track( __FUNCTION__ );
		$this->statuses_asked = $statuses;
		return array_values( array_filter( $this->licenses[ $customer_id ] ?? [], function ( $l ) use ( $statuses ) {
			return in_array( $l['status'], $statuses, true );
		} ) );
	}

	public function getUpgradePaths( int $license_id ): array {
		$this->track( __FUNCTION__ );
		return $this->upgrades[ $license_id ] ?? [];
	}

	public function getPrices( int $download_id ): array {
		$this->track( __FUNCTION__ );
		return $this->prices[ $download_id ] ?? [];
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
		return array_key_exists( $license_id, $this->costs ) ? $this->costs[ $license_id ] : null;
	}

	/**
	 * Same arithmetic as EDD_Discount::get_discounted_amount(), for codes in $discounts on the Lifetime download.
	 */
	public function discountedPrice( string $code, int $download_id, int $price_id, float $base, array $context = [] ): ?array {
		$this->track( __FUNCTION__ );
		$this->discount_calls[] = [ $code, $download_id, $price_id, $base, $context ];
		$d = $this->discounts[ strtoupper( $code ) ] ?? null;
		if ( ! $d || self::LIFETIME !== $download_id ) {
			return null;
		}
		$price = 'flat' === $d['type'] ? max( 0, $base - $d['amount'] ) : $base - $base * $d['amount'] / 100;
		return [ 'price' => round( $price, 2 ), 'type' => $d['type'], 'amount' => $d['amount'] ];
	}

	public function formatAmount( float $amount ): string {
		$this->track( __FUNCTION__ );
		return '&#36;' . number_format( $amount, 2 );
	}
}
