<?php
/**
 * Unit test bootstrap: the plugin's autoloader plus the few WordPress and EDD functions the
 * tested classes call. No WordPress is loaded.
 */

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

spl_autoload_register(
	function ( $class ) {
		$prefix = 'CustomCRM\\';
		if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
			return;
		}
		$file = dirname( __DIR__, 2 ) . '/classes/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( file_exists( $file ) ) {
			require $file;
		}
	}
);

$GLOBALS['test_filters']        = [];
$GLOBALS['test_edd_customers']  = [ 'user_id' => [], 'email' => [] ];
$GLOBALS['test_edd_lookups']    = [];
$GLOBALS['test_error_log']      = [];

function __( $text, $domain = 'default' ) {
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function home_url( $path = '' ) {
	return 'https://www.gravitykit.com' . $path;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function wp_unslash( $value ) {
	return $value;
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function esc_url( $url ) {
	return (string) $url;
}

function esc_url_raw( $url ) {
	return (string) $url;
}

$GLOBALS['test_options'] = [];
$GLOBALS['test_apply_filters'] = [];
$GLOBALS['test_transients'] = [];
$GLOBALS['test_transient_expirations'] = [];

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

function get_transient( $name ) {
	return $GLOBALS['test_transients'][ $name ] ?? false;
}

function set_transient( $name, $value, $expiration = 0 ) {
	$GLOBALS['test_transients'][ $name ] = $value;
	$GLOBALS['test_transient_expirations'][ $name ] = $expiration;
	return true;
}

function get_option( $name, $default = false ) {
	if ( isset( $GLOBALS['test_options_throw'] ) && $GLOBALS['test_options_throw'] ) {
		throw new \RuntimeException( 'get_option failed' );
	}
	return array_key_exists( $name, $GLOBALS['test_options'] ) ? $GLOBALS['test_options'][ $name ] : $default;
}

/**
 * Runs callbacks set in $GLOBALS['test_apply_filters'][ $hook ].
 */
function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['test_apply_filters'][ $hook ] ?? [] as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['test_filters'][ $hook ][] = [ $callback, $priority, $args ];
	return true;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $callback, $priority, $args );
}

function is_email( $email ) {
	return false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
}

function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}

/**
 * Same contract as WordPress for the (key, value, url) and (array, url) forms used here. Like
 * WordPress, values are NOT encoded, so a test sees exactly what the code passes in.
 */
function add_query_arg( $key, $value, $url = null ) {
	if ( is_array( $key ) ) {
		foreach ( $key as $k => $v ) {
			$value = add_query_arg( $k, $v, $value );
		}
		return $value;
	}
	$fragment = '';
	$hash     = strpos( $url, '#' );
	if ( false !== $hash ) {
		$fragment = substr( $url, $hash );
		$url      = substr( $url, 0, $hash );
	}
	$parts = explode( '?', $url, 2 );
	$pairs = [];
	if ( isset( $parts[1] ) && '' !== $parts[1] ) {
		foreach ( explode( '&', $parts[1] ) as $pair ) {
			$kv              = explode( '=', $pair, 2 );
			$pairs[ $kv[0] ] = $kv[1] ?? '';
		}
	}
	$pairs[ $key ] = $value;
	$query         = [];
	foreach ( $pairs as $k => $v ) {
		$query[] = $k . '=' . $v;
	}
	return $parts[0] . '?' . implode( '&', $query ) . $fragment;
}

$GLOBALS['test_logged_in']     = false;
$GLOBALS['test_user_contact']  = null;
$GLOBALS['test_cookie_contacts'] = [];

function is_user_logged_in() {
	return (bool) $GLOBALS['test_logged_in'];
}

/**
 * FluentCRM's contacts API: getCurrentContact() falls back to the fc_hash_secure cookie when asked to,
 * the behavior the router must not rely on for logged-in users.
 */
function FluentCrmApi( $key ) {
	return new class() {
		public function getCurrentContact( $cached = true, $use_cookie = false ) {
			$contact = $GLOBALS['test_logged_in'] ? $GLOBALS['test_user_contact'] : null;
			if ( ! $contact && $use_cookie ) {
				$contact = $this->getContactBySecureHash( $_COOKIE['fc_hash_secure'] ?? '' );
			}
			return $contact;
		}
		public function getContactBySecureHash( $hash ) {
			return $GLOBALS['test_cookie_contacts'][ $hash ] ?? null;
		}
	};
}

/**
 * EDD's customer lookup, answered from $GLOBALS['test_edd_customers'][ $field ][ $value ].
 */
function edd_get_customer_by( $field, $value ) {
	$GLOBALS['test_edd_lookups'][] = [ $field, $value ];
	$id = $GLOBALS['test_edd_customers'][ $field ][ $value ] ?? 0;
	return $id ? (object) [ 'id' => $id ] : false;
}

function maybe_unserialize( $data ) {
	if ( is_string( $data ) ) {
		$value = @unserialize( $data );
		return false === $value && 'b:0;' !== $data ? $data : $value;
	}
	return $data;
}

function wp_timezone() {
	return new DateTimeZone( 'America/New_York' );
}

function current_time( $type ) {
	return '2026-12-04 10:00:00';
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

$GLOBALS['test_cron'] = [];

function wp_next_scheduled( $hook ) {
	return $GLOBALS['test_cron'][ $hook ] ?? false;
}

function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	$GLOBALS['test_cron'][ $hook ] = $timestamp;
	return true;
}

function wp_date( $format, $timestamp = null ) {
	return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( wp_timezone() )->format( $format );
}

// The merge tag logs errors it swallows; keep them out of the test output.
ini_set( 'error_log', sys_get_temp_dir() . '/fccf-unit-error.log' );

require __DIR__ . '/FakeLicenseRepository.php';
require __DIR__ . '/FakeSubscriber.php';
