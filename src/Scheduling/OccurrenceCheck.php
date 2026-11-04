<?php
/**
 * Whether one occurrence of a series is bookable (plan 1.9, ADR-027).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * The occurrence, its availability, and same-day starts with the same staff when it is not.
 */
final class OccurrenceCheck {

	/**
	 * Creates the result.
	 *
	 * @param Occurrence $occurrence   The occurrence.
	 * @param bool       $available    Whether its start is bookable with its staff.
	 * @param int[]      $alternatives Other bookable starts that day with the same staff, ascending (empty when available).
	 */
	public function __construct(
		public readonly Occurrence $occurrence,
		public readonly bool $available,
		public readonly array $alternatives = array()
	) {
	}
}
