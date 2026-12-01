<?php

namespace CustomCRM\Tests;

use CustomCRM\Lifetime\EddLicenseSource;
use CustomCRM\Lifetime\LifetimeUpgradeLink;
use PHPUnit\Framework\TestCase;

class LifetimeUpgradeLinkTest extends TestCase {

	const FALLBACK = 'https://www.gravitykit.com/black-friday/#lifetime';

	/** @var FakeLicenseSource */
	private $source;

	/** @var LifetimeUpgradeLink */
	private $tag;

	protected function setUp(): void {
		$this->source = new FakeLicenseSource();
		$this->tag    = new LifetimeUpgradeLink( $this->source );
		$GLOBALS['test_filters']       = [];
		$GLOBALS['test_edd_customers'] = [ 'user_id' => [], 'email' => [] ];
		$GLOBALS['test_edd_lookups']   = [];
	}

	private function parse( string $key, $default = self::FALLBACK, $subscriber = null ) {
		$subscriber = $subscriber ?? new FakeSubscriber( 1, 'a@example.com', 11 );
		return $this->tag->parseSmartCode( '{{gk_lifetime.' . $key . '}}', $key, $default, $subscriber );
	}

	/** Customer 7 (WP user 11) with one license. */
	private function customerWith( string $status, int $limit, int $count = 0, int $license_id = 500 ): void {
		$this->source->customers_by_user[11] = 7;
		$this->source->addLicense( 7, $license_id, $status, $limit, $count );
	}

	// Selection rule.

	public function tierProvider(): array {
		return [
			'1 site'    => [ 1, 'Lifetime Single Site', 101 ],
			'2 sites'   => [ 2, 'Lifetime Up to 3 Sites', 102 ],
			'3 sites'   => [ 3, 'Lifetime Up to 3 Sites', 102 ],
			'4 sites'   => [ 4, 'Lifetime Up to 10 Sites', 105 ],
			'10 sites'  => [ 10, 'Lifetime Up to 10 Sites', 105 ],
			'11 sites'  => [ 11, 'Lifetime Up to 25 Sites', 106 ],
			'25 sites'  => [ 25, 'Lifetime Up to 25 Sites', 106 ],
			'26 sites'  => [ 26, 'Lifetime Up to 100 Sites', 107 ],
			'100 sites' => [ 100, 'Lifetime Up to 100 Sites', 107 ],
		];
	}

	/**
	 * @dataProvider tierProvider
	 */
	public function test_limited_license_gets_smallest_option_that_fits( int $limit, string $name, int $upgrade_id ): void {
		$this->customerWith( 'active', $limit );

		$this->assertSame( $name, $this->parse( 'option_name' ) );
		$this->assertSame( 'https://www.gravitykit.com/checkout/?edd_action=sl_license_upgrade&license_id=500&upgrade_id=' . $upgrade_id, $this->parse( 'upgrade_url' ) );
	}

	public function test_101_sites_has_no_fit_and_gets_default(): void {
		$this->customerWith( 'active', 101 );

		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url' ) );
		$this->assertSame( 'no option', $this->parse( 'option_name', 'no option' ) );
	}

	public function unlimitedProvider(): array {
		return [
			'0 active sites'   => [ 0, 'Lifetime Single Site' ],
			'1 active site'    => [ 1, 'Lifetime Single Site' ],
			'2 active sites'   => [ 2, 'Lifetime Up to 3 Sites' ],
			'11 active sites'  => [ 11, 'Lifetime Up to 25 Sites' ],
			'100 active sites' => [ 100, 'Lifetime Up to 100 Sites' ],
		];
	}

	/**
	 * @dataProvider unlimitedProvider
	 */
	public function test_unlimited_license_uses_active_sites( int $count, string $name ): void {
		$this->customerWith( 'active', 0, $count );

		$this->assertSame( $name, $this->parse( 'option_name' ) );
	}

	public function test_unlimited_license_with_more_than_100_active_sites_gets_default(): void {
		$this->customerWith( 'active', 0, 101 );

		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url' ) );
	}

