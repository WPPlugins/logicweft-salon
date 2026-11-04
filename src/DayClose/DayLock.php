<?php
/**
 * Closed business days.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Appointments\DayLocked;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\BusinessDate;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\DayStart;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\WpdbDayStore;
use WP_Error;

/**
 * Which business day an instant belongs to at a location, and whether that day is closed (ADR-038). A salon's
 * business day runs midnight to midnight in the location's time zone.
 */
final class DayLock {

	/**
	 * Where a salon's business day starts.
	 */
	public const DAY_START = '00:00';

	/**
	 * The business-days store.
	 */
	public static function store(): WpdbDayStore {
		global $wpdb;
		return new WpdbDayStore( $wpdb, Schema::names( $wpdb->prefix )['business_days'] );
	}

	/**
	 * A location's day start, or null for an unknown location.
	 *
	 * @param int $location_id Location.
	 */
	public static function day_start( int $location_id ): ?DayStart {
		$location = LocationRepository::find( $location_id );
		return null === $location ? null : new DayStart( $location->zone( wp_timezone() ), self::DAY_START );
	}

	/**
	 * A location's time zone (the site's for an unknown location).
	 *
	 * @param int $location_id Location.
	 */
	public static function zone( int $location_id ): DateTimeZone {
		return self::day_start( $location_id )?->timezone ?? wp_timezone();
	}

	/**
	 * The business date of an instant at a location.
	 *
	 * @param int               $location_id Location.
	 * @param DateTimeImmutable $at          Instant.
	 */
	public static function business_date( int $location_id, DateTimeImmutable $at ): string {
		return BusinessDate::for_instant( $at, self::zone( $location_id ), self::DAY_START );
	}

	/**
	 * Start and end (UTC, end exclusive) of a business date at a location.
	 *
	 * @param int    $location_id   Location.
	 * @param string $business_date Y-m-d.
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
	 */
	public static function bounds( int $location_id, string $business_date ): array {
		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( $business_date . ' ' . self::DAY_START, self::zone( $location_id ) );
		return array( $start->setTimezone( $utc ), $start->modify( '+1 day' )->setTimezone( $utc ) );
	}

	/**
	 * Whether the day an instant belongs to is closed.
	 *
	 * @param int               $location_id Location.
	 * @param DateTimeImmutable $at          Instant.
	 */
	public static function is_closed( int $location_id, DateTimeImmutable $at ): bool {
		return WpdbDayStore::CLOSED === self::store()->state( $location_id, self::business_date( $location_id, $at ) );
	}

	/**
	 * The REST answer to a write on a closed day.
	 */
	public static function error(): WP_Error {
		return new WP_Error( 'logicweft_salon_day_closed', __( 'This day is closed. Its appointments and tickets can no longer be changed.', 'logicweft-salon' ), array( 'status' => 423 ) );
	}

	/**
	 * Refuses a write to a closed day.
	 *
	 * @param int               $location_id Location.
	 * @param DateTimeImmutable $at          The appointment's start.
	 * @throws DayLocked When that day is closed.
	 */
	public static function assert_open( int $location_id, DateTimeImmutable $at ): void {
		if ( self::is_closed( $location_id, $at ) ) {
			$error = new DayLocked( 'This day is closed; its appointments and tickets cannot be changed.' );
			throw $error;
		}
	}
}
