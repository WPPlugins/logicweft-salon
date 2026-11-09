<?php
/**
 * Checkout settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Counter checkout settings and their defaults (spec "In-salon checkout", ADR-035), registered through
 * `logicweft_salon/settings/register`.
 */
final class CheckoutSettings {

	/**
	 * Payment method labels offered at the counter, in button order.
	 */
	public const METHODS = 'checkout_methods';

	/**
	 * Whether the counter can edit a ticket: add services, add-ons and retail, apply a coupon (ADR-064).
	 */
	public const EDIT = 'checkout_edit';

	/**
	 * Every method Free knows.
	 */
	public const KNOWN = array( 'cash', 'card', 'upi' );

	/**
	 * The offered methods: known ones only, cash when none is left so the counter never dead-ends.
	 *
	 * @return string[]
	 */
	public static function methods(): array {
		$stored  = Settings::get( self::METHODS );
		$methods = is_array( $stored ) ? array_values( array_intersect( array_map( 'strval', $stored ), self::KNOWN ) ) : array();
		return array() === $methods ? array( 'cash' ) : array_values( array_unique( $methods ) );
	}

	/**
	 * The methods the counter offers, id => label: the salon's, then any an add-on adds (a gift card terminal, a
	 * second card machine).
	 *
	 * @return array<string, string>
	 */
	public static function offered(): array {
		$methods = array();
		foreach ( self::methods() as $method ) {
			$methods[ $method ] = self::label( $method );
		}
		/**
		 * Filters the payment methods the counter offers: id => label. Ids are short keys (`a-z`, `0-9`, `_`); an
		 * add-on that adds one records its payments itself (`Operator\Checkout::settle()`), since Free's own
		 * payment takes only its methods.
		 *
		 * @since 1.4.0
		 *
		 * @param array<string, string> $methods Methods.
		 */
		$out = self::clean( apply_filters( 'logicweft_salon/checkout/methods', $methods ) );
		return array() === $out ? $methods : $out;
	}

	/**
	 * Methods as an add-on gave them: short-key ids, plain-text labels.
	 *
	 * @param mixed $value Id => label.
	 * @return array<string, string>
	 */
	private static function clean( mixed $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $id => $label ) {
			if ( is_string( $id ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $id ) && is_string( $label ) && '' !== trim( $label ) ) {
				$out[ $id ] = mb_substr( wp_strip_all_tags( $label ), 0, 60 );
			}
		}
		return $out;
	}

	/**
	 * Whether the counter can edit tickets.
	 */
	public static function editable(): bool {
		return false !== Settings::get( self::EDIT );
	}

	/**
	 * A method's translated label.
	 *
	 * @param string $method Method key.
	 */
	public static function label( string $method ): string {
		return match ( $method ) {
			'cash'  => __( 'Cash', 'logicweft-salon' ),
			'card'  => __( 'Card', 'logicweft-salon' ),
			'upi'   => __( 'UPI', 'logicweft-salon' ),
			default => $method,
		};
	}
}
