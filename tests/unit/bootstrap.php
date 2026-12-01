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

function esc_url_raw( $url ) {
	return (string) $url;
}

$GLOBALS['test_options'] = [];
$GLOBALS['test_apply_filters'] = [];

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

/**
 * Same contract as WordPress for the (key, value, url) and (array, url) forms used here.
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
	$query = [];
	if ( isset( $parts[1] ) ) {
		parse_str( $parts[1], $query );
	}
	$query[ $key ] = $value;
	return $parts[0] . '?' . http_build_query( $query ) . $fragment;
}

/**
 * EDD's customer lookup, answered from $GLOBALS['test_edd_customers'][ $field ][ $value ].
 */
function edd_get_customer_by( $field, $value ) {
	$GLOBALS['test_edd_lookups'][] = [ $field, $value ];
	$id = $GLOBALS['test_edd_customers'][ $field ][ $value ] ?? 0;
	return $id ? (object) [ 'id' => $id ] : false;
}

// The merge tag logs errors it swallows; keep them out of the test output.
ini_set( 'error_log', sys_get_temp_dir() . '/fccf-unit-error.log' );

require __DIR__ . '/FakeLicenseRepository.php';
require __DIR__ . '/FakeSubscriber.php';
