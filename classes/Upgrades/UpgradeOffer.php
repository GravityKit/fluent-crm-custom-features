<?php
/**
 * The upgrade chosen for a contact.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

/**
 * Plain values; nothing here is escaped.
 */
class UpgradeOffer {

	/**
	 * License being upgraded.
	 *
	 * @var int
	 */
	public $license_id;

	/**
	 * Software Licensing upgrade path ID.
	 *
	 * @var int
	 */
	public $upgrade_id;

	/**
	 * Target price ID.
	 *
	 * @var int
	 */
	public $price_id;

	/**
	 * Target price option name, e.g. "Lifetime Up to 3 Sites".
	 *
	 * @var string
	 */
	public $option_name;

	/**
	 * Checkout URL that puts the upgrade in the cart.
	 *
	 * @var string
	 */
	public $url;

	/**
	 * Current product and plan, e.g. "All Access Pass (Up to 3 Sites)". Empty when unknown.
	 *
	 * @var string
	 */
	public $current_product;

	/**
	 * Formatted upgrade price before any discount code. Empty when unknown.
	 *
	 * @var string
	 */
	public $upgrade_cost;

	/**
	 * Sets every value.
	 *
	 * @param int    $license_id      License ID.
	 * @param int    $upgrade_id      Upgrade path ID.
	 * @param int    $price_id        Target price ID.
	 * @param string $option_name     Target option name.
	 * @param string $url             Upgrade URL.
	 * @param string $current_product Current product and plan.
	 * @param string $upgrade_cost    Formatted upgrade price.
	 */
	public function __construct( int $license_id, int $upgrade_id, int $price_id, string $option_name, string $url, string $current_product, string $upgrade_cost ) {
		$this->license_id      = $license_id;
		$this->upgrade_id      = $upgrade_id;
		$this->price_id        = $price_id;
		$this->option_name     = $option_name;
		$this->url             = $url;
		$this->current_product = $current_product;
		$this->upgrade_cost    = $upgrade_cost;
	}
}
