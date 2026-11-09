<?php
/**
 * One booking, as an add-on sees it.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Appointments\Appointment;
use WC_Order;

/**
 * What `logicweft_salon/booking/initial_status` and `logicweft_salon/booking/plan` receive (ADR-070): the widget's
 * basket, stylist, start and options, the guest's details (sanitized, the phone normalized), the client card and the
 * linked account. `order()` gives a fresh order with the guest's details, for a plan that needs more than one.
 */
final class BookingRequest {

	/**
	 * Constructor.
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}>     $basket    Lines in basket order.
	 * @param int                                                              $staff_id  Stylist asked for, 0 for anyone.
	 * @param int                                                              $start     Start, UTC seconds.
	 * @param array<string, mixed>                                             $options   Sanitized add-on options.
	 * @param array{name: string, phone: string, email: string, notes: string} $guest Guest details; the phone normalized.
	 * @param int                                                              $client_id Client card.
	 * @param int                                                              $customer  Linked account, 0 for none.
	 * @param int                                                              $location  Location.
	 * @param int                                                              $now       Current instant, UTC seconds.
	 * @param string                                                           $source    Appointment source.
	 */
	public function __construct(
		public readonly array $basket,
		public readonly int $staff_id,
		public readonly int $start,
		public readonly array $options,
		public readonly array $guest,
		public readonly int $client_id,
		public readonly int $customer,
		public readonly int $location,
		public readonly int $now,
		public readonly string $source = Appointment::SOURCE_ONLINE,
	) {
	}

	/**
	 * A new, unsaved order with the guest's details and the policy acceptance, as Free's own booking makes.
	 */
	public function order(): WC_Order {
		return Booker::blank_order( $this->guest, $this->guest['phone'], $this->customer );
	}
}
