<?php
/**
 * A day store that can reopen a closed day.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

/**
 * Kept apart from DayStore so stores a plugin wrote itself (Plattivo's LocationDayStore) keep working unchanged;
 * DayClose::reopen() refuses with `not_reopenable` when the store does not implement it.
 */
interface ReopensDays {

	/**
	 * Reopens a closed day; false when it was not closed. The last close's summary stays on the row.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @param int    $reopened_by   User.
	 * @param int    $now           Unix time.
	 */
	public function reopen_if_closed( int $scope, string $business_date, int $reopened_by, int $now ): bool;
}
