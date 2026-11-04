<?php
/**
 * What one service needs from the schedule (plan 1.3, ADR-006).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Immutable service inputs. Free leaves the gap, resource type and staff count at
 * their defaults; Pro fills them through hooks (ADR-005, ADR-006).
 */
final class ServiceSpec {

	/**
	 * Required skill keys; a staff member qualifies when they have all of them.
	 *
	 * @var list<string>
	 */
	public readonly array $required_skills;

	/**
	 * Base price as a decimal string.
	 *
	 * @var string
	 */
	public readonly string $price;

	/**
	 * Overrides keyed by staff id.
	 *
	 * @var array<int, StaffOverride>
	 */
	private array $overrides;

	/**
	 * Creates the spec.
	 *
	 * @param ServiceTiming             $timing          Active, gap and finish.
	 * @param string                    $price           Decimal price string.
	 * @param int                       $buffer_before   Seconds blocked before the client's time.
	 * @param int                       $buffer_after    Seconds blocked after the client's time.
	 * @param string[]                  $required_skills Skill keys.
	 * @param string|null               $resource_type   Resource type consumed, or null.
	 * @param int                       $staff_count     Staff needed at the same time, 1 or more.
	 * @param array<int, StaffOverride> $overrides       Per-staff overrides keyed by staff id.
	 *
	 * @throws InvalidArgumentException When an input is out of range.
	 */
	public function __construct(
		public readonly ServiceTiming $timing,
		string $price = '0',
		public readonly int $buffer_before = 0,
		public readonly int $buffer_after = 0,
		array $required_skills = array(),
		public readonly ?string $resource_type = null,
		public readonly int $staff_count = 1,
		array $overrides = array()
	) {
		if ( $buffer_before < 0 || $buffer_after < 0 ) {
			$error = new InvalidArgumentException( 'Buffers must not be negative.' );
			throw $error;
		}
		if ( $staff_count < 1 ) {
			$error = new InvalidArgumentException( 'Staff count must be at least 1.' );
			throw $error;
		}
		if ( '' === $resource_type ) {
			$error = new InvalidArgumentException( 'Resource type must be null or non-empty.' );
			throw $error;
		}
		foreach ( $overrides as $override ) {
			if ( null !== $override->timing && $timing->has_gap() && ! $override->timing->has_gap() ) {
				$error = new InvalidArgumentException( 'An override on a service with a processing gap must give all phases.' );
				throw $error;
			}
		}
		$this->price           = Money::decimal( $price );
		$this->required_skills = array_values( array_unique( $required_skills ) );
		$this->overrides       = $overrides;
	}

	/**
	 * The spec as one staff member performs it (their overrides applied, none kept).
	 *
	 * @param int $staff_id Staff id.
	 */
	public function for_staff( int $staff_id ): self {
		$override = $this->overrides[ $staff_id ] ?? null;
		return new self(
			$override->timing ?? $this->timing,
			$override->price ?? $this->price,
			$this->buffer_before,
			$this->buffer_after,
			$this->required_skills,
			$this->resource_type,
			$this->staff_count
		);
	}

	/**
	 * Whether any staff member has an override (a "from" price or duration may vary).
	 */
	public function has_overrides(): bool {
		return array() !== $this->overrides;
	}

	/**
	 * Client time in seconds; buffers are not client time.
	 */
	public function duration(): int {
		return $this->timing->duration();
	}

	/**
	 * The client's time for a start instant.
	 *
	 * @param int $start Start instant (UTC seconds).
	 */
	public function client_interval( int $start ): Interval {
		return new Interval( $start, $start + $this->duration() );
	}

	/**
	 * Everything the booking holds, buffers included.
	 *
	 * @param int $start Start instant (UTC seconds).
	 */
	public function footprint( int $start ): Interval {
		return new Interval( $start - $this->buffer_before, $start + $this->duration() + $this->buffer_after );
	}

	/**
	 * When the stylist is busy: the footprint minus the processing gap.
	 *
	 * @param int $start Start instant (UTC seconds).
	 */
	public function staff_busy( int $start ): IntervalSet {
		$busy = new IntervalSet( $this->footprint( $start ) );
		if ( ! $this->timing->has_gap() ) {
			return $busy;
		}
		$gap_start = $start + $this->timing->active;
		return $busy->subtract( new IntervalSet( new Interval( $gap_start, $gap_start + $this->timing->gap ) ) );
	}
}
