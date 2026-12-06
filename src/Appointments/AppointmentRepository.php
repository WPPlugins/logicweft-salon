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
use LogicWeft\Salon\Booking\Payment;
use LogicWeft\Salon\DayClose\DayLock;
use LogicWeft\Salon\Install\Schema;
use Throwable;
use WC_Order;
use WC_Product;
use LogicWeft\Salon\Storage\SlotCacheStore;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoFlag;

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
	 * Orders checked at a time by count_completed().
	 */
	private const COUNT_BATCH = 200;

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
		return $this->create_plan( new BookingPlan( array( $order ), array( new PlannedAppointment( 0, $draft, $extras ) ) ) )[0];
	}

	/**
	 * Saves every order and appointment of a booking plan in one transaction (ADR-070 §3): each order gets a line
	 * per service of its appointments and their extras, then its totals, then the appointment rows; appointments of
	 * one order share its first's group id when the plan is a group. Status hooks fire after the commit, in plan
	 * order. On any failure nothing is kept.
	 *
	 * @param BookingPlan $plan Plan; every status must be `requested` or `confirmed`.
	 * @return Appointment[] The appointments as saved, in plan order.
	 * @throws Throwable RuntimeException when a product is missing or a write fails; InvalidTransition when an
	 *                   initial status is not requested or confirmed; DayLocked when a day is closed.
	 */
	public function create_plan( BookingPlan $plan ): array {
		global $wpdb;
		foreach ( $plan->appointments as $planned ) {
			if ( ! in_array( $planned->draft->status, array( StatusMachine::REQUESTED, StatusMachine::CONFIRMED ), true ) ) {
				$error = new InvalidTransition( sprintf( 'A new appointment cannot start as "%s".', $planned->draft->status ) );
				throw $error;
			}
			DayLock::assert_open( $planned->draft->location_id, $planned->draft->start_at );
		}
		$now = gmdate( self::DATETIME );
		$ids = array();
		$wpdb->query( 'START TRANSACTION' );
		try {
			$lines = array();
			foreach ( $plan->orders as $key => $order ) {
				$mine = array_filter( $plan->appointments, static fn( PlannedAppointment $p ): bool => $p->order === $key );
				if ( array() === $mine ) {
					continue;
				}
				foreach ( $mine as $i => $planned ) {
					$lines[ $i ] = array();
					foreach ( $planned->draft->items as $item ) {
						$product = wc_get_product( $item->variation_id ?? $item->product_id );
						if ( ! $product instanceof WC_Product ) {
							$error = new RuntimeException( 'A service on the appointment no longer exists.' );
							throw $error;
						}
						$lines[ $i ][] = (int) $order->add_product( $product, 1 );
					}
					foreach ( $planned->extras as $extra ) {
						$order->add_product( $extra, 1 );
					}
				}
				$order->calculate_totals();
				$order_id = (int) $order->save();
				if ( $order_id <= 0 ) {
					$error = new RuntimeException( 'The order could not be saved.' );
					throw $error;
				}
				$lead = 0;
				foreach ( $mine as $i => $planned ) {
					$draft = $planned->draft;
					$group = null !== $draft->group_id ? $draft->group_id : ( $plan->group && $lead > 0 ? $lead : null );
					$ok    = false !== $wpdb->insert(
						self::table( 'appointments' ),
						array(
							'order_id'       => $order_id,
							'location_id'    => $draft->location_id,
							'client_id'      => $draft->client_id,
							'staff_id'       => $draft->staff_id,
							'resource_id'    => $draft->resource_id,
							'series_id'      => $draft->series_id,
							'group_id'       => $group,
							'kind'           => $draft->kind,
							'seats'          => max( 1, $draft->seats ),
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
					$id    = (int) $wpdb->insert_id;
					foreach ( array_values( $draft->items ) as $k => $item ) {
						$ok = $ok && $this->insert_item( $id, $item, $lines[ $i ][ $k ], AppointmentItem::LEAD, $item->staff_id, $item->start_at, $item->end_at, $now );
					}
					foreach ( $draft->assists as $assist ) {
						$ok = $ok && $this->insert_item( $id, $assist, self::lead_line( $draft->items, $lines[ $i ], $assist ), AppointmentItem::ASSIST, $assist->staff_id, $assist->start_at, $assist->end_at, $now );
					}
					if ( ! $ok || $id <= 0 ) {
						$error = new RuntimeException( 'The appointment could not be saved.' );
						throw $error;
					}
					if ( $plan->group && null === $draft->group_id && 0 === $lead && count( $mine ) > 1 ) {
						$lead = $id;
						if ( false === $wpdb->update( self::table( 'appointments' ), array( 'group_id' => $id ), array( 'id' => $id ) ) ) {
							$error = new RuntimeException( 'The group could not be saved.' );
							throw $error;
						}
					}
					$ids[ $i ] = $id;
				}
			}
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			// The object cache still holds what the rollback undid (CLAUDE.md).
			wp_cache_flush();
			throw $e;
		}
		$wpdb->query( 'COMMIT' );
		SlotCacheStore::bump();
		$saved = array();
		foreach ( array_keys( $plan->appointments ) as $i ) {
			$appointment = $this->find( $ids[ $i ] ?? 0 );
			if ( null === $appointment ) {
				$error = new RuntimeException( 'The appointment could not be read back.' );
				throw $error;
			}
			$saved[] = $appointment;
		}
		foreach ( $saved as $appointment ) {
			self::fire( $appointment, '', array() );
		}
		return $saved;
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
	 * A client's paid visits: order id => the latest start of its paid or closed appointments (UTC seconds), for
	 * the client's figures (ClientStats).
	 *
	 * @param int $client_id Client id.
	 * @return array<int, int>
	 */
	public function paid_visits( int $client_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT order_id, MAX(start_at) AS last FROM %i WHERE client_id = %d AND status IN (%s, %s) GROUP BY order_id', self::table( 'appointments' ), $client_id, StatusMachine::PAID, StatusMachine::CLOSED ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['order_id'] ] = (int) strtotime( (string) $row['last'] . ' UTC' );
		}
		return $out;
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
	 * How many appointments the salon has handled, for the review request (ADR-083 as amended by ADR-084): those
	 * marked `finished`, `paid` or `closed`, and those still `confirmed`, `reminded`, `arrived` or `in_chair` whose
	 * end time has passed, since many salons take the booking and never tap it through. A passed one counts only
	 * while its order went through: not cancelled, refunded, failed or a draft in WooCommerce, nor an online
	 * prepayment still waiting to be paid. Never a cancelled, missed (`no_show`), rescheduled or still `requested`
	 * appointment, nor one whose order is trashed or deleted, nor, given the demo flag, the demo's. Counts no further
	 * than `$cap`. Orders are read through wc_get_orders() a batch at a time, so HPOS and posts storage both work.
	 *
	 * @param int           $cap  Most to count.
	 * @param DemoFlag|null $demo The demo flag: orders that carry it are left out.
	 * @param int|null      $now  Current instant (UTC seconds), for tests.
	 */
	public function count_completed( int $cap, ?DemoFlag $demo = null, ?int $now = null ): int {
		global $wpdb;
		$count = 0;
		$after = 0;
		$ended = gmdate( self::DATETIME, $now ?? time() );
		while ( $count < $cap ) {
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT order_id, SUM( status IN (%s, %s, %s) ) AS done, SUM( status IN (%s, %s, %s, %s) AND end_at < %s ) AS ended FROM %i WHERE ( status IN (%s, %s, %s) OR ( status IN (%s, %s, %s, %s) AND end_at < %s ) ) AND order_id > %d GROUP BY order_id ORDER BY order_id LIMIT %d',
					StatusMachine::FINISHED,
					StatusMachine::PAID,
					StatusMachine::CLOSED,
					StatusMachine::CONFIRMED,
					StatusMachine::REMINDED,
					StatusMachine::ARRIVED,
					StatusMachine::IN_CHAIR,
					$ended,
					self::table( 'appointments' ),
					StatusMachine::FINISHED,
					StatusMachine::PAID,
					StatusMachine::CLOSED,
					StatusMachine::CONFIRMED,
					StatusMachine::REMINDED,
					StatusMachine::ARRIVED,
					StatusMachine::IN_CHAIR,
					$ended,
					$after,
					self::COUNT_BATCH
				),
				ARRAY_A
			);
			$batch = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$batch[ (int) $row['order_id'] ] = array( (int) $row['done'], (int) $row['ended'] );
			}
			if ( array() === $batch ) {
				break;
			}
			// The statuses WooCommerce lists leave out the trash; a deleted order is not found. The demo flag is order
			// meta, and the payment choice too: read through CRUD, the batch's orders loaded together.
			$orders = wc_get_orders(
				array(
					'type'    => 'shop_order',
					'include' => array_keys( $batch ),
					'status'  => array_keys( wc_get_order_statuses() ),
					'limit'   => -1,
					'return'  => 'objects',
				)
			);
			foreach ( is_array( $orders ) ? $orders : array() as $order ) {
				if ( ! $order instanceof WC_Order || ( null !== $demo && $demo->is_object( $order ) ) ) {
					continue;
				}
				[ $done, $passed ] = $batch[ $order->get_id() ] ?? array( 0, 0 );
				$count            += $done + ( self::went_through( $order ) ? $passed : 0 );
			}
			if ( count( $batch ) < self::COUNT_BATCH ) {
				break;
			}
			$after = (int) array_key_last( $batch );
		}
		return min( $count, max( 0, $cap ) );
	}

	/**
	 * Whether a booking's order went through, so an appointment on it that staff never tapped through can count
	 * once its time has passed: not cancelled, refunded, failed or a checkout draft in WooCommerce (nothing moves the
	 * appointment when an order changes there), and not an online prepayment that was never paid. A walk-in's or a
	 * pay-at-the-salon order waits as pending or on hold until checkout, and counts.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function went_through( WC_Order $order ): bool {
		if ( $order->has_status( array( 'cancelled', 'refunded', 'failed', 'checkout-draft' ) ) ) {
			return false;
		}
		return ! ( $order->has_status( 'pending' ) && Payment::ONLINE === $order->get_meta( Payment::META ) );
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
			$reason = StatusMachine::CANCELLED === $to && is_string( $context['reason'] ?? null ) ? trim( $context['reason'] ) : '';
			if ( '' !== $reason ) {
				// Kept per appointment, since a party's guests share the order (ADR-071).
				$order->update_meta_data( self::reason_key( $appointment->id ), $reason );
				$order->save();
			}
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
	 * @param int[]|null        $assists     New assisting stylists in their rows' order, or null to keep them.
	 * @param int|null          $resource_id New room for the items that hold one, or null to keep it.
	 * @throws Throwable InvalidTransition when the status cannot be rescheduled; StaleStatus when the stored status
	 *                   is no longer $appointment->status; RuntimeException when a write fails (nothing is kept);
	 *                   DayLocked when the old or the new day is closed.
	 */
	public function reschedule( Appointment $appointment, DateTimeImmutable $start, ?int $staff_id, ?array $assists = null, ?int $resource_id = null ): Appointment {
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
			$ok   = false !== $wpdb->insert(
				self::table( 'appointments' ),
				array(
					'order_id'       => $appointment->order_id,
					'location_id'    => $appointment->location_id,
					'client_id'      => $appointment->client_id,
					'staff_id'       => $staff_id,
					'resource_id'    => $appointment->resource_id,
					'series_id'      => $appointment->series_id,
					'group_id'       => $appointment->group_id,
					'kind'           => $appointment->kind,
					'seats'          => $appointment->seats,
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
			$id   = (int) $wpdb->insert_id;
			$room = static fn( AppointmentItem $item ): AppointmentItem => null === $resource_id || null === $item->resource_id ? $item : new AppointmentItem( $item->product_id, $item->start_at, $item->end_at, $item->staff_id, $item->variation_id, $resource_id, $item->buffer_before, $item->buffer_after, $item->order_item_id, $item->id, $item->role, $item->gap_start, $item->gap_end );
			foreach ( $appointment->items as $item ) {
				$ok = $ok && $this->insert_item( $id, $room( $item ), $item->order_item_id, AppointmentItem::LEAD, $item->staff_id === $appointment->staff_id ? $staff_id : $item->staff_id, $item->start_at->modify( sprintf( '%+d seconds', $offset ) ), $item->end_at->modify( sprintf( '%+d seconds', $offset ) ), $now );
			}
			foreach ( array_values( $appointment->assists ) as $k => $assist ) {
				$ok = $ok && $this->insert_item( $id, $room( $assist ), $assist->order_item_id, AppointmentItem::ASSIST, null === $assists ? $assist->staff_id : (int) ( $assists[ $k ] ?? $assist->staff_id ), $assist->start_at->modify( sprintf( '%+d seconds', $offset ) ), $assist->end_at->modify( sprintf( '%+d seconds', $offset ) ), $now );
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
	 * A stylist's active appointments overlapping a UTC range (the calendar's fit check, My day): those they lead and
	 * those they assist on (ADR-069).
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
				'SELECT a.* FROM %i a WHERE ( a.staff_id = %d OR EXISTS ( SELECT 1 FROM %i i WHERE i.appointment_id = a.id AND i.staff_id = %d ) ) AND a.start_at < %s AND a.end_at > %s AND a.status NOT IN (%s, %s, %s) ORDER BY a.start_at, a.id',
				self::table( 'appointments' ),
				$staff_id,
				self::table( 'appointment_items' ),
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
	 * How many live appointments hold a room or device during a UTC range, leaving one out (the one being moved).
	 *
	 * @param int               $resource_id Room or device.
	 * @param DateTimeImmutable $from        Range start.
	 * @param DateTimeImmutable $to          Range end.
	 * @param int               $ignore      Appointment id to leave out.
	 */
	public function holding_resource( int $resource_id, DateTimeImmutable $from, DateTimeImmutable $to, int $ignore = 0 ): int {
		global $wpdb;
		$utc = new DateTimeZone( 'UTC' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT( DISTINCT a.id ) FROM %i a JOIN %i i ON i.appointment_id = a.id WHERE i.resource_id = %d AND a.id <> %d AND i.start_at < %s AND i.end_at > %s AND a.status NOT IN (%s, %s, %s)',
				self::table( 'appointments' ),
				self::table( 'appointment_items' ),
				$resource_id,
				$ignore,
				$to->setTimezone( $utc )->format( self::DATETIME ),
				$from->setTimezone( $utc )->format( self::DATETIME ),
				StatusMachine::CANCELLED,
				StatusMachine::RESCHEDULED,
				StatusMachine::NO_SHOW
			)
		);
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
			if ( is_string( $context['reason'] ?? null ) && '' !== trim( $context['reason'] ) ) {
				/* translators: %s: why the salon declined or cancelled. */
				$note .= ' ' . sprintf( __( 'Reason: %s', 'logicweft-salon' ), trim( $context['reason'] ) );
			}
		}
		return $note;
	}

	/**
	 * The order meta key of an appointment's cancellation reason.
	 *
	 * @param int $appointment_id Appointment.
	 */
	public static function reason_key( int $appointment_id ): string {
		return '_logicweft_salon_cancel_reason_' . $appointment_id;
	}

	/**
	 * Why the salon declined or cancelled an appointment, or ''.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	public static function reason( Appointment $appointment ): string {
		$order = wc_get_order( $appointment->order_id );
		return $order instanceof WC_Order ? (string) $order->get_meta( self::reason_key( $appointment->id ) ) : '';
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
	 * Inserts one item row.
	 *
	 * @param int               $appointment_id Appointment.
	 * @param AppointmentItem   $item           Item (product, room, buffers, gap).
	 * @param int|null          $order_item_id  Its order line.
	 * @param string            $role           AppointmentItem::LEAD or ::ASSIST.
	 * @param int|null          $staff_id       Stylist.
	 * @param DateTimeImmutable $start          Start (UTC).
	 * @param DateTimeImmutable $end            End (UTC).
	 * @param string            $now            Row time.
	 */
	private function insert_item( int $appointment_id, AppointmentItem $item, ?int $order_item_id, string $role, ?int $staff_id, DateTimeImmutable $start, DateTimeImmutable $end, string $now ): bool {
		global $wpdb;
		return false !== $wpdb->insert(
			self::table( 'appointment_items' ),
			array(
				'appointment_id' => $appointment_id,
				'order_item_id'  => $order_item_id,
				'product_id'     => $item->product_id,
				'variation_id'   => $item->variation_id,
				'staff_id'       => $staff_id,
				'resource_id'    => $item->resource_id,
				'role'           => $role,
				'start_at'       => self::column( $start ),
				'end_at'         => self::column( $end ),
				'buffer_before'  => $item->buffer_before,
				'buffer_after'   => $item->buffer_after,
				'gap_start'      => $item->gap_start,
				'gap_end'        => $item->gap_end,
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
	}

	/**
	 * The order line of the lead item an assisting row belongs to: the lead row with the same service and start.
	 *
	 * @param AppointmentItem[] $items    Lead items, in the order their lines were added.
	 * @param int[]             $item_ids Their order line ids.
	 * @param AppointmentItem   $assist   The assisting row.
	 */
	private static function lead_line( array $items, array $item_ids, AppointmentItem $assist ): ?int {
		foreach ( array_values( $items ) as $i => $item ) {
			if ( $item->product_id === $assist->product_id && $item->start_at->getTimestamp() === $assist->start_at->getTimestamp() ) {
				return $item_ids[ $i ] ?? null;
			}
		}
		return null;
	}

	/**
	 * Builds an appointment from its row and items.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function hydrate( array $row ): Appointment {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE appointment_id = %d ORDER BY start_at, id', self::table( 'appointment_items' ), (int) $row['id'] ), ARRAY_A );
		$items = array_map(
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
				(int) $item['id'],
				self::role( $item['role'] ?? null ),
				(int) ( $item['gap_start'] ?? 0 ),
				(int) ( $item['gap_end'] ?? 0 )
			),
			is_array( $rows ) ? array_values( $rows ) : array()
		);
		$lead  = array_values( array_filter( $items, static fn( AppointmentItem $item ): bool => AppointmentItem::LEAD === $item->role ) );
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
			$lead,
			array_values( array_filter( $items, static fn( AppointmentItem $item ): bool => AppointmentItem::ASSIST === $item->role ) ),
			self::id( $row['group_id'] ?? null ),
			Appointment::KIND_CLASS === ( $row['kind'] ?? '' ) ? Appointment::KIND_CLASS : Appointment::KIND_APPOINTMENT,
			max( 1, (int) ( $row['seats'] ?? 1 ) )
		);
	}

	/**
	 * An item row's role: assisting, else lead.
	 *
	 * @param mixed $value Column value.
	 */
	private static function role( mixed $value ): string {
		return AppointmentItem::ASSIST === $value ? AppointmentItem::ASSIST : AppointmentItem::LEAD;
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
