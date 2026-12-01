<?php
/**
 * FluentCRM merge tags for license upgrades: {{gk_upgrade.<target>.<key>|default}}.
 *
 * @package CustomCRM
 */

namespace CustomCRM\Upgrades;

/**
 * Adapter between FluentCRM's smart code parser and UpgradeOfferResolver.
 *
 * Keys per target: link, link_code.<CODE> (one tracked URL for everyone; use in campaigns), url, url_code.<CODE>, option_name, current_product, upgrade_cost, intro,
 * upgrade_cost_code.<CODE>, saving_code.<CODE>, intro_code.<CODE>.
 * Top-level key: thanks_years. Both {{…}} and ##…## forms work; FluentCRM's parser treats them alike.
 *
 * Runs inside campaign sends, so parseSmartCode() never throws and always returns a string: an
 * unknown target or key, a store without Software Licensing, the kill switch, or any error gives
 * the tag's default value.
 */
class UpgradeSmartCodes {

	/** Merge tag group. */
	const GROUP = 'gk_upgrade';

	/** Option that, when truthy, makes every tag return its default. */
	const KILL_SWITCH_OPTION = 'customcrm_upgrade_tags_disabled';

	/** Key prefix for the URL with a discount code. */
	const CODE_PREFIX = 'url_code.';

	/** Keys that take a discount code after a dot, e.g. intro_code.BFPRO25. */
	const DISCOUNT_KEYS = [ 'upgrade_cost_code', 'saving_code', 'intro_code' ];

	/** Contact field holding "N years with us". */
	const YEARS_FIELD = 'customer_years';

	/** Keys each target answers. */
	const TARGET_KEYS = [ 'url', 'option_name', 'current_product', 'upgrade_cost', 'intro' ];

	/**
	 * License data.
	 *
	 * @var LicenseRepository
	 */
	private $repository;

	/**
	 * Finds offers.
	 *
	 * @var UpgradeOfferResolver
	 */
	private $resolver;

	/**
	 * Offer per "subscriber_id:target" for this request (false = none).
	 *
	 * @var array<string,UpgradeOffer|false>
	 */
	private $memo = [];

	/**
	 * Discount result per "download_id:price_id:cost:code" for this request (false = code not usable).
	 *
	 * @var array<string,array<string,mixed>|false>
	 */
	private $discount_memo = [];

	/**
	 * Sets the repository and resolver.
	 *
	 * @param LicenseRepository|null    $repository License data; EDD Software Licensing when null.
	 * @param UpgradeOfferResolver|null $resolver   Resolver; built on $repository when null.
	 */
	public function __construct( ?LicenseRepository $repository = null, ?UpgradeOfferResolver $resolver = null ) {
		$this->repository = $repository ? $repository : new LicenseUpgradeRepository();
		$this->resolver   = $resolver ? $resolver : new UpgradeOfferResolver( $this->repository );
	}

