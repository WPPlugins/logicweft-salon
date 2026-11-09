<?php
/**
 * Waitlist entries in the database.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Waitlist;

use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Booking\SlotFinder;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Scheduling\Interval;
use LogicWeft\Salon\Scheduling\WaitlistEntry;
use RuntimeException;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; this class is its only reader and writer.

/**
 * ADR-074 §1. Reads and writes `logicweft_salon_waitlist`: a client waiting for a day, with their basket (as the
 * widget sends it) and the window they can come in, and the offer an add-on made them. Free shows nothing for it;
 * an add-on (Pro) joins clients, offers freed times and expires offers through this class, and matches entries with
 * the engine's WaitlistMatcher over `entries()`. Status changes are conditional updates, so two jobs act once.
 */
final class WaitlistRepository {

	public const WAITING   = 'waiting';
	public const OFFERED   = 'offered';
	public const BOOKED    = 'booked';
	public const EXPIRED   = 'expired';
	public const CANCELLED = 'cancelled';

	public const STATUSES = array( self::WAITING, self::OFFERED, self::BOOKED, self::EXPIRED, self::CANCELLED );

	private const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Full table name.
	 */
	private static function table(): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )['waitlist'];
	}

	/**
	 * Adds a waiting entry and returns its id.
	 *
	 * @param int                                                          $location_id Location.
	 * @param int                                                          $client_id   Client card.
	 * @param array<int, array{service: int, variant: int, addons: int[]}> $basket      Lines in basket order.
	 * @param string                                                       $date        Wanted date, "Y-m-d" in location time.
	 * @param string|null                                                  $from        Window start "H:i", or null for opening.
	 * @param string|null                                                  $until       Window end "H:i", or null for closing.
	 * @param int|null                                                     $staff_id    Stylist who must do it, or null.
	 * @throws RuntimeException When the basket or a time is not valid, or the write fails.
	 */
	public function add( int $location_id, int $client_id, array $basket, string $date, ?string $from = null, ?string $until = null, ?int $staff_id = null ): int {
		global $wpdb;
		$lines = self::basket( $basket );
		if ( array() === $lines || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! self::time_ok( $from ) || ! self::time_ok( $until ) ) {
			$error = new RuntimeException( 'The waitlist entry is not valid.' );
			throw $error;
		}
		$now = gmdate( self::DATETIME );
		$ok  = $wpdb->insert(
			self::table(),
			array(
				'location_id'  => $location_id,
				'client_id'    => $client_id,
				'product_id'   => $lines[0]['service'],
				'staff_id'     => null === $staff_id || $staff_id <= 0 ? null : $staff_id,
				'wanted_date'  => $date,
				'window_start' => null === $from ? null : $from . ':00',
				'window_end'   => null === $until ? null : $until . ':00',
				'basket'       => (string) wp_json_encode( $lines ),
				'status'       => self::WAITING,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		if ( false === $ok ) {
			$error = new RuntimeException( 'The waitlist entry could not be saved.' );
			throw $error;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * An entry by id, or null.
	 *
	 * @param int $id Id.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * A day's entries in a status, in the order the clients joined.
	 *
	 * @param int    $location_id Location.
	 * @param string $date        "Y-m-d".
	 * @param string $status      Status.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_day( int $location_id, string $date, string $status = self::WAITING ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE location_id = %d AND wanted_date = %s AND status = %s ORDER BY created_at, id', self::table(), $location_id, $date, $status ), ARRAY_A );
		return array_map( array( self::class, 'row' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * A day's waiting entries as the matcher takes them: each basket's specs and eligible staff as the slot search
	 * sees them, and the client's window in location time. Entries whose basket can no longer be booked online are
	 * left out.
	 *
	 * @param int        $location_id Location.
	 * @param string     $date        "Y-m-d".
	 * @param SlotFinder $finder      Specs for the baskets.
	 * @return WaitlistEntry[]
	 */
	public function entries( int $location_id, string $date, SlotFinder $finder = new SlotFinder() ): array {
		$location = LocationRepository::find( $location_id ) ?? LocationRepository::primary();
		$zone     = $location->zone( wp_timezone() );
		$entries  = array();
		foreach ( $this->for_day( $location_id, $date ) as $row ) {
			$specs = $finder->specs_for( $row['basket'] );
			if ( null === $specs ) {
				continue;
			}
			$from      = new DateTimeImmutable( $date . ' ' . ( $row['window_start'] ?? '00:00' ), $zone );
			$until     = null === $row['window_end'] ? ( new DateTimeImmutable( $date . ' 00:00', $zone ) )->modify( '+1 day' ) : new DateTimeImmutable( $date . ' ' . $row['window_end'], $zone );
			$entries[] = new WaitlistEntry(
				(int) $row['id'],
				$specs[0],
				$specs[1],
				new Interval( $from->getTimestamp(), max( $from->getTimestamp() + 1, $until->getTimestamp() ) ),
				(int) strtotime( (string) $row['created_at'] . ' UTC' ),
				$row['staff_id']
			);
		}
		return $entries;
	}

	/**
	 * Records an offer on a waiting entry: the start offered and when the offer ends. False when another job
	 * offered or changed it first.
	 *
	 * @param int $id      Entry.
	 * @param int $start   Start offered, UTC seconds.
	 * @param int $expires When the offer ends, UTC seconds.
	 */
	public function offer( int $id, int $start, int $expires ): bool {
		global $wpdb;
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, offered_start = %s, offer_expires_at = %s, offers = offers + 1, updated_at = %s WHERE id = %d AND status = %s',
				self::table(),
				self::OFFERED,
				gmdate( self::DATETIME, $start ),
				gmdate( self::DATETIME, $expires ),
				gmdate( self::DATETIME ),
				$id,
				self::WAITING
			)
		);
		return 1 === $changed;
	}

	/**
	 * Moves an entry from one status to another (booked, expired, cancelled, or back to waiting after an offer ran
	 * out); an offer's time is cleared unless it is booked. False when the stored status was not `$from`.
	 *
	 * @param int    $id   Entry.
	 * @param string $from Status it must have.
	 * @param string $to   New status.
	 * @param int    $appointment_id Appointment booked from the offer, for `booked`.
	 */
	public function move( int $id, string $from, string $to, int $appointment_id = 0 ): bool {
		global $wpdb;
		if ( ! in_array( $from, self::STATUSES, true ) || ! in_array( $to, self::STATUSES, true ) ) {
			return false;
		}
		if ( self::BOOKED === $to ) {
			$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, offered_appointment_id = %d, updated_at = %s WHERE id = %d AND status = %s', self::table(), $to, $appointment_id, gmdate( self::DATETIME ), $id, $from ) );
			return 1 === $changed;
		}
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, offered_start = NULL, offer_expires_at = NULL, updated_at = %s WHERE id = %d AND status = %s', self::table(), $to, gmdate( self::DATETIME ), $id, $from ) );
		return 1 === $changed;
	}

	/**
	 * Expires a location's waiting and offered entries for days before a date; returns how many.
	 *
	 * @param int    $location_id Location.
	 * @param string $before      "Y-m-d": entries wanted before it expire.
	 */
	public function expire_before( int $location_id, string $before ): int {
		global $wpdb;
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, offered_start = NULL, offer_expires_at = NULL, updated_at = %s WHERE location_id = %d AND wanted_date < %s AND status IN (%s, %s)',
				self::table(),
				self::EXPIRED,
				gmdate( self::DATETIME ),
				$location_id,
				$before,
				self::WAITING,
				self::OFFERED
			)
		);
	}

	/**
	 * Deletes an entry.
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->delete( self::table(), array( 'id' => $id ) );
	}

	/**
	 * Basket lines kept to their shape: a service id, a variant id and add-on ids, at most ten lines.
	 *
	 * @param array<mixed> $basket Lines.
	 * @return array<int, array{service: int, variant: int, addons: int[]}>
	 */
	private static function basket( array $basket ): array {
		$lines = array();
		foreach ( array_slice( $basket, 0, 10 ) as $line ) {
			$service = is_array( $line ) ? (int) ( $line['service'] ?? 0 ) : 0;
			if ( $service > 0 ) {
				$lines[] = array(
					'service' => $service,
					'variant' => max( 0, (int) ( $line['variant'] ?? 0 ) ),
					'addons'  => array_values( array_filter( array_map( 'intval', (array) ( $line['addons'] ?? array() ) ), static fn( int $id ): bool => $id > 0 ) ),
				);
			}
		}
		return $lines;
	}

	/**
	 * Whether a window time is null or "H:i".
	 *
	 * @param string|null $time Time.
	 */
	private static function time_ok( ?string $time ): bool {
		return null === $time || 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time );
	}

	/**
	 * A row with its basket decoded and its types set.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array{id: int, location_id: int, client_id: int, basket: array<int, array{service: int, variant: int, addons: int[]}>, staff_id: int|null, wanted_date: string, window_start: string|null, window_end: string|null, status: string, offered_start: int|null, offer_expires_at: int|null, offers: int, offered_appointment_id: int|null, created_at: string}
	 */
	private static function row( array $row ): array {
		// Our own column; basket() rebuilds every line from integers, so nothing else in the JSON is kept.
		$basket = is_string( $row['basket'] ?? null ) ? json_decode( $row['basket'], true ) : null;
		$lines  = self::basket( is_array( $basket ) ? $basket : array() );
		if ( array() === $lines && (int) $row['product_id'] > 0 ) {
			// Schema 1–5 entries held one service.
			$lines = array(
				array(
					'service' => (int) $row['product_id'],
					'variant' => 0,
					'addons'  => array(),
				),
			);
		}
		$time = static fn( mixed $value ): ?int => is_string( $value ) && '' !== $value ? (int) strtotime( $value . ' UTC' ) : null;
		$hm   = static fn( mixed $value ): ?string => is_string( $value ) && '' !== $value ? substr( $value, 0, 5 ) : null;
		return array(
			'id'                     => (int) $row['id'],
			'location_id'            => (int) $row['location_id'],
			'client_id'              => (int) $row['client_id'],
			'basket'                 => $lines,
			'staff_id'               => null === $row['staff_id'] ? null : (int) $row['staff_id'],
			'wanted_date'            => (string) $row['wanted_date'],
			'window_start'           => $hm( $row['window_start'] ),
			'window_end'             => $hm( $row['window_end'] ),
			'status'                 => (string) $row['status'],
			'offered_start'          => $time( $row['offered_start'] ?? null ),
			'offer_expires_at'       => $time( $row['offer_expires_at'] ?? null ),
			'offers'                 => (int) ( $row['offers'] ?? 0 ),
			'offered_appointment_id' => null === ( $row['offered_appointment_id'] ?? null ) ? null : (int) $row['offered_appointment_id'],
			'created_at'             => (string) $row['created_at'],
		);
	}
}
