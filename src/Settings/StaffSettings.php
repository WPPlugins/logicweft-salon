<?php
/**
 * The Staff settings tab.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Staff settings and their defaults (spec "Settings", Staff; ADR-008), registered through
 * `logicweft_salon/settings/register`. What stylists may see belongs to the Operator App tasks.
 */
final class StaffSettings {

	/**
	 * Working hours a new stylist starts with: ISO weekday => [start, end] "HH:MM"; absent days are off.
	 */
	public const DEFAULT_HOURS = 'staff_default_hours';

	/**
	 * Daily break a new stylist starts with: [start, end] "HH:MM", or an empty array for none.
	 */
	public const DEFAULT_BREAK = 'staff_default_break';

	/**
	 * Whether leave a stylist requests waits for a manager's approval. Leave a manager enters is approved.
	 */
	public const LEAVE_NEEDS_APPROVAL = 'staff_leave_needs_approval';

	/**
	 * Whether a new stylist can be booked online.
	 */
	public const ONLINE_BOOKABLE = 'staff_online_bookable';
}
