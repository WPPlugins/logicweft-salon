<?php
/**
 * A location's weekly opening hours, closures and holidays (ADR-007).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Immutable. Times and dates are in location time; openings() turns one local date into UTC intervals, so a
 * DST change moves the instants and not the wall-clock hours. Pure PHP: no WordPress calls.
 *
 * Array shape (stored in `logicweft_salon_locations.hours_json`):
 * `weekly`   weekday (0 = Sunday … 6 = Saturday) => list of `{start, end}` as "HH:MM", same-day, ascending, not overlapping;
 * `closures` list of `{from, to, label}`, local dates "Y-m-d", whole days, inclusive;
 * `holidays` list of `{date, label, yearly}`; a yearly holiday closes that month and day every year.
 */
final class BusinessHours {

	private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

	public const MAX_RANGES_PER_DAY = 4;

	/**
	 * Creates it; use from_array() for untrusted data.
	 *
	 * @param array<int, list<array{start: string, end: string}>>    $weekly   Weekday => ranges.
	 * @param list<array{from: string, to: string, label: string}>   $closures Closures.
	 * @param list<array{date: string, label: string, yearly: bool}> $holidays Holidays.
	 */
	private function __construct(
		public readonly array $weekly,
		public readonly array $closures,
		public readonly array $holidays
	) {}

	/**
	 * Validates and normalizes the stored or submitted shape.
	 *
	 * @param array<array-key, mixed> $data Shape described on the class.
	 * @throws InvalidArgumentException On a malformed time, date or range.
	 */
	public static function from_array( array $data ): self {
		$weekly = array();
		$source = is_array( $data['weekly'] ?? null ) ? $data['weekly'] : array();
		for ( $day = 0; $day <= 6; $day++ ) {
			$ranges = is_array( $source[ $day ] ?? null ) ? array_values( $source[ $day ] ) : array();
			if ( count( $ranges ) > self::MAX_RANGES_PER_DAY ) {
				$error = new InvalidArgumentException( 'Too many opening ranges in one day.' );
				throw $error;
			}
			$clean = array();
			foreach ( $ranges as $range ) {
				$start = self::time( is_array( $range ) ? ( $range['start'] ?? null ) : null );
				$end   = self::time( is_array( $range ) ? ( $range['end'] ?? null ) : null );
				if ( $end <= $start ) {
					$error = new InvalidArgumentException( 'An opening range must end after it starts.' );
					throw $error;
				}
				$clean[] = array(
					'start' => $start,
					'end'   => $end,
				);
			}
			usort( $clean, static fn( array $a, array $b ): int => strcmp( $a['start'], $b['start'] ) );
			for ( $i = 1, $n = count( $clean ); $i < $n; $i++ ) {
				if ( $clean[ $i ]['start'] < $clean[ $i - 1 ]['end'] ) {
					$error = new InvalidArgumentException( 'Opening ranges in one day overlap.' );
					throw $error;
				}
			}
			$weekly[ $day ] = $clean;
		}

		$closures = array();
		foreach ( is_array( $data['closures'] ?? null ) ? $data['closures'] : array() as $closure ) {
			$closure = is_array( $closure ) ? $closure : array();
			$from    = self::date( $closure['from'] ?? null );
			$to      = self::date( $closure['to'] ?? $from );
			if ( $to < $from ) {
				$error = new InvalidArgumentException( 'A closure must end on or after its first day.' );
				throw $error;
			}
			$closures[] = array(
				'from'  => $from,
				'to'    => $to,
				'label' => is_string( $closure['label'] ?? null ) ? $closure['label'] : '',
			);
		}
		usort( $closures, static fn( array $a, array $b ): int => strcmp( $a['from'], $b['from'] ) );

		$holidays = array();
		foreach ( is_array( $data['holidays'] ?? null ) ? $data['holidays'] : array() as $holiday ) {
			$holiday    = is_array( $holiday ) ? $holiday : array();
			$holidays[] = array(
				'date'   => self::date( $holiday['date'] ?? null ),
				'label'  => is_string( $holiday['label'] ?? null ) ? $holiday['label'] : '',
				'yearly' => true === ( $holiday['yearly'] ?? false ),
			);
		}
		usort( $holidays, static fn( array $a, array $b ): int => strcmp( $a['date'], $b['date'] ) );

		return new self( $weekly, $closures, $holidays );
	}

	/**
	 * The stored shape.
	 *
	 * @return array{weekly: array<int, list<array{start: string, end: string}>>, closures: list<array{from: string, to: string, label: string}>, holidays: list<array{date: string, label: string, yearly: bool}>}
	 */
	public function to_array(): array {
		return array(
			'weekly'   => $this->weekly,
			'closures' => $this->closures,
			'holidays' => $this->holidays,
		);
	}

	/**
	 * Whether a closure or holiday shuts the whole local date.
	 *
	 * @param string $date Local date, "Y-m-d".
	 * @throws InvalidArgumentException On a malformed date.
	 */
	public function is_closed_on( string $date ): bool {
		$date = self::date( $date );
		foreach ( $this->closures as $closure ) {
			if ( $closure['from'] <= $date && $date <= $closure['to'] ) {
				return true;
			}
		}
		foreach ( $this->holidays as $holiday ) {
			if ( $holiday['date'] === $date || ( $holiday['yearly'] && substr( $holiday['date'], 5 ) === substr( $date, 5 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The opening intervals of one local date, in UTC.
	 *
	 * @param string       $date Local date, "Y-m-d".
	 * @param DateTimeZone $zone The location's time zone.
	 * @return list<Interval>
	 * @throws InvalidArgumentException On a malformed date.
	 */
	public function openings( string $date, DateTimeZone $zone ): array {
		if ( $this->is_closed_on( $date ) ) {
			return array();
		}
		$weekday   = (int) ( new DateTimeImmutable( $date, $zone ) )->format( 'w' );
		$intervals = array();
		foreach ( $this->weekly[ $weekday ] ?? array() as $range ) {
			$start = ( new DateTimeImmutable( "{$date} {$range['start']}", $zone ) )->getTimestamp();
			$end   = ( new DateTimeImmutable( "{$date} {$range['end']}", $zone ) )->getTimestamp();
			if ( $end > $start ) {
				$intervals[] = new Interval( $start, $end );
			}
		}
		return $intervals;
	}

	/**
	 * A valid "HH:MM".
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException When it is not one.
	 */
	private static function time( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::TIME, $value ) ) {
			$error = new InvalidArgumentException( 'A time must be HH:MM.' );
			throw $error;
		}
		return $value;
	}

	/**
	 * A valid calendar date "Y-m-d".
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException When it is not one.
	 */
	private static function date( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			$error = new InvalidArgumentException( 'A date must be Y-m-d.' );
			throw $error;
		}
		return $value;
	}
}
