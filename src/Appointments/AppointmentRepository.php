<?php
/**
 * Appointments in the database, linked to WooCommerce orders.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use LogicWeft\Salon\DayClose\DayLock;
use LogicWeft\Salon\Install\Schema;
use Throwable;
use WC_Order;
use WC_Product;
use LogicWeft\Salon\Storage\SlotCacheStore;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; this class is their only reader and writer.

/**
 * The only code that reads and writes `logicweft_salon_appointments` and `logicweft_salon_appointment_items`. The order and the rows
 * are written in one transaction; `logicweft_salon/appointment/<status>` fires after the commit (ADR-010).
 */
final class AppointmentRepository {

	/**
	 * Stored UTC datetime format.
	 */
	private const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Full table name.
	 *
	 * @param string $table Short name.
	 */
	private static function table( string $table ): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )[ $table ];
	}

	/**
	 * Saves a new order with one line item per service and its appointment rows, in one transaction.
	 *
	 * @param WC_Order     $order Unsaved or saved order (billing details already set); line items are added here.
	 * @param Appointment  $draft Appointment fields (id, order_id and item ids are ignored); its status must be
	 *                            `requested` or `confirmed`.
	 * @param WC_Product[] $extras Products added after the services in the same transaction (a service's add-ons).
	 * @throws Throwable RuntimeException when a product is missing or a write fails (nothing is kept);
	 *                   InvalidTransition when the initial status is not requested or confirmed; DayLocked when
	 *                   the day is closed.
	 */
	public function create( WC_Order $order, Appointment $draft, array $extras = array() ): Appointment {
		global $wpdb;
		if ( ! in_array( $draft->status, array( StatusMachine::REQUESTED, StatusMachine::CONFIRMED ), true ) ) {
			$error = new InvalidTransition( sprintf( 'A new appointment cannot start as "%s".', $draft->status ) );
			throw $error;
		}
		DayLock::assert_open( $draft->location_id, $draft->start_at );
		$now = gmdate( self::DATETIME );
		$wpdb->query( 'START TRANSACTION' );
		try {
			$item_ids = array();
			foreach ( $draft->items as $item ) {
				$product = wc_get_product( $item->variation_id ?? $item->product_id );
				if ( ! $product instanceof WC_Product ) {
					$error = new RuntimeException( 'A service on the appointment no longer exists.' );
					throw $error;
				}
				$item_ids[] = (int) $order->add_product( $product, 1 );
			}
			foreach ( $extras as $extra ) {
				$order->add_product( $extra, 1 );
			}
			$order->calculate_totals();
			$order_id = (int) $order->save();
			$ok       = $order_id > 0 && false !== $wpdb->insert(
				self::table( 'appointments' ),
				array(
					'order_id'       => $order_id,
					'location_id'    => $draft->location_id,
					'client_id'      => $draft->client_id,
					'staff_id'       => $draft->staff_id,
					'resource_id'    => $draft->resource_id,
					'series_id'      => $draft->series_id,
					'start_at'       => self::column( $draft->start_at ),
					'end_at'         => self::column( $draft->end_at ),
					'status'         => $draft->status,
					'source'         => $draft->source,
					'client_notes'   => $draft->client_notes,
					'internal_notes' => $draft->internal_notes,
					'created_at'     => $now,
					'updated_at'     => $now,
				)
			);
			$id       = (int) $wpdb->insert_id;
			foreach ( array_values( $draft->items ) as $i => $item ) {
				$ok = $ok && false !== $wpdb->insert(
					self::table( 'appointment_items' ),
					array(
						'appointment_id' => $id,
						'order_item_id'  => $item_ids[ $i ],
						'product_id'     => $item->product_id,
						'variation_id'   => $item->variation_id,
						'staff_id'       => $item->staff_id,
						'resource_id'    => $item->resource_id,
						'start_at'       => self::column( $item->start_at ),
						'end_at'         => self::column( $item->end_at ),
						'buffer_before'  => $item->buffer_before,
						'buffer_after'   => $item->buffer_after,
						'created_at'     => $now,
						'updated_at'     => $now,
					)
				);
			}
			if ( ! $ok ) {
				$error = new RuntimeException( 'The appointment could not be saved.' );
				throw $error;
			}
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			// The object cache still holds what the rollback undid (CLAUDE.md).
			wp_cache_flush();
			throw $e;
		}
		$wpdb->query( 'COMMIT' );
		SlotCacheStore::bump();
		$appointment = $this->find( $id );
		if ( null === $appointment ) {
			$error = new RuntimeException( 'The appointment could not be read back.' );
			throw $error;
		}
		self::fire( $appointment, '', array() );
		return $appointment;
	}

	/**
	 * Takes the site-wide booking lock (a MySQL named lock), waiting up to `$timeout` seconds, so a slot check and
	 * the write that follows it cannot interleave with another booking's (ADR-022).
	 *
	 * @param int $timeout Seconds to wait.
	 */
	public function lock( int $timeout = 10 ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::table( 'appointments' ), $timeout ) );
	}

	/**
	 * Releases the booking lock.
	 */
	public function unlock(): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::table( 'appointments' ) ) );
	}

	/**
	 * An appointment by id, with its items.
	 *
	 * @param int $id Appointment id.
	 */
	public function find( int $id ): ?Appointment {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'appointments' ), $id ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * The appointments of an order (a rescheduled order has more than one).
	 *
	 * @param int $order_id Order id.
	 * @return Appointment[]
	 */
	public function for_order( int $order_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', self::table( 'appointments' ), $order_id ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * A client's appointments, newest first (the client card's visit history).
	 *
	 * @param int $client_id Client id.
	 * @param int $limit     Most rows.
	 * @return Appointment[]
	 */
	public function for_client( int $client_id, int $limit = 50 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %d ORDER BY start_at DESC, id DESC LIMIT %d', self::table( 'appointments' ), $client_id, $limit ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * How many of a client's appointments have one of the statuses, and the first one's start (UTC), for the card header.
	 *
	 * @param int      $client_id Client id.
	 * @param string[] $statuses  Statuses that count.
	 * @return array{count: int, first: string|null}
	 */
	public function client_summary( int $client_id, array $statuses ): array {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT status, MIN(start_at) AS first, COUNT(*) AS visits FROM %i WHERE client_id = %d GROUP BY status', self::table( 'appointments' ), $client_id ), ARRAY_A );
		$count = 0;
		$first = null;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( in_array( (string) $row['status'], $statuses, true ) ) {
				$count += (int) $row['visits'];
				$first  = null === $first || (string) $row['first'] < $first ? (string) $row['first'] : $first;
			}
		}
		return array(
			'count' => $count,
			'first' => $first,
		);
	}

	/**
	 * The orders a client has appointments on, newest first (plan B7: bookings made as a guest before the account).
	 *
	 * @param int $client_id Client id.
	 * @return int[]
	 */
	public function order_ids_for_client( int $client_id ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT order_id FROM %i WHERE client_id = %d AND order_id > 0 ORDER BY order_id DESC', self::table( 'appointments' ), $client_id ) );
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * A location's appointments starting in a UTC range, by start time.
	 *
	 * @param int               $location_id Location.
	 * @param DateTimeImmutable $from        Range start (inclusive).
	 * @param DateTimeImmutable $to          Range end (exclusive).
	 * @return Appointment[]
	 */
	public function starting_between( int $location_id, DateTimeImmutable $from, DateTimeImmutable $to ): array {
		global $wpdb;
		$utc  = new DateTimeZone( 'UTC' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE location_id = %d AND start_at >= %s AND start_at < %s ORDER BY start_at, id',
				self::table( 'appointments' ),
				$location_id,
				$from->setTimezone( $utc )->format( self::DATETIME ),
				$to->setTimezone( $utc )->format( self::DATETIME )
			),
			ARRAY_A
		);
		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * How many of a location's appointments from a source were created in a UTC range.
	 *
	 * @param int               $location_id Location.
	 * @param string            $source      Appointment source.
	 * @param DateTimeImmutable $from        Range start (inclusive).
	 * @param DateTimeImmutable $to          Range end (exclusive).
	 */
	public function count_created( int $location_id, string $source, DateTimeImmutable $from, DateTimeImmutable $to ): int {
		global $wpdb;
		$utc = new DateTimeZone( 'UTC' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE location_id = %d AND source = %s AND created_at >= %s AND created_at < %s',
				self::table( 'appointments' ),
				$location_id,
				$source,
				$from->setTimezone( $utc )->format( self::DATETIME ),
				$to->setTimezone( $utc )->format( self::DATETIME )
			)
		);
	}

	/**
	 * Moves an appointment to a new status through the machine, notes it on the order, and fires
	 * `logicweft_salon/appointment/<status>` after the commit.
	 *
	 * @param Appointment          $appointment Appointment as last read.
	 * @param string               $to          Next status.
	 * @param array<string, mixed> $context     Passed to the action; `by` (client or salon) for a cancellation.
	 * @throws InvalidTransition When the machine does not allow the move.
	 * @throws StaleStatus       When the stored status is no longer $appointment->status.
	 * @throws RuntimeException  When the write fails.
	 * @throws DayLocked         When the appointment's day is closed.
	 */
	public function transition( Appointment $appointment, string $to, array $context = array() ): Appointment {
		global $wpdb;
		StatusMachine::assert( $appointment->status, $to );
		DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		if ( StatusMachine::CANCELLED === $to ) {
			$context['by'] = StatusMachine::BY_CLIENT === ( $context['by'] ?? null ) ? StatusMachine::BY_CLIENT : StatusMachine::BY_SALON;
		}
		$wpdb->query( 'START TRANSACTION' );
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status = %s',
				self::table( 'appointments' ),
				$to,
				gmdate( self::DATETIME ),
				$appointment->id,
				$appointment->status
			)
		);
		if ( 1 !== $changed ) {
			$wpdb->query( 'ROLLBACK' );
			$error = false === $changed
				? new RuntimeException( 'The appointment status could not be saved.' )
				: new StaleStatus( 'The appointment was changed on another device. Reload and try again.' );
			throw $error;
		}
		$order = wc_get_order( $appointment->order_id );
		if ( $order instanceof WC_Order ) {
			$order->add_order_note( self::note( $appointment->status, $to, $context ) );
		}
		$wpdb->query( 'COMMIT' );
		SlotCacheStore::bump();
		$moved = $this->find( $appointment->id );
		if ( null === $moved ) {
			$error = new RuntimeException( 'The appointment could not be read back.' );
			throw $error;
		}
		self::fire( $moved, $appointment->status, $context );
		return $moved;
	}

	/**
	 * Reopens a paid appointment: back to finished, so its ticket can change and be paid again (ADR-067). It is not a
	 * transition of the status machine (nothing else may go back), and it fires only
	 * `logicweft_salon/appointment/reopened`, never `finished`, so what ran when it finished does not run twice.
	 *
	 * @param Appointment $appointment Appointment as last read, paid.
	 * @param string      $reason      Why, for the order note.
	 * @throws InvalidTransition When it is not paid.
	 * @throws StaleStatus When the stored status changed.
	 * @throws RuntimeException When the write fails.
	 * @throws \LogicWeft\Salon\Appointments\DayLocked When its day is closed.
	 */
	public function reopen( Appointment $appointment, string $reason ): Appointment {
		global $wpdb;
		if ( StatusMachine::PAID !== $appointment->status ) {
			$error = new InvalidTransition( sprintf( 'Only a paid appointment can be reopened, not "%s".', $appointment->status ) );
			throw $error;
		}
		DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status = %s',
				self::table( 'appointments' ),
				StatusMachine::FINISHED,
				gmdate( self::DATETIME ),
				$appointment->id,
				StatusMachine::PAID
			)
		);
		if ( 1 !== $changed ) {
			$error = false === $changed
				? new RuntimeException( 'The appointment status could not be saved.' )
				: new StaleStatus( 'The appointment was changed on another device. Reload and try again.' );
			throw $error;
		}
		SlotCacheStore::bump();
		$moved = $this->find( $appointment->id );
		if ( null === $moved ) {
			$error = new RuntimeException( 'The appointment could not be read back.' );
			throw $error;
		}
		/**
		 * Fires after a paid appointment was reopened at the counter (back to finished, its order pending payment
		 * again). `logicweft_salon/appointment/finished` does not fire again.
		 *
		 * @since 1.4.0
		 *
		 * @param Appointment          $appointment The appointment, finished again.
		 * @param string               $from        Always `paid`.
		 * @param array<string, mixed> $context     `reason`.
		 */
		do_action( 'logicweft_salon/appointment/reopened', $moved, StatusMachine::PAID, array( 'reason' => $reason ) );
		return $moved;
	}

	/**
	 * Reschedules: the old row becomes `rescheduled` and a new row on the same order takes the new start and
	 * stylist with the old status, its items shifted by the same offset, in one transaction (ADR-010, ADR-020).
	 * `logicweft_salon/appointment/rescheduled` fires for the old row (context `to`), then the new row's status action
	 * with from '' and context `rescheduled_from`.
	 *
	 * @param Appointment       $appointment Appointment as last read.
	 * @param DateTimeImmutable $start       New start.
	 * @param int|null          $staff_id    New stylist.
	 * @throws Throwable InvalidTransition when the status cannot be rescheduled; StaleStatus when the stored status
	 *                   is no longer $appointment->status; RuntimeException when a write fails (nothing is kept);
	 *                   DayLocked when the old or the new day is closed.
	 */
	public function reschedule( Appointment $appointment, DateTimeImmutable $start, ?int $staff_id ): Appointment {
		global $wpdb;
		StatusMachine::assert( $appointment->status, StatusMachine::RESCHEDULED );
		DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		DayLock::assert_open( $appointment->location_id, $start );
		$utc    = new DateTimeZone( 'UTC' );
		$offset = $start->getTimestamp() - $appointment->start_at->getTimestamp();
		$now    = gmdate( self::DATETIME );
		$shift  = static fn( DateTimeImmutable $at ): string => $at->setTimezone( $utc )->modify( sprintf( '%+d seconds', $offset ) )->format( self::DATETIME );
		$wpdb->query( 'START TRANSACTION' );
		try {
			$changed = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status = %s',
					self::table( 'appointments' ),
					StatusMachine::RESCHEDULED,
					$now,
					$appointment->id,
					$appointment->status
				)
			);
			if ( 1 !== $changed ) {
				$error = false === $changed
					? new RuntimeException( 'The appointment could not be rescheduled.' )
					: new StaleStatus( 'The appointment was changed on another device. Reload and try again.' );
				throw $error;
			}
			$ok = false !== $wpdb->insert(
				self::table( 'appointments' ),
				array(
					'order_id'       => $appointment->order_id,
					'location_id'    => $appointment->location_id,
					'client_id'      => $appointment->client_id,
					'staff_id'       => $staff_id,
					'resource_id'    => $appointment->resource_id,
					'series_id'      => $appointment->series_id,
					'start_at'       => $shift( $appointment->start_at ),
					'end_at'         => $shift( $appointment->end_at ),
					'status'         => $appointment->status,
					'source'         => $appointment->source,
					'client_notes'   => $appointment->client_notes,
					'internal_notes' => $appointment->internal_notes,
					'created_at'     => $now,
					'updated_at'     => $now,
				)
			);
			$id = (int) $wpdb->insert_id;
			foreach ( $appointment->items as $item ) {
				$ok = $ok && false !== $wpdb->insert(
					self::table( 'appointment_items' ),
					array(
						'appointment_id' => $id,
						'order_item_id'  => $item->order_item_id,
						'product_id'     => $item->product_id,
						'variation_id'   => $item->variation_id,
						'staff_id'       => $item->staff_id === $appointment->staff_id ? $staff_id : $item->staff_id,
						'resource_id'    => $item->resource_id,
						'start_at'       => $shift( $item->start_at ),
						'end_at'         => $shift( $item->end_at ),
						'buffer_before'  => $item->buffer_before,
						'buffer_after'   => $item->buffer_after,
						'created_at'     => $now,
						'updated_at'     => $now,
					)
				);
			}
			if ( ! $ok ) {
				$error = new RuntimeException( 'The appointment could not be rescheduled.' );
				throw $error;
			}
			$order = wc_get_order( $appointment->order_id );
			if ( $order instanceof WC_Order ) {
				/* translators: %s: new appointment start, UTC. */
				$order->add_order_note( sprintf( __( 'Appointment rescheduled to %s (UTC).', 'logicweft-salon' ), $shift( $appointment->start_at ) ) );
			}
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			wp_cache_flush();
			throw $e;
		}
		$wpdb->query( 'COMMIT' );
		SlotCacheStore::bump();
		$old   = $this->find( $appointment->id );
		$moved = $this->find( $id );
		if ( null === $old || null === $moved ) {
			$error = new RuntimeException( 'The appointment could not be read back.' );
			throw $error;
		}
		self::fire( $old, $appointment->status, array( 'to' => $moved->id ) );
		self::fire( $moved, '', array( 'rescheduled_from' => $appointment->id ) );
		return $moved;
	}

	/**
	 * A stylist's active appointments overlapping a UTC range (the calendar's fit check).
	 *
	 * @param int               $staff_id Staff id.
	 * @param DateTimeImmutable $from     Range start.
	 * @param DateTimeImmutable $to       Range end.
	 * @return Appointment[]
	 */
	public function for_staff_between( int $staff_id, DateTimeImmutable $from, DateTimeImmutable $to ): array {
		global $wpdb;
		$utc  = new DateTimeZone( 'UTC' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE staff_id = %d AND start_at < %s AND end_at > %s AND status NOT IN (%s, %s, %s) ORDER BY start_at, id',
				self::table( 'appointments' ),
				$staff_id,
				$to->setTimezone( $utc )->format( self::DATETIME ),
				$from->setTimezone( $utc )->format( self::DATETIME ),
				StatusMachine::CANCELLED,
				StatusMachine::RESCHEDULED,
				StatusMachine::NO_SHOW
			),
			ARRAY_A
		);
		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Order note for a move; stored text, so in the site language.
	 *
	 * @param string               $from    Old status.
	 * @param string               $to      New status.
	 * @param array<string, mixed> $context Context.
	 */
	private static function note( string $from, string $to, array $context ): string {
		/* translators: 1: old appointment status, 2: new appointment status. */
		$note = sprintf( __( 'Appointment status changed from %1$s to %2$s.', 'logicweft-salon' ), $from, $to );
		if ( StatusMachine::CANCELLED === $to ) {
			$note .= ' ' . ( StatusMachine::BY_CLIENT === $context['by'] ? __( 'Cancelled by the client.', 'logicweft-salon' ) : __( 'Cancelled by the salon.', 'logicweft-salon' ) );
		}
		return $note;
	}

	/**
	 * Fires the action of the appointment's status.
	 *
	 * @param Appointment          $appointment Appointment in its new status.
	 * @param string               $from        Previous status, '' for a new appointment.
	 * @param array<string, mixed> $context     Context.
	 */
	private static function fire( Appointment $appointment, string $from, array $context ): void {
		/**
		 * Fires after an appointment enters a status (after the commit). The hook name ends in the status, e.g.
		 * `logicweft_salon/appointment/in_chair` (ADR-010).
		 *
		 * @since 1.0.0
		 *
		 * @param Appointment          $appointment Appointment in its new status.
		 * @param string               $from        Previous status, '' for a new appointment.
		 * @param array<string, mixed> $context     Context, e.g. `by` for a cancellation.
		 */
		do_action( 'logicweft_salon/appointment/' . $appointment->status, $appointment, $from, $context );
	}

	/**
	 * Builds an appointment from its row and items.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function hydrate( array $row ): Appointment {
		global $wpdb;
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE appointment_id = %d ORDER BY start_at, id', self::table( 'appointment_items' ), (int) $row['id'] ), ARRAY_A );
		return new Appointment(
			(int) $row['id'],
			(int) $row['order_id'],
			(int) $row['location_id'],
			self::utc( (string) $row['start_at'] ),
			self::utc( (string) $row['end_at'] ),
			(string) $row['status'],
			(string) $row['source'],
			self::id( $row['client_id'] ),
			self::id( $row['staff_id'] ),
			self::id( $row['resource_id'] ),
			self::id( $row['series_id'] ),
			(string) $row['client_notes'],
			(string) $row['internal_notes'],
			array_map(
				static fn( array $item ): AppointmentItem => new AppointmentItem(
					(int) $item['product_id'],
					self::utc( (string) $item['start_at'] ),
					self::utc( (string) $item['end_at'] ),
					self::id( $item['staff_id'] ),
					self::id( $item['variation_id'] ),
					self::id( $item['resource_id'] ),
					(int) $item['buffer_before'],
					(int) $item['buffer_after'],
					self::id( $item['order_item_id'] ),
					(int) $item['id']
				),
				is_array( $items ) ? array_values( $items ) : array()
			)
		);
	}

	/**
	 * Nullable id column.
	 *
	 * @param mixed $value Column value.
	 */
	private static function id( mixed $value ): ?int {
		return null === $value ? null : (int) $value;
	}

	/**
	 * Stored UTC datetime.
	 *
	 * @param string $value Column value.
	 */
	private static function utc( string $value ): DateTimeImmutable {
		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * An instant as a UTC column value, whatever zone it carries.
	 *
	 * @param DateTimeImmutable $at Instant.
	 */
	private static function column( DateTimeImmutable $at ): string {
		return $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DATETIME );
	}

	/**
	 * Deletes an order's appointment rows and items (the demo's removal; the order itself is the caller's).
	 *
	 * @param int $order_id Order id.
	 * @return int Appointment rows deleted.
	 */
	public function delete_for_order( int $order_id ): int {
		global $wpdb;
		foreach ( $this->for_order( $order_id ) as $appointment ) {
			$wpdb->delete( self::table( 'appointment_items' ), array( 'appointment_id' => $appointment->id ) );
		}
		return (int) $wpdb->delete( self::table( 'appointments' ), array( 'order_id' => $order_id ) );
	}
}