	public function test_legacy_options_are_never_chosen(): void {
		// Make the legacy 1,000-site option the only one with enough sites.
		$this->customerWith( 'active', 500 );
		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url' ) );

		$options = LifetimeUpgradeLink::lifetimeOptions( FakeLicenseSource::livePrices() );
		$this->assertSame( [ 1, 2, 5, 6, 7 ], array_column( $options, 'price_id' ) );
		$this->assertSame( [ 1, 3, 10, 25, 100 ], array_column( $options, 'limit' ) );
	}

	public function test_legacy_is_detected_by_name_not_id(): void {
		$this->source->prices[2]['name'] = 'Lifetime Up to 3 Sites - legacy';
		$this->customerWith( 'active', 2 );

		$this->assertSame( 'Lifetime Up to 10 Sites', $this->parse( 'option_name' ) );
	}

	public function test_upgrades_to_other_downloads_are_ignored(): void {
		$this->customerWith( 'active', 3 );
		$this->source->upgrades[500] = [
			9  => [ 'download_id' => 790934, 'price_id' => 2 ],
			10 => [ 'download_id' => 808301, 'price_id' => 5 ],
		];

		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url' ) );
	}

	public function test_only_offered_lifetime_paths_are_used(): void {
		// No path to "Up to 3", so 3 sites goes to "Up to 10".
		$this->customerWith( 'active', 3 );
		unset( $this->source->upgrades[500][102] );

		$this->assertSame( 'Lifetime Up to 10 Sites', $this->parse( 'option_name' ) );
	}

	public function test_disabled_and_revoked_licenses_are_skipped(): void {
		$this->customerWith( 'disabled', 3 );
		$this->source->addLicense( 7, 501, 'revoked', 3 );

		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url' ) );
	}

	public function test_active_license_beats_larger_expired_license(): void {
		$this->customerWith( 'expired', 25, 0, 500 );
		$this->source->addLicense( 7, 501, 'active', 1 );

		$this->assertSame( 'Lifetime Single Site', $this->parse( 'option_name' ) );
		$this->assertStringContainsString( 'license_id=501', $this->parse( 'upgrade_url' ) );
	}

	public function test_among_active_licenses_the_largest_option_wins(): void {
		$this->customerWith( 'active', 3, 0, 500 );
		$this->source->addLicense( 7, 501, 'active', 10 );
		$this->source->addLicense( 7, 502, 'active', 1 );

		$this->assertSame( 'Lifetime Up to 10 Sites', $this->parse( 'option_name' ) );
		$this->assertStringContainsString( 'license_id=501', $this->parse( 'upgrade_url' ) );
	}

	public function test_among_inactive_and_expired_the_largest_option_wins(): void {
		$this->customerWith( 'expired', 3, 0, 500 );
		$this->source->addLicense( 7, 501, 'inactive', 25 );

		$this->assertSame( 'Lifetime Up to 25 Sites', $this->parse( 'option_name' ) );
	}

	public function test_tie_goes_to_the_lowest_license_id(): void {
		$this->customerWith( 'active', 3, 0, 600 );
		$this->source->addLicense( 7, 501, 'active', 3 );

		$this->assertStringContainsString( 'license_id=501', $this->parse( 'upgrade_url' ) );
	}

	public function test_license_with_no_fit_does_not_hide_one_that_fits(): void {
		$this->customerWith( 'active', 500, 0, 500 );
		$this->source->addLicense( 7, 501, 'expired', 3 );

		$this->assertStringContainsString( 'license_id=501', $this->parse( 'upgrade_url' ) );
	}

	// Customer lookup.

	public function test_customer_found_by_email_when_user_id_has_none(): void {
		$this->source->customers_by_email['a@example.com'] = 7;
		$this->source->addLicense( 7, 500, 'active', 1 );

		$this->assertStringContainsString( 'license_id=500', $this->parse( 'upgrade_url' ) );
	}

	public function test_no_customer_gets_default(): void {
		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url' ) );
		$this->assertSame( 'Hi there.', $this->parse( 'intro', 'Hi there.' ) );
	}

	public function test_customer_without_licenses_gets_default(): void {
		$this->source->customers_by_user[11] = 7;

		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url' ) );
	}

	public function test_edd_source_looks_up_user_id_first(): void {
		$GLOBALS['test_edd_customers']['user_id'][11]           = 7;
		$GLOBALS['test_edd_customers']['email']['a@example.com'] = 8;

		$this->assertSame( 7, ( new EddLicenseSource() )->findCustomerId( 11, 'a@example.com' ) );
		$this->assertSame( [ [ 'user_id', 11 ] ], $GLOBALS['test_edd_lookups'] );
	}

