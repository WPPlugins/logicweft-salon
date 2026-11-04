<?php
/**
 * When a scope's business day starts.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use DateTimeZone;

/**
 * The time zone and day start of a scope (a location), from the plugin's own location settings.
 */
final class DayStart {

	/**
	 * Creates it.
	 *
	 * @param DateTimeZone $timezone  The scope's time zone.
	 * @param string       $day_start "HH:MM" or "HH:MM:SS".
	 */
	public function __construct(
		public readonly DateTimeZone $timezone,
		public readonly string $day_start,
	) {
	}
}
