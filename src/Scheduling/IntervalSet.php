<?php
/**
 * Normalised set of half-open intervals (ADR-003).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Immutable set of intervals kept sorted, non-overlapping and non-touching.
 */
final class IntervalSet {

	/**
	 * Normalised intervals.
	 *
	 * @var list<Interval>
	 */
	private array $intervals;

	/**
	 * Creates the set; overlapping or touching intervals are merged.
	 *
	 * @param Interval ...$intervals Intervals in any order.
	 */
	public function __construct( Interval ...$intervals ) {
		usort(
			$intervals,
			static fn ( Interval $a, Interval $b ): int => $a->start <=> $b->start
		);
		$merged = array();
		foreach ( $intervals as $interval ) {
			$last = array_key_last( $merged );
			if ( null !== $last && $merged[ $last ]->overlaps_or_touches( $interval ) ) {
				$merged[ $last ] = new Interval( $merged[ $last ]->start, max( $merged[ $last ]->end, $interval->end ) );
				continue;
			}
			$merged[] = $interval;
		}
		$this->intervals = $merged;
	}

	/**
	 * The intervals, sorted.
	 *
	 * @return list<Interval>
	 */
	public function to_array(): array {
		return $this->intervals;
	}

	/**
	 * Whether the set covers no time.
	 */
	public function is_empty(): bool {
		return array() === $this->intervals;
	}

	/**
	 * Total covered seconds.
	 */
	public function length(): int {
		return array_sum( array_map( static fn ( Interval $i ): int => $i->length(), $this->intervals ) );
	}

	/**
	 * Whether $interval lies entirely inside one interval of the set.
	 *
	 * @param Interval $interval Interval to test.
	 */
	public function contains( Interval $interval ): bool {
		foreach ( $this->intervals as $own ) {
			if ( $own->contains( $interval ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Time covered by either set.
	 *
	 * @param IntervalSet $other Other set.
	 */
	public function union( IntervalSet $other ): IntervalSet {
		return new IntervalSet( ...$this->intervals, ...$other->intervals );
	}

	/**
	 * Time covered by both sets.
	 *
	 * @param IntervalSet $other Other set.
	 */
	public function intersect( IntervalSet $other ): IntervalSet {
		$parts = array();
		$i     = 0;
		$j     = 0;
		$a     = $this->intervals;
		$b     = $other->intervals;
		$a_end = count( $a );
		$b_end = count( $b );
		while ( $i < $a_end && $j < $b_end ) {
			$common = $a[ $i ]->intersect( $b[ $j ] );
			if ( null !== $common ) {
				$parts[] = $common;
			}
			if ( $a[ $i ]->end < $b[ $j ]->end ) {
				++$i;
			} else {
				++$j;
			}
		}
		return new IntervalSet( ...$parts );
	}

	/**
	 * Time covered by this set and not by $other.
	 *
	 * @param IntervalSet $other Set to remove.
	 */
	public function subtract( IntervalSet $other ): IntervalSet {
		$parts = $this->intervals;
		foreach ( $other->intervals as $cut ) {
			$next = array();
			foreach ( $parts as $part ) {
				array_push( $next, ...$part->subtract( $cut ) );
			}
			$parts = $next;
		}
		return new IntervalSet( ...$parts );
	}

	/**
	 * Whole steps of every interval, each interval split from its own start.
	 *
	 * @param int $step Step in seconds, positive.
	 * @return list<Interval>
	 */
	public function split( int $step ): array {
		$steps = array();
		foreach ( $this->intervals as $interval ) {
			array_push( $steps, ...$interval->split( $step ) );
		}
		return $steps;
	}

	/**
	 * Value equality.
	 *
	 * @param IntervalSet $other Other set.
	 */
	public function equals( IntervalSet $other ): bool {
		if ( count( $this->intervals ) !== count( $other->intervals ) ) {
			return false;
		}
		foreach ( $this->intervals as $k => $interval ) {
			if ( ! $interval->equals( $other->intervals[ $k ] ) ) {
				return false;
			}
		}
		return true;
	}
}
