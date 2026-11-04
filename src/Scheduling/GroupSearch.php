<?php
/**
 * Group bookings: a party of N at one start, each with their own staff (plan 1.8, ADR-024).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Filters a single-service search to starts that seat the whole party.
 */
final class GroupSearch {

	/**
	 * Creates the search.
	 *
	 * @param SlotSearch $search Single-service search.
	 */
	public function __construct( private readonly SlotSearch $search ) {
	}

	/**
	 * Starts where every member of the party gets their own staff (and resource unit).
	 *
	 * @param ServiceSpec             $service      The service each member books.
	 * @param int                     $party        Party size, 1 or more.
	 * @param array<int, IntervalSet> $free         Free staff time keyed by staff id.
	 * @param int                     $now          Current instant.
	 * @param int                     $anchor       Grid origin.
	 * @param int|null                $service_step The service's own step, or null.
	 * @param array<int, IntervalSet> $resources    Free resource units keyed by unit id.
	 * @throws InvalidArgumentException When the party is empty.
	 */
	public function search( ServiceSpec $service, int $party, array $free, int $now, int $anchor, ?int $service_step = null, array $resources = array() ): SlotSet {
		if ( $party < 1 ) {
			$error = new InvalidArgumentException( 'Party size must be at least 1.' );
			throw $error;
		}
		$single = $this->search->search( $service, $free, $now, $anchor, $service_step, $resources );
		$slots  = array();
		$units  = array();
		foreach ( $single->to_array() as $start => $staff ) {
			if ( count( $staff ) < $party * $service->staff_count ) {
				continue;
			}
			if ( null !== $service->resource_type && count( $single->resources_at( $start ) ) < $party ) {
				continue;
			}
			$slots[ $start ] = $staff;
			$units[ $start ] = $single->resources_at( $start );
		}
		return new SlotSet( $slots, $units );
	}

	/**
	 * Splits a start's free staff into one list per member.
	 *
	 * @param ServiceSpec         $service  The service.
	 * @param int                 $party    Party size.
	 * @param int[]               $staff    Staff free for the start (SlotSet::staff_at()).
	 * @param AnyoneAssigner|null $assigner Order to pick in, or ascending id.
	 * @return array<int, int[]> Staff ids per member, empty when the party does not fit.
	 */
	public static function assign( ServiceSpec $service, int $party, array $staff, ?AnyoneAssigner $assigner = null ): array {
		$need = $party * $service->staff_count;
		if ( $party < 1 ) {
			return array();
		}
		if ( null === $assigner ) {
			$staff = array_values( array_unique( $staff ) );
			sort( $staff );
			$picked = array_slice( $staff, 0, $need );
		} else {
			$picked = $assigner->pick( $staff, $need );
		}
		if ( count( $picked ) < $need ) {
			return array();
		}
		return array_chunk( $picked, $service->staff_count );
	}
}
