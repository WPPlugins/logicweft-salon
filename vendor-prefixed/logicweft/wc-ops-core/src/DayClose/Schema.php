<?php
/**
 * The business-day and audit tables' shape.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use InvalidArgumentException;

/**
 * `CREATE TABLE` statements for the plugin's own migration through dbDelta (ADR-003 §2, §5); the core runs no
 * migrations. The columns are Plattivo's; the table name and the scope column are the plugin's, so Plattivo's
 * existing tables (with `location_id`) need no change. States are VARCHAR, never ENUM.
 */
final class Schema {

	/**
	 * The business-days table.
	 *
	 * @param string $table           Full table name, e.g. "wp_slv_business_days".
	 * @param string $charset_collate `$wpdb->get_charset_collate()`.
	 * @param string $scope_column    "scope_id" or "location_id".
	 * @throws InvalidArgumentException On a table or column name that is not a plain identifier.
	 */
	public static function business_days( string $table, string $charset_collate, string $scope_column = 'scope_id' ): string {
		self::check( $table, $scope_column );
		$key = self::key_prefix( $scope_column ) . '_date';
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  {$scope_column} bigint(20) unsigned NOT NULL,
  business_date date NOT NULL,
  state varchar(16) NOT NULL DEFAULT 'open',
  opened_at datetime NOT NULL,
  opened_by bigint(20) unsigned NULL,
  closed_at datetime NULL,
  closed_by bigint(20) unsigned NULL,
  summary_json longtext NULL,
  notes text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY {$key} ({$scope_column},business_date)
) {$charset_collate};";
	}

	/**
	 * The audit table.
	 *
	 * @param string $table           Full table name, e.g. "wp_slv_audit".
	 * @param string $charset_collate `$wpdb->get_charset_collate()`.
	 * @param string $scope_column    "scope_id" or "location_id".
	 * @throws InvalidArgumentException On a table or column name that is not a plain identifier.
	 */
	public static function audit_log( string $table, string $charset_collate, string $scope_column = 'scope_id' ): string {
		self::check( $table, $scope_column );
		$key = self::key_prefix( $scope_column ) . '_created';
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  {$scope_column} bigint(20) unsigned NOT NULL,
  business_date date NOT NULL,
  actor_user_id bigint(20) unsigned NULL,
  device_id bigint(20) unsigned NULL,
  op_id varchar(64) NULL,
  action varchar(48) NOT NULL,
  entity varchar(32) NOT NULL,
  entity_id bigint(20) unsigned NULL,
  before_json longtext NULL,
  after_json longtext NULL,
  reason_code varchar(32) NULL,
  reason_text varchar(255) NULL,
  approved_by bigint(20) unsigned NULL,
  ip varchar(45) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY actor_user_id (actor_user_id),
  KEY entity (entity,entity_id),
  KEY {$key} ({$scope_column},created_at),
  KEY created_at (created_at)
) {$charset_collate};";
	}

	/**
	 * Index name prefix from the scope column: "location_id" gives Plattivo's existing "location_date" and
	 * "location_created", so dbDelta never adds a second key to its tables; "scope_id" gives "scope_…".
	 *
	 * @param string $scope_column Column name.
	 */
	private static function key_prefix( string $scope_column ): string {
		return str_ends_with( $scope_column, '_id' ) ? substr( $scope_column, 0, -3 ) : $scope_column;
	}

	/**
	 * Refuses names that are not plain identifiers (they are interpolated into DDL).
	 *
	 * @param string $table        Table name.
	 * @param string $scope_column Column name.
	 * @throws InvalidArgumentException When either is not one.
	 */
	private static function check( string $table, string $scope_column ): void {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/', $table ) || 1 !== preg_match( '/^[a-z_]{1,32}$/', $scope_column ) ) {
			throw new InvalidArgumentException( 'Table and column names must be plain identifiers.' );
		}
	}
}
