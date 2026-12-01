<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\UpgradeLinkRouter;
use CustomCRM\Upgrades\UpgradeSmartCodes;
use PHPUnit\Framework\TestCase;

/**
 * link / link_code and where a click on them goes.
 */
class UpgradeLinkRouterTest extends TestCase {

	const LINK = 'https://www.gravitykit.com/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25';

	/** @var FakeLicenseRepository */
	private $repo;

	protected function setUp(): void {
		$this->repo = new FakeLicenseRepository();
		$GLOBALS['test_logged_in']       = false;
		$GLOBALS['test_user_contact']    = null;
		$GLOBALS['test_cookie_contacts'] = [];
		$_COOKIE = [];
		$_GET    = [];
		$GLOBALS['test_apply_filters'] = [];
		$GLOBALS['test_options']       = [];
		$GLOBALS['test_options_throw'] = false;
	}

	private function holder( int $id = 1, int $user = 11, int $customer = 7, int $license = 500 ): FakeSubscriber {
		$this->repo->customers_by_user[ $user ] = $customer;
		$this->repo->addLicense( $customer, $license, 'active', 3 );
		return new FakeSubscriber( $id, "c$customer@example.com", $user );
	}

	private function router(): UpgradeLinkRouter {
		return new UpgradeLinkRouter( new UpgradeSmartCodes( $this->repo ) );
	}

	public function test_link_code_is_the_same_for_every_recipient(): void {
		$tags = new UpgradeSmartCodes( $this->repo );
		$a    = $tags->parseSmartCode( '', 'lifetime.link_code.BFPRO25', 'D', $this->holder( 1, 11, 7, 500 ) );
		$b    = $tags->parseSmartCode( '', 'lifetime.link_code.BFPRO25', 'D', new FakeSubscriber( 2, 'x@example.com', 99 ) );
		$c    = $tags->parseSmartCode( '', 'lifetime.link_code.BFPRO25', 'D', null );

		$this->assertSame( self::LINK, $a );
		$this->assertSame( $a, $b );
		$this->assertSame( $a, $c );
		$this->assertSame( [], $this->repo->calls, 'no lookup for the link' );
	}

	public function test_link_code_sanitizes_the_code_and_plain_link_has_none(): void {
		$tags = new UpgradeSmartCodes( $this->repo );

		$this->assertSame( self::LINK, $tags->parseSmartCode( '', 'lifetime.link_code.BF"PRO 25<>', 'D', null ) );
		$this->assertSame( 'https://www.gravitykit.com/checkout/?gk_upgrade=lifetime', $tags->parseSmartCode( '', 'lifetime.link', 'D', null ) );
	}

	public function test_link_keys_respect_unknown_target_and_kill_switch(): void {
		$tags = new UpgradeSmartCodes( $this->repo );

		$this->assertSame( 'D', $tags->parseSmartCode( '', 'nope.link_code.BFPRO25', 'D', null ) );
		$GLOBALS['test_options'][ UpgradeSmartCodes::KILL_SWITCH_OPTION ] = 1;
		$this->assertSame( 'D', $tags->parseSmartCode( '', 'lifetime.link_code.BFPRO25', 'D', null ) );
	}

	public function test_parse_query(): void {
		$this->assertSame( [ 'lifetime', 'BFPRO25' ], UpgradeLinkRouter::parseQuery( [ 'gk_upgrade' => 'Lifetime', 'gk_code' => 'BF<PRO>25' ] ) );
		$this->assertSame( [ 'lifetime', '' ], UpgradeLinkRouter::parseQuery( [ 'gk_upgrade' => 'lifetime' ] ) );
		$this->assertNull( UpgradeLinkRouter::parseQuery( [] ) );
		$this->assertNull( UpgradeLinkRouter::parseQuery( [ 'gk_upgrade' => [ 'x' ] ] ) );
		$this->assertNull( UpgradeLinkRouter::parseQuery( [ 'gk_upgrade' => '!!!' ] ) );
	}

