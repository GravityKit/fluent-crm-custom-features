<?php
/**
 * {{gk_upgrade.*}} merge tag checks (WEBSITE-717) against a copy of the store: the EDD repository
 * and the FluentCRM adapter through FluentCRM's own parser. Read-only: it writes nothing, changes
 * no option (the kill switch is forced with a pre_option filter in this process) and sends no mail.
 *
 *   docker cp tests/gkclone/upgrade-merge-tag-checks.php <cli>:/tmp/ && docker exec <cli> wp eval-file /tmp/upgrade-merge-tag-checks.php
 *
 * On a site running another version of this plugin, upload classes/Upgrades to a folder and set
 * GK_UPGRADE_CLASSES_DIR to it; the classes are then loaded from there and registered in-memory.
 */

use CustomCRM\Upgrades\LicenseUpgradeRepository;
use CustomCRM\Upgrades\UpgradeOfferResolver;
use CustomCRM\Upgrades\UpgradeSmartCodes;
use CustomCRM\Upgrades\UpgradeTargets;
use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Services\Libs\Parser\Parser;

global $wpdb;

$gku_results = [];
$gku_check   = function ( string $name, bool $pass, string $detail = '' ) use ( &$gku_results ) {
	$gku_results[] = [ $name, $pass, $detail ];
};

$gku_dir = getenv( 'GK_UPGRADE_CLASSES_DIR' );
if ( $gku_dir ) {
	foreach ( [ 'UpgradeTargets', 'UpgradeOffer', 'LicenseRepository', 'LicenseUpgradeRepository', 'Selectors/UpgradeSelector', 'Selectors/CoverSitesSelector', 'UpgradeOfferResolver', 'UpgradeCopy', 'UpgradeSmartCodes' ] as $gku_f ) {
		require_once rtrim( $gku_dir, '/' ) . '/' . $gku_f . '.php';
	}
	remove_all_filters( 'fluent_crm/smartcode_group_callback_gk_upgrade' );
	( new UpgradeSmartCodes() )->register();
}

$gku_check( 'adapter registered', has_filter( 'fluent_crm/smartcode_group_callback_gk_upgrade' ) !== false );
$gku_check( 'repository available (EDD + Software Licensing loaded)', ( new LicenseUpgradeRepository() )->isAvailable() );

$gku_groups = \FluentCrm\App\Services\Helper::getGlobalSmartCodes();
$gku_check( 'group listed in the editor', in_array( 'gk_upgrade', array_column( $gku_groups, 'key' ), true ) );

// Find a holder (gets an offer) and a non-holder among contacts that have a WordPress user or EDD customer.
$gku_resolver = new UpgradeOfferResolver( new LicenseUpgradeRepository() );
$gku_target   = UpgradeTargets::get( 'lifetime' );
$gku_holder   = null;
$gku_non      = null;
$gku_offer    = null;
$gku_ids      = $wpdb->get_col( "SELECT s.id FROM {$wpdb->prefix}fc_subscribers s JOIN {$wpdb->prefix}edd_customers c ON c.email = s.email ORDER BY s.id DESC LIMIT 400" );
foreach ( Subscriber::whereIn( 'id', $gku_ids ?: [ 0 ] )->get() as $gku_s ) {
	$gku_o = $gku_resolver->resolve( $gku_target, (int) $gku_s->getWpUserId(), (string) $gku_s->email );
	if ( $gku_o && ! $gku_holder ) {
		$gku_holder = $gku_s;
		$gku_offer  = $gku_o;
	} elseif ( ! $gku_o && ! $gku_non ) {
		$gku_non = $gku_s;
	}
	if ( $gku_holder && $gku_non ) {
		break;
	}
}
$gku_check( 'found a license holder with an offer', (bool) $gku_holder );
$gku_check( 'found a contact without an offer', (bool) $gku_non );

$gku_tpl = implode(
	"\n",
	[
		'<a href="{{gk_upgrade.lifetime.url_code.BFPRO25|https://www.gravitykit.com/black-friday/#lifetime}}">a</a>',
		'<a href="##gk_upgrade.lifetime.url_code.BFPRO25|https://www.gravitykit.com/black-friday/#lifetime##">b</a>',
		'<a href="##gk_upgrade.lifetime.url##">c</a>',
		'{{gk_upgrade.lifetime.option_name|NO_OPTION}}',
		'{{gk_upgrade.lifetime.current_product|NO_PRODUCT}}',
		'{{gk_upgrade.lifetime.upgrade_cost|NO_COST}}',
		'{{gk_upgrade.lifetime.intro|NON_CUSTOMER}}',
		'<{{gk_upgrade.lifetime.intro_code.BFPRO25|NON_CUSTOMER_CODE}}>',
		'<{{gk_upgrade.lifetime.upgrade_cost_code.NOSUCHCODE717|NO_CODE_COST}}>',
		'[{{gk_upgrade.thanks_years|}}]',
		'{{gk_upgrade.nope.url|UNKNOWN_TARGET}}',
		'{{gk_upgrade.lifetime.nope|UNKNOWN_KEY}}',
	]
);
$gku_render = function ( $s ) use ( $gku_tpl ) {
	return Parser::parse( $gku_tpl, $s );
};
$gku_clean  = function ( string $out ) {
	return false === strpos( $out, '{{' ) && false === strpos( $out, '##' );
};

