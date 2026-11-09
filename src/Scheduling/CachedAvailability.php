<?php
/**
 * Availability cached per location-day under a write version (plan 1.12, ADR-036).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use DateTimeImmutable;

/**
 * Caches a basket's whole location-day, computed without lead time or horizon, under a key holding the location,
 * the date, the store's version and a hash of the basket; the lead time and horizon are applied to the cached
 * rows on every read, so the clock moving on never stales an entry. Grid points are fixed by the day's anchor, so
 * filtering the unbounded day gives exactly the starts Availability::day() returns for the same `now`.
 */
final class CachedAvailability {

	/**
	 * Creates the reader.
	 *
	 * @param ScheduleRepository       $repository Storage.
	 * @param BookingRules             $rules      Lead time, horizon and step, with the basket's service override applied.
	 * @param SlotCacheStore           $store      Cache and version counter.
	 * @param array<int, BookingRules> $staff_rules Per-staff overrides keyed by staff id; the stricter window wins (ADR-047).
	 */
	public function __construct(
		private readonly ScheduleRepository $repository,
		private readonly BookingRules $rules,
		private readonly SlotCacheStore $store,
		private readonly array $staff_rules = array()
	) {
	}

	/**
	 * Bookable starts on one date; same contract as Availability::day().
	 *
	 * @param int           $location_id Location.
	 * @param string        $date        "Y-m-d" in location time.
	 * @param ServiceSpec[] $basket      Services in basket order.
	 * @param array<int[]>  $eligible    Eligible staff ids per basket position.
	 * @param int|null      $staff       Staff member the client asked for, or null for anyone.
	 * @param int           $now         Current instant (UTC seconds).
	 * @param int|null      $step        The first service's own step in seconds, or null.
	 * @return array<int, array{start: int, end: int, staff: int[], resources?: int[]}>
	 */
	public function day( int $location_id, string $date, array $basket, array $eligible, ?int $staff, int $now, ?int $step = null ): array {
		$key  = self::key( $location_id, $date, $this->store->version(), $basket, $eligible, $staff, $this->rules->step_for( $step ) );
		$rows = $this->store->get( $key );
		if ( null === $rows ) {
			$anchor = ( new DateTimeImmutable( $date . ' 00:00:00', $this->repository->timezone( $location_id ) ) )->getTimestamp();
			$open   = new BookingRules( $this->rules->slot_step, 0, 4 * 86400 );
			$rows   = ( new Availability( $this->repository, $open ) )->day( $location_id, $date, $basket, $eligible, $staff, $anchor - 86400, $step );
			$this->store->set( $key, $rows );
		}
		$basket = array_values( $basket );
		$out    = array();
		foreach ( $rows as $row ) {
			if ( ! $this->rules->allows( $row['start'], $now ) ) {
				continue;
			}
			if ( count( $basket ) > 1 ) {
				if ( Availability::chain_allowed( $this->rules, $this->staff_rules, $row['staff'], $row['start'], $now ) ) {
					$out[] = $row;
				}
				continue;
			}
			// One service: drop the staff whose own window excludes this start; the end follows the first left.
			$who = array_values( array_filter( $row['staff'], fn( int $id ): bool => $this->rules->for_staff( $this->staff_rules, $id )->allows( $row['start'], $now ) ) );
			if ( count( $who ) < max( 1, $basket[0]->staff_count ) ) {
				continue;
			}
			if ( $who !== $row['staff'] ) {
				$row['staff'] = $who;
				$row['end']   = $row['start'] + $basket[0]->for_staff( $who[0] )->duration();
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * The cache key: location, date and version readable, the request hashed.
	 *
	 * @param int           $location_id Location.
	 * @param string        $date        Date.
	 * @param int           $version     Store version.
	 * @param ServiceSpec[] $basket      Services.
	 * @param array<int[]>  $eligible    Eligible staff per position.
	 * @param int|null      $staff       Forced staff.
	 * @param int           $step        Effective step.
	 */
	public static function key( int $location_id, string $date, int $version, array $basket, array $eligible, ?int $staff, int $step ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hashing value objects, never unserialized.
		$request = md5( serialize( array( array_values( $basket ), $eligible, $staff, $step ) ) );
		return $location_id . '_' . $date . '_' . $version . '_' . $request;
	}
}
