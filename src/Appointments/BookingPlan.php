<?php
/**
 * What one booking writes.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use InvalidArgumentException;
use WC_Order;

/**
 * ADR-070 §3. Orders and the appointments on them, written together by AppointmentRepository::create_plan() in one
 * transaction: a party is one order with an appointment per guest (`group`, so they share a group id), a series an
 * order and an appointment per visit. The first appointment is the booking's own (its confirmation, payment and
 * manage link).
 */
final class BookingPlan {

	/**
	 * Constructor.
	 *
	 * @param WC_Order[]           $orders       Unsaved orders with their billing details, by index.
	 * @param PlannedAppointment[] $appointments Appointments, the booking's own first.
	 * @param bool                 $group        Whether the appointments of one order share a group id (its first's).
	 * @throws InvalidArgumentException When there is no appointment or one names a missing order.
	 */
	public function __construct(
		public readonly array $orders,
		public readonly array $appointments,
		public readonly bool $group = false,
	) {
		if ( array() === $appointments ) {
			$error = new InvalidArgumentException( 'A booking plan needs an appointment.' );
			throw $error;
		}
		foreach ( $appointments as $planned ) {
			if ( ! $planned instanceof PlannedAppointment || ! ( ( $orders[ $planned->order ] ?? null ) instanceof WC_Order ) ) {
				$error = new InvalidArgumentException( 'Each planned appointment needs an order of the plan.' );
				throw $error;
			}
		}
	}

	/**
	 * The plan with every appointment's draft replaced by a callback's.
	 *
	 * @param callable(Appointment): Appointment $change Change.
	 */
	public function with_drafts( callable $change ): self {
		return new self(
			$this->orders,
			array_map( static fn( PlannedAppointment $p ): PlannedAppointment => new PlannedAppointment( $p->order, $change( $p->draft ), $p->extras ), $this->appointments ),
			$this->group
		);
	}
}
