<?php
/**
 * Booking rules for slot search (plan 1.4, ADR-009).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Lead time, horizon and slot step, in seconds.
 */
final class BookingRules {

	/**
	 * Creates the rules.
	 *
	 * @param int $slot_step Default slot step, more than zero.
	 * @param int $lead_time Minimum notice before the client's start.
	 * @param int $horizon   How far ahead a start may be, more than zero.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly int $slot_step = 900,
		public readonly int $lead_time = 0,
		public readonly int $horizon = 30 * 86400
	) {
		if ( $slot_step <= 0 || $horizon <= 0 ) {
			$error = new InvalidArgumentException( 'Slot step and horizon must be more than zero.' );
			throw $error;
		}
		if ( $lead_time < 0 ) {
			$error = new InvalidArgumentException( 'Lead time must not be negative.' );
			throw $error;
		}
	}

	/**
	 * The step for a service: its own when set, else the default.
	 *
	 * @param int|null $service_step Per-service step in seconds, or null.
	 * @throws InvalidArgumentException When the service step is not positive.
	 */
	public function step_for( ?int $service_step ): int {
		if ( null === $service_step ) {
			return $this->slot_step;
		}
		if ( $service_step <= 0 ) {
			$error = new InvalidArgumentException( 'Service slot step must be more than zero.' );
			throw $error;
		}
		return $service_step;
	}

	/**
	 * These rules with a per-service or per-staff override applied (ADR-047).
	 *
	 * @param int|null $lead_time Override lead time in seconds, or null to inherit.
	 * @param int|null $horizon   Override horizon in seconds, or null to inherit.
	 */
	public function with( ?int $lead_time, ?int $horizon ): self {
		return new self( $this->slot_step, $lead_time ?? $this->lead_time, $horizon ?? $this->horizon );
	}

	/**
	 * The stricter window of these rules and another: the longer lead time and the shorter horizon.
	 *
	 * @param BookingRules $other Another set, e.g. a staff member's override.
	 */
	public function stricter( BookingRules $other ): self {
		return new self( $this->slot_step, max( $this->lead_time, $other->lead_time ), min( $this->horizon, $other->horizon ) );
	}

	/**
	 * Whether a start falls inside the window: at least the lead time from now and before the horizon.
	 *
	 * @param int $start Start, UTC seconds.
	 * @param int $now   Current instant.
	 */
	public function allows( int $start, int $now ): bool {
		return $start >= $now + $this->lead_time && $start < $now + $this->horizon;
	}

	/**
	 * The window for one staff member: these rules, made stricter by their override when there is one (ADR-047).
	 *
	 * @param array<int, BookingRules> $staff_rules Overrides keyed by staff id.
	 * @param int                      $staff_id    Staff member.
	 */
	public function for_staff( array $staff_rules, int $staff_id ): self {
		return isset( $staff_rules[ $staff_id ] ) ? $this->stricter( $staff_rules[ $staff_id ] ) : $this;
	}
}
