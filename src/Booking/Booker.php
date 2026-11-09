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
use LogicWeft\Salon\Appointments\BookingPlan;
use LogicWeft\Salon\Appointments\PlannedAppointment;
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
use LogicWeft\Salon\Storage\MysqlScheduleRepository;
use Throwable;
use WC_Order;
use WC_Product;
use WP_Error;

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
	 * Books the basket: Free's own plan (the match's stylists, team and room), or an add-on's through
	 * `logicweft_salon/booking/plan`, written in one transaction under the booking lock. Returns the booking's own
	 * appointment (the plan's first).
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}>     $basket   Lines in basket order.
	 * @param int                                                              $staff_id Staff asked for, 0 for anyone.
	 * @param int                                                              $start    Start, UTC seconds.
	 * @param array{name: string, phone: string, email: string, notes: string} $guest Guest details, sanitized.
	 * @param int                                                              $customer Logged-in user id, 0 for a guest.
	 * @param int|null                                                         $now      Current instant, for tests.
	 * @param array<string, mixed>                                             $options  Sanitized add-on options (BookingOptions).
	 * @throws BookingRefused When a detail is missing or the time is no longer free.
	 * @throws Throwable      When the order cannot be saved.
	 */
	public function book( array $basket, int $staff_id, int $start, array $guest, int $customer = 0, ?int $now = null, array $options = array() ): Appointment {
		return $this->book_all( $basket, $staff_id, $start, $guest, $customer, $now, $options )[0];
	}

	/**
	 * Books the basket and returns every appointment the plan wrote, the booking's own first.
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}>     $basket   Lines in basket order.
	 * @param int                                                              $staff_id Staff asked for, 0 for anyone.
	 * @param int                                                              $start    Start, UTC seconds.
	 * @param array{name: string, phone: string, email: string, notes: string} $guest Guest details, sanitized.
	 * @param int                                                              $customer Logged-in user id, 0 for a guest.
	 * @param int|null                                                         $now      Current instant, for tests.
	 * @param array<string, mixed>                                             $options  Sanitized add-on options.
	 * @return Appointment[]
	 * @throws BookingRefused When a detail is missing or the time is no longer free.
	 * @throws Throwable      When the order cannot be saved.
	 */
	public function book_all( array $basket, int $staff_id, int $start, array $guest, int $customer = 0, ?int $now = null, array $options = array() ): array {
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
		$taken = new BookingRefused( 'logicweft_salon_slot_taken', __( 'Sorry, that time was just taken. Choose another time.', 'logicweft-salon' ), 409 );

		if ( ! $this->appointments->lock() ) {
			$error = new BookingRefused( 'logicweft_salon_busy', __( 'Many people are booking right now. Try again in a moment.', 'logicweft-salon' ), 503 );
			throw $error;
		}
		try {
			$slot = $this->slots->match( $basket, $staff_id, $start, $now );
			if ( null === $slot && ! has_filter( 'logicweft_salon/booking/plan' ) ) {
				throw $taken;
			}
			$client = $this->clients->find_or_create( $phone, trim( $guest['name'] ), $guest['email'] );
			if ( $customer > 0 && null === $client->customer_id ) {
				$client = $this->clients->link_customer( $client->id, $customer );
			}
			$guest['phone'] = $phone;
			$request        = new BookingRequest( $basket, $staff_id, $start, $options, $guest, $client->id, $customer, null === $slot ? LocationRepository::primary()->id : $slot['location'], $now ?? time() );
			/**
			 * Filters the status a new online booking starts in: `confirmed`, or `requested` when the front desk must
			 * accept it first (approval mode). Any other value is ignored.
			 *
			 * @since 1.5.0
			 *
			 * @param string         $status  `confirmed`.
			 * @param BookingRequest $request The booking.
			 */
			$status = apply_filters( 'logicweft_salon/booking/initial_status', StatusMachine::CONFIRMED, $request );
			$status = StatusMachine::REQUESTED === $status ? StatusMachine::REQUESTED : StatusMachine::CONFIRMED;
			$team   = array();
			$plan   = null === $slot ? null : $this->plan( $request, $slot, $status, $team );
			/**
			 * Filters what a booking writes: Free's plan for the matched time (null when the time is not free for
			 * the basket as it stands), or an add-on's own, such as one order with an appointment per guest (a party)
			 * or an order per visit (a series). Return a BookingPlan to write it, a WP_Error to refuse the booking
			 * with its message, or null when the time is taken. Free writes the plan under the booking lock in one
			 * transaction; an add-on that builds its own checks its times under the same lock.
			 *
			 * @since 1.5.0
			 *
			 * @param BookingPlan|null $plan    Free's plan, or null.
			 * @param BookingRequest   $request The booking, with the status from `logicweft_salon/booking/initial_status`.
			 * @param string           $status  The initial status.
			 */
			$filtered = self::plan_or_error( apply_filters( 'logicweft_salon/booking/plan', $plan, $request, $status ) );
			if ( $filtered instanceof WP_Error ) {
				$data  = $filtered->get_error_data();
				$error = new BookingRefused( sanitize_key( (string) $filtered->get_error_code() ), wp_strip_all_tags( $filtered->get_error_message() ), is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 409 );
				throw $error;
			}
			if ( ! $filtered instanceof BookingPlan ) {
				throw $taken;
			}
			$saved = $this->appointments->create_plan( $filtered );
			if ( $filtered === $plan && count( $basket ) === 1 && 0 === $staff_id && array() !== $team ) {
				update_option( self::OPTION_LAST_ANYONE, $team[ count( $team ) - 1 ], false );
			}
			return $saved;
		} finally {
			$this->appointments->unlock();
		}
	}

	/**
	 * Free's plan for a matched time: one order, one appointment with the chain's items, a team service's assisting
	 * stylists and a room service's resource (ADR-069), and the basket's add-ons.
	 *
	 * @param BookingRequest                                                                                                 $request The booking.
	 * @param array{start: int, end: int, staff: int[], resources: int[], order: int[], specs: ServiceSpec[], location: int} $slot The match.
	 * @param string                                                                                                         $status  Initial status.
	 * @param int[]                                                                                                          $team    Set to the one-service team, lead first.
	 */
	public function plan( BookingRequest $request, array $slot, string $status, array &$team = array() ): BookingPlan {
		$basket = $request->basket;
		$needed = count( $basket ) > 1 ? 1 : $slot['specs'][0]->staff_count;
		$team   = count( $basket ) > 1 ? array() : $this->team( $slot['staff'], $slot['location'], $request->start, $needed, $request->staff_id );
		$who    = count( $basket ) > 1 ? $slot['staff'] : array( $team[0] );
		$items  = self::items( $basket, $slot['order'], $slot['specs'], $who, $request->start, self::resource( $slot['resources'] ) );
		$assist = array();
		foreach ( array_slice( $team, 1 ) as $member ) {
			$assist[] = $items[0]->assist( $member );
		}
		$utc = new DateTimeZone( 'UTC' );
		return new BookingPlan(
			array( $request->order() ),
			array(
				new PlannedAppointment(
					0,
					new Appointment(
						0,
						0,
						$slot['location'],
						new DateTimeImmutable( '@' . $request->start ),
						( new DateTimeImmutable( '@' . $slot['end'] ) )->setTimezone( $utc ),
						$status,
						$request->source,
						$request->client_id,
						$who[0],
						client_notes: $request->guest['notes'],
						items: $items,
						assists: $assist
					),
					self::extras( $basket )
				),
			)
		);
	}

	/**
	 * What the plan filter returned, if it is a plan or an error; anything else is null.
	 *
	 * @param mixed $value Filtered value.
	 */
	private static function plan_or_error( mixed $value ): BookingPlan|WP_Error|null {
		return $value instanceof BookingPlan || $value instanceof WP_Error ? $value : null;
	}

	/**
	 * The basket's add-ons allowed on their service, in basket order.
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}> $basket Lines.
	 * @return AddonProduct[]
	 */
	public static function extras( array $basket ): array {
		$extras = array();
		foreach ( $basket as $line ) {
			foreach ( $line['addons'] as $addon_id ) {
				$addon = wc_get_product( $addon_id );
				if ( $addon instanceof AddonProduct && in_array( $line['service'], $addon->get_allowed_services(), true ) ) {
					$extras[] = $addon;
				}
			}
		}
		return $extras;
	}

	/**
	 * Items in chain order, back to back from the start, each with its stylist's duration, its processing gap and,
	 * for a one-service booking of a room or device, the resource it holds (ADR-069).
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}> $basket   Lines in basket order.
	 * @param int[]                                                        $order    Basket position per chain position.
	 * @param ServiceSpec[]                                                $specs    Specs in basket order.
	 * @param int[]                                                        $who      Staff per chain position.
	 * @param int                                                          $start    Start, UTC seconds.
	 * @param int|null                                                     $resource_id Resource the first item holds, or null.
	 * @return AppointmentItem[]
	 */
	public static function items( array $basket, array $order, array $specs, array $who, int $start, ?int $resource_id = null ): array {
		$items  = array();
		$cursor = $start;
		foreach ( array_values( $order ) as $i => $position ) {
			$staff   = $who[ $i ] ?? $who[0];
			$spec    = $specs[ $position ]->staff_count > 1 ? $specs[ $position ] : $specs[ $position ]->for_staff( $staff );
			$end     = $cursor + $spec->duration();
			$line    = $basket[ $position ];
			$gap     = $spec->timing->has_gap();
			$items[] = new AppointmentItem(
				$line['service'],
				new DateTimeImmutable( '@' . $cursor ),
				new DateTimeImmutable( '@' . $end ),
				$staff,
				$line['variant'] > 0 ? $line['variant'] : null,
				null === $spec->resource_type ? null : $resource_id,
				intdiv( $spec->buffer_before, MINUTE_IN_SECONDS ),
				intdiv( $spec->buffer_after, MINUTE_IN_SECONDS ),
				gap_start: $gap ? intdiv( $spec->timing->active, MINUTE_IN_SECONDS ) : 0,
				gap_end: $gap ? intdiv( $spec->timing->active + $spec->timing->gap, MINUTE_IN_SECONDS ) : 0
			);
			$cursor  = $end;
		}
		return $items;
	}

	/**
	 * The resource behind the first free unit of a start, or null (units are resource id × UNITS + index, ADR-021).
	 *
	 * @param int[] $units Free units.
	 */
	public static function resource( array $units ): ?int {
		$units = array_values( $units );
		return array() === $units ? null : intdiv( (int) $units[0], MysqlScheduleRepository::UNITS );
	}

	/**
	 * The stylists of a one-service booking, lead first: the one asked for, else the salon's "Anyone" rule; a team
	 * service takes the rest by the same rule from the staff free at the start (ADR-069).
	 *
	 * @param int[] $candidates Staff free at the start.
	 * @param int   $location   Location.
	 * @param int   $start      Start, UTC seconds.
	 * @param int   $count      Stylists needed.
	 * @param int   $asked      Stylist asked for, 0 for anyone.
	 * @return int[]
	 */
	private function team( array $candidates, int $location, int $start, int $count, int $asked ): array {
		$lead = $asked > 0 ? $asked : $this->anyone( $candidates, $location, $start );
		if ( $count <= 1 ) {
			return array( $lead );
		}
		$rest = array_values( array_diff( array_map( 'intval', $candidates ), array( $lead ) ) );
		return array_merge( array( $lead ), array_slice( $this->ranked( $rest, $location, $start ), 0, $count - 1 ) );
	}

	/**
	 * The stylist "Anyone" gets at a start, by the salon's rule (ADR-018).
	 *
	 * @param int[] $candidates Staff free at the start.
	 * @param int   $location   Location.
	 * @param int   $start      Start, UTC seconds.
	 */
	private function anyone( array $candidates, int $location, int $start ): int {
		return $this->ranked( $candidates, $location, $start )[0] ?? $candidates[0];
	}

	/**
	 * Candidates in the order of the salon's "Anyone" rule (ADR-018).
	 *
	 * @param int[] $candidates Staff free at the start.
	 * @param int   $location   Location.
	 * @param int   $start      Start, UTC seconds.
	 * @return int[]
	 */
	private function ranked( array $candidates, int $location, int $start ): array {
		if ( array() === $candidates ) {
			return array();
		}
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
		$last = get_option( self::OPTION_LAST_ANYONE );
		return ( new AnyoneAssigner( $rule, $location . '|' . $day->format( 'Y-m-d' ), $count, is_numeric( $last ) ? (int) $last : null, $ranks ) )->order( $candidates );
	}

	/**
	 * A new, unsaved order with the guest's details and the policy acceptance; B5 adds the payment choice.
	 *
	 * @param array{name: string, phone: string, email: string, notes: string} $guest    Guest details.
	 * @param string                                                           $phone    Normalized phone.
	 * @param int                                                              $customer User id or 0.
	 */
	public static function blank_order( array $guest, string $phone, int $customer ): WC_Order {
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
