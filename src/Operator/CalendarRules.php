<?php
/**
 * Calendar rules without WordPress.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\Scheduling\Interval;
use LogicWeft\Salon\Scheduling\IntervalSet;
use LogicWeft\Salon\Scheduling\StaffDay;

/**
 * Which appointments the calendar shows and moves, and whether a time fits a stylist (ADR-020). Pure PHP.
 */
final class CalendarRules {

	public const FITS        = '';
	public const NOT_WORKING = 'not_working';
	public const OVERLAPS    = 'overlaps';

	/**
	 * Statuses that leave the calendar.
	 */
	public const HIDDEN = array( M::CANCELLED, M::RESCHEDULED, M::NO_SHOW );

	/**
	 * Statuses a drag may move (the machine allows `rescheduled` from these).
	 */
	public const MOVABLE = array( M::REQUESTED, M::CONFIRMED, M::REMINDED );

	/**
	 * Whether the calendar shows an appointment in this status.
	 *
	 * @param string $status Status.
	 */
	public static function shown( string $status ): bool {
		return ! in_array( $status, self::HIDDEN, true );
	}

	/**
	 * Whether an appointment in this status can be dragged.
	 *
	 * @param string $status Status.
	 */
	public static function movable( string $status ): bool {
		return in_array( $status, self::MOVABLE, true );
	}

	/**
	 * Why $slot does not fit the stylist, or FITS: it must lie in their free time and overlap none of $busy.
	 *
	 * @param StaffDay   $day  The stylist's day.
	 * @param Interval   $slot Wanted time (UTC seconds).
	 * @param Interval[] $busy Their other active appointments.
	 */
	public static function fit( StaffDay $day, Interval $slot, array $busy ): string {
		if ( ! $day->free()->contains( $slot ) ) {
			return self::NOT_WORKING;
		}
		foreach ( $busy as $taken ) {
			if ( $taken->overlaps( $slot ) ) {
				return self::OVERLAPS;
			}
		}
		return self::FITS;
	}

	/**
	 * Intervals as minutes after a location midnight, clipped to the day.
	 *
	 * @param IntervalSet $set      Intervals (UTC seconds).
	 * @param int         $midnight The day's midnight (UTC seconds).
	 * @param int         $next     The next midnight.
	 * @return array<array{0: int, 1: int}>
	 */
	public static function minutes( IntervalSet $set, int $midnight, int $next ): array {
		$out = array();
		foreach ( $set->intersect( new IntervalSet( new Interval( $midnight, $next ) ) )->to_array() as $interval ) {
			$out[] = array( intdiv( $interval->start - $midnight, 60 ), intdiv( $interval->end - $midnight, 60 ) );
		}
		return $out;
	}

	/**
	 * The grid's first and last minute: earliest work start and latest work end, padded to whole hours.
	 *
	 * @param array<array{0: int, 1: int}> $work     Work intervals in minutes, every stylist and day.
	 * @param array{0: int, 1: int}        $fallback When nobody works.
	 * @return array{0: int, 1: int}
	 */
	public static function range( array $work, array $fallback = array( 540, 1140 ) ): array {
		if ( array() === $work ) {
			return $fallback;
		}
		$open  = min( array_map( static fn( array $w ): int => $w[0], $work ) );
		$close = max( array_map( static fn( array $w ): int => $w[1], $work ) );
		return array( intdiv( $open, 60 ) * 60, min( 1440, (int) ceil( $close / 60 ) * 60 ) );
	}
}
