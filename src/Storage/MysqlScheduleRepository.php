<?php
/**
 * The scheduling engine's storage on the logicweft_salon_* tables (plan 1.14, ADR-021).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Storage;

use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Operator\BusyControls;
use LogicWeft\Salon\Scheduling\Interval;
use LogicWeft\Salon\Scheduling\IntervalSet;
use LogicWeft\Salon\Scheduling\ScheduleRepository;
use LogicWeft\Salon\Scheduling\StaffDayBuilder;
use LogicWeft\Salon\Staff\StaffRepository;

/**
 * Set-based reads: one query each for hours, leave and bookings, whatever the number of staff.
 */
final class MysqlScheduleRepository implements ScheduleRepository {

	/**
	 * Statuses that no longer hold staff or resource time (ADR-019).
	 */
	public const RELEASED = array( StatusMachine::CANCELLED, StatusMachine::NO_SHOW, StatusMachine::RESCHEDULED );

	/**
	 * Unit ids are resource id × UNITS + unit index (ADR-021).
	 */
	public const UNITS = 1000;

	private const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Locations read in this request, by id.
	 *
	 * @var array<int, Location>
	 */
	private array $locations = array();

	/**
	 * A table's full name.
	 *
	 * @param string $table Short name.
	 */
	private static function table( string $table ): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )[ $table ];
	}

	/**
	 * The location's zone, else the site's.
	 *
	 * @param int $location_id Location.
	 */
	public function timezone( int $location_id ): DateTimeZone {
		return $this->location( $location_id )->zone( wp_timezone() );
	}

	/**
	 * Free time per staff member on one location date.
	 *
	 * @param int    $location_id Location.
	 * @param string $date        "Y-m-d" in location time.
	 * @param int[]  $staff_ids   Staff to read.
	 * @return array<int, IntervalSet>
	 */
	public function free_staff_time( int $location_id, string $date, array $staff_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $staff_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$location = $this->location( $location_id );
		$zone     = $location->zone( wp_timezone() );
		$open     = new IntervalSet( ...$location->hours->openings( $date, $zone ) );
		if ( $open->is_empty() ) {
			return array();
		}
		$midnight = new DateTimeImmutable( $date . ' 00:00:00', $zone );
		$from     = $midnight->getTimestamp();
		$to       = $midnight->modify( '+1 day' )->getTimestamp();
		$in       = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// Free has one location (ADR-019), so hours are not filtered by location here.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables, cached by plan 1.12; $in is only %d placeholders, passed in one array.
		$hours = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE staff_id IN ( {$in} ) AND ( weekday IS NOT NULL OR on_date = %s ) ORDER BY start_time, id",
				array_merge( array( self::table( 'staff_hours' ) ), $ids, array( $date ) )
			),
			ARRAY_A
		);
		$leave = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE staff_id IN ( {$in} ) AND start_at < %s AND end_at > %s ORDER BY start_at, id",
				array_merge( array( self::table( 'staff_leave' ) ), $ids, array( gmdate( self::DATETIME, $to ), gmdate( self::DATETIME, $from ) ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		$by_staff = array();
		foreach ( is_array( $hours ) ? $hours : array() as $row ) {
			$by_staff[ (int) $row['staff_id'] ]['hours'][] = StaffRepository::hours_row( $row );
		}
		foreach ( is_array( $leave ) ? $leave : array() as $row ) {
			$by_staff[ (int) $row['staff_id'] ]['leave'][] = StaffRepository::leave_row( $row );
		}
		$busy = $this->busy( $location->id, 'staff_id', $ids, $from, $to );

		$free = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $by_staff[ $id ]['hours'] ) ) {
				continue;
			}
			$set = StaffDayBuilder::build( $date, $zone, $by_staff[ $id ]['hours'], $by_staff[ $id ]['leave'] ?? array() )->free()->intersect( $open );
			if ( isset( $busy[ $id ] ) ) {
				$set = $set->subtract( new IntervalSet( ...$busy[ $id ] ) );
			}
			$late = BusyControls::late_window( $id, $date );
			if ( null !== $late ) {
				$set = $set->subtract( new IntervalSet( new Interval( $late[0], $late[1] ) ) ); // Run-late blocks [T, T+X) (ADR-004, ADR-026).
			}
			if ( ! $set->is_empty() ) {
				$free[ $id ] = $set;
			}
		}
		return $free;
	}

	/**
	 * Free time per resource unit of one type on one location date.
	 *
	 * @param int    $location_id Location.
	 * @param string $date        "Y-m-d" in location time.
	 * @param string $type        Resource type.
	 * @return array<int, IntervalSet>
	 */
	public function free_resource_units( int $location_id, string $date, string $type ): array {
		global $wpdb;
		$location = $this->location( $location_id );
		$zone     = $location->zone( wp_timezone() );
		$open     = new IntervalSet( ...$location->hours->openings( $date, $zone ) );
		if ( $open->is_empty() ) {
			return array();
		}
		$rows     = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, cached by plan 1.12.
			$wpdb->prepare( 'SELECT id, capacity FROM %i WHERE location_id = %d AND type = %s AND status = %s ORDER BY id', self::table( 'resources' ), $location->id, $type, 'active' ),
			ARRAY_A
		);
		$capacity = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$capacity[ (int) $row['id'] ] = max( 1, min( self::UNITS, (int) $row['capacity'] ) );
		}
		if ( array() === $capacity ) {
			return array();
		}
		$midnight = new DateTimeImmutable( $date . ' 00:00:00', $zone );
		$busy     = $this->busy( $location->id, 'resource_id', array_keys( $capacity ), $midnight->getTimestamp(), $midnight->modify( '+1 day' )->getTimestamp() );

		$units = array();
		foreach ( $capacity as $id => $count ) {
			$sets = array_fill( 0, $count, $open );
			$held = $busy[ $id ] ?? array();
			usort( $held, static fn( Interval $a, Interval $b ): int => $a->start <=> $b->start );
			// Each booking takes the first unit still free for all of it; an overbooked one takes unit 0.
			foreach ( $held as $interval ) {
				$unit = 0;
				foreach ( $sets as $k => $set ) {
					if ( $set->contains( $interval ) ) {
						$unit = $k;
						break;
					}
				}
				$sets[ $unit ] = $sets[ $unit ]->subtract( new IntervalSet( $interval ) );
			}
			foreach ( $sets as $k => $set ) {
				if ( ! $set->is_empty() ) {
					$units[ $id * self::UNITS + $k ] = $set;
				}
			}
		}
		return $units;
	}

	/**
	 * Booked time, buffers included, per staff member or resource, from live bookings near a range.
	 * Items carry their own staff/resource; an appointment without items counts as one item.
	 *
	 * @param int    $location_id Location.
	 * @param string $column      "staff_id" or "resource_id".
	 * @param int[]  $ids         Staff or resource ids.
	 * @param int    $from        Range start.
	 * @param int    $to          Range end.
	 * @return array<int, Interval[]>
	 */
	private function busy( int $location_id, string $column, array $ids, int $from, int $to ): array {
		global $wpdb;
		$staff     = 'resource_id' === $column ? array( 0 ) : $ids;
		$resources = 'resource_id' === $column ? $ids : array( 0 );
		$in_staff  = implode( ', ', array_fill( 0, count( $staff ), '%d' ) );
		$in_res    = implode( ', ', array_fill( 0, count( $resources ), '%d' ) );
		// A one-day margin finds bookings whose buffers (a day at most in practice) reach into the range.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables, cached by plan 1.12; $in_staff and $in_res are only %d placeholders, passed in one array.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE( i.staff_id, a.staff_id ) AS staff, COALESCE( i.resource_id, a.resource_id ) AS resource, COALESCE( i.start_at, a.start_at ) AS start_at, COALESCE( i.end_at, a.end_at ) AS end_at, COALESCE( i.buffer_before, 0 ) AS buffer_before, COALESCE( i.buffer_after, 0 ) AS buffer_after
				FROM %i a LEFT JOIN %i i ON i.appointment_id = a.id
				WHERE a.location_id = %d AND a.status NOT IN ( %s, %s, %s )
				AND COALESCE( i.start_at, a.start_at ) < %s AND COALESCE( i.end_at, a.end_at ) > %s
				AND ( COALESCE( i.staff_id, a.staff_id ) IN ( {$in_staff} ) OR COALESCE( i.resource_id, a.resource_id ) IN ( {$in_res} ) )",
				array_merge(
					array( self::table( 'appointments' ), self::table( 'appointment_items' ), $location_id ),
					self::RELEASED,
					array( gmdate( self::DATETIME, $to + DAY_IN_SECONDS ), gmdate( self::DATETIME, $from - DAY_IN_SECONDS ) ),
					$staff,
					$resources
				)
			),
			ARRAY_A
		);
		// phpcs:enable
		$busy = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$start = (int) strtotime( $row['start_at'] . ' UTC' ) - (int) $row['buffer_before'] * MINUTE_IN_SECONDS;
			$end   = (int) strtotime( $row['end_at'] . ' UTC' ) + (int) $row['buffer_after'] * MINUTE_IN_SECONDS;
			if ( $end > $start && $end > $from && $start < $to ) {
				$owner = (int) ( 'resource_id' === $column ? $row['resource'] : $row['staff'] );
				if ( in_array( $owner, $ids, true ) ) {
					$busy[ $owner ][] = new Interval( $start, $end );
				}
			}
		}
		return $busy;
	}

	/**
	 * A location, else the primary one, read once per request.
	 *
	 * @param int $location_id Location.
	 */
	private function location( int $location_id ): Location {
		if ( ! isset( $this->locations[ $location_id ] ) ) {
			$this->locations[ $location_id ] = LocationRepository::find( $location_id ) ?? LocationRepository::primary();
		}
		return $this->locations[ $location_id ];
	}
}
