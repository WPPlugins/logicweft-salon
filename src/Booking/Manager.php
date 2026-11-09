<?php
/**
 * The client's own cancel and reschedule (plan B6, ADR-028).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use DateTimeImmutable;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Settings\PaymentSettings;
use LogicWeft\Salon\Storage\MysqlScheduleRepository;
use WC_Order;

/**
 * Reads, cancels and reschedules the live appointment of a booking order, honouring the cancellation window.
 * Status changes go through AppointmentRepository (the status machine), so `logicweft_salon/appointment/<status>` fires.
 */
final class Manager {

	/**
	 * Creates the manager.
	 *
	 * @param SlotFinder            $slots        Slot search.
	 * @param AppointmentRepository $appointments Appointments.
	 * @param Booker                $booker       Summary builder.
	 */
	public function __construct(
		private readonly SlotFinder $slots = new SlotFinder(),
		private readonly AppointmentRepository $appointments = new AppointmentRepository(),
		private readonly Booker $booker = new Booker()
	) {
	}

	/**
	 * The live appointment, or a 404 refusal.
	 *
	 * @param WC_Order $order Order.
	 * @throws BookingRefused When the order has no appointment.
	 */
	public function appointment( WC_Order $order ): Appointment {
		$appointment = ManageLink::appointment( $order->get_id(), $this->appointments );
		if ( null === $appointment ) {
			$error = new BookingRefused( 'logicweft_salon_not_found', __( 'This booking could not be found.', 'logicweft-salon' ), 404 );
			throw $error;
		}
		return $appointment;
	}

	/**
	 * What the manage screen shows.
	 *
	 * @param WC_Order    $order       Order.
	 * @param Appointment $appointment Live appointment.
	 * @param int|null    $now         Current instant, for tests.
	 * @return array<string, mixed>
	 */
	public function view( WC_Order $order, Appointment $appointment, ?int $now = null ): array {
		$event  = $this->event( $order, $appointment );
		$basket = ManageLink::basket( $order, $appointment );
		return $this->booker->summary( $appointment ) + array(
			'staffId'   => (int) $appointment->staff_id,
			'timezone'  => LocationRepository::primary()->zone( wp_timezone() )->getName(),
			'canChange' => ManageLink::can_change( $appointment, $now ),
			'late'      => $this->late_cancel( $appointment, $now ),
			'money'     => Payment::summary( $appointment ),
			'next'      => self::next( $appointment ),
			'deadline'  => gmdate( 'c', ManageLink::deadline( $appointment ) ),
			'window'    => PaymentSettings::cancel_window(),
			'basket'    => $basket,
			'manageUrl' => esc_url_raw( ManageLink::url( $order ) ),
			'ics'       => $this->ics( $order, $appointment ),
			// Built by http_build_query on a fixed https host; esc_url_raw would drop the encoded line breaks.
			'googleUrl' => CalendarLinks::google( $appointment->start_at->getTimestamp(), $appointment->end_at->getTimestamp(), $event['title'], $event['location'], $event['description'] ),
		);
	}

	/**
	 * A course's next session, when an add-on suggests one.
	 *
	 * @param Appointment $appointment Appointment.
	 * @return array{date: string, text: string, url: string}
	 */
	public static function next( Appointment $appointment ): array {
		$none = array(
			'date' => '',
			'text' => '',
			'url'  => '',
		);
		/**
		 * Filters the next session suggested after a booking, for a course of treatments: `{date, text, url}`, where
		 * `date` is the suggested day (Y-m-d) or '', `text` a plain line ("Your next session: around 6 Dec") and
		 * `url` a link on this site to book it, or ''. Shown in the booking confirmation and on the manage page;
		 * nothing is shown while `text` is empty.
		 *
		 * @since 1.2.0
		 *
		 * @param array<string, string> $next        The suggestion: none by default.
		 * @param Appointment           $appointment The booked appointment.
		 */
		return ExtensionData::next( apply_filters( 'logicweft_salon/booking/next', $none, $appointment ) );
	}

