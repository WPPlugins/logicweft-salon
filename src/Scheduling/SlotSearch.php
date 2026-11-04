<?php
/**
 * Single-service slot search (plan 1.4, ADR-009; multi-staff and resources plan 1.6, ADR-015).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Free intervals × ServiceSpec × BookingRules → SlotSet.
 */
final class SlotSearch {

	/**
	 * Creates the search.
	 *
	 * @param BookingRules             $rules       Lead time, horizon and default step; apply a service override with BookingRules::with().
	 * @param array<int, BookingRules> $staff_rules Per-staff lead time and horizon overrides keyed by staff id; the stricter window wins (ADR-047).
	 */
	public function __construct( private readonly BookingRules $rules, private readonly array $staff_rules = array() ) {
	}

	/**
	 * Bookable starts for one service.
	 *
	 * @param ServiceSpec             $service      The service.
	 * @param array<int, IntervalSet> $free         Free staff time keyed by staff id, bookings already removed.
	 * @param int                     $now          Current instant (UTC seconds).
	 * @param int                     $anchor       Grid origin, e.g. the location-day's local midnight.
	 * @param int|null                $service_step The service's own step in seconds, or null.
	 * @param array<int, IntervalSet> $resources    Free time of each resource unit of the service's type, keyed by unit id, bookings removed.
	 */
	public function search( ServiceSpec $service, array $free, int $now, int $anchor, ?int $service_step = null, array $resources = array() ): SlotSet {
		if ( null !== $service->resource_type && array() === $resources ) {
			return new SlotSet();
		}
		$step  = $this->rules->step_for( $service_step );
		$slots = array();
		foreach ( $free as $staff_id => $set ) {
			$rules    = $this->rules->for_staff( $this->staff_rules, (int) $staff_id );
			$earliest = $now + $rules->lead_time;
			$latest   = $now + $rules->horizon;
			$spec     = $service->staff_count > 1 ? $service : $service->for_staff( $staff_id );
			foreach ( $set->to_array() as $interval ) {
				$from = max( $earliest, $interval->start + $spec->buffer_before );
				for ( $start = self::align( $from, $anchor, $step ); $start < $latest && $start < $interval->end; $start += $step ) {
					if ( self::fits( $spec, $set, $start ) ) {
						$slots[ $start ][] = $staff_id;
					}
				}
			}
		}
		$units = array();
		foreach ( $slots as $start => $staff ) {
			if ( count( array_unique( $staff ) ) < $service->staff_count ) {
				unset( $slots[ $start ] );
				continue;
			}
			if ( null === $service->resource_type ) {
				continue;
			}
			$units[ $start ] = self::free_units( $service, $resources, $start );
			if ( array() === $units[ $start ] ) {
				unset( $slots[ $start ], $units[ $start ] );
			}
		}
		return new SlotSet( $slots, $units );
	}

	/**
	 * Resource units free for the whole footprint, processing gap included.
	 *
	 * @param ServiceSpec             $service   The service.
	 * @param array<int, IntervalSet> $resources Free time by unit id.
	 * @param int                     $start     Client start.
	 * @return int[]
	 */
	public static function free_units( ServiceSpec $service, array $resources, int $start ): array {
		$held = $service->footprint( $start );
		$ids  = array();
		foreach ( $resources as $id => $set ) {
			if ( $set->contains( $held ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Whether every part of the stylist's busy time lies in free time.
	 *
	 * @param ServiceSpec $spec  Spec for one staff member.
	 * @param IntervalSet $free  Their free time.
	 * @param int         $start Client start.
	 */
	public static function fits( ServiceSpec $spec, IntervalSet $free, int $start ): bool {
		foreach ( $spec->staff_busy( $start )->to_array() as $busy ) {
			if ( ! $free->contains( $busy ) ) {
				return false;
			}
		}
		return true;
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
