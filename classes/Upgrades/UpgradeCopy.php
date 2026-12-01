<?php
/**
 * Sentences built from an upgrade offer.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

/**
 * Fills a target's sentence templates. Returns HTML-safe text.
 */
class UpgradeCopy {

	/**
	 * The license holder's intro, or null when the template or a value it uses is missing.
	 *
	 * @param string       $template Target's intro_holder, with %current_product%, %option_name%, %upgrade_cost%.
	 * @param UpgradeOffer $offer    Chosen upgrade.
	 * @return string|null
	 */
	public static function intro( string $template, UpgradeOffer $offer ): ?string {
		if ( '' === trim( $template ) ) {
			return null;
		}

		$values = [
			'%current_product%' => esc_html( $offer->current_product ),
			'%option_name%'     => esc_html( $offer->option_name ),
			// Already formatted by EDD, which may use entities such as &#36;.
			'%upgrade_cost%'    => $offer->upgrade_cost,
		];

		foreach ( $values as $placeholder => $value ) {
			$is_used = false !== strpos( $template, $placeholder );

			if ( $is_used && '' === $value ) {
				return null;
			}
		}

		return strtr( esc_html( $template ), $values );
	}

	/**
	 * "Thanks for 3 years with us." from a stored "3 years with us", or null for anything else.
	 *
	 * @param mixed $stored Value of the customer_years contact field.
	 * @return string|null
	 */
	public static function thanksYears( $stored ): ?string {
		if ( ! is_string( $stored ) ) {
			return null;
		}

		$stored   = trim( $stored );
		$is_valid = 1 === preg_match( '/^\d+ years? with us$/', $stored );

		if ( ! $is_valid ) {
			return null;
		}

		/* translators: %s: how long the contact has been a customer, e.g. "3 years with us". */
		return esc_html( sprintf( __( 'Thanks for %s.', 'fluent-crm-custom-features' ), $stored ) );
	}
}
