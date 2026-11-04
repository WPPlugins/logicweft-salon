<?php
/**
 * One scheduled session of a capacity class (plan 1.8, ADR-024).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Immutable session: start, staff, capacity and seats already booked.
 */
final class ClassSession {

	/**
	 * Staff running the session.
	 *
	 * @var int[]
	 */
	public readonly array $staff;

	/**
	 * Creates the session.
	 *
	 * @param int   $start    Client start (UTC seconds).
	 * @param int[] $staff    Staff ids running it.
	 * @param int   $capacity Max attendees, 1 or more.
	 * @param int   $booked   Seats already booked, 0 to capacity.
	 * @throws InvalidArgumentException When an input is out of range.
	 */
	public function __construct( public readonly int $start, array $staff, public readonly int $capacity, public readonly int $booked = 0 ) {
		if ( $capacity < 1 ) {
			$error = new InvalidArgumentException( 'Capacity must be at least 1.' );
			throw $error;
		}
		if ( $booked < 0 || $booked > $capacity ) {
			$error = new InvalidArgumentException( 'Booked seats must be between 0 and capacity.' );
			throw $error;
		}
		$staff = array_values( array_unique( $staff ) );
		sort( $staff );
		$this->staff = $staff;
	}

	/**
	 * Seats still free.
	 */
	public function seats_left(): int {
		return $this->capacity - $this->booked;
	}
}
