<?php
/**
 * "Anyone" staff assignment (plan 1.7, ADR-018).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Orders the free staff for a start by the salon's rule and picks the first.
 */
final class AnyoneAssigner {

	public const LEAST_BOOKED = 'least_booked';
	public const ROUND_ROBIN  = 'round_robin';
	public const SENIORITY    = 'seniority';

	/**
	 * Creates the assigner.
	 *
	 * @param string          $strategy One of the class constants.
	 * @param string          $seed     Tie-break seed, e.g. location id and local date.
	 * @param array<int, int> $bookings Bookings today keyed by staff id (least_booked).
	 * @param int|null        $last     Last staff id assigned "anyone" (round_robin).
	 * @param array<int, int> $ranks    Rank keyed by staff id, lower is more senior (seniority).
	 * @throws InvalidArgumentException When the strategy is unknown.
	 */
	public function __construct(
		private readonly string $strategy,
		private readonly string $seed = '',
		private readonly array $bookings = array(),
		private readonly ?int $last = null,
		private readonly array $ranks = array()
	) {
		if ( ! in_array( $strategy, array( self::LEAST_BOOKED, self::ROUND_ROBIN, self::SENIORITY ), true ) ) {
			$error = new InvalidArgumentException( 'Unknown assignment strategy.' );
			throw $error;
		}
	}

	/**
	 * The first $count candidates in strategy order.
	 *
	 * @param int[] $candidates Staff free for the start.
	 * @param int   $count      Staff needed.
	 * @return int[]
	 */
	public function pick( array $candidates, int $count = 1 ): array {
		return array_slice( $this->order( $candidates ), 0, max( 0, $count ) );
	}

	/**
	 * Every candidate in strategy order.
	 *
	 * @param int[] $candidates Staff free for the start.
	 * @return int[]
	 */
	public function order( array $candidates ): array {
		$ids = array_values( array_unique( $candidates ) );
		sort( $ids );
		if ( self::ROUND_ROBIN === $this->strategy ) {
			if ( null === $this->last ) {
				return $ids;
			}
			$after  = array_values( array_filter( $ids, fn ( int $id ): bool => $id > $this->last ) );
			$before = array_values( array_filter( $ids, fn ( int $id ): bool => $id <= $this->last ) );
			return array_merge( $after, $before );
		}
		usort(
			$ids,
			function ( int $a, int $b ): int {
				return array( $this->key( $a ), $this->tie( $a ), $a ) <=> array( $this->key( $b ), $this->tie( $b ), $b );
			}
		);
		return $ids;
	}

	/**
	 * Primary sort key for a staff member.
	 *
	 * @param int $id Staff id.
	 */
	private function key( int $id ): int {
		if ( self::LEAST_BOOKED === $this->strategy ) {
			return $this->bookings[ $id ] ?? 0;
		}
		return $this->ranks[ $id ] ?? PHP_INT_MAX;
	}

	/**
	 * Seeded tie-break.
	 *
	 * @param int $id Staff id.
	 */
	private function tie( int $id ): int {
		return crc32( $this->seed . ':' . $id );
	}
}
