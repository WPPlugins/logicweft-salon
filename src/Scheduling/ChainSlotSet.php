<?php
/**
 * Bookable chain starts and their staff assignment (ADR-012).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Immutable map of chain start to staff ids per service (chain order), starts ascending.
 */
final class ChainSlotSet {

	/**
	 * Assignments keyed by chain start.
	 *
	 * @var array<int, int[]>
	 */
	private array $slots;

	/**
	 * Creates the set.
	 *
	 * @param ServiceSpec[]     $services Services in chain order.
	 * @param array<int, int[]> $slots    Staff id per position, keyed by chain start (UTC seconds).
	 */
	public function __construct( private readonly array $services, array $slots = array() ) {
		ksort( $slots );
		$this->slots = $slots;
	}

	/**
	 * Assignments keyed by chain start.
	 *
	 * @return array<int, int[]>
	 */
	public function to_array(): array {
		return $this->slots;
	}

	/**
	 * Chain starts, ascending.
	 *
	 * @return int[]
	 */
	public function starts(): array {
		return array_keys( $this->slots );
	}

	/**
	 * Each service's client start for a chain start, using the assigned staff's timing.
	 *
	 * @param int $start Chain start.
	 * @return int[]
	 */
	public function starts_for( int $start ): array {
		$out = array();
		$at  = $start;
		foreach ( $this->slots[ $start ] ?? array() as $i => $staff_id ) {
			$out[] = $at;
			$at   += $this->services[ $i ]->for_staff( $staff_id )->duration();
		}
		return $out;
	}

	/**
	 * Whether no chain start is bookable.
	 */
	public function is_empty(): bool {
		return array() === $this->slots;
	}
}
