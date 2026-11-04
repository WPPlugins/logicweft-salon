<?php
/**
 * Notification settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

use DateTimeZone;
use LogicWeft\Salon\Notifications\ReminderPlan;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\MessageSettings;

/**
 * Spec "Settings", Notifications (ADR-034): each event on/off and its channel order, reminder timing, sender name,
 * edited text templates, quiet hours, inline sending and message log retention, registered through
 * `logicweft_salon/settings/register` and mapped onto the core's MessageSettings. Email subject, heading and closing
 * text are WooCommerce email settings (core ADR-002 §6).
 */
final class NotificationSettings {

	/**
	 * By event id: `{on?: bool, channels?: string[]}`; missing events use their defaults.
	 */
	public const EVENTS = 'notifications_events';

	/**
	 * Hours before the start the first reminder goes out; 0 is off.
	 */
	public const REMINDER_FIRST_HOURS = 'notifications_reminder_first_hours';

	/**
	 * Hours before the start the second reminder goes out; 0 is off.
	 */
	public const REMINDER_SECOND_HOURS = 'notifications_reminder_second_hours';

	/**
	 * Name text channels send as; empty uses the location name.
	 */
	public const SENDER_NAME = 'notifications_sender_name';

	/**
	 * Edited message text by event, then channel; empty uses the default.
	 */
	public const TEMPLATES = 'notifications_templates';

	/**
	 * Quiet hours, "HH:MM" in the location's time zone; equal start and end means none.
	 */
	public const QUIET_START = 'notifications_quiet_start';
	public const QUIET_END   = 'notifications_quiet_end';

	/**
	 * Send inside the request instead of through Action Scheduler.
	 */
	public const INLINE = 'notifications_inline';

	/**
	 * Days the message log keeps rows (core ADR-002 §7).
	 */
	public const LOG_RETENTION_DAYS = 'notifications_log_retention_days';

	/**
	 * Hours before the start of each reminder, by event id.
	 *
	 * @return array<string, int>
	 */
	public static function reminder_hours(): array {
		return array(
			'reminder_first'  => ReminderPlan::hours( Settings::get( self::REMINDER_FIRST_HOURS ) ),
			'reminder_second' => ReminderPlan::hours( Settings::get( self::REMINDER_SECOND_HOURS ) ),
		);
	}

	/**
	 * The core's view of the settings.
	 *
	 * @param DateTimeZone $timezone The location's time zone.
	 */
	public static function message_settings( DateTimeZone $timezone ): MessageSettings {
		$events = array();
		foreach ( (array) Settings::get( self::EVENTS ) as $id => $row ) {
			if ( ! is_string( $id ) || ! is_array( $row ) ) {
				continue;
			}
			$event = array();
			if ( isset( $row['on'] ) ) {
				$event['on'] = (bool) $row['on'];
			}
			if ( isset( $row['channels'] ) && is_array( $row['channels'] ) ) {
				$event['channels'] = array_values( array_filter( $row['channels'], 'is_string' ) );
			}
			$events[ $id ] = $event;
		}
		$templates = array();
		foreach ( (array) Settings::get( self::TEMPLATES ) as $id => $channels ) {
			if ( is_string( $id ) && is_array( $channels ) ) {
				$templates[ $id ] = array_filter( $channels, static fn( $text, $channel ): bool => is_string( $channel ) && is_string( $text ), ARRAY_FILTER_USE_BOTH );
			}
		}
		return new MessageSettings(
			$events,
			self::clock( Settings::get( self::QUIET_START ), '21:00' ),
			self::clock( Settings::get( self::QUIET_END ), '08:00' ),
			$timezone,
			(string) Settings::get( self::SENDER_NAME ),
			(bool) Settings::get( self::INLINE ),
			max( 1, (int) Settings::get( self::LOG_RETENTION_DAYS ) ),
			$templates
		);
	}

	/**
	 * A stored "HH:MM", or the fallback.
	 *
	 * @param mixed  $value    Stored value.
	 * @param string $fallback Default.
	 */
	private static function clock( $value, string $fallback ): string {
		return is_string( $value ) && 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ? $value : $fallback;
	}
}
