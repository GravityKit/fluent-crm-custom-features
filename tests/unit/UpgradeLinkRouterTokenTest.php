<?php

namespace CustomCRM\Tests;

use CustomCRM\Upgrades\UpgradeLinkRouter;
use CustomCRM\Upgrades\UpgradeSmartCodes;
use PHPUnit\Framework\TestCase;

/**
 * Tracked clicks against a stand-in FluentCRM CampaignEmail model.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class UpgradeLinkRouterTokenTest extends TestCase {

	private function route( $token ) {
		eval( 'namespace FluentCrm\App\Models; class CampaignEmail {
			public $email_hash = "abcd1234efgh"; public $subscriber;
			public static function with( $r ) { return new static(); }
			public function find( $id ) { if ( 5 !== $id ) { return null; } $this->subscriber = $GLOBALS["stub_subscriber"]; return $this; }
		}' );
		$repo = new FakeLicenseRepository();
		$repo->customers_by_user[11] = 7;
		$repo->addLicense( 7, 500, 'active', 3 );
		$GLOBALS['stub_subscriber'] = new FakeSubscriber( 1, 'a@example.com', 11 );
		$router = new UpgradeLinkRouter( new UpgradeSmartCodes( $repo ) );

		return $router->trackedDestination( 'https://www.gravitykit.com/checkout/?gk_upgrade=lifetime&gk_code=BFPRO25', 5, (object) [ 'url_token' => $token ] );
	}

	public function test_click_with_the_email_token_goes_to_that_contacts_upgrade(): void {
		$this->assertStringContainsString( 'license_id=500', $this->route( 'abcd1234' ) );
	}

	public function test_click_with_a_wrong_token_gets_the_fallback(): void {
		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $this->route( 'zzzz9999' ) );
	}

	public function test_click_with_no_token_gets_the_fallback(): void {
		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $this->route( '' ) );
	}

	public function test_array_token_is_ignored_without_a_warning(): void {
		$GLOBALS['test_logged_in'] = false;
		$_COOKIE                   = [];
		$this->assertSame( 'https://www.gravitykit.com/black-friday/#lifetime', $this->route( [ 'abcd1234' ] ) );
	}
}
