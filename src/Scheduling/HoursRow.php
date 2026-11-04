<?php
/**
 * One row of a stylist's hours: a weekly or dated working block or break.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * A working block or break in location time (`logicweft_salon_staff_hours`, ADR-002). Weekly rows carry an ISO weekday
 * (1 = Monday … 7 = Sunday); date overrides carry `on_date` and replace the weekly rows of that date (ADR-008).
 */
final class HoursRow {

	public const WORK  = 'work';
	public const BREAK = 'break';

	/**
	 * Start, minutes after location midnight.
	 *
	 * @var int
	 */
	public readonly int $start;

	/**
	 * End, minutes after location midnight; up to 1440.
	 *
	 * @var int
	 */
	public readonly int $end;

	/**
	 * Creates the row.
	 *
	 * @param string      $kind    `work` or `break`.
	 * @param string      $start   Start, "HH:MM" or "HH:MM:SS".
	 * @param string      $end     End, after the start; "24:00" is midnight at the end of the day.
	 * @param int|null    $weekday ISO weekday for a weekly row.
	 * @param string|null $on_date "Y-m-d" for a date override.
	 *
	 * @throws InvalidArgumentException On a bad kind, time, weekday or date, or when the row is not one of weekly or dated.
	 */
	public function __construct(
		public readonly string $kind,
		string $start,
		string $end,
		public readonly ?int $weekday = null,
		public readonly ?string $on_date = null
	) {
		if ( self::WORK !== $kind && self::BREAK !== $kind ) {
			$error = new InvalidArgumentException( 'Hours kind must be work or break.' );
			throw $error;
		}
		if ( ( null === $weekday ) === ( null === $on_date ) ) {
			$error = new InvalidArgumentException( 'Hours need exactly one of weekday and date.' );
			throw $error;
		}
		if ( null !== $weekday && ( $weekday < 1 || $weekday > 7 ) ) {
			$error = new InvalidArgumentException( 'Weekday must be 1 (Monday) to 7 (Sunday).' );
			throw $error;
		}
		if ( null !== $on_date && ! self::is_date( $on_date ) ) {
			$error = new InvalidArgumentException( 'Date must be Y-m-d.' );
			throw $error;
		}
		$this->start = self::minutes( $start );
		$this->end   = self::minutes( $end );
		if ( $this->end <= $this->start ) {
			$error = new InvalidArgumentException( 'Hours must end after they start.' );
			throw $error;
		}
	}

	/**
	 * Minutes after midnight as "HH:MM".
	 *
	 * @param int $minutes Minutes, 0 to 1440.
	 */
	public static function clock( int $minutes ): string {
		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/**
	 * Whether a string is a real "Y-m-d" date.
	 *
	 * @param string $date Date.
	 */
	public static function is_date( string $date ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Parses "HH:MM[:SS]" to minutes; seconds are dropped.
	 *
	 * @param string $time Time.
	 *
	 * @throws InvalidArgumentException On a bad time.
	 */
	private static function minutes( string $time ): int {
		if ( 1 !== preg_match( '/^(\d{2}):(\d{2})(?::\d{2})?$/', $time, $m ) ) {
			$error = new InvalidArgumentException( 'Time must be HH:MM.' );
			throw $error;
		}
		$minutes = (int) $m[1] * 60 + (int) $m[2];
		if ( (int) $m[2] > 59 || $minutes > 1440 ) {
			$error = new InvalidArgumentException( 'Time is out of range.' );
			throw $error;
		}
		return $minutes;
	}
}
