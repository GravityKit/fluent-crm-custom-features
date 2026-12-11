<?php

use CustomCRM\AbandonCart\Edd\EddCartDriver;
use CustomCRM\AbandonCart\Edd\EddCartTracking;
use CustomCRM\AbandonCart\Edd\EddRenewalCartDriver;
use CustomCRM\AbandonCart\Edd\EddUpgradeCartDriver;
use FluentCrm\App\Modules\AbandonCart\AbandonCartModel;
use PHPUnit\Framework\TestCase;

/**
 * Clicks on a cart's recovery link. The host's edge sends each visit to WordPress twice (WEBSITE-738).
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RecoveryLinkClickTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/recovery-link-stubs.php';

		$GLOBALS['test_logged_in'] = true; // Skips the checkout prefill.

		$this->addCart( 1, 'edd' );
		$this->addCart( 2, 'edd' );
		$this->addCart( 3, 'edd_renewal', [ 'license_id' => 9 ] );
		$this->addCart( 4, 'edd_upgrade' );
	}

	public function providers(): array {
		return [
			'new purchase' => [ 1, EddCartDriver::class ],
			'renewal'      => [ 3, EddRenewalCartDriver::class ],
			'upgrade'      => [ 4, EddUpgradeCartDriver::class ],
		];
	}

	/**
	 * @dataProvider providers
	 */
	public function test_one_visit_sent_twice_counts_once( int $cart_id, string $driver ): void {
		$this->request( $cart_id, $driver );
		$cart = $GLOBALS['test_cart'];
		$this->request( $cart_id, $driver );

		$this->assertSame( 1, $this->clicks( $cart_id ) );
		$this->assertCount( 1, $cart );
		$this->assertSame( $cart, $GLOBALS['test_cart'], 'The repeat rebuilds the same cart' );
	}

	public function test_a_later_visit_counts(): void {
		$this->request( 1 );
		$this->request( 1 );

		$this->assertSame( [ 30 ], array_values( $GLOBALS['test_transient_expirations'] ), 'The first click is remembered for 30 seconds' );
		$GLOBALS['test_transients'] = [];

		$this->request( 1 );
		$this->request( 1 );

		$this->assertSame( 2, $this->clicks( 1 ) );
	}

	public function test_another_carts_click_counts_right_away(): void {
		$this->request( 1 );
		$this->request( 2 );

		$this->assertSame( 1, $this->clicks( 1 ) );
		$this->assertSame( 1, $this->clicks( 2 ) );
	}

	private function addCart( int $id, string $provider, array $item = [] ): void {
		AbandonCartModel::$rows[ $id ] = [
			'id'           => $id,
			'checkout_key' => "key-$id",
			'provider'     => $provider,
			'status'       => 'processing',
			'currency'     => 'USD',
			'click_counts' => 0,
			'note'         => null,
			'cart'         => [ 'cart_contents' => [ $item + [ 'product_id' => 100 + $id ] ] ],
		];
	}

	private function request( int $cart_id, string $driver = EddCartDriver::class ): void {
		try {
			( new EddCartTracking( new $driver() ) )->restoreCart( [ 'fc_ab_hash' => "key-$cart_id" ] );
			$this->fail( 'The link did not redirect' );
		} catch ( Test_Redirect $redirect ) {
			$this->assertStringContainsString( "fc_ab_cart=$cart_id", $redirect->getMessage() );
		}
	}

	private function clicks( int $cart_id ): int {
		return AbandonCartModel::$rows[ $cart_id ]['click_counts'];
	}
}
