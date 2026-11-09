<?php
/**
 * A basket's bookable starts on one location-day (plan B3, ADR-019).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use DateTimeImmutable;

/**
 * Reads free time through a ScheduleRepository and runs SlotSearch (one service) or ChainSearch (several).
 */
final class Availability {

	/**
	 * Creates the reader.
	 *
	 * @param ScheduleRepository       $repository  Storage.
	 * @param BookingRules             $rules       Lead time, horizon and step, with the basket's service override applied.
	 * @param array<int, BookingRules> $staff_rules Per-staff overrides keyed by staff id; the stricter window wins (ADR-047).
	 */
	public function __construct( private readonly ScheduleRepository $repository, private readonly BookingRules $rules, private readonly array $staff_rules = array() ) {
	}

	/**
	 * Bookable starts on one date.
	 *
	 * Each row's `staff` is, for one service, every staff member who can take that start (ascending); for a chain,
	 * the staff member assigned to each service in chain order (ChainSearch::order()). `end` is when the client
	 * leaves, with the first listed staff member's durations (the service's own for a team service, which ignores
	 * overrides, ADR-015). `resources` lists the room or device units free for a one-service start (empty for a chain
	 * or a service without one), so the booking can hold one (ADR-069).
	 *
	 * @param int           $location_id Location.
	 * @param string        $date        "Y-m-d" in location time.
	 * @param ServiceSpec[] $basket      Services in basket order.
	 * @param array<int[]>  $eligible    Eligible staff ids per basket position.
	 * @param int|null      $staff       Staff member the client asked for, or null for anyone.
	 * @param int           $now         Current instant (UTC seconds).
	 * @param int|null      $step        The first service's own step in seconds, or null.
	 * @return array<int, array{start: int, end: int, staff: int[], resources: int[]}>
	 */
	public function day( int $location_id, string $date, array $basket, array $eligible, ?int $staff, int $now, ?int $step = null ): array {
		$basket = array_values( $basket );
		if ( array() === $basket ) {
			return array();
		}
		$ids = array();
		// A team service keeps every eligible stylist: the one asked for leads, the rest come from the others (ADR-069).
		$team = 1 === count( $basket ) && $basket[0]->staff_count > 1;
		foreach ( $basket as $i => $service ) {
			$eligible[ $i ] = array_values( array_map( 'intval', $eligible[ $i ] ?? array() ) );
			if ( null !== $staff && ! in_array( $staff, $eligible[ $i ], true ) ) {
				$eligible[ $i ] = array();
			} elseif ( null !== $staff && ! $team ) {
				$eligible[ $i ] = array( $staff );
			}
			if ( array() === $eligible[ $i ] ) {
				return array();
			}
			$ids = array_merge( $ids, $eligible[ $i ] );
		}
		$ids    = array_values( array_unique( $ids ) );
		$anchor = ( new DateTimeImmutable( $date . ' 00:00:00', $this->repository->timezone( $location_id ) ) )->getTimestamp();
		$free   = $this->repository->free_staff_time( $location_id, $date, $ids );
		$rows   = array();

		if ( 1 === count( $basket ) ) {
			$service = $basket[0];
			$mine    = array_intersect_key( $free, array_flip( $eligible[0] ) );
			$units   = null === $service->resource_type ? array() : $this->repository->free_resource_units( $location_id, $date, $service->resource_type );
			$slots   = ( new SlotSearch( $this->rules, $this->staff_rules ) )->search( $service, $mine, $now, $anchor, $step, $units );
			foreach ( $slots->starts() as $start ) {
				$who = $slots->staff_at( $start );
				if ( $team && null !== $staff ) {
					if ( ! in_array( $staff, $who, true ) ) {
						continue;
					}
					$who = array_values( array_merge( array( $staff ), array_diff( $who, array( $staff ) ) ) );
				}
				$spec   = $service->staff_count > 1 ? $service : $service->for_staff( $who[0] );
				$rows[] = array(
					'start'     => $start,
					'end'       => $start + $spec->duration(),
					'staff'     => $who,
					'resources' => $slots->resources_at( $start ),
				);
			}
			return $rows;
		}

		$order = ChainSearch::order( $basket );
		$chain = array_values( $order );
		$lists = array();
		foreach ( array_keys( $order ) as $position ) {
			$lists[] = $eligible[ $position ];
		}
		$slots = ( new ChainSearch( $this->rules ) )->search( $chain, $free, $lists, $now, $anchor, $staff, $step );
		foreach ( $slots->to_array() as $start => $who ) {
			if ( ! self::chain_allowed( $this->rules, $this->staff_rules, $who, $start, $now ) ) {
				continue;
			}
			$end = $start;
			foreach ( $chain as $i => $service ) {
				$end += $service->for_staff( $who[ $i ] )->duration();
			}
			$rows[] = array(
				'start'     => $start,
				'end'       => $end,
				'staff'     => $who,
				'resources' => array(),
			);
		}
		return $rows;
	}

	/**
	 * Whether every staff member in a chain may take a start under their own window (ADR-047, ADR-049).
	 *
	 * @param BookingRules             $rules       The basket's rules.
	 * @param array<int, BookingRules> $staff_rules Per-staff overrides.
	 * @param int[]                    $who         Staff per chain position.
	 * @param int                      $start       Client start.
	 * @param int                      $now         Current instant.
	 */
	public static function chain_allowed( BookingRules $rules, array $staff_rules, array $who, int $start, int $now ): bool {
		foreach ( array_unique( $who ) as $id ) {
			if ( ! $rules->for_staff( $staff_rules, (int) $id )->allows( $start, $now ) ) {
				return false;
			}
		}
		return true;
	}
}
