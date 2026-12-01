<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\LicenseUpgradeRepository;
use PHPUnit\Framework\TestCase;

/**
 * LicenseUpgradeRepository::discountedPrice() against a stand-in EDD_Discount with EDD's arithmetic.
 * Each test runs alone because it defines global classes and functions.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RepositoryDiscountTest extends TestCase {

	private function stub( array $codes, bool $with_minimum = false ): void {
		$GLOBALS['stub_discounts'] = $codes;
		if ( ! class_exists( '\EDD_Discount', false ) ) {
			eval( '
			class EDD_Discount {
				public $d;
				public function __construct( $d ) { $this->d = $d + [ "status" => "active", "expired" => false, "started" => true, "maxed" => false, "reqs" => [], "condition" => "any", "excluded" => [], "min" => 0 ]; }
				public function exists() { return true; }
				public function is_active( $update = true, $set_error = true ) { return "active" === $this->d["status"] && ! $this->d["expired"] && $this->d["started"]; }
				public function is_expired( $update = true ) { return $this->d["expired"]; }
				public function is_maxed_out( $set_error = true ) { return $this->d["maxed"]; }
				public function get_min_price() { return $this->d["min"]; }
				public function get_type() { return $this->d["type"]; }
				public function get_amount() { return $this->d["amount"]; }
				public function is_product_requirements_met( $set_error = true, $cart_ids = false ) {
					$ids = array_map( "absint", $cart_ids );
					if ( $this->d["reqs"] && ! array_intersect( $ids, $this->d["reqs"] ) ) { return false; }
					if ( $this->d["excluded"] && count( array_intersect( $ids, $this->d["excluded"] ) ) === count( $ids ) ) { return false; }
					return true;
				}
				public function get_discounted_amount( $base ) {
					$base = floatval( $base );
					if ( "flat" === $this->d["type"] ) { return max( 0, $base - $this->d["amount"] ); }
					return $base - ( $base * ( floatval( $this->d["amount"] ) / 100 ) );
				}
			}
			function absint( $v ) { return abs( (int) $v ); }
			function edd_get_item_discount_amount( $item, $items, $discounts, $price ) {
				$d = $discounts[0];
				$GLOBALS["stub_item_calls"][] = [ $item, $price ];
				return "flat" === $d->get_type() ? min( (float) $price, (float) $d->get_amount() ) : round( (float) $price * $d->get_amount() / 100, 2 );
			}
			function edd_get_discount_by_code( $code ) { $d = $GLOBALS["stub_discounts"][ $code ] ?? null; return $d ? new EDD_Discount( $d ) : false; }
			' );
		}
		if ( $with_minimum ) {
			eval( 'function gk_upgrade_discount_leaves_minimum( $amount, $discounts, $item, $price ) { return ( ! empty( $item["options"]["is_upgrade"] ) && isset( $item["options"]["upgrade_id"] ) ) ? max( (float) $amount, min( 1.0, (float) $price ) ) : $amount; }' );
		}
	}

	private function price( string $code, float $base = 2838.48, int $download = 843058 ) {
		return ( new LicenseUpgradeRepository() )->discountedPrice( $code, $download, 2, $base );
	}

	public function test_percent_code(): void {
		$this->stub( [ 'BFPRO25' => [ 'type' => 'percent', 'amount' => 25, 'reqs' => [ 808301, 794612, 843058, 794599 ] ] ] );

		$this->assertSame( [ 'price' => 2128.86, 'type' => 'percent', 'amount' => 25.0 ], $this->price( 'BFPRO25' ) );
	}

	public function test_percent_rounds_the_discount_like_the_cart(): void {
		$this->stub( [ 'BFPRO25' => [ 'type' => 'percent', 'amount' => 25 ] ] );

		// Staging cart: 4,944.54 with BFPRO25 -> discount 1,236.14, total 3,708.40.
		$this->assertSame( 3708.40, $this->price( 'BFPRO25', 4944.54 )['price'] );
		$this->assertSame( [ [ 'id' => 843058, 'quantity' => 1, 'options' => [ 'price_id' => 2 ] ], 4944.54 ], $GLOBALS['stub_item_calls'][0] );
	}

	public function test_flat_code(): void {
		$this->stub( [ 'FLAT100' => [ 'type' => 'flat', 'amount' => 100 ] ] );

		$this->assertSame( [ 'price' => 2738.48, 'type' => 'flat', 'amount' => 100.0 ], $this->price( 'FLAT100' ) );
	}

	public function test_unknown_code(): void {
		$this->stub( [] );

		$this->assertNull( $this->price( 'NOPE' ) );
		$this->assertNull( $this->price( '' ) );
	}

	public function refusedProvider(): array {
		return [
			'inactive'               => [ [ 'status' => 'inactive' ] ],
			'archived'               => [ [ 'status' => 'archived' ] ],
			'expired'                => [ [ 'expired' => true ] ],
			'not started'            => [ [ 'started' => false ] ],
			'maxed out'              => [ [ 'maxed' => true ] ],
			'requires other product' => [ [ 'reqs' => [ 17 ] ] ],
			'excludes Lifetime'      => [ [ 'excluded' => [ 843058 ] ] ],
			'minimum not met'        => [ [ 'min' => 5000 ] ],
		];
	}

	/**
	 * @dataProvider refusedProvider
	 */
	public function test_refused_codes( array $config ): void {
		$this->stub( [ 'X' => $config + [ 'type' => 'percent', 'amount' => 25 ] ] );

		$this->assertNull( $this->price( 'X' ) );
	}

	public function test_store_minimum_is_applied(): void {
		$this->stub( [ 'ALL' => [ 'type' => 'percent', 'amount' => 100 ] ], true );

		$this->assertSame( 1.0, $this->price( 'ALL' )['price'] );
	}

	public function test_without_edd_it_is_null(): void {
		$this->assertNull( $this->price( 'BFPRO25' ) );
	}
}
