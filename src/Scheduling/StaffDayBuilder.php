<?php
/**
 * Builds a StaffDay from stored hours and leave.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Turns a stylist's rows for one location-date into the UTC intervals StaffDay takes (ADR-003, ADR-004). Rows dated
 * that day replace its weekly rows; a day with dated breaks only keeps no working hours (ADR-008). Pure PHP.
 */
final class StaffDayBuilder {

	/**
	 * The stylist's day.
	 *
	 * @param string          $date     Location date, "Y-m-d".
	 * @param DateTimeZone    $timezone Location time zone.
	 * @param array<HoursRow> $hours   Weekly rows and date overrides (any dates; others are ignored).
	 * @param array<LeaveRow> $leave   Leave and blocked rows (any range; unapproved are ignored).
	 *
	 * @throws InvalidArgumentException On a bad date.
	 */
	public static function build( string $date, DateTimeZone $timezone, array $hours, array $leave = array() ): StaffDay {
		if ( ! HoursRow::is_date( $date ) ) {
			$error = new InvalidArgumentException( 'Date must be Y-m-d.' );
			throw $error;
		}
		$midnight = new DateTimeImmutable( $date . ' 00:00:00', $timezone );
		$weekday  = (int) $midnight->format( 'N' );

		$dated = array_values( array_filter( $hours, static fn ( HoursRow $row ): bool => $row->on_date === $date ) );
		$rows  = array() !== $dated
			? $dated
			: array_values( array_filter( $hours, static fn ( HoursRow $row ): bool => $row->weekday === $weekday ) );

		$work   = array();
		$breaks = array();
		foreach ( $rows as $row ) {
			$interval = new Interval( self::at( $midnight, $row->start ), self::at( $midnight, $row->end ) );
			if ( HoursRow::WORK === $row->kind ) {
				$work[] = $interval;
			} else {
				$breaks[] = $interval;
			}
		}

		$working = new IntervalSet( ...$work );
		$whole   = new Interval( $midnight->getTimestamp(), self::at( $midnight, 1440 ) );
		$day     = new IntervalSet( $whole );
		$away    = array();
		$blocked = array();
		foreach ( $leave as $row ) {
			if ( LeaveRow::APPROVED !== $row->status || ! $row->interval->overlaps( $whole ) ) {
				continue;
			}
			if ( LeaveRow::BLOCKED === $row->kind ) {
				$blocked[] = $row->interval;
			} else {
				$away[] = $row->interval;
			}
		}

		return new StaffDay(
			$working,
			new IntervalSet( ...$breaks ),
			( new IntervalSet( ...$away ) )->intersect( $day ),
			( new IntervalSet( ...$blocked ) )->intersect( $day )
		);
	}

	/**
	 * The UTC instant of a wall-clock minute on that date; DST gaps and repeats follow PHP's rules.
	 *
	 * @param DateTimeImmutable $midnight Location midnight.
	 * @param int               $minutes  Minutes after midnight, up to 1440.
	 */
	private static function at( DateTimeImmutable $midnight, int $minutes ): int {
		if ( 1440 === $minutes ) {
			return $midnight->modify( '+1 day' )->getTimestamp();
		}
		return $midnight->setTime( intdiv( $minutes, 60 ), $minutes % 60 )->getTimestamp();
	}
}
