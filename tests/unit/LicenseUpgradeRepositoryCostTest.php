<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\LicenseUpgradeRepository;
use PHPUnit\Framework\TestCase;

/**
 * Cost source. Each test runs alone because it defines global functions.
 */
class LicenseUpgradeRepositoryCostTest extends TestCase {

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uses_software_licensing_cost_without_store_helper(): void {
		eval( 'function edd_sl_get_license_upgrade_cost( $l, $u ) { return 0.0; }' );

		$this->assertSame( 0.0, ( new LicenseUpgradeRepository() )->getUpgradeCost( 1, 2 ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_prefers_store_helper_with_cart_minimum(): void {
		eval( 'function edd_sl_get_license_upgrade_cost( $l, $u ) { return 0.0; }' );
		eval( 'function gk_upgrade_cost_shown( $l, $u ) { return max( 1.0, edd_sl_get_license_upgrade_cost( $l, $u ) ); }' );

		$this->assertSame( 1.0, ( new LicenseUpgradeRepository() )->getUpgradeCost( 1, 2 ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_non_numeric_cost_is_unknown(): void {
		eval( 'function edd_sl_get_license_upgrade_cost( $l, $u ) { return false; }' );

		$this->assertNull( ( new LicenseUpgradeRepository() )->getUpgradeCost( 1, 2 ) );
	}
}
