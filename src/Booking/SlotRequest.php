<?php
/**
 * One slot search, as an add-on sees it.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Scheduling\BookingRules;
use LogicWeft\Salon\Scheduling\ScheduleRepository;
use LogicWeft\Salon\Scheduling\ServiceSpec;

/**
 * What `logicweft_salon/booking/search` receives (ADR-070 §2): the widget's basket and options, and what Free worked
 * out for it (each line's spec and eligible staff, the booking rules), so an add-on can search with the engine's own
 * classes (GroupSearch, ClassSearch, RecurringSearch) over the same free time.
 */
final class SlotRequest {

	/**
	 * Constructor.
	 *
	 * @param array<int, array{service: int, variant?: int, addons?: int[]}> $basket      Lines in basket order.
	 * @param int                                                            $staff_id    Stylist asked for, 0 for anyone.
	 * @param string                                                         $from        First date, "Y-m-d" in location time.
	 * @param int                                                            $days        Number of dates.
	 * @param array<string, mixed>                                           $options     Sanitized add-on options (BookingOptions).
	 * @param int                                                            $location    Location.
	 * @param int                                                            $now         Current instant, UTC seconds.
	 * @param ServiceSpec[]                                                  $specs       Spec per basket line, filtered.
	 * @param array<int[]>                                                   $eligible    Eligible staff per basket line.
	 * @param BookingRules                                                   $rules       The basket's booking rules.
	 * @param array<int, BookingRules>                                       $staff_rules Per-staff overrides.
	 * @param ScheduleRepository                                             $repository  Free time for staff and resources.
	 */
	public function __construct(
		public readonly array $basket,
		public readonly int $staff_id,
		public readonly string $from,
		public readonly int $days,
		public readonly array $options,
		public readonly int $location,
		public readonly int $now,
		public readonly array $specs,
		public readonly array $eligible,
		public readonly BookingRules $rules,
		public readonly array $staff_rules,
		public readonly ScheduleRepository $repository,
	) {
	}
}
