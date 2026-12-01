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
		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $this->router()->trackedDestination( self::LINK . '&utm_source=fluentcrm', 5, (object) [ 'url_token' => 'abc' ] ) );
	}
}
