<?php
/**
 * Defaults for the location and business hours (General tab).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Registers the General-tab location defaults through `logicweft_salon/settings/register` (spec "Settings", General;
 * ADR-007). They seed the location row the first time it is read; after that the row is the source.
 */
final class LocationDefaults {

	/**
	 * Location name; empty means the site title.
	 */
	public const NAME = 'general_location_name';

	/**
	 * Location time zone (IANA name); empty means the site's time zone.
	 */
	public const TIMEZONE = 'general_timezone';

	/**
	 * Weekly opening hours template: weekday (0 = Sunday) => list of {start, end}.
	 */
	public const HOURS = 'general_business_hours';
}
