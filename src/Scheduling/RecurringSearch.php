<?php
/**
 * Checks every occurrence of a recurring series against free time (plan 1.9, ADR-027).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Runs the single-service search per occurrence day for the occurrence's staff.
 */
final class RecurringSearch {

	/**
	 * Creates the search.
	 *
	 * @param SlotSearch $search Single-service search (its rules' horizon must cover the series).
	 */
	public function __construct( private readonly SlotSearch $search ) {
	}

	/**
	 * One check per occurrence, in index order.
	 *
	 * @param ServiceSpec     $service      The service.
	 * @param RecurringSeries $series       The series with its exceptions.
	 * @param callable        $free         fn( string $date, int[] $staff_ids ): array<int, IntervalSet>, bookings removed.
	 * @param int             $now          Current instant (UTC seconds).
	 * @param int|null        $service_step The service's own step in seconds, or null.
	 * @param callable|null   $resources    fn( string $date ): array<int, IntervalSet> free units of the service's resource type, or null.
	 * @return OccurrenceCheck[]
	 */
	public function check( ServiceSpec $service, RecurringSeries $series, callable $free, int $now, ?int $service_step = null, ?callable $resources = null ): array {
		$out = array();
		foreach ( $series->occurrences() as $occurrence ) {
			$staff = $occurrence->staff_id;
			$day   = $free( $occurrence->date, array( $staff ) );
			$mine  = isset( $day[ $staff ] ) ? array( $staff => $day[ $staff ] ) : array();
			$units = null === $resources ? array() : $resources( $occurrence->date );
			$set   = $this->search->search( $service, $mine, $now, $occurrence->anchor, $service_step, $units );
			if ( in_array( $staff, $set->staff_at( $occurrence->start ), true ) ) {
				$out[] = new OccurrenceCheck( $occurrence, true );
				continue;
			}
			$out[] = new OccurrenceCheck( $occurrence, false, $set->starts() );
		}
		return $out;
	}
}
