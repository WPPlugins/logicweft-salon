<?php
/**
 * Waitlist matcher (plan 1.10, ADR-030).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Finds the first waitlist entry whose basket fits a freed interval.
 */
final class WaitlistMatcher {

	/**
	 * Creates the matcher.
	 *
	 * @param ChainSearch $search Chain search.
	 */
	public function __construct( private readonly ChainSearch $search ) {
	}

	/**
	 * First entry, in joining order, with a chain that starts inside the freed interval.
	 *
	 * @param Interval                $freed   The freed interval.
	 * @param WaitlistEntry[]         $entries Waiting entries.
	 * @param array<int, IntervalSet> $free    Free time by staff, the freed booking given back.
	 * @param int                     $now     Current instant (UTC seconds).
	 * @param int                     $anchor  Grid origin.
	 */
	public function match( Interval $freed, array $entries, array $free, int $now, int $anchor ): ?WaitlistMatch {
		usort( $entries, static fn ( WaitlistEntry $a, WaitlistEntry $b ): int => array( $a->joined_at, $a->id ) <=> array( $b->joined_at, $b->id ) );
		foreach ( $entries as $entry ) {
			if ( ! $entry->window->overlaps( $freed ) ) {
				continue;
			}
			$found = $this->fit( $freed, $entry, $free, $now, $anchor );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Earliest chain start for one entry inside the freed interval, or null.
	 *
	 * @param Interval                $freed  Freed interval.
	 * @param WaitlistEntry           $entry  Entry.
	 * @param array<int, IntervalSet> $free   Free time by staff.
	 * @param int                     $now    Current instant.
	 * @param int                     $anchor Grid origin.
	 */
	private function fit( Interval $freed, WaitlistEntry $entry, array $free, int $now, int $anchor ): ?WaitlistMatch {
		$chain    = ChainSearch::order( $entry->basket );
		$eligible = array();
		foreach ( array_keys( $chain ) as $position ) {
			$eligible[] = $entry->eligible[ $position ] ?? array();
		}
		$window = new IntervalSet( $entry->window );
		$inside = array();
		foreach ( $free as $id => $set ) {
			$inside[ $id ] = $set->intersect( $window );
		}
		$slots = $this->search->search( array_values( $chain ), $inside, $eligible, $now, $anchor, $entry->staff );
		foreach ( $slots->to_array() as $start => $staff ) {
			if ( $start >= $freed->end ) {
				break;
			}
			if ( $start >= $freed->start ) {
				return new WaitlistMatch( $entry, $start, $chain, $staff );
			}
		}
		return null;
	}
}
