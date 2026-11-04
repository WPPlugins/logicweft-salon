<?php
/**
 * The owner's messaging settings, read from the plugin's settings.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use DateTimeZone;

/**
 * Per event on/off and channel order, quiet hours, sender name, inline sending, log retention and stored
 * text templates (ADR-002 §2). The plugin maps its own settings registry onto this.
 */
final class MessageSettings {

	/**
	 * Creates the settings.
	 *
	 * @param array<string, array{on?: bool, channels?: list<string>}> $events         By event id; missing keys use the event's defaults.
	 * @param string                                                   $quiet_start    "HH:MM" in the location's time zone; equal to the end for none.
	 * @param string                                                   $quiet_end      "HH:MM".
	 * @param DateTimeZone                                             $timezone       The location's time zone.
	 * @param string                                                   $sender_name    Name text channels send as.
	 * @param bool                                                     $inline         Send inside the request instead of through Action Scheduler.
	 * @param int                                                      $retention_days Days the send log keeps rows.
	 * @param array<string, array<string, string>>                     $templates      Edited text templates by event, then channel.
	 */
	public function __construct(
		public readonly array $events = array(),
		public readonly string $quiet_start = '21:00',
		public readonly string $quiet_end = '08:00',
		public readonly DateTimeZone $timezone = new DateTimeZone( 'UTC' ),
		public readonly string $sender_name = '',
		public readonly bool $inline = false,
		public readonly int $retention_days = 90,
		public readonly array $templates = array(),
	) {
	}

	/**
	 * Whether an event is on.
	 *
	 * @param MessageEvent $event Event.
	 */
	public function is_on( MessageEvent $event ): bool {
		return $this->events[ $event->id ]['on'] ?? $event->default_on;
	}

	/**
	 * The event's channels in the owner's order, limited to those the event may use.
	 *
	 * @param MessageEvent $event Event.
	 * @return list<string>
	 */
	public function channels( MessageEvent $event ): array {
		$chosen = $this->events[ $event->id ]['channels'] ?? null;
		if ( null === $chosen ) {
			return $event->channels;
		}
		return array_values( array_unique( array_intersect( $chosen, $event->channels ) ) );
	}
}
