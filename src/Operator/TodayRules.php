<?php
/**
 * Today board rules: columns, card actions and attention flags.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use LogicWeft\Salon\Appointments\StatusMachine as M;

/**
 * Pure PHP (ADR-016): which column a status sits in, which moves a card offers, and when it is late.
 */
final class TodayRules {

	public const CONFIRMED = 'confirmed';
	public const ARRIVED   = 'arrived';
	public const IN_CHAIR  = 'in_chair';
	public const FINISHED  = 'finished';

	/**
	 * Column => statuses, in board order.
	 */
	public const COLUMNS = array(
		self::CONFIRMED => array( M::REQUESTED, M::CONFIRMED, M::REMINDED ),
		self::ARRIVED   => array( M::ARRIVED ),
		self::IN_CHAIR  => array( M::IN_CHAIR ),
		self::FINISHED  => array( M::FINISHED, M::PAID ),
	);

	/**
	 * Statuses that are no longer an appointment of the day.
	 */
	public const GONE = array( M::CANCELLED, M::RESCHEDULED );

	/**
	 * Statuses counted as done.
	 */
	public const DONE = array( M::FINISHED, M::PAID, M::CLOSED );

	/**
	 * The column of a status, null when the card leaves the board.
	 *
	 * @param string $status Appointment status.
	 */
	public static function column( string $status ): ?string {
		foreach ( self::COLUMNS as $column => $statuses ) {
			if ( in_array( $status, $statuses, true ) ) {
				return $column;
			}
		}
		return null;
	}

	/**
	 * Minutes past the start for an appointment the client has not arrived for, else 0.
	 *
	 * @param string            $status Status.
	 * @param DateTimeImmutable $start  Start.
	 * @param DateTimeImmutable $now    Now.
	 */
	public static function late_minutes( string $status, DateTimeImmutable $start, DateTimeImmutable $now ): int {
		if ( ! in_array( $status, array( M::CONFIRMED, M::REMINDED ), true ) ) {
			return 0;
		}
		$late = intdiv( $now->getTimestamp() - $start->getTimestamp(), 60 );
		return max( 0, $late );
	}

	/**
	 * The moves a card offers, in button order; each is allowed by the status machine.
	 *
	 * @param string            $status Status.
	 * @param DateTimeImmutable $start  Start.
	 * @param DateTimeImmutable $now    Now.
	 * @return string[] Target statuses.
	 */
	public static function actions( string $status, DateTimeImmutable $start, DateTimeImmutable $now ): array {
		$actions = match ( $status ) {
			M::REQUESTED            => array( M::CONFIRMED, M::CANCELLED ),
			M::CONFIRMED, M::REMINDED => $now >= $start ? array( M::ARRIVED, M::NO_SHOW ) : array( M::ARRIVED ),
			M::ARRIVED              => array( M::IN_CHAIR ),
			M::IN_CHAIR             => array( M::FINISHED ),
			default                 => array(),
		};
		return array_values( array_filter( $actions, static fn( string $to ): bool => M::can( $status, $to ) ) );
	}
}
