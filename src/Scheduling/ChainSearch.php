<?php
/**
 * Multi-service chain search (plan 1.5, ADR-012).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Back-to-back slots for a basket, one staff member or one per service.
 */
final class ChainSearch {

	/**
	 * Creates the search.
	 *
	 * @param BookingRules $rules Lead time, horizon and default step.
	 */
	public function __construct( private readonly BookingRules $rules ) {
	}

	/**
	 * Chain order: services with a processing gap first, otherwise basket order (stable).
	 *
	 * @param ServiceSpec[] $basket Services as added.
	 * @return array<int, ServiceSpec> Services keyed by basket position, in chain order.
	 */
	public static function order( array $basket ): array {
		$gap  = array();
		$rest = array();
		foreach ( array_values( $basket ) as $i => $service ) {
			if ( $service->timing->has_gap() ) {
				$gap[ $i ] = $service;
			} else {
				$rest[ $i ] = $service;
			}
		}
		return $gap + $rest;
	}

	/**
	 * Bookable chain starts.
	 *
	 * @param ServiceSpec[]           $chain        Services in chain order (see order()).
	 * @param array<int, IntervalSet> $free         Free staff time keyed by staff id, bookings already removed.
	 * @param array<int[]>            $eligible     Eligible staff ids per chain position.
	 * @param int                     $now          Current instant (UTC seconds).
	 * @param int                     $anchor       Grid origin, e.g. the location-day's local midnight.
	 * @param int|null                $forced_staff Staff member who must do every service, or null.
	 * @param int|null                $service_step The first service's own step in seconds, or null.
	 */
	public function search( array $chain, array $free, array $eligible, int $now, int $anchor, ?int $forced_staff = null, ?int $service_step = null ): ChainSlotSet {
		$chain = array_values( $chain );
		if ( array() === $chain ) {
			return new ChainSlotSet( $chain );
		}
		foreach ( $chain as $service ) {
			if ( $service->staff_count > 1 || null !== $service->resource_type ) {
				return new ChainSlotSet( $chain ); // ADR-015: booked on their own, not chained.
			}
		}
		$candidates = array();
		foreach ( $chain as $i => $service ) {
			$ids = array_values( array_filter( $eligible[ $i ] ?? array(), static fn ( int $id ): bool => isset( $free[ $id ] ) ) );
			if ( null !== $forced_staff ) {
				$ids = in_array( $forced_staff, $ids, true ) ? array( $forced_staff ) : array();
			}
			sort( $ids );
			if ( array() === $ids ) {
				return new ChainSlotSet( $chain );
			}
			$candidates[ $i ] = $ids;
		}
		$step     = $this->rules->step_for( $service_step );
		$earliest = $now + $this->rules->lead_time;
		$latest   = $now + $this->rules->horizon;
		$bounds   = self::bounds( $free );
		$slots    = array();
		if ( null === $bounds ) {
			return new ChainSlotSet( $chain );
		}
		$from = max( $earliest, $bounds[0] );
		$end  = min( $latest, $bounds[1] );
		for ( $start = self::align( $from, $anchor, $step ); $start < $end; $start += $step ) {
			$assignment = $this->assign( $chain, $free, $candidates, $start );
			if ( null !== $assignment ) {
				$slots[ $start ] = $assignment;
			}
		}
		return new ChainSlotSet( $chain, $slots );
	}

	/**
	 * First assignment for a start: one person for everything, else depth-first by id.
	 *
	 * @param ServiceSpec[]           $chain      Chain.
	 * @param array<int, IntervalSet> $free       Free time by staff.
	 * @param array<int[]>            $candidates Eligible ids per position, ascending.
	 * @param int                     $start      Chain start.
	 * @return int[]|null
	 */
	private function assign( array $chain, array $free, array $candidates, int $start ): ?array {
		$common = $candidates[0];
		foreach ( $candidates as $ids ) {
			$common = array_values( array_intersect( $common, $ids ) );
		}
		foreach ( $common as $id ) {
			$one = self::walk( $chain, $free, array_fill( 0, count( $chain ), array( $id ) ), $start, 0, array() );
			if ( null !== $one ) {
				return $one;
			}
		}
		return self::walk( $chain, $free, $candidates, $start, 0, array() );
	}

