<?php
/**
 * Picks the upgrade option for one license.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades\Selectors;

/**
 * A selection strategy. Pure PHP on plain arrays: no WordPress or EDD calls.
 */
interface UpgradeSelector {

	/**
	 * The option to offer one license, or null when none fits.
	 *
	 * @param array<string,mixed>            $license Keys: id, status, activation_limit, activation_count.
	 * @param array<int,int>                 $paths   Target price ID => upgrade ID, for paths this license can take.
	 * @param array<int,array<string,mixed>> $options Target price options: price_id, name, limit (0 = unlimited).
	 * @return array{price_id:int,name:string,limit:int,upgrade_id:int}|null
	 */
	public function select( array $license, array $paths, array $options ): ?array;
}
