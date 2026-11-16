<?php
/**
 * Where business days are kept.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

/**
 * One row per scope and date, `open` or `closed` (ADR-003 §2). WpdbDayStore implements it over the plugin's
 * business-days table.
 */
interface DayStore {

	public const OPEN   = 'open';
	public const CLOSED = 'closed';

	/**
	 * State of a day, or null when no row exists.
	 *
	 * @param int    $scope         Scope (the plugin's partition key).
	 * @param string $business_date Y-m-d.
	 */
	public function state( int $scope, string $business_date ): ?string;

	/**
	 * Opens a day unless a row exists (a concurrent open keeps one row).
	 *
	 * @param int      $scope         Scope.
	 * @param string   $business_date Y-m-d.
	 * @param int|null $opened_by     User, or null for an automatic open.
	 * @param int      $now           Unix time.
	 * @return int|null The new row's id, or null when a row already existed.
	 */
	public function open( int $scope, string $business_date, ?int $opened_by, int $now ): ?int;

	/**
	 * A day row.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>|null
	 */
	public function find( int $scope, string $business_date ): ?array;

	/**
	 * Closes an open day; false when it was not open (already closed, or no row).
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @param string $summary_json  The stored summary.
	 * @param int    $closed_by     User.
	 * @param int    $now           Unix time.
	 */
	public function close_if_open( int $scope, string $business_date, string $summary_json, int $closed_by, int $now ): bool;

	/**
	 * The oldest open day before a date, or null.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 */
	public function oldest_open_before( int $scope, string $business_date ): ?string;
}
