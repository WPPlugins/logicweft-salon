<?php
/**
 * Which business day work belongs to.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

/**
 * Result of BusinessDays::resolve_for() (from Plattivo).
 */
final class BusinessDayResolution {

	/**
	 * Creates the result.
	 *
	 * @param string $business_date Date (Y-m-d) the work belongs to.
	 * @param bool   $is_open       Whether that day is open (false only when auto-open is off or every day ahead is closed).
	 * @param bool   $opened        Whether this call opened it (and handed `day.opened` to the plugin).
	 */
	public function __construct(
		public readonly string $business_date,
		public readonly bool $is_open,
		public readonly bool $opened,
	) {
	}
}
