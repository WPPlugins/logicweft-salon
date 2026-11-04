<?php
/**
 * Stylist My day rules.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appointments\StatusMachine as M;

/**
 * Which appointment is the stylist's current client, and which one-tap action it offers (ADR-029). Pure PHP.
 */
final class MyDayRules {

	public const START  = 'start';
	public const FINISH = 'finish';

	/**
	 * Statuses that leave the stylist's day.
	 */
	public const GONE = array( M::CANCELLED, M::RESCHEDULED, M::NO_SHOW );

	/**
	 * Statuses that count as done.
	 */
	public const DONE = array( M::FINISHED, M::PAID, M::CLOSED );

	/**
	 * Statuses Start accepts; Start walks confirmed and reminded through arrived to in chair.
	 */
	public const STARTABLE = array( M::CONFIRMED, M::REMINDED, M::ARRIVED );

	/**
	 * Statuses retail can be added in: the ticket is open and not yet paid.
	 */
	public const RETAIL = array( M::ARRIVED, M::IN_CHAIR, M::FINISHED );

	/**
	 * The index of the current client in a day sorted by start: the one in the chair, else the first arrived,
	 * else the first still to come; null when nothing is left.
	 *
	 * @param string[] $statuses Statuses in start order.
	 */
	public static function current( array $statuses ): ?int {
		foreach ( array( array( M::IN_CHAIR ), array( M::ARRIVED ), array( M::CONFIRMED, M::REMINDED ) ) as $wanted ) {
			foreach ( $statuses as $i => $status ) {
				if ( in_array( $status, $wanted, true ) ) {
					return (int) $i;
				}
			}
		}
		return null;
	}

	/**
	 * The one-tap action of a status, or null.
	 *
	 * @param string $status Status.
	 */
	public static function action( string $status ): ?string {
		if ( M::IN_CHAIR === $status ) {
			return self::FINISH;
		}
		return in_array( $status, self::STARTABLE, true ) ? self::START : null;
	}

	/**
	 * The statuses Start passes through, in order.
	 *
	 * @param string $status Current status.
	 * @return string[]
	 */
	public static function start_path( string $status ): array {
		return match ( $status ) {
			M::CONFIRMED, M::REMINDED => array( M::ARRIVED, M::IN_CHAIR ),
			M::ARRIVED                => array( M::IN_CHAIR ),
			default                   => array(),
		};
	}

	/**
	 * Whole minutes from one timestamp to another, never negative.
	 *
	 * @param int $from Unix time.
	 * @param int $to   Unix time.
	 */
	public static function elapsed( int $from, int $to ): int {
		return max( 0, intdiv( $to - $from, 60 ) );
	}
}
