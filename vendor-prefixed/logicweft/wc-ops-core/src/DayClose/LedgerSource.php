<?php
/**
 * Something a day close counts.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

/**
 * The plan's `register_ledger_source()`, as a registry the plugin hands out through its own hook
 * (`plattivo_day_close_sources`, `logicweft_salon/day_close/sources`), ADR-003 §3. Plattivo's orders, kitchen and cash and
 * LogicWeft Salon's appointments and tickets are sources; an add-on adds its own (deposits, tips, cash count).
 */
interface LedgerSource {

	/**
	 * Stable id; also the summary section's key.
	 */
	public function id(): string;

	/**
	 * What stops or warns before closing this day.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @return list<Check>
	 */
	public function checks( int $scope, string $business_date ): array;

	/**
	 * This source's section of the day's summary (JSON-encodable). Built before anything is marked, so it
	 * counts the same records close() marks.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>
	 */
	public function summary( int $scope, string $business_date ): array;

	/**
	 * Marks what the close counted (e.g. Plattivo's `summary_date`). Runs inside the close transaction, after
	 * the guarded close.
	 *
	 * @param int                  $scope         Scope.
	 * @param string               $business_date Y-m-d.
	 * @param array<string, mixed> $options       Close options (e.g. carry_forward).
	 */
	public function close( int $scope, string $business_date, array $options ): void;
}