	public function test_edd_source_falls_back_to_email(): void {
		$GLOBALS['test_edd_customers']['email']['a@example.com'] = 8;

		$this->assertSame( 8, ( new EddLicenseSource() )->findCustomerId( 11, 'a@example.com' ) );
		$this->assertSame( [ [ 'user_id', 11 ], [ 'email', 'a@example.com' ] ], $GLOBALS['test_edd_lookups'] );
	}

	public function test_edd_source_skips_user_lookup_without_user_and_email_lookup_without_email(): void {
		$source = new EddLicenseSource();

		$this->assertSame( 0, $source->findCustomerId( 0, '' ) );
		$this->assertSame( [], $GLOBALS['test_edd_lookups'] );
	}

	// Discount code variant.

	public function test_code_variant_appends_discount(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame(
			'https://www.gravitykit.com/checkout/?edd_action=sl_license_upgrade&license_id=500&upgrade_id=102&discount=BFPRO25',
			$this->parse( 'upgrade_url_code.BFPRO25' )
		);
	}

	public function test_code_variant_sanitizes_the_code(): void {
		$this->customerWith( 'active', 3 );

		$url = $this->parse( 'upgrade_url_code.BF<b>"PRO 25\'&x=1' );

		$this->assertStringEndsWith( '&discount=BFbPRO25x1', $url );
		$this->assertSame( 'BF_PRO-25', LifetimeUpgradeLink::sanitizeCode( 'BF_PRO-25' ) );
	}

	public function test_code_variant_with_empty_code_returns_plain_url(): void {
		$this->customerWith( 'active', 3 );

		$this->assertStringNotContainsString( 'discount', $this->parse( 'upgrade_url_code.!!!' ) );
	}

	public function test_code_variant_leaves_fallback_untouched(): void {
		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url_code.BFPRO25' ) );
	}

	public function test_home_url_from_software_licensing_gives_default(): void {
		$this->customerWith( 'active', 3 );
		$this->source->url_override = 'https://www.gravitykit.com';

		$this->assertSame( self::FALLBACK, $this->parse( 'upgrade_url_code.BFPRO25' ) );
	}

	// Defaults and safety.

	public function test_unknown_key_gets_default_without_a_lookup(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame( 'dflt', $this->parse( 'nope', 'dflt' ) );
		$this->assertSame( 'dflt', $this->parse( 'upgrade_urls', 'dflt' ) );
		$this->assertArrayNotHasKey( 'findCustomerId', $this->source->calls );
	}

	public function test_missing_software_licensing_gets_default(): void {
		$this->customerWith( 'active', 3 );
		$this->source->available = false;

		foreach ( [ 'upgrade_url', 'upgrade_url_code.BFPRO25', 'option_name', 'current_product', 'upgrade_cost', 'intro' ] as $key ) {
			$this->assertSame( 'dflt', $this->parse( $key, 'dflt' ), $key );
		}
	}

	public function test_real_edd_source_without_edd_loaded_gets_default(): void {
		$tag = new LifetimeUpgradeLink( new EddLicenseSource() );

		$this->assertFalse( ( new EddLicenseSource() )->isAvailable() );
		$this->assertSame( self::FALLBACK, $tag->parseSmartCode( '', 'upgrade_url', self::FALLBACK, new FakeSubscriber( 1, 'a@example.com', 11 ) ) );
	}

	public function throwingMethodProvider(): array {
		$out = [];
		foreach ( [ 'isAvailable', 'findCustomerId', 'getLicenses', 'getUpgrades', 'getLifetimePrices', 'getUpgradeUrl', 'getProductName', 'getUpgradeCost', 'formatAmount' ] as $m ) {
			$out[ $m ] = [ $m ];
		}
		return $out;
	}

