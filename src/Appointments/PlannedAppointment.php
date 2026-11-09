<?php
/**
 * One appointment of a booking plan.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use WC_Product;

/**
 * An appointment to write (ADR-070 §3): its draft (status, times, staff, items, assisting rows, kind, seats, series
 * and group ids), the order it goes on (an index into the plan's orders) and the products added after its services
 * (its add-ons).
 */
final class PlannedAppointment {

	/**
	 * Constructor.
	 *
	 * @param int          $order  Index of its order in the plan.
	 * @param Appointment  $draft  Appointment fields; ids are ignored.
	 * @param WC_Product[] $extras Products added after its services.
	 */
	public function __construct(
		public readonly int $order,
		public readonly Appointment $draft,
		public readonly array $extras = array(),
	) {
	}
}
