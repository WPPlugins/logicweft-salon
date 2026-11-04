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