	/**
	 * @dataProvider throwingMethodProvider
	 */
	public function test_exception_anywhere_in_lookup_gets_default( string $method ): void {
		$this->customerWith( 'active', 3 );
		$this->source->throw_in = $method;

		foreach ( [ 'upgrade_url', 'upgrade_url_code.BFPRO25', 'option_name', 'current_product', 'upgrade_cost', 'intro' ] as $key ) {
			$tag = new LifetimeUpgradeLink( $this->source );
			$this->assertSame( 'dflt', $tag->parseSmartCode( '', $key, 'dflt', new FakeSubscriber( 1, 'a@example.com', 11 ) ), $key );
		}
	}

	public function test_php_error_in_subscriber_gets_default(): void {
		$subscriber = new class() {
			public $id = 3;
			public $email = 'x@example.com';
			public function getWpUserId() {
				return intdiv( 1, 0 );
			}
		};

		$this->assertSame( 'dflt', $this->tag->parseSmartCode( '', 'upgrade_url', 'dflt', $subscriber ) );
	}

	public function oddInputProvider(): array {
		return [
			'null default'     => [ 'upgrade_url', null, new FakeSubscriber( 1, 'a@example.com', 11 ) ],
			'array default'    => [ 'upgrade_url', [ 'x' ], new FakeSubscriber( 1, 'a@example.com', 11 ) ],
			'int default'      => [ 'option_name', 5, new FakeSubscriber( 1, 'a@example.com', 11 ) ],
			'null subscriber'  => [ 'upgrade_url', 'd', null ],
			'array subscriber' => [ 'intro', 'd', [ 'id' => 1 ] ],
			'array key'        => [ [ 'upgrade_url' ], 'd', new FakeSubscriber( 1, 'a@example.com', 11 ) ],
		];
	}

	/**
	 * @dataProvider oddInputProvider
	 */
	public function test_always_returns_a_string( $key, $default, $subscriber ): void {
		$this->assertIsString( $this->tag->parseSmartCode( '', $key, $default, $subscriber ) );
	}

	public function test_every_key_returns_a_string_for_a_match_and_a_miss(): void {
		$keys = [ 'upgrade_url', 'upgrade_url_code.BFPRO25', 'option_name', 'current_product', 'upgrade_cost', 'intro', 'unknown' ];

		foreach ( $keys as $key ) {
			$this->assertIsString( $this->parse( $key, '' ), 'miss ' . $key );
		}

		$this->customerWith( 'active', 3 );
		$tag = new LifetimeUpgradeLink( $this->source );

		foreach ( $keys as $key ) {
			$this->assertIsString( $tag->parseSmartCode( '', $key, '', new FakeSubscriber( 1, 'a@example.com', 11 ) ), 'match ' . $key );
		}
	}

	// Caching.

	public function test_lookup_runs_once_per_subscriber(): void {
		$this->customerWith( 'active', 3 );

		$this->parse( 'upgrade_url' );
		$this->parse( 'option_name' );
		$this->parse( 'intro' );

		$this->assertSame( 1, $this->source->calls['findCustomerId'] );
	}

	public function test_cache_does_not_leak_between_subscribers(): void {
		$this->source->customers_by_user[11] = 7;
		$this->source->addLicense( 7, 500, 'active', 3 );
		$this->source->customers_by_user[12] = 8;
		$this->source->addLicense( 8, 600, 'active', 25 );

		$first  = new FakeSubscriber( 1, 'a@example.com', 11 );
		$second = new FakeSubscriber( 2, 'b@example.com', 12 );
		$third  = new FakeSubscriber( 3, 'c@example.com', 13 );

		$this->assertSame( 'Lifetime Up to 3 Sites', $this->parse( 'option_name', '', $first ) );
		$this->assertSame( 'Lifetime Up to 25 Sites', $this->parse( 'option_name', '', $second ) );
		$this->assertSame( 'none', $this->parse( 'option_name', 'none', $third ) );
		$this->assertSame( 'Lifetime Up to 3 Sites', $this->parse( 'option_name', '', $first ) );
		$this->assertStringContainsString( 'license_id=600', $this->parse( 'upgrade_url', '', $second ) );
	}

	public function test_a_miss_is_cached_too(): void {
		$this->parse( 'upgrade_url' );
		$this->parse( 'intro' );

		$this->assertSame( 1, $this->source->calls['findCustomerId'] );
	}

	// current_product, upgrade_cost, intro.

