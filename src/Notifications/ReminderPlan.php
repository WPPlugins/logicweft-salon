<?php
/**
 * When an appointment's reminders go out.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Notifications;

/**
 * Pure arithmetic over the two reminder slots (ADR-034): each slot is a number of hours before the start, 0 for
 * off. A reminder whose time has already passed is not sent, and two slots that land on the same instant send
 * once.
 */
final class ReminderPlan {

	/**
	 * Most hours a reminder may go out before the start (two weeks).
	 */
	public const MAX_HOURS = 336;

	/**
	 * Hours from a stored setting: 0 (off) to MAX_HOURS.
	 *
	 * @param mixed $value Stored value.
	 */
	public static function hours( $value ): int {
		return is_numeric( $value ) ? max( 0, min( self::MAX_HOURS, (int) $value ) ) : 0;
	}

	/**
	 * The reminder times still ahead, by event id.
	 *
	 * @param int                $start Appointment start, Unix time.
	 * @param array<string, int> $slots Hours before the start by event id; 0 is off.
	 * @param int                $now   Current Unix time.
	 * @return array<string, int> Event id => Unix time, earliest first.
	 */
	public static function times( int $start, array $slots, int $now ): array {
		$times = array();
		foreach ( $slots as $event => $hours ) {
			$hours = self::hours( $hours );
			$at    = $start - $hours * 3600;
			if ( $hours > 0 && $at > $now && ! in_array( $at, $times, true ) ) {
				$times[ $event ] = $at;
			}
		}
		asort( $times );
		return $times;
	}
}