if ( $gku_holder ) {
	$gku_out = $gku_render( $gku_holder );
	$gku_check( 'holder: no {{ or ## left', $gku_clean( $gku_out ) );
	$gku_check( 'holder: both href forms carry the upgrade URL with BFPRO25', 2 === substr_count( $gku_out, 'discount=BFPRO25' ) );
	$gku_check( 'holder: plain URL form works', 3 === substr_count( $gku_out, 'sl_license_upgrade' ) );
	$gku_check( 'holder: option, product, cost, intro filled', false === strpos( $gku_out, 'NO_OPTION' ) && false === strpos( $gku_out, 'NO_PRODUCT' ) && false === strpos( $gku_out, 'NO_COST' ) && false === strpos( $gku_out, 'NON_CUSTOMER' ) );
	$gku_check( 'holder: intro names the option', false !== strpos( $gku_out, 'Upgrade it to ' . esc_html( $gku_offer->option_name ) ) );
	$gku_check( 'holder: unknown target and key give their defaults', false !== strpos( $gku_out, 'UNKNOWN_TARGET' ) && false !== strpos( $gku_out, 'UNKNOWN_KEY' ) );
	$gku_has_code = edd_get_discount_by_code( 'BFPRO25' );
	if ( $gku_has_code ) {
		$gku_check( 'holder: intro_code states the BFPRO25 price and saving', 1 === preg_match( '/<You have .+ for .+ with your .+ off \(you save .+\)\. Log in/', $gku_out ) );
	}
	$gku_check( 'holder: an unknown code gives the default price', false !== strpos( $gku_out, '<NO_CODE_COST>' ) );
	$gku_check( 'holder: no (Legacy) in current_product', false === stripos( $gku_offer->current_product, 'legacy' ) );

	add_filter( 'pre_option_' . UpgradeSmartCodes::KILL_SWITCH_OPTION, '__return_true' );
	$gku_off = Parser::parse( $gku_tpl, $gku_holder );
	remove_filter( 'pre_option_' . UpgradeSmartCodes::KILL_SWITCH_OPTION, '__return_true' );
	$gku_check( 'kill switch: every tag gives its default', $gku_clean( $gku_off ) && false === strpos( $gku_off, 'sl_license_upgrade' ) && false !== strpos( $gku_off, 'NON_CUSTOMER' ) && false !== strpos( $gku_off, '[]' ) );
}

if ( $gku_non ) {
	$gku_out = $gku_render( $gku_non );
	$gku_check( 'non-holder: no {{ or ## left', $gku_clean( $gku_out ) );
	$gku_check( 'non-holder: fallback URL and defaults', 2 === substr_count( $gku_out, 'black-friday/#lifetime' ) && false !== strpos( $gku_out, 'NON_CUSTOMER' ) && false !== strpos( $gku_out, 'NO_COST' ) );
}

// An exception anywhere in the lookup gives the default, through the real parser.
$gku_throw = function () {
	throw new \RuntimeException( 'forced by upgrade-merge-tag-checks' );
};
add_filter( 'customcrm/upgrade_targets', $gku_throw );
$gku_err = $gku_holder ? Parser::parse( '{{gk_upgrade.lifetime.intro|NON_CUSTOMER}}|{{gk_upgrade.lifetime.url|FALLBACK}}', $gku_holder ) : '';
remove_filter( 'customcrm/upgrade_targets', $gku_throw );
$gku_check( 'exception in lookup: defaults, no throw', 'NON_CUSTOMER|FALLBACK' === $gku_err, $gku_err );

// Always a string, for odd input straight into the callback.
$gku_tags = new UpgradeSmartCodes();
$gku_all_strings = true;
foreach ( [ [ 'lifetime.url', null, null ], [ [ 'x' ], 'd', $gku_holder ], [ 'thanks_years', [ 'x' ], $gku_non ], [ 'lifetime.intro', 5, $gku_holder ] ] as $gku_in ) {
	$gku_all_strings = $gku_all_strings && is_string( $gku_tags->parseSmartCode( '', $gku_in[0], $gku_in[1], $gku_in[2] ) );
}
$gku_check( 'callback always returns a string', $gku_all_strings );

$gku_failed = 0;
foreach ( $gku_results as $gku_r ) {
	$gku_failed += $gku_r[1] ? 0 : 1;
	echo ( $gku_r[1] ? 'PASS ' : 'FAIL ' ) . $gku_r[0] . ( $gku_r[2] && ! $gku_r[1] ? ' -- ' . $gku_r[2] : '' ) . "\n";
}
echo $gku_failed ? "{$gku_failed} FAILED\n" : 'ALL PASS (' . count( $gku_results ) . " checks)\n";
