<?php
/**
 * A per-occurrence change to a recurring series (plan 1.9, ADR-027).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Skips one occurrence, or moves it to another start and/or staff member.
 */
final class OccurrenceException {

	/**
	 * Creates the exception.
	 *
	 * @param int      $index    Zero-based occurrence index.
	 * @param bool     $skip     Whether the occurrence is cancelled.
	 * @param int|null $start    New start instant (UTC seconds), or null to keep the rule's.
	 * @param int|null $staff_id New staff id, or null to keep the series staff.
	 * @throws InvalidArgumentException When the index is negative or a skip also moves.
	 */
	public function __construct(
		public readonly int $index,
		public readonly bool $skip = false,
		public readonly ?int $start = null,
		public readonly ?int $staff_id = null
	) {
		if ( $index < 0 ) {
			$error = new InvalidArgumentException( 'Occurrence index must not be negative.' );
			throw $error;
		}
		if ( $skip && ( null !== $start || null !== $staff_id ) ) {
			$error = new InvalidArgumentException( 'A skipped occurrence cannot also be moved.' );
			throw $error;
		}
	}

	/**
	 * Cancels one occurrence.
	 *
	 * @param int $index Occurrence index.
	 */
	public static function skip( int $index ): self {
		return new self( $index, true );
	}

	/**
	 * Moves one occurrence.
	 *
	 * @param int      $index    Occurrence index.
	 * @param int|null $start    New start, or null to keep it.
	 * @param int|null $staff_id New staff, or null to keep it.
	 */
	public static function move( int $index, ?int $start, ?int $staff_id = null ): self {
		return new self( $index, false, $start, $staff_id );
	}
}
