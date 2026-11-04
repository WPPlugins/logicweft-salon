<?php
/**
 * A waitlist entry that fits a freed interval (ADR-030).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * The matched entry, its chain start and the staff per service in chain order.
 */
final class WaitlistMatch {

	/**
	 * Creates the match.
	 *
	 * @param WaitlistEntry           $entry Matched entry.
	 * @param int                     $start Chain start (UTC seconds).
	 * @param array<int, ServiceSpec> $chain Services in chain order, keyed by basket position.
	 * @param int[]                   $staff Staff id per chain position.
	 */
	public function __construct(
		public readonly WaitlistEntry $entry,
		public readonly int $start,
		public readonly array $chain,
		public readonly array $staff,
	) {
	}
}