	/**
	 * Lists the group in the editor and handles its tags.
	 *
	 * Registered even without Software Licensing: an unhandled group would print the raw tag into
	 * the email, while this returns each tag's default.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'fluent_crm/smartcode_groups', [ $this, 'addSmartCodeGroup' ], 100 );
		add_filter( 'fluent_crm/smartcode_group_callback_' . self::GROUP, [ $this, 'parseSmartCode' ], 10, 4 );
	}

	/**
	 * Adds the group to the editor's merge tag list.
	 *
	 * @param mixed $groups Merge tag groups.
	 * @return mixed
	 */
	public function addSmartCodeGroup( $groups ) {
		if ( ! is_array( $groups ) ) {
			return $groups;
		}

		try {
			$shortcodes = [];

			foreach ( UpgradeTargets::all() as $slug => $target ) {
				$prefix = '{{' . self::GROUP . '.' . $slug . '.';
				$label  = is_array( $target ) && isset( $target['label'] ) ? (string) $target['label'] : (string) $slug;

				/* translators: %s: upgrade target, e.g. "Lifetime All Access". */
				$shortcodes[ '##' . self::GROUP . '.' . $slug . '.link_code.CODE##' ] = sprintf( __( '%s: tracked upgrade link with a discount code (use this in campaigns)', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ '##' . self::GROUP . '.' . $slug . '.url##' ] = sprintf( __( '%s: upgrade URL', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ '##' . self::GROUP . '.' . $slug . '.url_code.CODE##' ] = sprintf( __( '%s: upgrade URL with a discount code (replace CODE)', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ $prefix . 'option_name}}' ] = sprintf( __( '%s: option offered', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ $prefix . 'current_product}}' ] = sprintf( __( '%s: current product and plan', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ $prefix . 'upgrade_cost}}' ] = sprintf( __( '%s: upgrade price before discount', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ $prefix . 'intro|Sentence for non-customers}}' ] = sprintf( __( '%s: intro for license holders', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ $prefix . 'upgrade_cost_code.CODE}}' ] = sprintf( __( '%s: upgrade price after a discount code (replace CODE)', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ $prefix . 'saving_code.CODE}}' ] = sprintf( __( '%s: amount a discount code saves (replace CODE)', 'fluent-crm-custom-features' ), $label );
				/* translators: %s: upgrade target. */
				$shortcodes[ $prefix . 'intro_code.CODE|Sentence for non-customers}}' ] = sprintf( __( '%s: intro with a discount code (replace CODE)', 'fluent-crm-custom-features' ), $label );
			}

			$shortcodes[ '{{' . self::GROUP . '.thanks_years|}}' ] = __( '"Thanks for N years with us." (empty when unknown)', 'fluent-crm-custom-features' );

			$groups[] = [
				'key'        => self::GROUP,
				'title'      => __( 'License Upgrades', 'fluent-crm-custom-features' ),
				'shortcodes' => $shortcodes,
			];
		} catch ( \Throwable $e ) {
			self::logError( 'addSmartCodeGroup', $e );
		}

		return $groups;
	}

	/**
	 * FluentCRM callback for {{gk_upgrade.*}}. Always a string; never throws.
	 *
	 * @param string $code          Full merge tag.
	 * @param string $value_key     Part after the group, before the pipe.
	 * @param string $default_value Value after the pipe.
	 * @param mixed  $subscriber    FluentCRM Subscriber.
	 * @return string
	 */
	public function parseSmartCode( $code, $value_key, $default_value, $subscriber ) {
		$fallback = is_scalar( $default_value ) ? (string) $default_value : '';

		try {
			$value = $this->resolve( is_scalar( $value_key ) ? trim( (string) $value_key ) : '', $fallback, $subscriber );
		} catch ( \Throwable $e ) {
			self::logError( 'parseSmartCode', $e );
			return $fallback;
		}

		if ( null !== $value ) {
			return $value;
		}

		$is_previewing = defined( 'FLUENTCRM_PREVIEWING_EMAIL' );

		return $is_previewing ? (string) __( 'Dynamic text will be available in the real email', 'fluent-crm-custom-features' ) : $fallback;
	}

	/**
	 * Value for a key.
	 *
	 * @param string $value_key  Key after the group.
	 * @param string $fallback   Default value.
	 * @param mixed  $subscriber FluentCRM Subscriber.
	 * @return string|null Null when the contact has no upgrade to show.
	 */
	private function resolve( string $value_key, string $fallback, $subscriber ): ?string {
		$is_disabled = (bool) get_option( self::KILL_SWITCH_OPTION );

		if ( $is_disabled ) {
			return $fallback;
		}

		if ( 'thanks_years' === $value_key ) {
			$sentence = UpgradeCopy::thanksYears( self::contactField( $subscriber, self::YEARS_FIELD ) );

			return null !== $sentence ? $sentence : $fallback;
		}

		$parts  = explode( '.', $value_key, 2 );
		$target = UpgradeTargets::get( $parts[0] );
		$key    = $parts[1] ?? '';

		$is_code_key     = 0 === strpos( $key, self::CODE_PREFIX );
		$key_parts       = explode( '.', $key, 2 );
		$is_discount_key = isset( $key_parts[1] ) && in_array( $key_parts[0], self::DISCOUNT_KEYS, true );
		$is_link_key     = 'link' === $key || 0 === strpos( $key, 'link_code.' );
		$is_known        = $is_code_key || $is_discount_key || $is_link_key || in_array( $key, self::TARGET_KEYS, true );

		if ( ! $target || ! $is_known ) {
			return $fallback;
		}

		// The same URL for everyone, so FluentCRM tracks it; UpgradeLinkRouter routes each click.
		if ( $is_link_key ) {
			$link_code = 'link' === $key ? '' : self::sanitizeCode( substr( $key, strlen( 'link_code.' ) ) );

			return UpgradeLinkRouter::linkUrl( $parts[0], $link_code );
		}

		if ( ! is_object( $subscriber ) ) {
			return $fallback;
		}

		$is_available = $this->repository->isAvailable();

		if ( ! $is_available ) {
			return $fallback;
		}

		$offer = $this->offerFor( $subscriber, $parts[0], $target );

		if ( ! $offer ) {
			return null;
		}

		if ( $is_code_key ) {
			$discount = self::sanitizeCode( substr( $key, strlen( self::CODE_PREFIX ) ) );

			return '' === $discount ? $offer->url : add_query_arg( 'discount', $discount, $offer->url );
		}

		if ( $is_discount_key ) {
			return $this->discountValue( $key_parts[0], self::sanitizeCode( (string) $key_parts[1] ), $offer, $target, $fallback );
		}

		switch ( $key ) {
			case 'url':
				return $offer->url;
			case 'option_name':
				return esc_html( $offer->option_name );
			case 'current_product':
				return '' === $offer->current_product ? null : esc_html( $offer->current_product );
			case 'upgrade_cost':
				return '' === $offer->upgrade_cost ? null : $offer->upgrade_cost;
			case 'intro':
				return UpgradeCopy::intro( (string) $target['intro_holder'], $offer );
		}

		return $fallback;
	}

	/**
	 * Value of a *_code key. A code that cannot be used gives the plain intro, or the default.
	 *
	 * @param string              $key      upgrade_cost_code, saving_code or intro_code.
	 * @param string              $code     Sanitized discount code.
	 * @param UpgradeOffer        $offer    Chosen upgrade.
	 * @param array<string,mixed> $target   Target.
	 * @param string              $fallback Default value.
	 * @return string|null
	 */
	private function discountValue( string $key, string $code, UpgradeOffer $offer, array $target, string $fallback ): ?string {
		$discount = $this->discountFor( $code, $offer );

		if ( ! $discount ) {
			return 'intro_code' === $key ? UpgradeCopy::intro( (string) $target['intro_holder'], $offer ) : $fallback;
		}

		$discounted_cost = $this->repository->formatAmount( $discount['price'] );
		$saving          = $this->repository->formatAmount( max( 0, round( (float) $offer->cost - $discount['price'], 2 ) ) );

		switch ( $key ) {
			case 'upgrade_cost_code':
				return $discounted_cost;
			case 'saving_code':
				return $saving;
		}

		// A flat code's label is what it takes off this price, so it can never differ from the saving.
		$label = 'flat' === $discount['type']
			? $saving
			: esc_html( rtrim( rtrim( number_format( $discount['amount'], 2, '.', '' ), '0' ), '.' ) . '%' );

		$sentence = UpgradeCopy::introWithCode( (string) $target['intro_holder_code'], $offer, $discounted_cost, $label, $saving );

		return null !== $sentence ? $sentence : UpgradeCopy::intro( (string) $target['intro_holder'], $offer );
	}

	/**
	 * EDD's price after a code for this offer, memoized per request.
	 *
	 * @param string       $code  Sanitized discount code.
	 * @param UpgradeOffer $offer Chosen upgrade.
	 * @return array{price:float,type:string,amount:float}|null
	 */
	private function discountFor( string $code, UpgradeOffer $offer ): ?array {
		if ( '' === $code || null === $offer->cost ) {
			return null;
		}

		$memo_key = $offer->customer_id . ':' . $offer->download_id . ':' . $offer->price_id . ':' . $offer->cost . ':' . strtoupper( $code );

		if ( ! array_key_exists( $memo_key, $this->discount_memo ) ) {
			$context = [
				'customer_id' => $offer->customer_id,
				'license_id'  => $offer->license_id,
				'upgrade_id'  => $offer->upgrade_id,
			];
			$result  = $this->repository->discountedPrice( $code, $offer->download_id, $offer->price_id, $offer->cost, $context );

			$is_valid = is_array( $result ) && isset( $result['price'], $result['type'], $result['amount'] ) && is_numeric( $result['price'] );

			$this->discount_memo[ $memo_key ] = $is_valid ? $result : false;
		}

		$memoized = $this->discount_memo[ $memo_key ];

		return $memoized ? $memoized : null;
	}

	/**
	 * The offer for a subscriber and target, memoized per request.
	 *
	 * @param object              $subscriber FluentCRM Subscriber.
	 * @param string              $slug       Target slug.
	 * @param array<string,mixed> $target     Target.
	 * @return UpgradeOffer|null
	 */
	private function offerFor( $subscriber, string $slug, array $target ): ?UpgradeOffer {
		$subscriber_id = isset( $subscriber->id ) ? (int) $subscriber->id : 0;
		$memo_key      = $subscriber_id . ':' . $slug;
		$can_memo      = $subscriber_id > 0;

		if ( $can_memo && array_key_exists( $memo_key, $this->memo ) ) {
			$memoized = $this->memo[ $memo_key ];
			return $memoized ? $memoized : null;
		}

		$user_id = method_exists( $subscriber, 'getWpUserId' ) ? (int) $subscriber->getWpUserId() : 0;
		$email   = isset( $subscriber->email ) ? (string) $subscriber->email : '';
		$offer   = $this->resolver->resolve( $target, $user_id, $email );

		if ( $can_memo ) {
			$this->memo[ $memo_key ] = $offer ? $offer : false;
		}

		return $offer;
	}

	/**
	 * A contact custom field through FluentCRM's API, or null.
	 *
	 * @param mixed  $subscriber FluentCRM Subscriber.
	 * @param string $slug       Field slug.
	 * @return mixed
	 */
	private static function contactField( $subscriber, string $slug ) {
		$has_api = is_object( $subscriber ) && method_exists( $subscriber, 'custom_fields' );

		if ( ! $has_api ) {
			return null;
		}

		$fields = $subscriber->custom_fields();

		return is_array( $fields ) && isset( $fields[ $slug ] ) ? $fields[ $slug ] : null;
	}

	/**
	 * Keeps a discount code to letters, digits, underscores and hyphens, as EDD does.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	public static function sanitizeCode( string $code ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $code );
	}

	/**
	 * Logs a swallowed error, in EddCartTracking::logError()'s format.
	 *
	 * @param string     $where Method.
	 * @param \Throwable $e     Error.
	 * @return void
	 */
	private static function logError( string $where, \Throwable $e ): void {
		error_log( sprintf( '[fluent-crm-custom-features] gk_upgrade %s: %s in %s:%d', $where, $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
