<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\LicenseUpgradeRepository;
use CustomCRM\Upgrades\UpgradeOfferResolver;
use CustomCRM\Upgrades\UpgradeSmartCodes;
use CustomCRM\Upgrades\UpgradeTargets;
use PHPUnit\Framework\TestCase;

/**
 * {{gk_upgrade.*}} through the FluentCRM callback, with an in-memory repository.
 */
class UpgradeSmartCodesTest extends TestCase {

	const FALLBACK = 'https://www.gravitykit.com/black-friday/#lifetime';
	const KEYS     = [ 'lifetime.url', 'lifetime.url_code.BFPRO25', 'lifetime.option_name', 'lifetime.current_product', 'lifetime.upgrade_cost', 'lifetime.intro', 'thanks_years' ];

	/** @var FakeLicenseRepository */
	private $repo;

	/** @var UpgradeSmartCodes */
	private $tags;

	protected function setUp(): void {
		$this->repo = new FakeLicenseRepository();
		$this->tags = new UpgradeSmartCodes( $this->repo );
		$GLOBALS['test_filters']       = [];
		$GLOBALS['test_apply_filters'] = [];
		$GLOBALS['test_options']       = [];
		$GLOBALS['test_options_throw'] = false;
		$GLOBALS['test_edd_customers'] = [ 'user_id' => [], 'email' => [] ];
		$GLOBALS['test_edd_lookups']   = [];
	}

	private function subscriber( int $id = 1, int $user_id = 11 ): FakeSubscriber {
		return new FakeSubscriber( $id, 'a@example.com', $user_id );
	}

	private function parse( string $key, $default = self::FALLBACK, $subscriber = null, ?UpgradeSmartCodes $tags = null ) {
		$tags = $tags ?? $this->tags;
		return $tags->parseSmartCode( '{{gk_upgrade.' . $key . '}}', $key, $default, $subscriber ?? $this->subscriber() );
	}

	/** Customer 7 (WP user 11) with one license. */
	private function customerWith( string $status, int $limit, int $count = 0, int $license_id = 500 ): void {
		$this->repo->customers_by_user[11] = 7;
		$this->repo->addLicense( 7, $license_id, $status, $limit, $count );
	}

	// Selection through the whole chain.

	public function test_url_and_option_for_a_license_holder(): void {
		$this->customerWith( 'active', 4 );

		$this->assertSame( 'https://www.gravitykit.com/checkout/?edd_action=sl_license_upgrade&license_id=500&upgrade_id=105&utm_source=fluentcrm&utm_medium=email&utm_campaign=lifetime-upgrade', $this->parse( 'lifetime.url' ) );
		$this->assertSame( 'Lifetime Up to 10 Sites', $this->parse( 'lifetime.option_name' ) );
	}

	public function test_target_without_utm_leaves_the_url_alone(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['lifetime']['utm'] = [];
			return $targets;
		};
		$this->customerWith( 'active', 4 );

