<?php
/**
 * How often a recurring series repeats and how many times (plan 1.9, ADR-027).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Every N days, a fixed number of occurrences, the first included.
 */
final class RecurrenceRule {

	/**
	 * Most occurrences one series may hold (two years of weekly visits).
	 */
	public const MAX_COUNT = 104;

	/**
	 * Creates the rule.
	 *
	 * @param int $every_days Days between occurrences, 1 to 365.
	 * @param int $count      Occurrences including the first, 1 to MAX_COUNT.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct( public readonly int $every_days, public readonly int $count ) {
		if ( $every_days < 1 || $every_days > 365 ) {
			$error = new InvalidArgumentException( 'Recurrence interval must be 1 to 365 days.' );
			throw $error;
		}
		if ( $count < 1 || $count > self::MAX_COUNT ) {
			$error = new InvalidArgumentException( 'Recurrence count must be 1 to ' . self::MAX_COUNT . '.' );
			throw $error;
		}
	}

	/**
	 * Every N weeks.
	 *
	 * @param int $weeks Weeks between occurrences.
	 * @param int $count Occurrences including the first.
	 */
	public static function weekly( int $weeks, int $count ): self {
		return new self( 7 * $weeks, $count );
	}
}