	public function test_current_product(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame( 'All Access Pass (Up to 3 Sites)', $this->parse( 'current_product' ) );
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
		$this->assertSame( $clean, LifetimeUpgradeLink::cleanProductName( $raw ) );

		$this->customerWith( 'active', 3 );
		$this->source->products[500] = $raw;
		$this->assertSame( $clean, $this->parse( 'current_product' ) );
	}

	public function test_current_product_is_escaped(): void {
		$this->customerWith( 'active', 3 );
		$this->source->products[500] = 'A <b>&</b> B';

		$this->assertSame( 'A &lt;b&gt;&amp;&lt;/b&gt; B', $this->parse( 'current_product' ) );
	}

	public function test_upgrade_cost(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame( '&#36;450.50', $this->parse( 'upgrade_cost' ) );
	}

	public function test_zero_upgrade_cost_is_shown(): void {
		$this->customerWith( 'active', 3 );
		$this->source->costs[500] = 0.0;

		$this->assertSame( '&#36;0.00', $this->parse( 'upgrade_cost' ) );
	}

	public function test_unknown_upgrade_cost_gets_default(): void {
		$this->customerWith( 'active', 3 );
		$this->source->costs[500] = null;

		$this->assertSame( 'd', $this->parse( 'upgrade_cost', 'd' ) );
		$this->assertSame( 'd', $this->parse( 'intro', 'd' ) );
		// The link still works without a price.
		$this->assertStringContainsString( 'license_id=500', $this->parse( 'upgrade_url' ) );
	}

	public function test_intro_for_license_holder(): void {
		$this->customerWith( 'active', 3 );

		$this->assertSame(
			'You have All Access Pass (Up to 3 Sites). Upgrade it to Lifetime Up to 3 Sites and you pay only the difference: &#36;450.50 before your discount. Log in to your GravityKit account first so checkout shows this price.',
			$this->parse( 'intro', 'Non-customer sentence.' )
		);
	}

	public function test_intro_without_license_gets_default(): void {
		$this->assertSame( 'Non-customer sentence.', $this->parse( 'intro', 'Non-customer sentence.' ) );
	}

	public function test_intro_without_product_name_gets_default(): void {
		$this->customerWith( 'active', 3 );
		$this->source->products[500] = '';

		$this->assertSame( 'Non-customer sentence.', $this->parse( 'intro', 'Non-customer sentence.' ) );
		$this->assertSame( 'd', $this->parse( 'current_product', 'd' ) );
	}

	public function test_no_license_gets_default_for_new_keys(): void {
		$this->assertSame( 'd1', $this->parse( 'current_product', 'd1' ) );
		$this->assertSame( 'd2', $this->parse( 'upgrade_cost', 'd2' ) );
	}

	// Registration.

	public function test_register_adds_editor_group_and_callback(): void {
		$this->tag->register();

		$this->assertArrayHasKey( 'fluent_crm/extended_smart_codes', $GLOBALS['test_filters'] );
		$this->assertSame( 4, $GLOBALS['test_filters']['fluent_crm/smartcode_group_callback_gk_lifetime'][0][2] );

		$groups = $this->tag->addSmartCodeGroup( [] );
		$this->assertSame( 'gk_lifetime', $groups[0]['key'] );
		$this->assertArrayHasKey( '{{gk_lifetime.upgrade_url}}', $groups[0]['shortcodes'] );
		$this->assertArrayHasKey( '{{gk_lifetime.intro}}', $groups[0]['shortcodes'] );
		$this->assertSame( 'not an array', $this->tag->addSmartCodeGroup( 'not an array' ) );
	}

	// Preview. Runs in its own process because the constant cannot be undefined.

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_preview_shows_placeholder_on_miss_and_real_value_on_match(): void {
		define( 'FLUENTCRM_PREVIEWING_EMAIL', true );

		$this->assertSame( 'Dynamic text will be available in the real email', $this->parse( 'upgrade_url' ) );
		$this->assertSame( 'dflt', $this->parse( 'unknown', 'dflt' ) );

		$this->customerWith( 'active', 3 );
		$tag = new LifetimeUpgradeLink( $this->source );
		$this->assertSame( 'Lifetime Up to 3 Sites', $tag->parseSmartCode( '', 'option_name', '', new FakeSubscriber( 9, 'a@example.com', 11 ) ) );
	}
}
