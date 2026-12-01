<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\UpgradeSmartCodes;
use PHPUnit\Framework\TestCase;

/**
 * lifetime.upgrade_cost_code / saving_code / intro_code through the FluentCRM callback.
 */
class DiscountCodeKeysTest extends TestCase {

	const PLAIN_INTRO = 'You have All Access Pass (Up to 3 Sites). Upgrade it to Lifetime Up to 3 Sites and you pay only the difference: &#36;2,838.48 before your discount. Log in to your GravityKit account first so you can complete the upgrade.';

	/** @var FakeLicenseRepository */
	private $repo;

	protected function setUp(): void {
		$this->repo = new FakeLicenseRepository();
		$GLOBALS['test_apply_filters'] = [];
		$GLOBALS['test_options']       = [];
		$GLOBALS['test_options_throw'] = false;
	}

	/** Customer 7 with one active 3-site license whose upgrade costs 2,838.48 (the staging license). */
	private function holder(): void {
		$this->repo->customers_by_user[11] = 7;
		$this->repo->addLicense( 7, 500, 'active', 3 );
		$this->repo->costs[500] = 2838.48;
	}

	private function parse( string $key, $default = 'DFLT', ?UpgradeSmartCodes $tags = null ) {
		$tags = $tags ?? new UpgradeSmartCodes( $this->repo );
		return $tags->parseSmartCode( '', $key, $default, new FakeSubscriber( 1, 'a@example.com', 11 ) );
	}

	public function test_percent_code_matches_the_staging_cart(): void {
		$this->holder();

		$this->assertSame( '&#36;2,128.86', $this->parse( 'lifetime.upgrade_cost_code.BFPRO25' ) );
		$this->assertSame( '&#36;709.62', $this->parse( 'lifetime.saving_code.BFPRO25' ) );
		$this->assertSame(
			'You have All Access Pass (Up to 3 Sites). Upgrade it to Lifetime Up to 3 Sites for &#36;2,128.86 with your 25% off (you save &#36;709.62). Log in to your GravityKit account first so you can complete the upgrade.',
			$this->parse( 'lifetime.intro_code.BFPRO25' )
		);
	}

	public function test_flat_code_label_is_the_formatted_amount(): void {
		$this->holder();

		$this->assertSame( '&#36;2,738.48', $this->parse( 'lifetime.upgrade_cost_code.FLAT100' ) );
		$this->assertSame( '&#36;100.00', $this->parse( 'lifetime.saving_code.FLAT100' ) );
		$this->assertStringContainsString( 'for &#36;2,738.48 with your &#36;100.00 off (you save &#36;100.00).', $this->parse( 'lifetime.intro_code.FLAT100' ) );
	}

	public function test_flat_label_is_the_saving_when_the_code_exceeds_the_price(): void {
		$this->holder();
		$this->repo->discounts['FLAT5000'] = [ 'type' => 'flat', 'amount' => 5000.0 ];

		$this->assertStringContainsString( 'for &#36;0.00 with your &#36;2,838.48 off (you save &#36;2,838.48).', $this->parse( 'lifetime.intro_code.FLAT5000' ) );
	}

	public function test_discount_memo_is_per_customer(): void {
		$this->holder();
		$this->repo->customers_by_user[12] = 8;
		$this->repo->addLicense( 8, 600, 'active', 3 );
		$this->repo->costs[600] = 2838.48;
		$tags = new UpgradeSmartCodes( $this->repo );

		$tags->parseSmartCode( '', 'lifetime.saving_code.BFPRO25', 'D', new FakeSubscriber( 1, 'a@example.com', 11 ) );
		$tags->parseSmartCode( '', 'lifetime.saving_code.BFPRO25', 'D', new FakeSubscriber( 2, 'b@example.com', 12 ) );

		$this->assertCount( 2, $this->repo->discount_calls );
		$this->assertSame( [ 7, 8 ], [ $this->repo->discount_calls[0][4]['customer_id'], $this->repo->discount_calls[1][4]['customer_id'] ] );
	}

	public function test_fractional_percent_label(): void {
		$this->holder();
		$this->repo->discounts['THIRD'] = [ 'type' => 'percent', 'amount' => 33.334 ];

		$this->assertStringContainsString( 'with your 33.33% off', $this->parse( 'lifetime.intro_code.THIRD' ) );
	}

	public function unusableProvider(): array {
		return [
			'unknown code'                 => [ 'NOSUCHCODE' ],
			'code refused by the repository (inactive, expired, maxed or excluded)' => [ 'REFUSED' ],
			'code that sanitizes to empty' => [ '!!!' ],
		];
	}

