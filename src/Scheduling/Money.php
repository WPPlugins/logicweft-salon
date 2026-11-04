<?php
/**
 * Decimal money strings for the engine (never floats).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Validates prices; the engine never does arithmetic on them.
 */
final class Money {

	/**
	 * Returns the price unchanged when it is a non-negative decimal string.
	 *
	 * @param string $price Price such as "25" or "25.50".
	 *
	 * @throws InvalidArgumentException When it is not a non-negative decimal.
	 */
	public static function decimal( string $price ): string {
		if ( 1 !== preg_match( '/^\d+(\.\d+)?$/', $price ) ) {
			$error = new InvalidArgumentException( 'Price must be a non-negative decimal string.' );
			throw $error;
		}
		return $price;
	}
}
