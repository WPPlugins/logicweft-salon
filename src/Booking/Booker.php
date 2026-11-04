<?php
/**
 * The booking widget's confirm step (plan B4, ADR-022).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentItem;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Clients\Phone;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Scheduling\AnyoneAssigner;
use LogicWeft\Salon\Scheduling\ServiceSpec;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use Throwable;
use WC_Order;
use WC_Product;

/**
 * Turns the widget's basket, time and guest details into a WooCommerce order with `salon_service` line items and
 * `logicweft_salon_appointments` rows in one transaction. The time is re-checked under a lock just before the commit, so
 * two clients cannot take the same stylist's time.
 */
final class Booker {

	/**
	 * Order meta: when the client accepted the booking policy (UTC, Y-m-d H:i:s).
	 */
	public const META_POLICY = '_logicweft_salon_policy_accepted';

	/**
	 * Option: the last staff id "Anyone" was given (round robin).
	 */
	public const OPTION_LAST_ANYONE = 'logicweft_salon_anyone_last';

	/**
	 * Order `created_via`.
	 */
	public const CREATED_VIA = 'logicweft-salon-booking';

	/**
	 * Creates the booker.
	 *
	 * @param SlotFinder            $slots        Slot search.
	 * @param AppointmentRepository $appointments Appointments.
	 * @param ClientRepository      $clients      Clients.
	 * @param StaffRepository       $staff        Staff.
	 */
	public function __construct(
		private readonly SlotFinder $slots = new SlotFinder(),
		private readonly AppointmentRepository $appointments = new AppointmentRepository(),
		private readonly ClientRepository $clients = new ClientRepository(),
		private readonly StaffRepository $staff = new StaffRepository()
	) {
	}

	/**
	 * Books the basket.
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}>     $basket   Lines in basket order.
	 * @param int                                                              $staff_id Staff asked for, 0 for anyone.
	 * @param int                                                              $start    Start, UTC seconds.
	 * @param array{name: string, phone: string, email: string, notes: string} $guest Guest details, sanitized.
	 * @param int                                                              $customer Logged-in user id, 0 for a guest.
	 * @param int|null                                                         $now      Current instant, for tests.
	 * @throws BookingRefused When a detail is missing or the time is no longer free.
	 * @throws Throwable      When the order cannot be saved.
	 */
	public function book( array $basket, int $staff_id, int $start, array $guest, int $customer = 0, ?int $now = null ): Appointment {
		if ( '' === trim( $guest['name'] ) ) {
			$error = new BookingRefused( 'logicweft_salon_name_required', __( 'Enter your name.', 'logicweft-salon' ) );
			throw $error;
		}
		$phone = Phone::normalize( $guest['phone'] );
		if ( '' === $phone ) {
			$error = new BookingRefused( 'logicweft_salon_bad_phone', __( 'Enter a valid phone number.', 'logicweft-salon' ) );
			throw $error;
		}
		if ( '' !== $guest['email'] && ! is_email( $guest['email'] ) ) {
			$error = new BookingRefused( 'logicweft_salon_bad_email', __( 'Enter a valid email address or leave it empty.', 'logicweft-salon' ) );
			throw $error;
		}
		if ( array() === $basket ) {
			$error = new BookingRefused( 'logicweft_salon_empty_basket', __( 'Choose a service first.', 'logicweft-salon' ) );
			throw $error;
		}

		if ( ! $this->appointments->lock() ) {
			$error = new BookingRefused( 'logicweft_salon_busy', __( 'Many people are booking right now. Try again in a moment.', 'logicweft-salon' ), 503 );
			throw $error;
		}
		try {
			$slot = $this->slots->match( $basket, $staff_id, $start, $now );
			if ( null === $slot ) {
				$error = new BookingRefused( 'logicweft_salon_slot_taken', __( 'Sorry, that time was just taken. Choose another time.', 'logicweft-salon' ), 409 );
				throw $error;
			}
			$who    = count( $basket ) > 1 ? $slot['staff'] : array( $staff_id > 0 ? $staff_id : $this->anyone( $slot['staff'], $slot['location'], $start ) );
			$client = $this->clients->find_or_create( $phone, trim( $guest['name'] ), $guest['email'] );
			if ( $customer > 0 && null === $client->customer_id ) {
				$client = $this->clients->link_customer( $client->id, $customer );
			}
			$items  = self::items( $basket, $slot['order'], $slot['specs'], $who, $start );
			$extras = array();
			foreach ( $basket as $line ) {
				foreach ( $line['addons'] as $addon_id ) {
					$addon = wc_get_product( $addon_id );
					if ( $addon instanceof AddonProduct && in_array( $line['service'], $addon->get_allowed_services(), true ) ) {
						$extras[] = $addon;
					}
				}
			}

			$utc         = new DateTimeZone( 'UTC' );
			$appointment = $this->appointments->create(
				$this->order( $guest, $phone, $customer ),
				new Appointment(
					0,
					0,
					$slot['location'],
					new DateTimeImmutable( '@' . $start ),
					( new DateTimeImmutable( '@' . $slot['end'] ) )->setTimezone( $utc ),
					StatusMachine::CONFIRMED,
					Appointment::SOURCE_ONLINE,
					$client->id,
					$who[0],
					client_notes: $guest['notes'],
					items: $items
				),
				$extras
			);
			if ( count( $basket ) === 1 && 0 === $staff_id ) {
				update_option( self::OPTION_LAST_ANYONE, $who[0], false );
			}
			return $appointment;
		} finally {
			$this->appointments->unlock();
		}
	}