	/**
	 * The appointment as a calendar file.
	 *
	 * @param WC_Order    $order       Order.
	 * @param Appointment $appointment Live appointment.
	 */
	public function ics( WC_Order $order, Appointment $appointment ): string {
		$event = $this->event( $order, $appointment );
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return CalendarLinks::ics( 'logicweft-salon-' . $order->get_id() . '@' . $host, $appointment->start_at->getTimestamp(), $appointment->end_at->getTimestamp(), $event['title'], $event['location'], $event['description'], time() );
	}

	/**
	 * Whether the client may still cancel online after the window has closed, and at what fee: only when an
	 * add-on allows it (`logicweft_salon/manage/late_cancel`), and never once the appointment has started.
	 *
	 * @param Appointment $appointment Appointment.
	 * @param int|null    $now         Current instant, for tests.
	 * @return array{allowed: bool, feeText: string, note: string}
	 */
	public function late_cancel( Appointment $appointment, ?int $now = null ): array {
		$closed = array(
			'allowed' => false,
			'feeText' => '',
			'note'    => '',
		);
		$now    = $now ?? time();
		if ( ManageLink::can_change( $appointment, $now ) || ! in_array( $appointment->status, ManageLink::CHANGEABLE, true ) || $now >= $appointment->start_at->getTimestamp() ) {
			return $closed;
		}
		/**
		 * Filters whether a client may cancel online after the free cancellation window, and what it costs:
		 * `allowed`, `feeText` (shown before the client confirms, e.g. "$25") and a plain-text `note`. By default a
		 * late cancellation is refused online ("call the salon"). The cancellation then fires
		 * `logicweft_salon/appointment/cancelled` with `late` in its context.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, mixed> $quote       The quote: not allowed by default.
		 * @param Appointment          $appointment The appointment.
		 */
		return ExtensionData::late_cancel( apply_filters( 'logicweft_salon/manage/late_cancel', $closed, $appointment ) );
	}

	/**
	 * Cancels for the client: the appointment through the status machine, then an unpaid order.
	 *
	 * @param WC_Order $order      Order.
	 * @param int|null $now        Current instant, for tests.
	 * @param bool     $accept_fee The client accepted a late cancellation's fee.
	 * @throws BookingRefused When the window has closed, or a late fee was not accepted.
	 */
	public function cancel( WC_Order $order, ?int $now = null, bool $accept_fee = false ): Appointment {
		$appointment = $this->appointment( $order );
		$context     = array( 'by' => StatusMachine::BY_CLIENT );
		if ( ! ManageLink::can_change( $appointment, $now ) && $this->late_cancel( $appointment, $now )['allowed'] ) {
			if ( ! $accept_fee ) {
				$error = new BookingRefused( 'logicweft_salon_fee_not_accepted', __( 'Accept the late cancellation fee to cancel.', 'logicweft-salon' ), 409 );
				throw $error;
			}
			$context['late'] = true;
		} else {
			$this->assert_open( $appointment, $now );
		}
		$cancelled = $this->appointments->transition( $appointment, StatusMachine::CANCELLED, $context );
		$order     = wc_get_order( $order->get_id() );
		if ( $order instanceof WC_Order && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			$order->update_status( 'cancelled', __( 'Cancelled by the client from the booking link.', 'logicweft-salon' ) );
		}
		return $cancelled;
	}

	/**
	 * Moves the booking to a new start after re-checking it under the booking lock.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $start    New start, UTC seconds.
	 * @param int      $staff_id Stylist asked for (one service), 0 for anyone.
	 * @param int|null $now      Current instant, for tests.
	 * @throws BookingRefused When the window has closed or the time is not free.
	 */
	public function reschedule( WC_Order $order, int $start, int $staff_id = 0, ?int $now = null ): Appointment {
		$appointment = $this->appointment( $order );
		$this->assert_open( $appointment, $now );
		if ( ! $this->appointments->lock() ) {
			$error = new BookingRefused( 'logicweft_salon_busy', __( 'Many people are booking right now. Try again in a moment.', 'logicweft-salon' ), 503 );
			throw $error;
		}
		try {
			$basket = ManageLink::basket( $order, $appointment );
			$single = count( $basket ) === 1;
			$slot   = $this->slots->match( $basket, $single ? $staff_id : 0, $start, $now );
			$lead   = null;
			if ( null !== $slot && $single ) {
				$lead = $staff_id > 0 ? $staff_id : ( in_array( (int) $appointment->staff_id, $slot['staff'], true ) ? (int) $appointment->staff_id : (int) $slot['staff'][0] );
			} elseif ( null !== $slot && array_map( 'intval', $slot['staff'] ) === array_map( static fn( $item ): int => (int) $item->staff_id, $appointment->items ) ) {
				$lead = $appointment->staff_id;
			}
			if ( null === $lead ) {
				$error = new BookingRefused( 'logicweft_salon_slot_taken', __( 'Sorry, that time was just taken. Choose another time.', 'logicweft-salon' ), 409 );
				throw $error;
			}
			[ $assists, $room ] = self::team_and_room( $appointment, $slot, (int) $lead );
			return $this->appointments->reschedule( $appointment, new DateTimeImmutable( '@' . $start ), $lead, $assists, $room );
		} finally {
			$this->appointments->unlock();
		}
	}