	/**
	 * @dataProvider unusableProvider
	 */
	public function test_unusable_code_gives_plain_intro_and_defaults( string $code ): void {
		$this->holder();

		$this->assertSame( self::PLAIN_INTRO, $this->parse( 'lifetime.intro_code.' . $code ) );
		$this->assertSame( 'DFLT', $this->parse( 'lifetime.upgrade_cost_code.' . $code ) );
		$this->assertSame( 'DFLT', $this->parse( 'lifetime.saving_code.' . $code ) );
	}

	public function test_code_is_sanitized_before_lookup(): void {
		$this->holder();

		$this->assertSame( '&#36;2,128.86', $this->parse( 'lifetime.upgrade_cost_code.BF PRO"25<>' ) );
		$this->assertSame( 'BFPRO25', $this->repo->discount_calls[0][0] );
		$this->assertSame( [ 843058, 2, 2838.48 ], array_slice( $this->repo->discount_calls[0], 1, 3 ) );
		$this->assertSame( [ 'customer_id' => 7, 'license_id' => 500, 'upgrade_id' => 102 ], $this->repo->discount_calls[0][4] );
	}

	public function test_code_without_a_value_is_an_unknown_key(): void {
		$this->holder();

		$this->assertSame( 'DFLT', $this->parse( 'lifetime.intro_code' ) );
		$this->assertSame( 'DFLT', $this->parse( 'lifetime.saving_code' ) );
	}

	public function test_no_license_gets_default(): void {
		foreach ( [ 'intro_code', 'upgrade_cost_code', 'saving_code' ] as $key ) {
			$this->assertSame( 'Non-customer.', $this->parse( 'lifetime.' . $key . '.BFPRO25', 'Non-customer.' ), $key );
		}
		$this->assertSame( [], $this->repo->discount_calls );
	}

	public function test_unknown_upgrade_cost_gets_defaults(): void {
		$this->holder();
		$this->repo->costs[500] = null;

		$this->assertSame( 'DFLT', $this->parse( 'lifetime.upgrade_cost_code.BFPRO25' ) );
		$this->assertSame( 'DFLT', $this->parse( 'lifetime.intro_code.BFPRO25' ) );
		$this->assertSame( [], $this->repo->discount_calls );
	}

	public function test_exception_in_discount_lookup_gets_default(): void {
		$this->holder();
		$this->repo->throw_in = 'discountedPrice';

		foreach ( [ 'intro_code', 'upgrade_cost_code', 'saving_code' ] as $key ) {
			$this->assertSame( 'DFLT', $this->parse( 'lifetime.' . $key . '.BFPRO25' ), $key );
		}
	}

	public function test_malformed_repository_result_is_treated_as_unusable(): void {
		$this->holder();
		$repo = new class() extends FakeLicenseRepository {
			public function discountedPrice( string $code, int $download_id, int $price_id, float $base, array $context = [] ): ?array {
				return [ 'price' => 'abc' ];
			}
		};
		$repo->customers_by_user[11] = 7;
		$repo->addLicense( 7, 500, 'active', 3 );
		$repo->costs[500] = 2838.48;

		$this->assertSame( 'DFLT', ( new UpgradeSmartCodes( $repo ) )->parseSmartCode( '', 'lifetime.saving_code.X', 'DFLT', new FakeSubscriber( 1, 'a@example.com', 11 ) ) );
	}

	public function test_kill_switch_returns_defaults(): void {
		$this->holder();
		$GLOBALS['test_options'][ UpgradeSmartCodes::KILL_SWITCH_OPTION ] = 1;

		$this->assertSame( 'DFLT', $this->parse( 'lifetime.intro_code.BFPRO25' ) );
	}

	public function test_empty_code_template_falls_back_to_plain_intro(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['lifetime']['intro_holder_code'] = '';
			return $targets;
		};
		$this->holder();

		$this->assertSame( self::PLAIN_INTRO, $this->parse( 'lifetime.intro_code.BFPRO25' ) );
	}

	public function test_discount_lookup_is_memoized(): void {
		$this->holder();
		$tags = new UpgradeSmartCodes( $this->repo );

		$this->parse( 'lifetime.intro_code.BFPRO25', 'D', $tags );
		$this->parse( 'lifetime.saving_code.BFPRO25', 'D', $tags );
		$this->parse( 'lifetime.upgrade_cost_code.bfpro25', 'D', $tags );

		$this->assertCount( 1, $this->repo->discount_calls );
	}

	public function test_always_strings(): void {
		$this->holder();

		foreach ( [ 'intro_code.BFPRO25', 'saving_code.BFPRO25', 'upgrade_cost_code.FLAT100', 'intro_code.NOPE', 'saving_code.NOPE' ] as $key ) {
			$this->assertIsString( $this->parse( 'lifetime.' . $key, null ), $key );
		}
	}
}