	public function test_each_contact_goes_to_their_own_upgrade(): void {
		$router = $this->router();
		$a      = $this->holder( 1, 11, 7, 500 );
		$b      = $this->holder( 2, 12, 8, 600 );

		$to_a = $router->destination( 'lifetime', 'BFPRO25', $a, [] );
		$to_b = $router->destination( 'lifetime', 'BFPRO25', $b, [] );

		$this->assertStringContainsString( 'license_id=500', $to_a );
		$this->assertStringContainsString( 'license_id=600', $to_b );
		$this->assertStringContainsString( 'discount=BFPRO25', $to_a );
		$this->assertStringContainsString( 'utm_source=fluentcrm', $to_a );
	}

	public function test_campaign_utm_values_win(): void {
		$to = $this->router()->destination( 'lifetime', 'BFPRO25', $this->holder(), [ 'utm_campaign' => 'bf-11012', 'other' => 'x' ] );

		$this->assertStringContainsString( 'utm_campaign=bf-11012', $to );
		$this->assertStringNotContainsString( 'other=x', $to );
	}

	public function test_unknown_visitor_no_offer_and_unknown_target_get_the_fallback(): void {
		$router = $this->router();

		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $router->destination( 'lifetime', 'BFPRO25', null, [] ) );
		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $router->destination( 'lifetime', 'BFPRO25', new FakeSubscriber( 3, 'n@example.com', 0 ), [] ) );
		$this->assertSame( 'https://www.gravitykit.com/', $router->destination( 'nope', 'BFPRO25', $this->holder(), [] ) );
	}

	public function test_lookup_error_gets_the_fallback(): void {
		$sub = $this->holder();
		$this->repo->throw_in = 'getLicenses';

		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $this->router()->destination( 'lifetime', 'BFPRO25', $sub, [] ) );
	}

	public function test_tracked_click_on_another_url_is_left_alone(): void {
		$this->assertNull( $this->router()->trackedDestination( 'https://www.gravitykit.com/pricing/?utm_source=x', 5, (object) [ 'url_token' => 'abc' ] ) );
	}

	public function test_tracked_click_without_a_verified_contact_gets_the_fallback(): void {
		// No FluentCRM models in unit tests, so no contact can be verified: never a personal URL.
		$this->assertSame( 'https://www.gravitykit.com/black-friday/?utm_source=fluentcrm#lifetime', $this->router()->trackedDestination( self::LINK . '&utm_source=fluentcrm', 5, (object) [ 'url_token' => 'abc' ] ) );
	}

	// Second review.

	private function capturing(): UpgradeLinkRouter {
		return new class( new UpgradeSmartCodes( $this->repo ) ) extends UpgradeLinkRouter {
			public $sent_to = null;
			protected function redirect( string $url ): void {
				$this->sent_to = $url;
			}
		};
	}

	public function ownershipProvider(): array {
		return [
			'other host'        => [ 'https://example.org/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25' ],
			'home page'         => [ 'https://www.gravitykit.com/?gk_upgrade=lifetime&gk_code=BFPRO25' ],
			'other path'        => [ 'https://www.gravitykit.com/pricing/?gk_upgrade=lifetime' ],
			'lookalike host'    => [ 'https://www.gravitykit.com.example.org/checkout/?gk_upgrade=lifetime' ],
			'deeper path'       => [ 'https://www.gravitykit.com/checkout/extra/?gk_upgrade=lifetime' ],
		];
	}

	/**
	 * @dataProvider ownershipProvider
	 */
	public function test_tracked_click_on_a_foreign_url_with_our_query_is_left_alone( string $url ): void {
		$this->holder();

		$this->assertNull( $this->router()->trackedDestination( $url, 5, (object) [ 'url_token' => 'abc' ] ) );
		$this->assertFalse( UpgradeLinkRouter::isOwnLink( $url ) );
	}

	public function test_own_link_with_or_without_trailing_slash(): void {
		$this->assertTrue( UpgradeLinkRouter::isOwnLink( self::LINK ) );
		$this->assertTrue( UpgradeLinkRouter::isOwnLink( 'https://WWW.gravitykit.com/checkout?gk_upgrade=lifetime' ) );
	}

	public function test_direct_visit_only_on_the_checkout_path(): void {
		$router = $this->capturing();
		$_GET   = [ 'gk_upgrade' => 'lifetime', 'gk_code' => 'BFPRO25' ];

		$_SERVER['REQUEST_URI'] = '/?gk_upgrade=lifetime&gk_code=BFPRO25';
		$router->onDirectVisit();
		$this->assertNull( $router->sent_to, 'home page is not ours' );

		$_SERVER['REQUEST_URI'] = '/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25';
		$router->onDirectVisit();
		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $router->sent_to );
	}

	public function test_logged_in_user_without_a_contact_never_uses_the_cookie(): void {
		$someone = $this->holder( 1, 11, 7, 500 );
		$GLOBALS['test_cookie_contacts']['h1'] = $someone;
		$_COOKIE['fc_hash_secure']             = 'h1';
		$GLOBALS['test_logged_in']             = true;
		$GLOBALS['test_user_contact']          = null;

		$router = $this->capturing();
		$_GET   = [ 'gk_upgrade' => 'lifetime', 'gk_code' => 'BFPRO25' ];
		$_SERVER['REQUEST_URI'] = '/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25';
		$router->onDirectVisit();

		$this->assertStringNotContainsString( 'license_id', (string) $router->sent_to );
		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $router->sent_to );
	}

	public function test_logged_in_user_with_a_contact_gets_their_own_upgrade(): void {
		$mine = $this->holder( 2, 12, 8, 600 );
		$GLOBALS['test_cookie_contacts']['h1'] = $this->holder( 1, 11, 7, 500 );
		$_COOKIE['fc_hash_secure']             = 'h1';
		$GLOBALS['test_logged_in']             = true;
		$GLOBALS['test_user_contact']          = $mine;

		$router = $this->capturing();
		$_GET   = [ 'gk_upgrade' => 'lifetime', 'gk_code' => 'BFPRO25' ];
		$_SERVER['REQUEST_URI'] = '/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25';
		$router->onDirectVisit();

		$this->assertStringContainsString( 'license_id=600', (string) $router->sent_to );
	}

	public function test_logged_out_visitor_uses_the_cookie(): void {
		$GLOBALS['test_cookie_contacts']['h1'] = $this->holder( 1, 11, 7, 500 );
		$_COOKIE['fc_hash_secure']             = 'h1';

		$router = $this->capturing();
		$_GET   = [ 'gk_upgrade' => 'lifetime', 'gk_code' => 'BFPRO25' ];
		$_SERVER['REQUEST_URI'] = '/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25';
		$router->onDirectVisit();

		$this->assertStringContainsString( 'license_id=500', (string) $router->sent_to );
	}

	public function test_unverified_click_falls_through_to_the_cookie(): void {
		$GLOBALS['test_cookie_contacts']['h1'] = $this->holder( 1, 11, 7, 500 );
		$_COOKIE['fc_hash_secure']             = 'h1';

		$this->assertStringContainsString( 'license_id=500', (string) $this->router()->trackedDestination( self::LINK, 5, (object) [ 'url_token' => 'wrong' ] ) );
	}

	public function test_direct_visit_keeps_incoming_utm_values(): void {
		$router = $this->capturing();
		$_GET   = [ 'gk_upgrade' => 'lifetime', 'gk_code' => 'BFPRO25', 'utm_campaign' => 'holiday' ];
		$_SERVER['REQUEST_URI'] = '/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25&utm_campaign=holiday';
		$router->onDirectVisit();

		$this->assertSame( 'https://www.gravitykit.com/black-friday/?utm_campaign=holiday#lifetime', $router->sent_to );
	}

	public function test_incoming_utm_values_override_and_are_encoded_once(): void {
		$to = $this->router()->destination( 'lifetime', 'BFPRO25', $this->holder(), [ 'utm_campaign' => 'black friday' ] );

		$this->assertStringContainsString( 'utm_campaign=black%20friday', $to );
		$this->assertStringNotContainsString( 'utm_campaign=lifetime-upgrade', $to );
		$this->assertStringContainsString( 'utm_source=fluentcrm', $to, 'target values not overridden stay' );
	}
}
