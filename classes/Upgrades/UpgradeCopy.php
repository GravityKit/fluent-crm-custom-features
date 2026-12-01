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
		return self::fill( $template, self::offerValues( $offer ) );
	}

	/**
	 * The license holder's intro with a discount code, or null when a value it uses is missing.
	 *
	 * @param string       $template        Target's intro_holder_code; adds %discounted_cost%, %discount_label%, %saving%.
	 * @param UpgradeOffer $offer           Chosen upgrade.
	 * @param string       $discounted_cost Formatted price after the code.
	 * @param string       $discount_label  "25%" or a formatted flat amount.
	 * @param string       $saving          Formatted amount saved.
	 * @return string|null
	 */
	public static function introWithCode( string $template, UpgradeOffer $offer, string $discounted_cost, string $discount_label, string $saving ): ?string {
		$values = self::offerValues( $offer ) + [
			'%discounted_cost%' => $discounted_cost,
			'%discount_label%'  => $discount_label,
			'%saving%'          => $saving,
		];

		return self::fill( $template, $values );
	}

	/**
	 * Placeholder values every intro can use. Names are escaped; amounts come formatted from EDD,
	 * which may use entities such as &#36;.
	 *
	 * @param UpgradeOffer $offer Chosen upgrade.
	 * @return array<string,string>
	 */
	private static function offerValues( UpgradeOffer $offer ): array {
		return [
			'%current_product%' => esc_html( $offer->current_product ),
			'%option_name%'     => esc_html( $offer->option_name ),
			'%upgrade_cost%'    => $offer->upgrade_cost,
		];
	}

	/**
	 * Fills a template, or null when it is empty or uses a value that is empty.
	 *
	 * @param string               $template Template.
	 * @param array<string,string> $values   Placeholder => HTML-safe value.
	 * @return string|null
	 */
	private static function fill( string $template, array $values ): ?string {
		if ( '' === trim( $template ) ) {
			return null;
		}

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
