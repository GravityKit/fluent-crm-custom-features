<?php
/**
 * Finds the upgrade to offer a contact for one target.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

use CustomCRM\Upgrades\Selectors\CoverSitesSelector;
use CustomCRM\Upgrades\Selectors\UpgradeSelector;

/**
 * Target -> repository -> selector -> UpgradeOffer.
 *
 * Each license gets one option from the target's strategy; across licenses, active licenses win,
 * then the largest option, then the lowest license ID.
 */
class UpgradeOfferResolver {

	/**
	 * License data.
	 *
	 * @var LicenseRepository
	 */
	private $repository;

	/**
	 * Strategy key => selector.
	 *
	 * @var array<string,UpgradeSelector>
	 */
	private $selectors;

	/**
	 * Sets the repository and selectors.
	 *
	 * @param LicenseRepository                  $repository License data.
	 * @param array<string,UpgradeSelector>|null $selectors  Strategy key => selector; built-ins when null.
	 */
	public function __construct( LicenseRepository $repository, ?array $selectors = null ) {
		$this->repository = $repository;
		$this->selectors  = null !== $selectors ? $selectors : [ 'cover_sites' => new CoverSitesSelector() ];
	}

	/**
	 * The offer for a contact, or null when nothing fits.
	 *
	 * @param array<string,mixed> $target  From UpgradeTargets::get().
	 * @param int                 $user_id WordPress user ID (0 for none).
	 * @param string              $email   Contact email.
	 * @return UpgradeOffer|null
	 */
	public function resolve( array $target, int $user_id, string $email ): ?UpgradeOffer {
		$selector = $this->selectors[ (string) $target['strategy'] ] ?? null;

		if ( ! $selector ) {
			return null;
		}

		$customer_id = $this->repository->findCustomerId( $user_id, $email );

		if ( $customer_id <= 0 ) {
			return null;
		}

		$licenses = $this->repository->getLicenses( $customer_id, (array) $target['license_statuses'] );

		if ( ! $licenses ) {
			return null;
		}

		$download_id = (int) $target['download_id'];
		$options     = self::targetOptions( $this->repository->getPrices( $download_id ), (array) $target['exclude_price_names'] );
		$candidates  = [];

		foreach ( $licenses as $license ) {
			$is_on_target = isset( $license['download_id'] ) && (int) $license['download_id'] === $download_id;

			// Already on the product being offered: a different option of it is not this offer.
			if ( $is_on_target ) {
				continue;
			}

			$paths = self::pathsTo( $this->repository->getUpgradePaths( (int) $license['id'] ), $download_id );
			$pick  = $selector->select( $license, $paths, $options );

			if ( $pick ) {
				$candidates[] = $pick + [
					'license_id' => (int) $license['id'],
					'is_active'  => 'active' === $license['status'],
				];
			}
		}

		$best = self::pickBest( $candidates );

		if ( ! $best ) {
			return null;
		}

		$url = $this->repository->getUpgradeUrl( $best['license_id'], $best['upgrade_id'] );

		// Software Licensing returns the home URL for a path it does not know; that link adds nothing to the cart.
		$is_upgrade_url = false !== strpos( $url, 'sl_license_upgrade' );

		if ( ! $is_upgrade_url ) {
			return null;
		}

		$utm = isset( $target['utm'] ) && is_array( $target['utm'] ) ? array_filter( array_map( 'sanitize_key', $target['utm'] ) ) : [];

		if ( $utm ) {
			$url = add_query_arg( $utm, $url );
		}

		$cost         = $this->repository->getUpgradeCost( $best['license_id'], $best['upgrade_id'] );
		$has_cost     = null !== $cost && 0 <= $cost;
		$upgrade_cost = $has_cost ? $this->repository->formatAmount( (float) $cost ) : '';

		return new UpgradeOffer(
			$best['license_id'],
			$best['upgrade_id'],
			$best['price_id'],
			$best['name'],
			esc_url_raw( $url ),
			self::cleanProductName( $this->repository->getProductName( $best['license_id'] ) ),
			$upgrade_cost,
			$has_cost ? (float) $cost : null,
			$download_id,
			$customer_id
		);
	}

	/**
	 * Price options that can be offered: named, and not matching an excluded name.
	 *
	 * @param array<int|string,array<string,mixed>> $prices        Variable prices.
	 * @param string[]                              $exclude_names Case-insensitive name fragments to skip.
	 * @return array<int,array{price_id:int,name:string,limit:int}>
	 */
	public static function targetOptions( array $prices, array $exclude_names ): array {
		$options = [];

		foreach ( $prices as $price_id => $price ) {
			$name = isset( $price['name'] ) ? (string) $price['name'] : '';

			if ( '' === $name ) {
				continue;
			}

			$is_excluded = false;

			foreach ( $exclude_names as $fragment ) {
				$fragment = (string) $fragment;

				if ( '' !== $fragment && false !== stripos( $name, $fragment ) ) {
					$is_excluded = true;
					break;
				}
			}

			if ( $is_excluded ) {
				continue;
			}

			$options[] = [
				'price_id' => (int) $price_id,
				'name'     => $name,
				'limit'    => isset( $price['license_limit'] ) ? (int) $price['license_limit'] : 0,
			];
		}

		return $options;
	}

	/**
	 * Target price ID => upgrade ID, for the license's paths to the target download.
	 *
	 * @param array<int|string,array<string,mixed>> $paths       From getUpgradePaths().
	 * @param int                                   $download_id Target download.
	 * @return array<int,int>
	 */
	public static function pathsTo( array $paths, int $download_id ): array {
		$out = [];

		foreach ( $paths as $upgrade_id => $path ) {
			$is_target = isset( $path['download_id'], $path['price_id'] ) && (int) $path['download_id'] === $download_id;

			if ( $is_target ) {
				$out[ (int) $path['price_id'] ] = (int) $upgrade_id;
			}
		}

		return $out;
	}

	/**
	 * The winning candidate: active first, then the largest option, then the lowest license ID.
	 *
	 * @param array<int,array<string,mixed>> $candidates Selector picks with license_id and is_active.
	 * @return array<string,mixed>|null
	 */
	public static function pickBest( array $candidates ): ?array {
		$best = null;

		foreach ( $candidates as $candidate ) {
			$is_better = null === $best || self::compare( $candidate, $best ) > 0;

			if ( $is_better ) {
				$best = $candidate;
			}
		}

		return $best;
	}

	/**
	 * Positive when $a should win over $b.
	 *
	 * @param array<string,mixed> $a Candidate.
	 * @param array<string,mixed> $b Current best.
	 * @return int
	 */
	private static function compare( array $a, array $b ): int {
		if ( $a['is_active'] !== $b['is_active'] ) {
			return $a['is_active'] ? 1 : -1;
		}

		if ( $a['limit'] !== $b['limit'] ) {
			return $a['limit'] <=> $b['limit'];
		}

		return $b['license_id'] <=> $a['license_id'];
	}

	/**
	 * Drops "(Legacy)" from a product name; customers never see that word on their plan.
	 *
	 * @param string $name Product name.
	 * @return string
	 */
	public static function cleanProductName( string $name ): string {
		$name = (string) preg_replace( '/\s*\(\s*legacy\s*\)/i', '', $name );
		$name = (string) preg_replace( '/\s*\(\s*\)/', '', $name );

		return trim( (string) preg_replace( '/\s{2,}/', ' ', $name ) );
	}
}
