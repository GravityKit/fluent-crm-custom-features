<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\Selectors\CoverSitesSelector;
use CustomCRM\Upgrades\UpgradeOfferResolver;
use PHPUnit\Framework\TestCase;

/**
 * The selection rule on plain arrays: no WordPress, no EDD.
 */
class CoverSitesSelectorTest extends TestCase {

	private function options(): array {
		return UpgradeOfferResolver::targetOptions( FakeLicenseRepository::livePrices(), [ 'Legacy' ] );
	}

	private function paths(): array {
		return UpgradeOfferResolver::pathsTo( FakeLicenseRepository::allLifetimePaths(), FakeLicenseRepository::LIFETIME );
	}

	private function pick( int $limit, int $count = 0, ?array $paths = null ) {
		$license = [ 'id' => 1, 'status' => 'active', 'activation_limit' => $limit, 'activation_count' => $count ];
		return ( new CoverSitesSelector() )->select( $license, $paths ?? $this->paths(), $this->options() );
	}

	public function tierProvider(): array {
		return [
			'1'   => [ 1, 'Lifetime Single Site' ],
			'2'   => [ 2, 'Lifetime Up to 3 Sites' ],
			'3'   => [ 3, 'Lifetime Up to 3 Sites' ],
			'4'   => [ 4, 'Lifetime Up to 10 Sites' ],
			'10'  => [ 10, 'Lifetime Up to 10 Sites' ],
			'11'  => [ 11, 'Lifetime Up to 25 Sites' ],
			'25'  => [ 25, 'Lifetime Up to 25 Sites' ],
			'26'  => [ 26, 'Lifetime Up to 100 Sites' ],
			'100' => [ 100, 'Lifetime Up to 100 Sites' ],
		];
	}

	/**
	 * @dataProvider tierProvider
	 */
	public function test_tier_boundaries( int $limit, string $name ): void {
		$this->assertSame( $name, $this->pick( $limit )['name'] );
	}

	public function test_101_sites_has_no_fit(): void {
		$this->assertNull( $this->pick( 101 ) );
	}

	public function test_legacy_1000_site_option_is_never_offered(): void {
		$this->assertNull( $this->pick( 500 ) );
	}

	public function unlimitedProvider(): array {
		return [
			'0 active'   => [ 0, 'Lifetime Single Site' ],
			'1 active'   => [ 1, 'Lifetime Single Site' ],
			'2 active'   => [ 2, 'Lifetime Up to 3 Sites' ],
			'11 active'  => [ 11, 'Lifetime Up to 25 Sites' ],
			'100 active' => [ 100, 'Lifetime Up to 100 Sites' ],
		];
	}

	/**
	 * @dataProvider unlimitedProvider
	 */
	public function test_unlimited_license_uses_active_sites( int $count, string $name ): void {
		$this->assertSame( $name, $this->pick( 0, $count )['name'] );
	}

	public function test_unlimited_license_with_101_active_sites_has_no_fit(): void {
		$this->assertNull( $this->pick( 0, 101 ) );
	}

	public function test_returns_upgrade_and_price_ids(): void {
		$this->assertSame( [ 'price_id' => 5, 'name' => 'Lifetime Up to 10 Sites', 'limit' => 10, 'upgrade_id' => 105 ], $this->pick( 4 ) );
	}

	public function test_skips_options_the_license_has_no_path_to(): void {
		$paths = $this->paths();
		unset( $paths[2] );

		$this->assertSame( 'Lifetime Up to 10 Sites', $this->pick( 3, 0, $paths )['name'] );
	}

	public function test_unlimited_target_option_is_never_offered(): void {
		$options = [ [ 'price_id' => 9, 'name' => 'Unlimited', 'limit' => 0 ] ];
		$license = [ 'id' => 1, 'status' => 'active', 'activation_limit' => 1, 'activation_count' => 0 ];

		$this->assertNull( ( new CoverSitesSelector() )->select( $license, [ 9 => 1 ], $options ) );
	}

	public function test_option_order_does_not_matter(): void {
		$options = array_reverse( $this->options() );
		$license = [ 'id' => 1, 'status' => 'active', 'activation_limit' => 2, 'activation_count' => 0 ];

		$this->assertSame( 'Lifetime Up to 3 Sites', ( new CoverSitesSelector() )->select( $license, $this->paths(), $options )['name'] );
	}

	public function test_target_options_exclude_legacy_by_name(): void {
		$this->assertSame( [ 1, 2, 5, 6, 7 ], array_column( $this->options(), 'price_id' ) );

		$prices    = FakeLicenseRepository::livePrices();
		$prices[2] = [ 'name' => 'Lifetime Up to 3 Sites - legacy', 'license_limit' => 3 ];
		$this->assertSame( [ 1, 5, 6, 7 ], array_column( UpgradeOfferResolver::targetOptions( $prices, [ 'Legacy' ] ), 'price_id' ) );
	}

	public function test_paths_to_other_downloads_are_ignored(): void {
		$paths = [
			9  => [ 'download_id' => 790934, 'price_id' => 2 ],
			10 => [ 'download_id' => FakeLicenseRepository::LIFETIME, 'price_id' => 5 ],
			11 => [ 'download_id' => FakeLicenseRepository::LIFETIME ],
		];

		$this->assertSame( [ 5 => 10 ], UpgradeOfferResolver::pathsTo( $paths, FakeLicenseRepository::LIFETIME ) );
	}

	public function test_pick_best_prefers_active_then_largest_then_lowest_id(): void {
		$c = function ( $id, $active, $limit ) {
			return [ 'license_id' => $id, 'is_active' => $active, 'limit' => $limit ];
		};

		$this->assertSame( 2, UpgradeOfferResolver::pickBest( [ $c( 1, false, 100 ), $c( 2, true, 1 ) ] )['license_id'] );
		$this->assertSame( 2, UpgradeOfferResolver::pickBest( [ $c( 1, true, 3 ), $c( 2, true, 10 ), $c( 3, true, 1 ) ] )['license_id'] );
		$this->assertSame( 1, UpgradeOfferResolver::pickBest( [ $c( 3, false, 3 ), $c( 1, false, 25 ) ] )['license_id'] );
		$this->assertSame( 4, UpgradeOfferResolver::pickBest( [ $c( 9, true, 3 ), $c( 4, true, 3 ) ] )['license_id'] );
		$this->assertNull( UpgradeOfferResolver::pickBest( [] ) );
	}
}
