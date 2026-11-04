<?php
/**
 * A client waiting for a slot (plan 1.10, ADR-030).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Immutable waitlist entry: basket, staff, window and when the client joined.
 */
final class WaitlistEntry {

	/**
	 * Creates the entry.
	 *
	 * @param int           $id        Entry id.
	 * @param ServiceSpec[] $basket    Services as added.
	 * @param array<int[]>  $eligible  Eligible staff ids per basket position.
	 * @param Interval      $window    When the client can be at the salon.
	 * @param int           $joined_at When the client joined (UTC seconds).
	 * @param int|null      $staff     Staff member who must do every service, or null.
	 */
	public function __construct(
		public readonly int $id,
		public readonly array $basket,
		public readonly array $eligible,
		public readonly Interval $window,
		public readonly int $joined_at,
		public readonly ?int $staff = null,
	) {
	}
}
