<?php
/**
 * The client's signed link to manage a booking (plan B6, ADR-028).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Settings\PaymentSettings;
use WC_Order;

/**
 * A manage link is the booking page with `#logicweft-salon-manage=<order>.<token>`; the token is an HMAC of the order id
 * and the order key, so it lasts across reschedules and needs no account.
 */
final class ManageLink {

	/**
	 * Order meta: the page the client booked on.
	 */
	public const META_PAGE = '_logicweft_salon_booking_page';

	/**
	 * Order meta: the basket as booked (JSON), for a reschedule's slot search.
	 */
	public const META_BASKET = '_logicweft_salon_basket';

	/**
	 * URL fragment key the widget looks for.
	 */
	public const FRAGMENT = 'logicweft-salon-manage';

	/**
	 * Statuses a client may still change.
	 */
	private const CHANGEABLE = array( StatusMachine::REQUESTED, StatusMachine::CONFIRMED, StatusMachine::REMINDED );

	/**
	 * The order's token.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function token( WC_Order $order ): string {
		return substr( hash_hmac( 'sha256', 'logicweft-salon-manage|' . $order->get_id() . '|' . $order->get_order_key(), wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * The booking order the token belongs to, or null.
	 *
	 * @param int    $order_id Order id.
	 * @param string $token    Token from the link.
	 */
	public static function order( int $order_id, string $token ): ?WC_Order {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order || Booker::CREATED_VIA !== $order->get_created_via() || '' === $token ) {
			return null;
		}
		return hash_equals( self::token( $order ), $token ) ? $order : null;
	}

	/**
	 * The manage link of an order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function url( WC_Order $order ): string {
		$page = (string) $order->get_meta( self::META_PAGE );
		$page = '' !== $page ? $page : ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) );
		$page = (string) strtok( $page, '#' );
		return $page . '#' . self::FRAGMENT . '=' . $order->get_id() . '.' . self::token( $order );
	}

	/**
	 * The order's live appointment: the newest row that was not rescheduled away.
	 *
	 * @param int                        $order_id     Order id.
	 * @param AppointmentRepository|null $appointments Appointments.
	 */
	public static function appointment( int $order_id, ?AppointmentRepository $appointments = null ): ?Appointment {
		$rows = ( $appointments ?? new AppointmentRepository() )->for_order( $order_id );
		$live = array_values( array_filter( $rows, static fn( Appointment $a ): bool => StatusMachine::RESCHEDULED !== $a->status ) );
		$last = array_pop( $live );
		return $last ?? array_pop( $rows );
	}

	/**
	 * The last instant (UTC seconds) the client may cancel or reschedule online.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	public static function deadline( Appointment $appointment ): int {
		return $appointment->start_at->getTimestamp() - PaymentSettings::cancel_window() * HOUR_IN_SECONDS;
	}

	/**
	 * Whether the client may still cancel or reschedule online: an open status and before the window closes.
	 *
	 * @param Appointment $appointment Appointment.
	 * @param int|null    $now         Current instant, for tests.
	 */
	public static function can_change( Appointment $appointment, ?int $now = null ): bool {
		return in_array( $appointment->status, self::CHANGEABLE, true ) && ( $now ?? time() ) < self::deadline( $appointment );
	}

	/**
	 * The stored basket, or the appointment's service lines when the booking predates B6.
	 *
	 * @param WC_Order    $order       Order.
	 * @param Appointment $appointment Appointment.
	 * @return array<int, array{service: int, variant: int, addons: int[]}>
	 */
	public static function basket( WC_Order $order, Appointment $appointment ): array {
		$stored = json_decode( (string) $order->get_meta( self::META_BASKET ), true );
		$basket = array();
		foreach ( is_array( $stored ) ? $stored : array() as $line ) {
			if ( is_array( $line ) && isset( $line['service'] ) && is_numeric( $line['service'] ) ) {
				$basket[] = array(
					'service' => (int) $line['service'],
					'variant' => (int) ( $line['variant'] ?? 0 ),
					'addons'  => array_values( array_map( 'intval', is_array( $line['addons'] ?? null ) ? $line['addons'] : array() ) ),
				);
			}
		}
		if ( array() !== $basket ) {
			return $basket;
		}
		foreach ( $appointment->items as $item ) {
			$basket[] = array(
				'service' => $item->product_id,
				'variant' => (int) $item->variation_id,
				'addons'  => array(),
			);
		}
		return $basket;
	}
}
