<?php
/**
 * When reminders and marketing may not go out.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A daily window in the location's time zone, e.g. 21:00–08:00 across midnight (ADR-002 §4).
 */
final class QuietHours {

	/**
	 * When the quiet window ends, if `now` is inside it; null when sending is fine now. A window whose
	 * start equals its end, or with a malformed time, is no window.
	 *
	 * @param int          $now      Unix time.
	 * @param string       $start    "HH:MM".
	 * @param string       $end      "HH:MM".
	 * @param DateTimeZone $timezone Location time zone.
	 */
	public static function until( int $now, string $start, string $end, DateTimeZone $timezone ): ?int {
		$from = self::minutes( $start );
		$to   = self::minutes( $end );
		if ( null === $from || null === $to || $from === $to ) {
			return null;
		}

		$local  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $timezone );
		$minute = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		$inside = $from < $to ? ( $minute >= $from && $minute < $to ) : ( $minute >= $from || $minute < $to );
		if ( ! $inside ) {
			return null;
		}

		$ends = $local->setTime( intdiv( $to, 60 ), $to % 60 );
		if ( $ends->getTimestamp() <= $now ) {
			$ends = $ends->modify( '+1 day' );
		}
		return $ends->getTimestamp();
	}

	/**
	 * Minutes after midnight of "HH:MM", or null.
	 *
	 * @param string $time Time.
	 */
	private static function minutes( string $time ): ?int {
		if ( 1 !== preg_match( '/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $time, $match ) ) {
			return null;
		}
		return (int) $match[1] * 60 + (int) $match[2];
	}
}
