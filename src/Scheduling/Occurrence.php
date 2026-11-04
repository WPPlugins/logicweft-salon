<?php
/**
 * One generated occurrence of a recurring series (plan 1.9, ADR-027).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Index, start, staff, local date, and whether an exception changed it.
 */
final class Occurrence {

	/**
	 * Creates the occurrence.
	 *
	 * @param int    $index    Zero-based index in the series.
	 * @param int    $start    Start instant (UTC seconds).
	 * @param int    $staff_id Staff member.
	 * @param string $date     "Y-m-d" of the start in location time.
	 * @param int    $anchor   Local midnight of that date (UTC seconds), the slot grid origin.
	 * @param bool   $changed  Whether an exception moved it.
	 */
	public function __construct(
		public readonly int $index,
		public readonly int $start,
		public readonly int $staff_id,
		public readonly string $date,
		public readonly int $anchor,
		public readonly bool $changed = false
	) {
	}
}
