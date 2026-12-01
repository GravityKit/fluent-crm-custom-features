<?php
/**
 * Smallest option that covers the license's sites.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades\Selectors;

/**
 * Sites needed is the license's activation limit, or for an unlimited license the sites in use
 * (at least 1). The smallest option with a limit at or above that wins. Unlimited options (limit 0)
 * are never offered.
 */
class CoverSitesSelector implements UpgradeSelector {

	/**
	 * Picks the option.
	 *
	 * @param array<string,mixed>            $license License.
	 * @param array<int,int>                 $paths   Price ID => upgrade ID.
	 * @param array<int,array<string,mixed>> $options Price options.
	 * @return array{price_id:int,name:string,limit:int,upgrade_id:int}|null
	 */
	public function select( array $license, array $paths, array $options ): ?array {
		$limit        = (int) ( $license['activation_limit'] ?? 0 );
		$sites_needed = $limit > 0 ? $limit : max( 1, (int) ( $license['activation_count'] ?? 0 ) );

		usort(
			$options,
			function ( $a, $b ) {
				return (int) $a['limit'] <=> (int) $b['limit'];
			}
		);

		foreach ( $options as $option ) {
			$price_id    = (int) $option['price_id'];
			$option_size = (int) $option['limit'];
			$fits        = isset( $paths[ $price_id ] ) && $option_size > 0 && $option_size >= $sites_needed;

			if ( $fits ) {
				return [
					'price_id'   => $price_id,
					'name'       => (string) $option['name'],
					'limit'      => $option_size,
					'upgrade_id' => (int) $paths[ $price_id ],
				];
			}
		}

		return null;
	}
}
