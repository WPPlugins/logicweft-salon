<?php
/**
 * One stylist's day: working hours minus unavailable time (ADR-004).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Immutable inputs for one staff member on one location-day.
 */
final class StaffDay {

	/**
	 * Run-late window [T, T+X), or null when not running late.
	 *
	 * @var Interval|null
	 */
	private ?Interval $run_late;

	/**
	 * Creates the day.
	 *
	 * @param IntervalSet $working_hours  Working hours (UTC, ADR-003).
	 * @param IntervalSet $breaks         Breaks.
	 * @param IntervalSet $leave          Approved leave.
	 * @param IntervalSet $blocked        Blocked time (lunch, training, personal).
	 * @param int|null    $run_late_from  Instant T the run-late offset was set at, or null.
	 * @param int         $run_late_by    Offset X in seconds, zero or more.
	 *
	 * @throws InvalidArgumentException When the offset is negative.
	 */
	public function __construct(
		public readonly IntervalSet $working_hours,
		public readonly IntervalSet $breaks = new IntervalSet(),
		public readonly IntervalSet $leave = new IntervalSet(),
		public readonly IntervalSet $blocked = new IntervalSet(),
		?int $run_late_from = null,
		int $run_late_by = 0
	) {
		if ( $run_late_by < 0 ) {
			$error = new InvalidArgumentException( 'Run-late offset must not be negative.' );
			throw $error;
		}
		$this->run_late = null !== $run_late_from && $run_late_by > 0
			? new Interval( $run_late_from, $run_late_from + $run_late_by )
			: null;
	}

	/**
	 * Working hours minus breaks, leave, blocked time and the run-late window.
	 */
	public function free(): IntervalSet {
		$busy = $this->breaks->union( $this->leave )->union( $this->blocked );
		if ( null !== $this->run_late ) {
			$busy = $busy->union( new IntervalSet( $this->run_late ) );
		}
		return $this->working_hours->subtract( $busy );
	}
}
