<?php
/**
 * Fixtures for recovery-link-http-checks.sh: one product, two licenses and one cart per type, all
 * named t738-*.
 *
 *   wp eval-file recovery-link-fixtures.php create            One "<provider> <cart id> <license id> <link>" line per cart.
 *   wp eval-file recovery-link-fixtures.php cart <session>    What that visitor has in their cart, as JSON.
 *   wp eval-file recovery-link-fixtures.php row <cart id>     "<status> <clicks> <note>".
 *   wp eval-file recovery-link-fixtures.php clean <sessions>  Deletes it all; prints how many rows are left.
 */

use FluentCrm\App\Modules\AbandonCart\AbandonCartModel;
use FluentCrm\App\Modules\AbandonCart\Drivers\DriverManager;

$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$is_local = in_array( $host, [ 'localhost', '127.0.0.1' ], true ) || '.orb.local' === substr( $host, -10 );
if ( ! $is_local ) {
	throw new RuntimeException( 'Recovery link checks require a disposable local site.' );
}

// Completed orders start automations and send receipts.
add_filter( 'pre_http_request', static function () { return new WP_Error( 't738', 'blocked' ); }, 1 );
add_filter( 'pre_wp_mail', '__return_false', 1 );

global $wpdb;
$p    = $wpdb->prefix;
$mode = $args[0] ?? '';

