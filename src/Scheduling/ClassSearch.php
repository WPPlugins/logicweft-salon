<?php
/**
 * Capacity classes: fixed sessions with max attendees (plan 1.8, ADR-024).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Sessions bookable now for a number of seats.
 */
final class ClassSearch {

	/**
	 * Creates the search.
	 *
	 * @param BookingRules $rules Lead time and horizon.
	 */
	public function __construct( private readonly BookingRules $rules ) {
	}

	/**
	 * Sessions inside lead time and horizon with at least $seats free, keyed by start.
	 *
	 * @param ClassSession[] $sessions Planned sessions.
	 * @param int            $now      Current instant.
	 * @param int            $seats    Seats wanted, 1 or more.
	 * @return array<int, ClassSession>
	 * @throws InvalidArgumentException When no seat is wanted.
	 */
	public function search( array $sessions, int $now, int $seats = 1 ): array {
		if ( $seats < 1 ) {
			$error = new InvalidArgumentException( 'Seats must be at least 1.' );
			throw $error;
		}
		$earliest = $now + $this->rules->lead_time;
		$latest   = $now + $this->rules->horizon;
		$found    = array();
		foreach ( $sessions as $session ) {
			if ( $session->start < $earliest || $session->start >= $latest || $session->seats_left() < $seats ) {
				continue;
			}
			if ( ! isset( $found[ $session->start ] ) || $session->seats_left() > $found[ $session->start ]->seats_left() ) {
				$found[ $session->start ] = $session;
			}
		}
		ksort( $found );
		return $found;
	}
}