		$this->assertSame( 'https://www.gravitykit.com/checkout/?edd_action=sl_license_upgrade&license_id=500&upgrade_id=105', $this->parse( 'lifetime.url' ) );
	}

	public function test_license_already_on_the_target_is_skipped(): void {
		$this->customerWith( 'active', 1, 0, 500 );
		$this->repo->licenses[7][0]['download_id'] = 843058;

		$this->assertSame( 'dflt', $this->parse( 'lifetime.url', 'dflt' ) );

		$this->repo->addLicense( 7, 501, 'active', 3 );
		$tags = new UpgradeSmartCodes( $this->repo );
		$this->assertStringContainsString( 'license_id=501', $this->parse( 'lifetime.url', 'dflt', $this->subscriber( 5 ), $tags ) );
	}

	public function test_filtered_target_defaults_to_active_and_inactive(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['pro'] = [ 'download_id' => 794612, 'strategy' => 'cover_sites' ];
			return $targets;
		};

		$this->assertSame( [ 'active', 'inactive' ], UpgradeTargets::get( 'pro' )['license_statuses'] );
	}

	public function test_unlimited_license_with_no_active_sites_gets_single_site(): void {
		$this->customerWith( 'active', 0, 0 );

		$this->assertSame( 'Lifetime Single Site', $this->parse( 'lifetime.option_name' ) );
	}

	public function test_no_fit_gets_default(): void {
		$this->customerWith( 'active', 101 );

		foreach ( self::KEYS as $key ) {
			if ( 'thanks_years' !== $key ) {
				$this->assertSame( 'dflt', $this->parse( $key, 'dflt' ), $key );
			}
		}
	}

	public function test_target_statuses_are_passed_to_the_repository(): void {
		$this->customerWith( 'active', 1 );
		$this->parse( 'lifetime.url' );

		$this->assertSame( [ 'active', 'inactive' ], $this->repo->statuses_asked );
	}

	public function test_disabled_and_revoked_licenses_are_skipped(): void {
		$this->customerWith( 'disabled', 3 );
		$this->repo->addLicense( 7, 501, 'revoked', 3 );

		$this->assertSame( self::FALLBACK, $this->parse( 'lifetime.url' ) );
	}

	public function test_larger_expired_license_is_skipped(): void {
		$this->customerWith( 'expired', 25, 0, 500 );
		$this->repo->addLicense( 7, 501, 'active', 1 );

		$this->assertStringContainsString( 'license_id=501', $this->parse( 'lifetime.url' ) );
		$this->assertSame( 'Lifetime Single Site', $this->parse( 'lifetime.option_name' ) );
	}

	public function test_customer_with_only_expired_licenses_gets_fallback(): void {
		$this->customerWith( 'expired', 3 );

		$this->assertSame( self::FALLBACK, $this->parse( 'lifetime.url' ) );
		$this->assertSame( 'dflt', $this->parse( 'lifetime.intro', 'dflt' ) );
	}

	public function test_among_active_licenses_the_largest_option_wins(): void {
		$this->customerWith( 'active', 3, 0, 500 );
		$this->repo->addLicense( 7, 501, 'active', 10 );
		$this->repo->addLicense( 7, 502, 'active', 1 );

		$this->assertStringContainsString( 'license_id=501', $this->parse( 'lifetime.url' ) );
	}

	public function test_license_with_no_fit_does_not_hide_one_that_fits(): void {
		$this->customerWith( 'active', 500, 0, 500 );
		$this->repo->addLicense( 7, 501, 'inactive', 3 );

		$this->assertStringContainsString( 'license_id=501', $this->parse( 'lifetime.url' ) );
	}

	public function test_upgrades_to_other_downloads_are_ignored(): void {
		$this->customerWith( 'active', 3 );
		$this->repo->upgrades[500] = [ 9 => [ 'download_id' => 790934, 'price_id' => 2 ] ];

		$this->assertSame( self::FALLBACK, $this->parse( 'lifetime.url' ) );
	}

	// Customer lookup.

	public function test_customer_found_by_email(): void {
		$this->repo->customers_by_email['a@example.com'] = 7;
		$this->repo->addLicense( 7, 500, 'active', 1 );

		$this->assertStringContainsString( 'license_id=500', $this->parse( 'lifetime.url' ) );
	}

	public function test_no_customer_gets_default(): void {
		$this->assertSame( self::FALLBACK, $this->parse( 'lifetime.url' ) );
		$this->assertSame( 'Non-customer sentence.', $this->parse( 'lifetime.intro', 'Non-customer sentence.' ) );
	}

	public function test_edd_repository_looks_up_user_id_first(): void {
		$GLOBALS['test_edd_customers']['user_id'][11]           = 7;
		$GLOBALS['test_edd_customers']['email']['a@example.com'] = 8;

		$this->assertSame( 7, ( new LicenseUpgradeRepository() )->findCustomerId( 11, 'a@example.com' ) );
		$this->assertSame( [ [ 'user_id', 11 ] ], $GLOBALS['test_edd_lookups'] );
	}

	public function test_edd_repository_falls_back_to_email(): void {
		$GLOBALS['test_edd_customers']['email']['a@example.com'] = 8;

		$this->assertSame( 8, ( new LicenseUpgradeRepository() )->findCustomerId( 11, 'a@example.com' ) );
		$this->assertSame( [ [ 'user_id', 11 ], [ 'email', 'a@example.com' ] ], $GLOBALS['test_edd_lookups'] );
	}

	public function test_edd_repository_without_user_or_email_looks_nothing_up(): void {
		$this->assertSame( 0, ( new LicenseUpgradeRepository() )->findCustomerId( 0, ' ' ) );
		$this->assertSame( [], $GLOBALS['test_edd_lookups'] );
	}

	// Discount code variant.

	public function test_code_variant_appends_discount(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame(
			'https://www.gravitykit.com/checkout/?edd_action=sl_license_upgrade&license_id=500&upgrade_id=102&utm_source=fluentcrm&utm_medium=email&utm_campaign=lifetime-upgrade&discount=BFPRO25',
			$this->parse( 'lifetime.url_code.BFPRO25' )
		);
	}

	public function test_code_variant_sanitizes_the_code(): void {
		$this->customerWith( 'active', 3 );

		$this->assertStringEndsWith( '&discount=BFbPRO25x1', $this->parse( 'lifetime.url_code.BF<b>"PRO 25\'&x=1' ) );
		$this->assertSame( 'BF_PRO-25', UpgradeSmartCodes::sanitizeCode( 'BF_PRO-25' ) );
	}

	public function test_code_variant_with_empty_code_returns_plain_url(): void {
		$this->customerWith( 'active', 3 );

		$this->assertStringNotContainsString( 'discount', $this->parse( 'lifetime.url_code.!!!' ) );
	}

	public function test_code_variant_leaves_fallback_untouched(): void {
		$this->assertSame( self::FALLBACK, $this->parse( 'lifetime.url_code.BFPRO25' ) );
	}

	public function test_home_url_from_software_licensing_gets_default(): void {
		$this->customerWith( 'active', 3 );
		$this->repo->url_override = 'https://www.gravitykit.com';

		$this->assertSame( self::FALLBACK, $this->parse( 'lifetime.url_code.BFPRO25' ) );
	}

	// Unknown targets and keys, availability, kill switch, errors.

	public function unknownProvider(): array {
		return [
			'unknown key'          => [ 'lifetime.nope' ],
			'near-miss key'        => [ 'lifetime.urls' ],
			'old tag name'         => [ 'lifetime.upgrade_url' ],
			'unknown target'       => [ 'pro.url' ],
			'target only'          => [ 'lifetime' ],
			'empty'                => [ '' ],
			'thanks_years on a target' => [ 'lifetime.thanks_years' ],
		];
	}

	/**
	 * @dataProvider unknownProvider
	 */
	public function test_unknown_target_or_key_gets_default_without_a_lookup( string $key ): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame( 'dflt', $this->parse( $key, 'dflt' ) );
		$this->assertArrayNotHasKey( 'findCustomerId', $this->repo->calls );
	}

	public function test_missing_software_licensing_gets_default(): void {
		$this->customerWith( 'active', 3 );
		$this->repo->available = false;

		foreach ( self::KEYS as $key ) {
			if ( 'thanks_years' !== $key ) {
				$this->assertSame( 'dflt', $this->parse( $key, 'dflt' ), $key );
			}
		}
	}

	public function test_real_repository_without_edd_loaded_gets_default(): void {
		$tags = new UpgradeSmartCodes();

		$this->assertFalse( ( new LicenseUpgradeRepository() )->isAvailable() );
		$this->assertSame( self::FALLBACK, $this->parse( 'lifetime.url', self::FALLBACK, null, $tags ) );
	}

	public function test_kill_switch_returns_every_default(): void {
		$this->customerWith( 'active', 3 );
		$GLOBALS['test_options'][ UpgradeSmartCodes::KILL_SWITCH_OPTION ] = '1';
		$subscriber = $this->subscriber();
		$subscriber->fields = [ 'customer_years' => '3 years with us' ];

		foreach ( self::KEYS as $key ) {
			$this->assertSame( 'dflt', $this->parse( $key, 'dflt', $subscriber ), $key );
		}
		$this->assertSame( [], $this->repo->calls );
	}

	public function test_kill_switch_off_values_work(): void {
		$this->customerWith( 'active', 3 );
		$GLOBALS['test_options'][ UpgradeSmartCodes::KILL_SWITCH_OPTION ] = '0';

		$this->assertSame( 'Lifetime Up to 3 Sites', $this->parse( 'lifetime.option_name' ) );
	}

	public function throwingMethodProvider(): array {
		$out = [];
		foreach ( [ 'isAvailable', 'findCustomerId', 'getLicenses', 'getUpgradePaths', 'getPrices', 'getUpgradeUrl', 'getProductName', 'getUpgradeCost', 'formatAmount' ] as $m ) {
			$out[ $m ] = [ $m ];
		}
		return $out;
	}

	/**
	 * @dataProvider throwingMethodProvider
	 */
	public function test_exception_anywhere_in_lookup_gets_default( string $method ): void {
		$this->customerWith( 'active', 3 );
		$this->repo->throw_in = $method;

		foreach ( self::KEYS as $key ) {
			if ( 'thanks_years' === $key ) {
				continue;
			}
			$tags = new UpgradeSmartCodes( $this->repo );
			$this->assertSame( 'dflt', $this->parse( $key, 'dflt', null, $tags ), $key );
		}
	}

	public function test_exception_in_get_option_gets_default(): void {
		$GLOBALS['test_options_throw'] = true;

		$this->assertSame( 'dflt', $this->parse( 'lifetime.url', 'dflt' ) );
	}

	public function test_exception_in_targets_filter_gets_default(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function () {
			throw new \LogicException( 'bad filter' );
		};

		$this->assertSame( 'dflt', $this->parse( 'lifetime.url', 'dflt' ) );
	}

	public function test_php_error_in_subscriber_gets_default(): void {
		$subscriber = new class() {
			public $id = 3;
			public $email = 'x@example.com';
			public function getWpUserId() {
				return intdiv( 1, 0 );
			}
		};

		$this->assertSame( 'dflt', $this->tags->parseSmartCode( '', 'lifetime.url', 'dflt', $subscriber ) );
	}

	public function oddInputProvider(): array {
		$sub = new FakeSubscriber( 1, 'a@example.com', 11 );
		return [
			'null default'     => [ 'lifetime.url', null, $sub ],
			'array default'    => [ 'lifetime.url', [ 'x' ], $sub ],
			'int default'      => [ 'lifetime.option_name', 5, $sub ],
			'null subscriber'  => [ 'lifetime.url', 'd', null ],
			'array subscriber' => [ 'lifetime.intro', 'd', [ 'id' => 1 ] ],
			'array key'        => [ [ 'lifetime.url' ], 'd', $sub ],
			'null key'         => [ null, 'd', $sub ],
			'thanks, null sub' => [ 'thanks_years', null, null ],
		];
	}

	/**
	 * @dataProvider oddInputProvider
	 */
	public function test_always_returns_a_string( $key, $default, $subscriber ): void {
		$this->assertIsString( $this->tags->parseSmartCode( '', $key, $default, $subscriber ) );
	}

	public function test_every_key_returns_a_string_on_match_and_miss(): void {
		foreach ( self::KEYS as $key ) {
			$this->assertIsString( $this->parse( $key, '' ), 'miss ' . $key );
		}

		$this->customerWith( 'active', 3 );
		$tags       = new UpgradeSmartCodes( $this->repo );
		$subscriber = $this->subscriber( 2 );
		$subscriber->fields = [ 'customer_years' => '2 years with us' ];

		foreach ( self::KEYS as $key ) {
			$value = $this->parse( $key, '', $subscriber, $tags );
			$this->assertIsString( $value, 'match ' . $key );
			$this->assertNotSame( '', $value, 'match ' . $key );
		}
	}

	// Memo.

	public function test_lookup_runs_once_per_subscriber_and_target(): void {
		$this->customerWith( 'active', 3 );

		foreach ( self::KEYS as $key ) {
			$this->parse( $key );
		}

		$this->assertSame( 1, $this->repo->calls['findCustomerId'] );
	}

	public function test_a_miss_is_memoized_too(): void {
		$this->parse( 'lifetime.url' );
		$this->parse( 'lifetime.intro' );

		$this->assertSame( 1, $this->repo->calls['findCustomerId'] );
	}

	public function test_memo_does_not_leak_between_subscribers(): void {
		$this->repo->customers_by_user[11] = 7;
		$this->repo->addLicense( 7, 500, 'active', 3 );
		$this->repo->customers_by_user[12] = 8;
		$this->repo->addLicense( 8, 600, 'active', 25 );

		$first  = $this->subscriber( 1, 11 );
		$second = $this->subscriber( 2, 12 );
		$third  = $this->subscriber( 3, 13 );

		$this->assertSame( 'Lifetime Up to 3 Sites', $this->parse( 'lifetime.option_name', '', $first ) );
		$this->assertSame( 'Lifetime Up to 25 Sites', $this->parse( 'lifetime.option_name', '', $second ) );
		$this->assertSame( 'none', $this->parse( 'lifetime.option_name', 'none', $third ) );
		$this->assertSame( 'Lifetime Up to 3 Sites', $this->parse( 'lifetime.option_name', '', $first ) );
		$this->assertStringContainsString( 'license_id=600', $this->parse( 'lifetime.url', '', $second ) );
	}

	public function test_memo_is_per_target(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['bigger'] = [ 'download_id' => 777, 'strategy' => 'cover_sites' ];
			return $targets;
		};
		$this->customerWith( 'active', 3 );
		$this->repo->prices[777]     = [ 1 => [ 'name' => 'Big 10', 'license_limit' => 10 ] ];
		$this->repo->upgrades[500][55] = [ 'download_id' => 777, 'price_id' => 1 ];

		$this->assertSame( 'Lifetime Up to 3 Sites', $this->parse( 'lifetime.option_name' ) );
		$this->assertSame( 'Big 10', $this->parse( 'bigger.option_name' ) );
		$this->assertStringContainsString( 'upgrade_id=55', $this->parse( 'bigger.url' ) );
		$this->assertSame( 2, $this->repo->calls['findCustomerId'] );
	}

	// Targets registry.

	public function test_lifetime_target_is_registered(): void {
		$target = UpgradeTargets::get( 'lifetime' );

		$this->assertSame( 843058, $target['download_id'] );
		$this->assertSame( 'cover_sites', $target['strategy'] );
		$this->assertSame( [ 'Legacy' ], $target['exclude_price_names'] );
		$this->assertNull( UpgradeTargets::get( 'nope' ) );
	}

	public function test_incomplete_or_broken_targets_are_ignored(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['half'] = [ 'label' => 'No download' ];
			return $targets;
		};
		$this->assertNull( UpgradeTargets::get( 'half' ) );

		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'] = [ function () {
			return 'junk';
		} ];
		$this->assertNotNull( UpgradeTargets::get( 'lifetime' ) );
	}

	public function test_unknown_strategy_gets_default(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['odd'] = [ 'download_id' => 843058, 'strategy' => 'no_such_strategy' ];
			return $targets;
		};
		$this->customerWith( 'active', 3 );

		$this->assertSame( 'dflt', $this->parse( 'odd.url', 'dflt' ) );
	}

	// current_product, upgrade_cost, intro.

	public function test_current_product(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame( 'All Access Pass (Up to 3 Sites)', $this->parse( 'lifetime.current_product' ) );
	}

	public function legacyNameProvider(): array {
		return [
			'price name'       => [ 'All Access Pass (Unlimited Sites (Legacy))', 'All Access Pass (Unlimited Sites)' ],
			'title only'       => [ 'All Access Pass (Legacy)', 'All Access Pass' ],
			'lower case'       => [ 'GravityView (legacy)', 'GravityView' ],
			'price is legacy'  => [ 'All Access Pass ((Legacy))', 'All Access Pass' ],
			'nothing to strip' => [ 'GravityView (Up to 3 Sites)', 'GravityView (Up to 3 Sites)' ],
		];
	}

	/**
	 * @dataProvider legacyNameProvider
	 */
	public function test_legacy_is_removed_from_current_product( string $raw, string $clean ): void {
		$this->assertSame( $clean, UpgradeOfferResolver::cleanProductName( $raw ) );

		$this->customerWith( 'active', 3 );
		$this->repo->products[500] = $raw;
		$this->assertSame( $clean, $this->parse( 'lifetime.current_product' ) );
	}

	public function test_names_are_escaped(): void {
		$this->customerWith( 'active', 3 );
		$this->repo->products[500] = 'A <b>&</b> B';
		$this->repo->prices[843058][2]['name'] = 'Up <i>3</i>';

		$this->assertSame( 'A &lt;b&gt;&amp;&lt;/b&gt; B', $this->parse( 'lifetime.current_product' ) );
		$this->assertSame( 'Up &lt;i&gt;3&lt;/i&gt;', $this->parse( 'lifetime.option_name' ) );
		$this->assertStringContainsString( 'You have A &lt;b&gt;&amp;&lt;/b&gt; B. Upgrade it to Up &lt;i&gt;3&lt;/i&gt; and', $this->parse( 'lifetime.intro' ) );
	}

	public function test_upgrade_cost(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame( '&#36;450.50', $this->parse( 'lifetime.upgrade_cost' ) );
	}

	public function test_zero_upgrade_cost_is_shown(): void {
		$this->customerWith( 'active', 3 );
		$this->repo->costs[500] = 0.0;

		$this->assertSame( '&#36;0.00', $this->parse( 'lifetime.upgrade_cost' ) );
	}

	public function test_unknown_upgrade_cost_gets_default_but_link_still_works(): void {
		$this->customerWith( 'active', 3 );
		$this->repo->costs[500] = null;

		$this->assertSame( 'd', $this->parse( 'lifetime.upgrade_cost', 'd' ) );
		$this->assertSame( 'd', $this->parse( 'lifetime.intro', 'd' ) );
		$this->assertStringContainsString( 'license_id=500', $this->parse( 'lifetime.url' ) );
	}

	public function test_intro_for_license_holder(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame(
			'You have All Access Pass (Up to 3 Sites). Upgrade it to Lifetime Up to 3 Sites and you pay only the difference: &#36;450.50 before your discount. Log in to your GravityKit account first so you can complete the upgrade.',
			$this->parse( 'lifetime.intro', 'Non-customer sentence.' )
		);
	}

	public function test_intro_without_product_name_gets_default(): void {
		$this->customerWith( 'active', 3 );
		$this->repo->products[500] = '';

		$this->assertSame( 'Non-customer sentence.', $this->parse( 'lifetime.intro', 'Non-customer sentence.' ) );
		$this->assertSame( 'd', $this->parse( 'lifetime.current_product', 'd' ) );
	}

	public function test_intro_template_without_cost_does_not_need_a_cost(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['lifetime']['intro_holder'] = 'You have %current_product%. Go %option_name%.';
			return $targets;
		};
		$this->customerWith( 'active', 3 );
		$this->repo->costs[500] = null;

		$this->assertSame( 'You have All Access Pass (Up to 3 Sites). Go Lifetime Up to 3 Sites.', $this->parse( 'lifetime.intro' ) );
	}

	public function test_empty_intro_template_gets_default(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function ( $targets ) {
			$targets['lifetime']['intro_holder'] = '';
			return $targets;
		};
		$this->customerWith( 'active', 3 );

		$this->assertSame( 'd', $this->parse( 'lifetime.intro', 'd' ) );
	}

	// thanks_years.

	public function yearsProvider(): array {
		return [
			'3 years'        => [ '3 years with us', 'Thanks for 3 years with us.' ],
			'1 year'         => [ '1 year with us', 'Thanks for 1 year with us.' ],
			'12 years'       => [ '12 years with us', 'Thanks for 12 years with us.' ],
			'padded'         => [ ' 3 years with us ', 'Thanks for 3 years with us.' ],
			'empty'          => [ '', '' ],
			'missing'        => [ null, '' ],
			'no number'      => [ 'years with us', '' ],
			'words'          => [ 'three years with us', '' ],
			'extra text'     => [ '3 years with us!', '' ],
			'html'           => [ '<b>3</b> years with us', '' ],
			'number only'    => [ '3', '' ],
			'array'          => [ [ '3 years with us' ], '' ],
			'int'            => [ 3, '' ],
		];
	}

	/**
	 * @dataProvider yearsProvider
	 */
	public function test_thanks_years( $stored, string $expected ): void {
		$subscriber = $this->subscriber();
		$subscriber->fields = null === $stored ? [] : [ 'customer_years' => $stored ];

		$this->assertSame( $expected, $this->parse( 'thanks_years', '', $subscriber ) );
	}

	public function test_thanks_years_does_not_need_software_licensing(): void {
		$this->repo->available = false;
		$subscriber = $this->subscriber();
		$subscriber->fields = [ 'customer_years' => '3 years with us' ];

		$this->assertSame( 'Thanks for 3 years with us.', $this->parse( 'thanks_years', '', $subscriber ) );
	}

	public function test_thanks_years_exception_gets_default(): void {
		$subscriber = $this->subscriber();
		$subscriber->fields = new \RuntimeException( 'custom fields failed' );

		$this->assertSame( 'd', $this->parse( 'thanks_years', 'd', $subscriber ) );
	}

	public function test_thanks_years_without_custom_fields_api_gets_default(): void {
		$subscriber = (object) [ 'id' => 1, 'email' => 'a@example.com' ];

		$this->assertSame( 'd', $this->tags->parseSmartCode( '', 'thanks_years', 'd', $subscriber ) );
	}

	// Registration.

	public function test_register_adds_editor_group_and_callback(): void {
		$this->tags->register();

		$this->assertArrayHasKey( 'fluent_crm/smartcode_groups', $GLOBALS['test_filters'] );
		$this->assertSame( 4, $GLOBALS['test_filters']['fluent_crm/smartcode_group_callback_gk_upgrade'][0][2] );

		$groups = $this->tags->addSmartCodeGroup( [ [ 'key' => 'general' ] ] );
		$this->assertSame( 'gk_upgrade', $groups[1]['key'] );
		$this->assertArrayHasKey( '##gk_upgrade.lifetime.url_code.CODE##', $groups[1]['shortcodes'] );
		$this->assertArrayHasKey( '{{gk_upgrade.thanks_years|}}', $groups[1]['shortcodes'] );
		$this->assertSame( 'not an array', $this->tags->addSmartCodeGroup( 'not an array' ) );
	}

	public function test_editor_group_survives_a_broken_targets_filter(): void {
		$GLOBALS['test_apply_filters']['customcrm/upgrade_targets'][] = function () {
			throw new \LogicException( 'bad filter' );
		};

		$this->assertSame( [ [ 'key' => 'general' ] ], $this->tags->addSmartCodeGroup( [ [ 'key' => 'general' ] ] ) );
	}

	// Preview. Own process: the constant cannot be undefined.

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_preview_shows_placeholder_on_miss_and_real_value_on_match(): void {
		define( 'FLUENTCRM_PREVIEWING_EMAIL', true );

		$this->assertSame( 'Dynamic text will be available in the real email', $this->parse( 'lifetime.url' ) );
		$this->assertSame( 'dflt', $this->parse( 'lifetime.unknown', 'dflt' ) );
		$this->assertSame( '', $this->parse( 'thanks_years', '' ) );

		$this->customerWith( 'active', 3 );
		$tags = new UpgradeSmartCodes( $this->repo );
		$this->assertSame( 'Lifetime Up to 3 Sites', $this->parse( 'lifetime.option_name', '', $this->subscriber( 9 ), $tags ) );
	}
}
