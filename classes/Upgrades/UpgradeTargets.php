<?php
/**
 * Upgrade targets the {{gk_upgrade.<target>.*}} merge tags can link to.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

/**
 * Registry of upgrade targets, keyed by the slug used in the merge tag.
 */
class UpgradeTargets {

	/**
	 * Every target, after the customcrm/upgrade_targets filter.
	 *
	 * Each target: label, download_id (the product to upgrade to), strategy (a key of
	 * UpgradeOfferResolver's selectors), exclude_price_names (price options whose name contains any
	 * of these are never offered), license_statuses (licenses that can be offered an upgrade) and
	 * intro_holder (sentence for license holders; %current_product%, %option_name% and
	 * %upgrade_cost% are filled in) and intro_holder_code (the same with a discount code: adds
	 * %discounted_cost%, %discount_label% and %saving%).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$targets = [
			'lifetime' => [
				'label'               => __( 'Lifetime All Access', 'fluent-crm-custom-features' ),
				'download_id'         => 843058,
				'strategy'            => 'cover_sites',
				'exclude_price_names' => [ 'Legacy' ],
				// Software Licensing refuses to upgrade an expired license, so expired ones get the fallback link.
				'license_statuses'    => [ 'active', 'inactive' ],
				// Where link_code sends anyone without an offer.
				'fallback_url'        => home_url( '/black-friday/#lifetime' ),
				// Added to the upgrade URL; FluentCRM click tracking misses per-recipient URLs.
				'utm'                 => [
					'utm_source'   => 'fluentcrm',
					'utm_medium'   => 'email',
					'utm_campaign' => 'lifetime-upgrade',
				],
				/* translators: Keep the %placeholders% as they are. */
				'intro_holder'        => __( 'You have %current_product%. Upgrade it to %option_name% and you pay only the difference: %upgrade_cost% before your discount. Log in to your GravityKit account first so you can complete the upgrade.', 'fluent-crm-custom-features' ), // phpcs:ignore WordPress.WP.I18n -- %name% placeholders are filled by UpgradeCopy, not sprintf.
				/* translators: Keep the %placeholders% as they are. %discount_label% is "25%" or a flat amount. */
				'intro_holder_code'   => __( 'You have %current_product%. Upgrade it to %option_name% for %discounted_cost% with your %discount_label% off (you save %saving%). Log in to your GravityKit account first so you can complete the upgrade.', 'fluent-crm-custom-features' ), // phpcs:ignore WordPress.WP.I18n -- %name% placeholders are filled by UpgradeCopy, not sprintf.
			],
		];

		$filtered = apply_filters( 'customcrm/upgrade_targets', $targets );

		return is_array( $filtered ) ? $filtered : $targets;
	}

	/**
	 * One target, or null when the slug is unknown or the target is incomplete.
	 *
	 * @param string $slug Target slug.
	 * @return array<string,mixed>|null
	 */
	public static function get( string $slug ): ?array {
		$targets = self::all();
		$target  = $targets[ $slug ] ?? null;

		$is_complete = is_array( $target ) && ! empty( $target['download_id'] ) && ! empty( $target['strategy'] );

		if ( ! $is_complete ) {
			return null;
		}

		return $target + [
			'label'               => $slug,
			'exclude_price_names' => [],
			'license_statuses'    => [ 'active', 'inactive' ],
			'utm'                 => [],
			'fallback_url'        => home_url( '/' ),
			'intro_holder'        => '',
			'intro_holder_code'   => '',
		];
	}
}
