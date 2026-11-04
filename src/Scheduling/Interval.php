<?php
/**
 * Half-open time interval [start, end) in UTC Unix seconds (ADR-003).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Immutable, non-empty half-open interval.
 */
final class Interval {

	/**
	 * Inclusive start, UTC Unix seconds.
	 *
	 * @var int
	 */
	public readonly int $start;

	/**
	 * Exclusive end, UTC Unix seconds.
	 *
	 * @var int
	 */
	public readonly int $end;

	/**
	 * Creates the interval.
	 *
	 * @param int $start Inclusive start.
	 * @param int $end   Exclusive end, greater than $start.
	 *
	 * @throws InvalidArgumentException When the interval would be empty or reversed.
	 */
	public function __construct( int $start, int $end ) {
		if ( $end <= $start ) {
			$error = new InvalidArgumentException( 'Interval end must be after its start.' );
			throw $error;
		}
		$this->start = $start;
		$this->end   = $end;
	}

	/**
	 * Length in seconds.
	 */
	public function length(): int {
		return $this->end - $this->start;
	}

	/**
	 * Whether the two intervals share at least one second.
	 *
	 * @param Interval $other Other interval.
	 */
	public function overlaps( Interval $other ): bool {
		return $this->start < $other->end && $other->start < $this->end;
	}

	/**
	 * Whether the two intervals overlap or touch end to start.
	 *
	 * @param Interval $other Other interval.
	 */
	public function overlaps_or_touches( Interval $other ): bool {
		return $this->start <= $other->end && $other->start <= $this->end;
	}

	/**
	 * Whether $other lies entirely inside this interval.
	 *
	 * @param Interval $other Other interval.
	 */
	public function contains( Interval $other ): bool {
		return $this->start <= $other->start && $other->end <= $this->end;
	}

	/**
	 * The common part, or null when there is none.
	 *
	 * @param Interval $other Other interval.
	 */
	public function intersect( Interval $other ): ?Interval {
		$start = max( $this->start, $other->start );
		$end   = min( $this->end, $other->end );
		return $end > $start ? new Interval( $start, $end ) : null;
	}

	/**
	 * This interval minus $other: zero, one or two intervals, in order.
	 *
	 * @param Interval $other Interval to remove.
	 * @return list<Interval>
	 */
	public function subtract( Interval $other ): array {
		if ( ! $this->overlaps( $other ) ) {
			return array( $this );
		}
		$parts = array();
		if ( $other->start > $this->start ) {
			$parts[] = new Interval( $this->start, $other->start );
		}
		if ( $other->end < $this->end ) {
			$parts[] = new Interval( $other->end, $this->end );
		}
		return $parts;
	}

	/**
	 * Consecutive whole steps from the start; a shorter remainder is dropped.
	 *
	 * @param int $step Step in seconds, positive.
	 * @return list<Interval>
	 *
	 * @throws InvalidArgumentException When the step is not positive.
	 */
	public function split( int $step ): array {
		if ( $step <= 0 ) {
			$error = new InvalidArgumentException( 'Split step must be positive.' );
			throw $error;
		}
		$parts = array();
		for ( $at = $this->start; $at + $step <= $this->end; $at += $step ) {
			$parts[] = new Interval( $at, $at + $step );
		}
		return $parts;
	}

	/**
	 * Value equality.
	 *
	 * @param Interval $other Other interval.
	 */
	public function equals( Interval $other ): bool {
		return $this->start === $other->start && $this->end === $other->end;
	}
}
