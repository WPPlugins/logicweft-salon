<?php
/**
 * What the availability engine reads from storage (docs/plan.md "Scheduling engine").
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use DateTimeZone;

/**
 * Persistence behind the engine, so it is tested with in-memory fixtures and run against the logicweft_salon_* tables.
 * LogicWeft\Salon\Storage\MysqlScheduleRepository implements it against the logicweft_salon_* tables (plan 1.14, ADR-021).
 */
interface ScheduleRepository {

	/**
	 * The location's time zone.
	 *
	 * @param int $location_id Location.
	 */
	public function timezone( int $location_id ): DateTimeZone;

	/**
	 * Each staff member's free time on one location date: opening hours ∩ working hours, minus breaks, leave,
	 * blocked time and existing bookings' staff-busy time (ADR-009).
	 *
	 * @param int    $location_id Location.
	 * @param string $date        "Y-m-d" in location time.
	 * @param int[]  $staff_ids   Staff to read.
	 * @return array<int, IntervalSet> Keyed by staff id; staff with no free time may be left out.
	 */
	public function free_staff_time( int $location_id, string $date, array $staff_ids ): array;

	/**
	 * Free time of each resource unit of one type on one location date: opening hours minus bookings that hold
	 * the resource, buffers included (ADR-015). A resource of capacity N is N units.
	 *
	 * @param int    $location_id Location.
	 * @param string $date        "Y-m-d" in location time.
	 * @param string $type        Resource type.
	 * @return array<int, IntervalSet> Keyed by unit id.
	 */
	public function free_resource_units( int $location_id, string $date, string $type ): array;
}
