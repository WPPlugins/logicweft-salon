<?php
/**
 * Business days in the plugin's table.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use wpdb;

/**
 * Over a business-days table (Schema::business_days()). The table and scope column are the plugin's, so
 * Plattivo keeps `wp_plattivo_business_days` with `location_id` and new plugins use `scope_id`. Times are
 * stored in UTC.
 */
final class WpdbDayStore implements DayStore, ReopensDays {

	/**
	 * Creates the store.
	 *
	 * @param wpdb   $db           Database.
	 * @param string $table        Full table name.
	 * @param string $scope_column Scope column, "scope_id" or Plattivo's "location_id".
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly string $table,
		private readonly string $scope_column = 'scope_id',
	) {
	}

	/**
	 * State of a day.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 */
	public function state( int $scope, string $business_date ): ?string {
		$state = $this->db->get_var( $this->db->prepare( 'SELECT state FROM %i WHERE %i = %d AND business_date = %s', $this->table, $this->scope_column, $scope, $business_date ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; a day's state must be current.
		return null === $state ? null : (string) $state;
	}

	/**
	 * Opens a day unless a row exists.
	 *
	 * @param int      $scope         Scope.
	 * @param string   $business_date Y-m-d.
	 * @param int|null $opened_by     User or null.
	 * @param int      $now           Unix time.
	 */
	public function open( int $scope, string $business_date, ?int $opened_by, int $now ): ?int {
		$at       = gmdate( 'Y-m-d H:i:s', $now );
		$inserted = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			$this->db->prepare(
				'INSERT IGNORE INTO %i (%i, business_date, state, opened_at, opened_by, created_at, updated_at) VALUES (%d, %s, %s, %s, NULLIF(%d, 0), %s, %s)',
				$this->table,
				$this->scope_column,
				$scope,
				$business_date,
				self::OPEN,
				$at,
				$opened_by ?? 0,
				$at,
				$at
			)
		);
		return 1 === $inserted ? (int) $this->db->insert_id : null;
	}

	/**
	 * A day row.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>|null
	 */
	public function find( int $scope, string $business_date ): ?array {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE %i = %d AND business_date = %s', $this->table, $this->scope_column, $scope, $business_date ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Closes an open day (guarded on state).
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @param string $summary_json  Summary.
	 * @param int    $closed_by     User.
	 * @param int    $now           Unix time.
	 */
	public function close_if_open( int $scope, string $business_date, string $summary_json, int $closed_by, int $now ): bool {
		$at = gmdate( 'Y-m-d H:i:s', $now );
		return 1 === $this->db->query( $this->db->prepare( 'UPDATE %i SET state = %s, summary_json = %s, closed_at = %s, closed_by = %d, updated_at = %s WHERE %i = %d AND business_date = %s AND state = %s', $this->table, self::CLOSED, $summary_json, $at, $closed_by, $at, $this->scope_column, $scope, $business_date, self::OPEN ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/**
	 * Reopens a closed day: open again, the close's time and user cleared, the summary kept.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @param int    $reopened_by   User (kept in the audit entry).
	 * @param int    $now           Unix time.
	 */
	public function reopen_if_closed( int $scope, string $business_date, int $reopened_by, int $now ): bool {
		$at = gmdate( 'Y-m-d H:i:s', $now );
		return 1 === $this->db->query( $this->db->prepare( 'UPDATE %i SET state = %s, closed_at = NULL, closed_by = NULL, updated_at = %s WHERE %i = %d AND business_date = %s AND state = %s', $this->table, self::OPEN, $at, $this->scope_column, $scope, $business_date, self::CLOSED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/**
	 * The oldest open day before a date.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 */
	public function oldest_open_before( int $scope, string $business_date ): ?string {
		$date = $this->db->get_var( $this->db->prepare( 'SELECT business_date FROM %i WHERE %i = %d AND state = %s AND business_date < %s ORDER BY business_date LIMIT 1', $this->table, $this->scope_column, $scope, self::OPEN, $business_date ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		return null === $date ? null : (string) $date;
	}
}
