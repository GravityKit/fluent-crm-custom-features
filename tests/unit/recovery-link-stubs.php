<?php
/**
 * The FluentCRM, EDD and WordPress pieces EddCartTracking::restoreCart() needs, for RecoveryLinkClickTest.
 * Loaded only in that test's own processes.
 */

namespace FluentCrm\Framework\Support {
	class Arr {
		public static function get( $items, $key, $default = null ) {
			foreach ( explode( '.', (string) $key ) as $part ) {
				if ( ! is_array( $items ) || ! array_key_exists( $part, $items ) ) {
					return $default;
				}
				$items = $items[ $part ];
			}
			return $items;
		}
	}
}

namespace FluentCrm\App\Modules\AbandonCart\Drivers {
	abstract class AbstractCartDriver {
		public function getHandlerName() {
			return 'fc_cart_' . $this->getProviderSlug();
		}
	}
}

namespace FluentCrm\App\Modules\AbandonCart {
	/** Rows live in $rows, so each restore reads what the one before it saved, as two requests do. */
	class AbandonCartModel extends \stdClass {
		public static $rows = [];

		private $where = [];

		public static function __callStatic( $name, $args ) {
			return ( new self() )->addWhere( ...$args );
		}

		public function __call( $name, $args ) {
			return $this->addWhere( ...$args );
		}

		private function addWhere( $column, $value ) {
			$this->where[ $column ] = $value;
			return $this;
		}

		public function first() {
			foreach ( self::$rows as $row ) {
				if ( $this->where === array_intersect_key( $row, $this->where ) ) {
					$record = new self();
					foreach ( $row as $column => $value ) {
						$record->$column = $value;
					}
					return $record;
				}
			}
			return null;
		}

		public function save() {
			self::$rows[ $this->id ] = array_diff_key( get_object_vars( $this ), [ 'where' => 1 ] );
			return true;
		}
	}
}

namespace {
	class Test_Redirect extends \RuntimeException {}

	define( 'COOKIEPATH', '/' );
	define( 'COOKIE_DOMAIN', '' );

	// Stops restoreCart() at its redirect, before its exit.
	function wp_safe_redirect( $url ) {
		throw new Test_Redirect( $url );
	}

	function do_action( $hook, ...$args ) {}
	function wp_salt( $scheme = 'auth' ) {
		return 'salt';
	}
	function is_ssl() {
		return true;
	}
	function wp_list_pluck( $items, $field ) {
		return array_column( $items, $field );
	}
	function is_wp_error( $thing ) {
		return false;
	}
	function edd_get_checkout_uri() {
		return 'https://www.gravitykit.com/checkout/';
	}
	function edd_empty_cart() {
		$GLOBALS['test_cart'] = [];
	}
	function edd_add_to_cart( $download_id, $options = [] ) {
		$GLOBALS['test_cart'][] = $download_id;
	}
	function edd_sl_add_renewal_to_cart( $license_id ) {
		$GLOBALS['test_cart'][] = "renewal-$license_id";
		return true;
	}
}