	/**
	 * Items in chain order, back to back from the start, each with its stylist's duration.
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}> $basket Lines in basket order.
	 * @param int[]                                                        $order  Basket position per chain position.
	 * @param ServiceSpec[]                                                $specs  Specs in basket order.
	 * @param int[]                                                        $who    Staff per chain position.
	 * @param int                                                          $start  Start, UTC seconds.
	 * @return AppointmentItem[]
	 */
	public static function items( array $basket, array $order, array $specs, array $who, int $start ): array {
		$items  = array();
		$cursor = $start;
		foreach ( array_values( $order ) as $i => $position ) {
			$staff   = $who[ $i ] ?? $who[0];
			$spec    = $specs[ $position ]->for_staff( $staff );
			$end     = $cursor + $spec->duration();
			$line    = $basket[ $position ];
			$items[] = new AppointmentItem(
				$line['service'],
				new DateTimeImmutable( '@' . $cursor ),
				new DateTimeImmutable( '@' . $end ),
				$staff,
				$line['variant'] > 0 ? $line['variant'] : null,
				buffer_before: intdiv( $spec->buffer_before, MINUTE_IN_SECONDS ),
				buffer_after: intdiv( $spec->buffer_after, MINUTE_IN_SECONDS )
			);
			$cursor  = $end;
		}
		return $items;
	}

	/**
	 * The stylist "Anyone" gets at a start, by the salon's rule (ADR-018).
	 *
	 * @param int[] $candidates Staff free at the start.
	 * @param int   $location   Location.
	 * @param int   $start      Start, UTC seconds.
	 */
	private function anyone( array $candidates, int $location, int $start ): int {
		$rule  = (string) Settings::get( Settings::BOOKING_ANYONE_RULE );
		$rule  = in_array( $rule, array( AnyoneAssigner::LEAST_BOOKED, AnyoneAssigner::ROUND_ROBIN, AnyoneAssigner::SENIORITY ), true ) ? $rule : AnyoneAssigner::LEAST_BOOKED;
		$zone  = LocationRepository::primary()->zone( wp_timezone() );
		$day   = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $zone )->setTime( 0, 0 );
		$count = array();
		foreach ( $this->appointments->starting_between( $location, $day, $day->modify( '+1 day' ) ) as $booked ) {
			if ( null !== $booked->staff_id && ! in_array( $booked->status, array( StatusMachine::CANCELLED, StatusMachine::RESCHEDULED, StatusMachine::NO_SHOW ), true ) ) {
				$count[ $booked->staff_id ] = ( $count[ $booked->staff_id ] ?? 0 ) + 1;
			}
		}
		$ranks = array();
		$level = array_flip( array_reverse( StaffProfile::LEVELS ) );
		foreach ( $candidates as $id ) {
			$member = $this->staff->find( $id );
			if ( null !== $member && isset( $level[ $member->level ] ) ) {
				$ranks[ $id ] = $level[ $member->level ];
			}
		}
		$last   = get_option( self::OPTION_LAST_ANYONE );
		$picked = ( new AnyoneAssigner( $rule, $location . '|' . $day->format( 'Y-m-d' ), $count, is_numeric( $last ) ? (int) $last : null, $ranks ) )->pick( $candidates );
		return $picked[0] ?? $candidates[0];
	}

	/**
	 * The unsaved order with the guest's details; B5 adds the payment choice.
	 *
	 * @param array{name: string, phone: string, email: string, notes: string} $guest    Guest details.
	 * @param string                                                           $phone    Normalized phone.
	 * @param int                                                              $customer User id or 0.
	 */
	private function order( array $guest, string $phone, int $customer ): WC_Order {
		$parts = preg_split( '/\s+/u', trim( $guest['name'] ), 2 );
		$parts = is_array( $parts ) ? $parts : array( trim( $guest['name'] ) );
		$order = new WC_Order();
		$order->set_created_via( self::CREATED_VIA );
		$order->set_customer_id( $customer );
		$order->set_billing_first_name( $parts[0] );
		$order->set_billing_last_name( $parts[1] ?? '' );
		$order->set_billing_phone( $phone );
		$order->set_billing_email( $guest['email'] );
		$order->set_customer_note( $guest['notes'] );
		$order->set_status( 'pending' );
		$order->update_meta_data( self::META_POLICY, gmdate( 'Y-m-d H:i:s' ) );
		return $order;
	}

	/**
	 * What the widget shows after booking.
	 *
	 * @param Appointment $appointment Appointment.
	 * @return array<string, mixed>
	 */
	public function summary( Appointment $appointment ): array {
		$order    = wc_get_order( $appointment->order_id );
		$services = array();
		foreach ( $appointment->items as $item ) {
			$product    = wc_get_product( $item->variation_id ?? $item->product_id );
			$services[] = $product instanceof WC_Product ? wp_strip_all_tags( $product->get_name() ) : '';
		}
		$stylist = null === $appointment->staff_id ? null : $this->staff->find( $appointment->staff_id );
		return array(
			'id'       => $appointment->id,
			'number'   => $order instanceof WC_Order ? (string) $order->get_order_number() : '',
			'start'    => gmdate( 'c', $appointment->start_at->getTimestamp() ),
			'end'      => gmdate( 'c', $appointment->end_at->getTimestamp() ),
			'staff'    => null === $stylist ? '' : $stylist->display_name,
			'services' => $services,
			'total'    => $order instanceof WC_Order ? wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) : '0',
			'status'   => $appointment->status,
		);
	}
}
