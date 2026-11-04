<?php
/**
 * Bookable starts and the staff who can take them (ADR-009).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Immutable map of start instant to sorted staff ids, starts ascending.
 */
final class SlotSet {

	/**
	 * Staff ids keyed by start instant.
	 *
	 * @var array<int, int[]>
	 */
	private array $slots;

	/**
	 * Free resource unit ids keyed by start instant (resource-bound services only).
	 *
	 * @var array<int, int[]>
	 */
	private array $resources;

	/**
	 * Creates the set; empty starts are dropped, ids de-duplicated and sorted.
	 *
	 * @param array<int, int[]> $slots     Staff ids keyed by start instant (UTC seconds).
	 * @param array<int, int[]> $resources Free resource unit ids keyed by start instant.
	 */
	public function __construct( array $slots = array(), array $resources = array() ) {
		$clean = array();
		foreach ( $slots as $start => $staff ) {
			$staff = array_values( array_unique( $staff ) );
			if ( array() === $staff ) {
				continue;
			}
			sort( $staff );
			$clean[ $start ] = $staff;
		}
		ksort( $clean );
		$this->slots     = $clean;
		$this->resources = array();
		foreach ( array_keys( $clean ) as $start ) {
			if ( isset( $resources[ $start ] ) ) {
				$units = array_values( array_unique( $resources[ $start ] ) );
				sort( $units );
				$this->resources[ $start ] = $units;
			}
		}
	}

	/**
	 * Free resource unit ids for a start (empty when the service needs none).
	 *
	 * @param int $start Start instant.
	 * @return int[]
	 */
	public function resources_at( int $start ): array {
		return $this->resources[ $start ] ?? array();
	}

	/**
	 * Staff ids keyed by start instant.
	 *
	 * @return array<int, int[]>
	 */
	public function to_array(): array {
		return $this->slots;
	}

	/**
	 * Start instants, ascending.
	 *
	 * @return int[]
	 */
	public function starts(): array {
		return array_keys( $this->slots );
	}

	/**
	 * Staff who can take a start (empty when none).
	 *
	 * @param int $start Start instant.
	 * @return int[]
	 */
	public function staff_at( int $start ): array {
		return $this->slots[ $start ] ?? array();
	}

	/**
	 * Whether no start is bookable.
	 */
	public function is_empty(): bool {
		return array() === $this->slots;
	}
}
