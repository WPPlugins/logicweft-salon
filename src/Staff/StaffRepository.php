<?php
/**
 * Staff profiles, hours and leave in the database.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Staff;

use DateTimeZone;
use RuntimeException;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Scheduling\HoursRow;
use LogicWeft\Salon\Scheduling\Interval;
use LogicWeft\Salon\Scheduling\LeaveRow;
use LogicWeft\Salon\Scheduling\StaffDay;
use LogicWeft\Salon\Scheduling\StaffDayBuilder;
use LogicWeft\Salon\Storage\SlotCacheStore;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; this class is their only reader and writer.

/**
 * The only code that reads and writes `logicweft_salon_staff`, `logicweft_salon_staff_hours` and `logicweft_salon_staff_leave`. Writes
 * that touch several rows run in one transaction, and their actions fire after the commit.
 */
final class StaffRepository {

	/**
	 * Location of new profiles until locations exist (Free has one; plan A5).
	 */
	public const DEFAULT_LOCATION = 1;

	/**
	 * Stored UTC datetime format.
	 */
	private const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Full table name.
	 *
	 * @param string $table Short name, e.g. "staff_hours".
	 */
	private static function table( string $table ): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )[ $table ];
	}

	/**
	 * Every profile, in sort order.
	 *
	 * @param bool $active_only Leave out inactive staff.
	 * @return list<StaffProfile>
	 */
	public function all( bool $active_only = false ): array {
		global $wpdb;
		$rows = $active_only
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY sort_order, display_name, id', self::table( 'staff' ), StaffProfile::ACTIVE ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY sort_order, display_name, id', self::table( 'staff' ) ), ARRAY_A );
		return array_map( array( self::class, 'profile' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * A profile by id.
	 *
	 * @param int $id Staff id.
	 */
	public function find( int $id ): ?StaffProfile {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'staff' ), $id ), ARRAY_A );
		return is_array( $row ) ? self::profile( $row ) : null;
	}

	/**
	 * A profile by WordPress user.
	 *
	 * @param int $user_id User id.
	 */
	public function find_by_user( int $user_id ): ?StaffProfile {
		global $wpdb;
		if ( $user_id < 1 ) {
			return null; // Staff without a login have no user (ADR-051).
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d', self::table( 'staff' ), $user_id ), ARRAY_A );
		return is_array( $row ) ? self::profile( $row ) : null;
	}

	/**
	 * Inserts or updates a profile (keyed by id, else by user) and returns it as stored.
	 *
	 * @param StaffProfile $profile Profile.
	 *
	 * @throws RuntimeException When the write fails.
	 */
	public function save( StaffProfile $profile ): StaffProfile {
		global $wpdb;
		$now      = gmdate( self::DATETIME );
		$existing = $profile->id > 0 ? $this->find( $profile->id ) : $this->find_by_user( $profile->user_id );
		$data     = array(
			'user_id'         => $profile->user_id > 0 ? $profile->user_id : null,
			'location_id'     => $profile->location_id,
			'display_name'    => $profile->display_name,
			'level'           => $profile->level,
			'bio'             => $profile->bio,
			'photo_id'        => $profile->photo_id,
			'skills_json'     => (string) wp_json_encode( array_map( static fn ( Skill $skill ): array => $skill->to_array(), $profile->skills ) ),
			'languages'       => $profile->languages,
			'online_bookable' => $profile->online_bookable ? 1 : 0,
			'show_on_website' => $profile->show_on_website ? 1 : 0,
			'status'          => $profile->status,
			'sort_order'      => $profile->sort_order,
			'lead_time'       => $profile->lead_time,
			'updated_at'      => $now,
		);
		if ( null === $existing ) {
			$data['created_at'] = $now;
			$ok                 = $wpdb->insert( self::table( 'staff' ), $data );
			$id                 = (int) $wpdb->insert_id;
		} else {
			$ok = $wpdb->update( self::table( 'staff' ), $data, array( 'id' => $existing->id ) );
			$id = $existing->id;
		}
		SlotCacheStore::bump();
		$saved = false === $ok ? null : $this->find( $id );
		if ( null === $saved ) {
			$error = new RuntimeException( 'The staff profile could not be saved.' );
			throw $error;
		}
		/**
		 * Fires after a staff profile is created or changed.
		 *
		 * @since 1.0.0
		 *
		 * @param StaffProfile $saved The profile as stored.
		 */
		do_action( 'logicweft_salon/staff/updated', $saved );
		return $saved;
	}

	/**
	 * A stylist's hours: weekly rows, plus date overrides from $from to $to ("Y-m-d", inclusive) when given.
	 *
	 * @param int         $staff_id Staff id.
	 * @param string|null $from     First override date.
	 * @param string|null $to       Last override date.
	 * @return list<HoursRow>
	 */
	public function hours( int $staff_id, ?string $from = null, ?string $to = null ): array {
		global $wpdb;
		$rows  = null !== $from && null !== $to
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE staff_id = %d AND ( weekday IS NOT NULL OR on_date BETWEEN %s AND %s ) ORDER BY on_date, weekday, start_time', self::table( 'staff_hours' ), $staff_id, $from, $to ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE staff_id = %d AND weekday IS NOT NULL ORDER BY weekday, start_time', self::table( 'staff_hours' ), $staff_id ), ARRAY_A );
		$hours = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$hours[] = self::hours_row( $row );
		}
		return $hours;
	}

	/**
	 * Replaces a stylist's weekly rows in one transaction.
	 *
	 * @param StaffProfile $staff Staff.
	 * @param HoursRow[]   $rows  Weekly rows (dated rows are refused).
	 *
	 * @throws RuntimeException On a dated row or a failed write; nothing is changed then.
	 */
	public function replace_weekly_hours( StaffProfile $staff, array $rows ): void {
		foreach ( $rows as $row ) {
			if ( null === $row->weekday ) {
				$error = new RuntimeException( 'Weekly hours take weekly rows only.' );
				throw $error;
			}
		}
		$this->replace_hours( $staff, $rows, null );
	}

	/**
	 * Replaces a stylist's override for one date in one transaction; no rows clears it, so the weekly rows apply.
	 *
	 * @param StaffProfile $staff Staff.
	 * @param string       $date  "Y-m-d".
	 * @param HoursRow[]   $rows  Rows dated $date.
	 *
	 * @throws RuntimeException On a row for another date or a failed write.
	 */
	public function replace_date_hours( StaffProfile $staff, string $date, array $rows ): void {
		foreach ( $rows as $row ) {
			if ( $row->on_date !== $date ) {
				$error = new RuntimeException( 'Every row must be dated the override date.' );
				throw $error;
			}
		}
		$this->replace_hours( $staff, $rows, $date );
	}

	/**
	 * Leave and blocked rows overlapping [$from, $to) (UTC seconds), with their ids and reasons.
	 *
	 * @param int      $staff_id Staff id.
	 * @param int|null $from     Range start, or null for all.
	 * @param int|null $to       Range end.
	 * @return list<array{id: int, row: LeaveRow, reason: string}>
	 */
	public function leave( int $staff_id, ?int $from = null, ?int $to = null ): array {
		global $wpdb;
		$rows  = null !== $from && null !== $to
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE staff_id = %d AND start_at < %s AND end_at > %s ORDER BY start_at', self::table( 'staff_leave' ), $staff_id, gmdate( self::DATETIME, $to ), gmdate( self::DATETIME, $from ) ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE staff_id = %d ORDER BY start_at', self::table( 'staff_leave' ), $staff_id ), ARRAY_A );
		$leave = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$leave[] = array(
				'id'     => (int) $row['id'],
				'row'    => self::leave_row( $row ),
				'reason' => (string) $row['reason'],
			);
		}
		return $leave;
	}

	/**
	 * Adds leave or blocked time and returns its id. Approved rows record the current user as approver.
	 *
	 * @param StaffProfile $staff  Staff.
	 * @param LeaveRow     $row    Row.
	 * @param string       $reason Reason.
	 *
	 * @throws RuntimeException When the write fails.
	 */
	public function add_leave( StaffProfile $staff, LeaveRow $row, string $reason = '' ): int {
		global $wpdb;
		$now  = gmdate( self::DATETIME );
		$user = get_current_user_id();
		$ok   = $wpdb->insert(
			self::table( 'staff_leave' ),
			array(
				'staff_id'    => $staff->id,
				'start_at'    => gmdate( self::DATETIME, $row->interval->start ),
				'end_at'      => gmdate( self::DATETIME, $row->interval->end ),
				'kind'        => $row->kind,
				'status'      => $row->status,
				'reason'      => $reason,
				'created_by'  => $user > 0 ? $user : null,
				'approved_by' => LeaveRow::APPROVED === $row->status && $user > 0 ? $user : null,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( false === $ok ) {
			$error = new RuntimeException( 'The leave could not be saved.' );
			throw $error;
		}
		$id = (int) $wpdb->insert_id;
		SlotCacheStore::bump();
		if ( LeaveRow::APPROVED === $row->status ) {
			self::approved( $id, $staff );
		}
		return $id;
	}

	/**
	 * Approves or rejects a leave request.
	 *
	 * @param StaffProfile $staff  Staff the row belongs to.
	 * @param int          $id     Leave id.
	 * @param string       $status `approved` or `rejected`.
	 * @return bool Whether a row of that stylist changed.
	 */
	public function set_leave_status( StaffProfile $staff, int $id, string $status ): bool {
		global $wpdb;
		if ( ! in_array( $status, array( LeaveRow::APPROVED, LeaveRow::REJECTED ), true ) ) {
			return false;
		}
		$user    = get_current_user_id();
		$changed = $wpdb->update(
			self::table( 'staff_leave' ),
			array(
				'status'      => $status,
				'approved_by' => $user > 0 ? $user : null,
				'updated_at'  => gmdate( self::DATETIME ),
			),
			array(
				'id'       => $id,
				'staff_id' => $staff->id,
			)
		);
		if ( ! is_int( $changed ) || $changed < 1 ) {
			return false;
		}
		SlotCacheStore::bump();
		if ( LeaveRow::APPROVED === $status ) {
			self::approved( $id, $staff );
		}
		return true;
	}

	/**
	 * Deletes a leave row.
	 *
	 * @param StaffProfile $staff Staff the row belongs to.
	 * @param int          $id    Leave id.
	 */
	public function delete_leave( StaffProfile $staff, int $id ): bool {
		global $wpdb;
		$deleted = $wpdb->delete(
			self::table( 'staff_leave' ),
			array(
				'id'       => $id,
				'staff_id' => $staff->id,
			)
		);
		SlotCacheStore::bump();
		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * The stylist's StaffDay for a location date, for the scheduling engine.
	 *
	 * @param StaffProfile $staff    Staff.
	 * @param string       $date     "Y-m-d" in location time.
	 * @param DateTimeZone $timezone Location time zone.
	 */
	public function staff_day( StaffProfile $staff, string $date, DateTimeZone $timezone ): StaffDay {
		$start = ( new \DateTimeImmutable( $date . ' 00:00:00', $timezone ) )->getTimestamp();
		$end   = ( new \DateTimeImmutable( $date . ' 00:00:00', $timezone ) )->modify( '+1 day' )->getTimestamp();
		return StaffDayBuilder::build(
			$date,
			$timezone,
			$this->hours( $staff->id, $date, $date ),
			array_map( static fn ( array $leave ): LeaveRow => $leave['row'], $this->leave( $staff->id, $start, $end ) )
		);
	}

	/**
	 * Deletes the weekly rows (no date) or one date's rows and inserts $rows, in one transaction.
	 *
	 * @param StaffProfile $staff Staff.
	 * @param HoursRow[]   $rows  New rows.
	 * @param string|null  $date  Override date, or null for the weekly rows.
	 *
	 * @throws RuntimeException When a write fails; the transaction is rolled back.
	 */
	private function replace_hours( StaffProfile $staff, array $rows, ?string $date ): void {
		global $wpdb;
		$table = self::table( 'staff_hours' );
		$now   = gmdate( self::DATETIME );
		$wpdb->query( 'START TRANSACTION' );
		$deleted = null === $date
			? $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE staff_id = %d AND weekday IS NOT NULL', $table, $staff->id ) )
			: $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE staff_id = %d AND on_date = %s', $table, $staff->id, $date ) );
		$ok      = false !== $deleted;
		foreach ( $rows as $row ) {
			$ok = $ok && false !== $wpdb->insert(
				$table,
				array(
					'staff_id'    => $staff->id,
					'location_id' => $staff->location_id,
					'weekday'     => $row->weekday,
					'on_date'     => $row->on_date,
					'kind'        => $row->kind,
					'start_time'  => HoursRow::clock( $row->start ) . ':00',
					'end_time'    => 1440 === $row->end ? '00:00:00' : HoursRow::clock( $row->end ) . ':00',
					'created_at'  => $now,
					'updated_at'  => $now,
				)
			);
		}
		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			$error = new RuntimeException( 'The hours could not be saved.' );
			throw $error;
		}
		$wpdb->query( 'COMMIT' );
		SlotCacheStore::bump();
		/**
		 * Fires after a stylist's hours change (after the commit); slot caches for them are stale.
		 *
		 * @since 1.0.0
		 *
		 * @param StaffProfile $staff The stylist.
		 */
		do_action( 'logicweft_salon/staff/hours_updated', $staff );
	}

	/**
	 * Fires the leave-approved action.
	 *
	 * @param int          $id    Leave id.
	 * @param StaffProfile $staff Staff.
	 */
	private static function approved( int $id, StaffProfile $staff ): void {
		/**
		 * Fires after leave or blocked time is approved (spec "Notifications": staff leave approved).
		 *
		 * @since 1.0.0
		 *
		 * @param int          $id    Leave id.
		 * @param StaffProfile $staff The stylist.
		 */
		do_action( 'logicweft_salon/staff/leave_approved', $id, $staff );
	}

	/**
	 * A logicweft_salon_staff_hours row as an HoursRow.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function hours_row( array $row ): HoursRow {
		return new HoursRow(
			(string) $row['kind'],
			(string) $row['start_time'],
			'00:00:00' === $row['end_time'] ? '24:00' : (string) $row['end_time'],
			null === $row['weekday'] ? null : (int) $row['weekday'],
			null === $row['on_date'] ? null : (string) $row['on_date']
		);
	}

	/**
	 * A logicweft_salon_staff_leave row as a LeaveRow.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function leave_row( array $row ): LeaveRow {
		return new LeaveRow( new Interval( self::time( (string) $row['start_at'] ), self::time( (string) $row['end_at'] ) ), (string) $row['kind'], (string) $row['status'] );
	}

	/**
	 * A stored UTC datetime as Unix seconds.
	 *
	 * @param string $datetime "Y-m-d H:i:s" UTC.
	 */
	private static function time( string $datetime ): int {
		return (int) strtotime( $datetime . ' UTC' );
	}

	/**
	 * A row as a profile.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function profile( array $row ): StaffProfile {
		$decoded = json_decode( (string) ( $row['skills_json'] ?? '' ), true );
		$skills  = array_values( array_filter( array_map( array( Skill::class, 'from_array' ), is_array( $decoded ) ? $decoded : array() ) ) );
		return new StaffProfile(
			(int) $row['id'],
			(int) $row['user_id'],
			(int) $row['location_id'],
			(string) $row['display_name'],
			(string) $row['level'],
			(string) ( $row['bio'] ?? '' ),
			null === $row['photo_id'] ? null : (int) $row['photo_id'],
			$skills,
			(string) ( $row['languages'] ?? '' ),
			'1' === (string) $row['online_bookable'],
			! isset( $row['show_on_website'] ) || '1' === (string) $row['show_on_website'],
			(string) $row['status'],
			(int) $row['sort_order'],
			isset( $row['lead_time'] ) ? (int) $row['lead_time'] : null
		);
	}

	/**
	 * Deletes a profile with its hours and leave (the demo's removal); the WordPress user is the caller's.
	 *
	 * @param int $id Staff id.
	 * @return bool Whether the profile existed and was deleted.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$wpdb->delete( self::table( 'staff_hours' ), array( 'staff_id' => $id ) );
		$wpdb->delete( self::table( 'staff_leave' ), array( 'staff_id' => $id ) );
		return 1 === $wpdb->delete( self::table( 'staff' ), array( 'id' => $id ) );
	}
}
