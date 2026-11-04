<?php
/**
 * The business date of an instant.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Work before the day start belongs to the previous date (moved from Plattivo's Domain\Operations, ADR-003 §2):
 * with a 06:00 start, 01:30 on the 5th is the 4th. Wall-clock time in the scope's time zone decides, so clock
 * changes are handled by the time zone.
 */
final class BusinessDate {

	/**
	 * Business date (Y-m-d) of an instant.
	 *
	 * @param DateTimeImmutable $at        The instant (any time zone).
	 * @param DateTimeZone      $timezone  The scope's time zone.
	 * @param string            $day_start "HH:MM" or "HH:MM:SS".
	 * @throws InvalidArgumentException On a malformed day start.
	 */
	public static function for_instant( DateTimeImmutable $at, DateTimeZone $timezone, string $day_start ): string {
		if ( 1 !== preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $day_start, $m ) ) {
			throw new InvalidArgumentException( 'Invalid day start; use HH:MM or HH:MM:SS.' );
		}

		$local         = $at->setTimezone( $timezone );
		$seconds       = (int) $local->format( 'G' ) * 3600 + (int) $local->format( 'i' ) * 60 + (int) $local->format( 's' );
		$start_seconds = (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ( $m[3] ?? 0 );

		return $seconds < $start_seconds
			? $local->modify( '-1 day' )->format( 'Y-m-d' )
			: $local->format( 'Y-m-d' );
	}
}
