<?php
/**
 * Range check for service minutes.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Products;

use InvalidArgumentException;

/**
 * Durations, buffers and extra minutes are whole minutes, at most a day (ADR-005).
 */
final class Minutes {

	public const MAX = 1440;

	/**
	 * A minutes value in range, or an exception.
	 *
	 * @param int $minutes Minutes.
	 * @param int $min     Smallest allowed.
	 * @throws InvalidArgumentException Out of range.
	 */
	public static function check( int $minutes, int $min ): int {
		if ( $minutes < $min || $minutes > self::MAX ) {
			$error = new InvalidArgumentException( sprintf( 'Minutes must be between %d and %d.', $min, self::MAX ) );
			throw $error;
		}
		return $minutes;
	}
}
