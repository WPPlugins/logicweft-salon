<?php
/**
 * A service's client time: active, processing gap, finish (ADR-006).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Durations in seconds (ADR-003). A service without a processing gap is all active time.
 */
final class ServiceTiming {

	/**
	 * Creates the timing.
	 *
	 * @param int $active Active time in seconds, more than zero.
	 * @param int $gap    Processing gap in seconds, when the stylist is free.
	 * @param int $finish Finish block after the gap, in seconds.
	 *
	 * @throws InvalidArgumentException When a duration is out of range.
	 */
	public function __construct(
		public readonly int $active,
		public readonly int $gap = 0,
		public readonly int $finish = 0
	) {
		if ( $active <= 0 ) {
			$error = new InvalidArgumentException( 'Active time must be more than zero.' );
			throw $error;
		}
		if ( $gap < 0 || $finish < 0 ) {
			$error = new InvalidArgumentException( 'Gap and finish must not be negative.' );
			throw $error;
		}
		if ( $gap > 0 && 0 === $finish ) {
			$error = new InvalidArgumentException( 'A processing gap needs a finish block after it.' );
			throw $error;
		}
	}

	/**
	 * Total client time: active + gap + finish.
	 */
	public function duration(): int {
		return $this->active + $this->gap + $this->finish;
	}

	/**
	 * Whether the stylist is freed during the service.
	 */
	public function has_gap(): bool {
		return $this->gap > 0;
	}
}
