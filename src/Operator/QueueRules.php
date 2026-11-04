<?php
/**
 * Walk-in queue rules without WordPress.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

/**
 * The wait estimate on the stylists' shared timeline (ADR-023). Pure PHP; times are minutes after the
 * location's midnight.
 */
final class QueueRules {

	public const WAITING = 'waiting';
	public const CALLED  = 'called';
	public const SEATED  = 'seated';
	public const LEFT    = 'left';

	/**
	 * Places waiting entries, in order, at the earliest time a stylist who may serve them is free.
	 *
	 * @param int                                      $now     Now.
	 * @param array<int, array<array{0: int, 1: int}>> $free    Free intervals by stylist id, sorted.
	 * @param array<int, array<int, int>>              $entries Entry id => (stylist id => minutes), in queue order.
	 * @param int                                      $buffer  Minutes kept free after each walk-in.
	 * @return array<int, array{staff: int|null, start: int|null, wait: int|null}>
	 */
	public static function estimate( int $now, array $free, array $entries, int $buffer = 0 ): array {
		$out = array();
		foreach ( $entries as $id => $options ) {
			$best = null;
			foreach ( $options as $staff => $minutes ) {
				$start = self::first_fit( $free[ $staff ] ?? array(), $now, $minutes );
				if ( null !== $start && ( null === $best || $start < $best[1] ) ) {
					$best = array( $staff, $start );
				}
			}
			if ( null === $best ) {
				$out[ $id ] = array(
					'staff' => null,
					'start' => null,
					'wait'  => null,
				);
				continue;
			}
			[ $staff, $start ] = $best;
			$free[ $staff ]    = self::take( $free[ $staff ], $start, $start + $options[ $staff ] + max( 0, $buffer ) );
			$out[ $id ]        = array(
				'staff' => $staff,
				'start' => $start,
				'wait'  => $start - $now,
			);
		}
		return $out;
	}

	/**
	 * The earliest start at or after $now where $minutes fit in one interval, or null.
	 *
	 * @param array<array{0: int, 1: int}> $free    Free intervals.
	 * @param int                          $now     Now.
	 * @param int                          $minutes Duration.
	 */
	public static function first_fit( array $free, int $now, int $minutes ): ?int {
		foreach ( $free as [ $from, $to ] ) {
			$start = max( $from, $now );
			if ( $start + $minutes <= $to ) {
				return $start;
			}
		}
		return null;
	}

	/**
	 * Free intervals with [$from, $to) removed.
	 *
	 * @param array<array{0: int, 1: int}> $free Free intervals.
	 * @param int                          $from Start.
	 * @param int                          $to   End.
	 * @return array<array{0: int, 1: int}>
	 */
	public static function take( array $free, int $from, int $to ): array {
		$out = array();
		foreach ( $free as [ $a, $b ] ) {
			if ( $b <= $from || $a >= $to ) {
				$out[] = array( $a, $b );
				continue;
			}
			if ( $a < $from ) {
				$out[] = array( $a, $from );
			}
			if ( $b > $to ) {
				$out[] = array( $to, $b );
			}
		}
		return $out;
	}
}
