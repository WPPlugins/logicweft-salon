<?php
/**
 * A client's visits, last visit and spend.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use WC_Order;
use WC_Order_Refund;

/**
 * ADR-075 §2. A visit is an order with a paid appointment: when the first of its appointments is paid, the client
 * gets one more visit, the visit's start as their last visit if later, and the order's total less refunds as
 * spend. The order remembers it was counted (order meta, through WC_Order), so a group's or a reopened ticket's
 * second payment counts nothing. A refund on a counted order takes its amount off. Sums are done by the database
 * in DECIMAL, never in floats. Sites upgrading to schema 7 fill the figures once in Action Scheduler batches.
 */
final class ClientStats {

	public const META     = '_logicweft_salon_visit_client';
	public const BACKFILL = 'logicweft_salon_client_stats_backfill';
	public const GROUP    = 'logicweft-salon-clients';
	private const BATCH   = 50;

	/**
	 * Hooks the payment, the refund and the backfill job.
	 */
	public static function register(): void {
		add_action( 'logicweft_salon/appointment/paid', array( self::class, 'paid' ) );
		add_action( 'woocommerce_order_refunded', array( self::class, 'refunded' ), 10, 2 );
		add_action( self::BACKFILL, array( self::class, 'backfill_job' ) );
	}

	/**
	 * An appointment was paid: counts its order once.
	 *
	 * @param mixed $appointment The appointment.
	 */
	public static function paid( $appointment ): void {
		if ( ! $appointment instanceof Appointment || null === $appointment->client_id ) {
			return;
		}
		$order = wc_get_order( $appointment->order_id );
		if ( $order instanceof WC_Order ) {
			self::count( $appointment->client_id, $order, $appointment->start_at->getTimestamp() );
		}
	}

	/**
	 * Counts an order for a client unless it was counted.
	 *
	 * @param int      $client_id Client.
	 * @param WC_Order $order     Order.
	 * @param int      $start     The visit's start.
	 */
	private static function count( int $client_id, WC_Order $order, int $start ): bool {
		if ( '' !== (string) $order->get_meta( self::META ) ) {
			return false;
		}
		$order->update_meta_data( self::META, (string) $client_id );
		$order->save();
		$clients = new ClientRepository();
		$clients->count_visit( $client_id, $start, (string) $order->get_total() );
		$refunded = (string) $order->get_total_refunded();
		if ( '' !== $refunded && '0' !== $refunded ) {
			$clients->take_off_spend( $client_id, $refunded );
		}
		return true;
	}

	/**
	 * A refund on a counted order comes off the client's spend.
	 *
	 * @param mixed $order_id  Order.
	 * @param mixed $refund_id Refund.
	 */
	public static function refunded( $order_id, $refund_id = 0 ): void {
		$order  = wc_get_order( (int) $order_id );
		$refund = wc_get_order( (int) $refund_id );
		if ( ! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund ) {
			return;
		}
		if ( '' === (string) $order->get_meta( self::META ) ) {
			return;
		}
		// The appointments say whose visit it is now (a merge moves them; the meta only marks the order counted).
		foreach ( ( new AppointmentRepository() )->for_order( $order->get_id() ) as $appointment ) {
			if ( null !== $appointment->client_id ) {
				( new ClientRepository() )->take_off_spend( $appointment->client_id, (string) $refund->get_amount() );
				return;
			}
		}
	}

	/**
	 * Queues the one-time fill of every client's figures (the upgrade to schema 7).
	 */
	public static function schedule_backfill(): void {
		// The upgrade runs as the plugin loads, before Action Scheduler is ready to take actions.
		if ( ! did_action( 'action_scheduler_init' ) ) {
			add_action( 'action_scheduler_init', array( self::class, 'schedule_backfill' ) );
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_next_scheduled_action' ) && false === as_next_scheduled_action( self::BACKFILL, null, self::GROUP ) ) {
			as_enqueue_async_action( self::BACKFILL, array( 0 ), self::GROUP );
		}
	}

	/**
	 * The backfill job: one batch of clients after an id, then the next batch.
	 *
	 * @param mixed $after_id Last client id done.
	 */
	public static function backfill_job( $after_id = 0 ): void {
		$last = self::backfill( (int) $after_id );
		if ( null !== $last && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::BACKFILL, array( $last ), self::GROUP );
		}
	}

	/**
	 * Fills the figures of the clients after an id; the last id done, or null when none were left.
	 *
	 * @param int $after_id Last client id done.
	 * @param int $batch    Clients per batch.
	 */
	public static function backfill( int $after_id, int $batch = self::BATCH ): ?int {
		$ids = ( new ClientQuery() )->ids_after( $after_id, $batch );
		if ( array() === $ids ) {
			return null;
		}
		$clients      = new ClientRepository();
		$appointments = new AppointmentRepository();
		foreach ( $ids as $id ) {
			$clients->set_stats( $id, 0, null, '0' );
			foreach ( $appointments->paid_visits( $id ) as $order_id => $start ) {
				$order = wc_get_order( $order_id );
				if ( $order instanceof WC_Order ) {
					$order->delete_meta_data( self::META );
					self::count( $id, $order, $start );
				}
			}
		}
		return $ids[ count( $ids ) - 1 ];
	}
}