	/**
	 * The assisting stylists and the room at the new time (ADR-069): those already booked when they are free again,
	 * else others free at that start; null keeps what the appointment has.
	 *
	 * @param Appointment                           $appointment Appointment being moved.
	 * @param array{staff: int[], resources: int[]} $slot        The new start's match.
	 * @param int                                   $lead        The lead stylist at the new time.
	 * @return array{0: int[]|null, 1: int|null}
	 */
	private static function team_and_room( Appointment $appointment, array $slot, int $lead ): array {
		$assists = null;
		if ( array() !== $appointment->assists ) {
			$free    = array_values( array_diff( array_map( 'intval', $slot['staff'] ), array( $lead ) ) );
			$kept    = array_values( array_intersect( array_map( static fn( $item ): int => (int) $item->staff_id, $appointment->assists ), $free ) );
			$assists = array_slice( array_values( array_unique( array_merge( $kept, $free ) ) ), 0, count( $appointment->assists ) );
		}
		$room = null;
		if ( null !== $appointment->room() && array() !== $slot['resources'] ) {
			$ids  = array_map( static fn( int $unit ): int => intdiv( $unit, MysqlScheduleRepository::UNITS ), $slot['resources'] );
			$room = in_array( $appointment->room(), $ids, true ) ? $appointment->room() : Booker::resource( $slot['resources'] );
		}
		return array( $assists, $room );
	}

	/**
	 * Refuses a change once the window has closed or the appointment is no longer open.
	 *
	 * @param Appointment $appointment Appointment.
	 * @param int|null    $now         Current instant.
	 * @throws BookingRefused When it may not change.
	 */
	private function assert_open( Appointment $appointment, ?int $now ): void {
		if ( ! ManageLink::can_change( $appointment, $now ) ) {
			$error = new BookingRefused( 'logicweft_salon_window_closed', __( 'This booking can no longer be changed online. Please call the salon.', 'logicweft-salon' ), 403 );
			throw $error;
		}
	}

	/**
	 * Title, place and description of the calendar event.
	 *
	 * @param WC_Order    $order       Order.
	 * @param Appointment $appointment Appointment.
	 * @return array{title: string, location: string, description: string}
	 */
	private function event( WC_Order $order, Appointment $appointment ): array {
		$summary  = $this->booker->summary( $appointment );
		$location = LocationRepository::primary();
		// Calendar text is plain: names and addresses come stored for HTML.
		$salon = html_entity_decode( '' !== $location->name ? $location->name : (string) get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		/* translators: 1: services, 2: salon name. */
		$title = sprintf( __( '%1$s at %2$s', 'logicweft-salon' ), implode( ', ', $summary['services'] ), $salon );
		$lines = array();
		if ( '' !== $summary['staff'] ) {
			/* translators: %s: stylist name. */
			$lines[] = sprintf( __( 'With %s', 'logicweft-salon' ), $summary['staff'] );
		}
		/* translators: %s: booking (order) number. */
		$lines[] = sprintf( __( 'Booking #%s', 'logicweft-salon' ), $summary['number'] );
		/* translators: %s: link to manage the booking. */
		$lines[] = sprintf( __( 'Reschedule or cancel: %s', 'logicweft-salon' ), ManageLink::url( $order ) );
		return array(
			'title'       => $title,
			'location'    => html_entity_decode( $location->address, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'description' => implode( "\n", $lines ),
		);
	}
}
