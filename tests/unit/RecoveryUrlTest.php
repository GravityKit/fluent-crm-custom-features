<?php

use CustomCRM\AbandonCart\Edd\EddCartDriver;
use CustomCRM\AbandonCart\Edd\EddRenewalCartDriver;
use CustomCRM\AbandonCart\Edd\EddUpgradeCartDriver;
use FluentCrm\App\Modules\AbandonCart\AbandonCartModel;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RecoveryUrlTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/recovery-url-stubs.php';
	}

	public static function drivers(): array {
		return [
			'new purchase' => [ EddCartDriver::class, 'fc_cart_edd' ],
			'renewal'      => [ EddRenewalCartDriver::class, 'fc_cart_edd_renewal' ],
			'upgrade'      => [ EddUpgradeCartDriver::class, 'fc_cart_edd_upgrade' ],
		];
	}

	/**
	 * The host sends redirecting visits to WordPress twice everywhere but under /checkout/ (WEBSITE-738).
	 *
	 * @dataProvider drivers
	 */
	public function test_link_starts_at_checkout( string $driver, string $handler ): void {
		$cart         = new AbandonCartModel();
		$cart->status = 'processing';

		$this->assertSame(
			"https://www.gravitykit.com/checkout/?fluentcrm=1&route=general&handler=$handler&fc_ab_hash=abc123",
			( new $driver() )->getRecoveryUrl( $cart )
		);
	}

	public function test_no_link_unless_the_sequence_is_running(): void {
		$cart         = new AbandonCartModel();
		$cart->status = 'lost';

		$this->assertSame( '', ( new EddCartDriver() )->getRecoveryUrl( $cart ) );
	}
}