if ( 'create' === $mode ) {
	foreach ( [ 'edd', 'edd_renewal', 'edd_upgrade' ] as $provider ) {
		if ( ! has_action( 'fluent_crm/handle_frontend_for_fc_cart_' . $provider ) ) {
			throw new RuntimeException( "Turn on the $provider cart provider in FluentCRM first." );
		}
	}

	$product_id = wp_insert_post( [ 'post_type' => 'download', 'post_status' => 'publish', 'post_title' => 't738-product' ] );
	$prices     = [
		1 => [ 'index' => 1, 'name' => 'Single', 'amount' => '99.00', 'license_limit' => 1 ],
		2 => [ 'index' => 2, 'name' => 'Ten', 'amount' => '199.00', 'license_limit' => 10 ],
	];
	$meta       = [
		'_variable_pricing'     => 1,
		'edd_variable_prices'   => $prices,
		'_edd_sl_enabled'       => 1,
		'_edd_sl_exp_length'    => 1,
		'_edd_sl_exp_unit'      => 'years',
		'_edd_sl_upgrade_paths' => [ 1 => [ 'download_id' => $product_id, 'price_id' => 2, 'discount' => 0, 'pro_rated' => 1 ] ],
	];
	foreach ( $meta as $key => $value ) {
		update_post_meta( $product_id, $key, $value );
	}

	$make_license = static function ( string $email ) use ( $product_id ) {
		$options  = [ 'price_id' => 1 ];
		$order_id = edd_build_order( [
			'price' => 99, 'date' => current_time( 'mysql' ), 'user_email' => $email, 'purchase_key' => md5( uniqid( '', true ) ), 'currency' => 'USD',
			'downloads' => [ [ 'id' => $product_id, 'quantity' => 1, 'options' => $options ] ],
			'cart_details' => [ [ 'name' => 't738-product', 'id' => $product_id, 'item_number' => [ 'id' => $product_id, 'quantity' => 1, 'options' => $options ], 'item_price' => 99, 'quantity' => 1, 'discount' => 0, 'subtotal' => 99, 'tax' => 0, 'fees' => [], 'price' => 99 ] ],
			'user_info' => [ 'id' => 0, 'email' => $email, 'first_name' => 'T', 'last_name' => 'Seven', 'discount' => 'none', 'address' => [] ],
			'status' => 'pending', 'gateway' => 'manual', 'mode' => 'test',
		] );
		edd_update_order_status( $order_id, 'complete' );
		$license = edd_software_licensing()->get_license_by_purchase( $order_id, $product_id );
		if ( ! $license ) {
			( new EDD_SL_License() )->create( $product_id, $order_id, 1, 0 );
			$license = edd_software_licensing()->get_license_by_purchase( $order_id, $product_id );
		}
		return $license;
	};

	$item    = [ 'key' => 't738', 'is_renewal' => false, 'is_upgrade' => false, 'license_id' => null, 'product_id' => $product_id, 'price_id' => 1, 'quantity' => 1, 'title' => 't738-product', 'line_total' => 99, 'item_price' => 99 ];
	$owned   = static function ( $license ) use ( $product_id ) {
		return [ 'license_id' => (int) $license->ID, 'license_expiration' => (int) $license->expiration, 'license_lifetime' => false, 'license_download_id' => $product_id, 'license_price_id' => 1 ];
	};
	$items   = [
		'edd'         => $item,
		'edd_renewal' => array_merge( $item, $owned( $make_license( 't738-renewal@example.test' ) ), [ 'is_renewal' => true ] ),
		'edd_upgrade' => array_merge( $item, $owned( $make_license( 't738-upgrade@example.test' ) ), [ 'is_upgrade' => true, 'upgrade_id' => 1, 'price_id' => 2 ] ),
	];
	foreach ( $items as $provider => $cart_item ) {
		$cart = AbandonCartModel::create( [
			'email' => "t738-$provider@example.test", 'full_name' => 'T Seven', 'provider' => $provider, 'status' => 'processing',
			'subtotal' => 99, 'total' => 99, 'currency' => 'USD', 'cart' => [ 'cart_contents' => [ $cart_item ], 'coupons' => [] ],
		] );
		echo "$provider {$cart->id} " . (int) $cart_item['license_id'] . ' ' . DriverManager::getDriver( $provider )->getRecoveryUrl( $cart ) . "\n";
	}
} elseif ( 'cart' === $mode ) {
	$session = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT session_value FROM {$p}edd_sessions WHERE session_key = %s", $args[1] ?? '' ) ) );
	$lines   = [];
	foreach ( (array) ( $session['edd_cart'] ?? [] ) as $line ) {
		$options = $line['options'];
		$lines[] = [
			'product' => get_the_title( $line['id'] ),
			'price'   => (int) ( $options['price_id'] ?? 0 ),
			'license' => (int) ( $options['license_id'] ?? 0 ),
			'type'    => ! empty( $options['is_upgrade'] ) ? 'edd_upgrade' : ( ! empty( $options['is_renewal'] ) ? 'edd_renewal' : 'edd' ),
		];
	}
	echo wp_json_encode( $lines ), "\n";
} elseif ( 'row' === $mode ) {
	$cart = AbandonCartModel::find( (int) ( $args[1] ?? 0 ) );
	echo $cart->status, ' ', (int) $cart->click_counts, ' ', $cart->note ?: '-', "\n";
} elseif ( 'clean' === $mode ) {
	// By marker, so a crashed earlier run is cleaned up too.
	foreach ( array_slice( $args, 1 ) as $session_key ) {
		$wpdb->delete( "{$p}edd_sessions", [ 'session_key' => $session_key ] );
	}
	$wpdb->query( "DELETE FROM {$p}fc_abandoned_carts WHERE email LIKE 't738-%'" );
	$order_ids = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$p}edd_orders WHERE email LIKE 't738-%'" ) );
	foreach ( $order_ids as $order_id ) {
		foreach ( (array) edd_software_licensing()->get_licenses_of_purchase( $order_id ) as $license ) {
			if ( $license ) {
				$license->delete();
			}
		}
		edd_destroy_order( $order_id );
	}
	foreach ( $wpdb->get_col( "SELECT id FROM {$p}edd_customers WHERE email LIKE 't738-%'" ) as $customer_id ) {
		edd_delete_customer( (int) $customer_id );
	}
	$contact_ids = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$p}fc_subscribers WHERE email LIKE 't738-%'" ) );
	if ( $contact_ids ) {
		$in = implode( ',', $contact_ids );
		$wpdb->query( "DELETE FROM {$p}fc_funnel_subscribers WHERE subscriber_id IN ($in)" );
		$wpdb->query( "DELETE FROM {$p}fc_campaign_emails WHERE subscriber_id IN ($in)" );
		\FluentCrm\App\Services\Helper::deleteContacts( $contact_ids );
	}
	$product_ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'download' AND post_title = 't738-product'" ) );
	foreach ( $product_ids as $product_id ) {
		wp_delete_post( $product_id, true );
	}
	$left = 0;
	foreach ( [ 'fc_abandoned_carts', 'fc_subscribers', 'edd_orders', 'edd_customers' ] as $table ) {
		$left += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}{$table} WHERE email LIKE 't738-%'" );
	}
	if ( $product_ids ) {
		$left += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}edd_licenses WHERE download_id IN (" . implode( ',', $product_ids ) . ')' );
	}
	$left += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = 't738-product'" );
	echo "left $left\n";
}