	/**
	 * Depth-first search over positions.
	 *
	 * The previous part's buffer after is held back: it is checked only when the next part goes
	 * to someone else or the chain ends, so the same person can continue without it.
	 *
	 * @param ServiceSpec[]           $chain      Chain.
	 * @param array<int, IntervalSet> $free       Free time by staff, earlier parts removed.
	 * @param array<int[]>            $candidates Eligible ids per position.
	 * @param int                     $at         This position's client start.
	 * @param int                     $i          Position.
	 * @param int[]                   $picked     Staff per earlier position.
	 * @param int                     $after      Previous part's buffer after, in seconds.
	 * @return int[]|null
	 */
	private static function walk( array $chain, array $free, array $candidates, int $at, int $i, array $picked, int $after = 0 ): ?array {
		$prev = $picked[ $i - 1 ] ?? null;
		if ( count( $chain ) === $i ) {
			return self::settle( $free, $prev, $at, $after ) ? $picked : null;
		}
		foreach ( $candidates[ $i ] as $id ) {
			$left = $free;
			if ( $id !== $prev ) {
				if ( ! self::settle( $left, $prev, $at, $after ) ) {
					continue;
				}
			}
			$spec = $chain[ $i ]->for_staff( $id );
			$part = new ServiceSpec( $spec->timing, $spec->price, $id === $prev ? 0 : $spec->buffer_before, 0, $spec->required_skills, $spec->resource_type, $spec->staff_count );
			if ( ! SlotSearch::fits( $part, $left[ $id ], $at ) ) {
				continue;
			}
			$left[ $id ] = $left[ $id ]->subtract( $part->staff_busy( $at ) );
			$found       = self::walk( $chain, $left, $candidates, $at + $part->duration(), $i + 1, array_merge( $picked, array( $id ) ), $spec->buffer_after );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Claims a held-back buffer after from its staff member's free time.
	 *
	 * @param array<int, IntervalSet> $free  Free time by staff, updated in place.
	 * @param int|null                $staff Staff who owes the buffer, or null.
	 * @param int                     $at    Buffer start.
	 * @param int                     $after Buffer length in seconds.
	 */
	private static function settle( array &$free, ?int $staff, int $at, int $after ): bool {
		if ( null === $staff || 0 === $after ) {
			return true;
		}
		$buffer = new Interval( $at, $at + $after );
		if ( ! $free[ $staff ]->contains( $buffer ) ) {
			return false;
		}
		$free[ $staff ] = $free[ $staff ]->subtract( new IntervalSet( $buffer ) );
		return true;
	}

	/**
	 * Earliest start and latest end over every staff member's free time.
	 *
	 * @param array<int, IntervalSet> $free Free time by staff.
	 * @return int[]|null
	 */
	private static function bounds( array $free ): ?array {
		$lo = null;
		$hi = null;
		foreach ( $free as $set ) {
			foreach ( $set->to_array() as $interval ) {
				$lo = null === $lo ? $interval->start : min( $lo, $interval->start );
				$hi = null === $hi ? $interval->end : max( $hi, $interval->end );
			}
		}
		return null === $lo ? null : array( $lo, $hi );
	}

	/**
	 * The first grid point at or after $at.
	 *
	 * @param int $at     Instant.
	 * @param int $anchor Grid origin.
	 * @param int $step   Step.
	 */
	private static function align( int $at, int $anchor, int $step ): int {
		$offset = ( $at - $anchor ) % $step;
		if ( $offset < 0 ) {
			$offset += $step;
		}
		return 0 === $offset ? $at : $at + $step - $offset;
	}
}
