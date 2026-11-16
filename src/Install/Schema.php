<?php
/**
 * The Free plugin's tables.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Install;

use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\Schema as DayCloseSchema;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Schema as MessagingSchema;

/**
 * `CREATE TABLE` statements for dbDelta: every table the Free plugin owns (docs/plan.md "Database"; names per
 * ADR-001, columns per ADR-002). Pure PHP, so the statements are unit tested without WordPress. States and
 * types are VARCHAR, never ENUM; times are UTC DATETIME.
 *
 * Schema changes are numbered: bump VERSION and edit the statements, and dbDelta adds the new columns and
 * keys on the next upgrade. Running the same version twice changes nothing.
 */
final class Schema {

	/**
	 * Schema version, stored in the `logicweft_salon_db_version` option after a successful install. 2: staff languages
	 * and show-on-website (A4). 3: staff lead time (ADR-049). 4: staff user_id optional, for staff without a login
	 * (ADR-051; Installer changes the column, which dbDelta leaves as it is). 5: no table change; client cards linked
	 * to a staff account are unlinked once (1.3.0, ADR-060 as amended). 6 (1.5.0, ADR-069): items carry a role (`lead`
	 * or `assist`, one row per stylist of a team service) and their processing gap; appointments a group id, a kind
	 * and seats; resources an "out of use until" time; waitlist entries a basket and their offer. 7 (1.6.0, ADR-075):
	 * clients a birthday and their visits, last visit and spend; `client_phones` holds a client's other numbers.
	 */
	public const VERSION = 7;

	/**
	 * Short table names, without `$wpdb->prefix` and the plugin prefix.
	 */
	public const TABLES = array(
		'appointments',
		'appointment_items',
		'clients',
		'client_notes',
		'client_phones',
		'staff',
		'staff_hours',
		'staff_leave',
		'locations',
		'resources',
		'waitlist',
		'queue',
		'events',
		'message_log',
		'message_optouts',
		'business_days',
	);

	/**
	 * The plugin's table prefix.
	 *
	 * @param string $wpdb_prefix `$wpdb->prefix`, e.g. "wp_".
	 */
	public static function prefix( string $wpdb_prefix ): string {
		return $wpdb_prefix . 'logicweft_salon';
	}

	/**
	 * Full table names keyed by short name.
	 *
	 * @param string $wpdb_prefix `$wpdb->prefix`.
	 * @return array<string, string>
	 */
	public static function names( string $wpdb_prefix ): array {
		$names = array();
		foreach ( self::TABLES as $table ) {
			$names[ $table ] = self::prefix( $wpdb_prefix ) . '_' . $table;
		}
		return $names;
	}

	/**
	 * Every statement, one table each, formatted for dbDelta (two spaces before PRIMARY KEY, one key per line).
	 *
	 * @param string $wpdb_prefix     `$wpdb->prefix`.
	 * @param string $charset_collate `$wpdb->get_charset_collate()`.
	 * @return list<string>
	 */
	public static function statements( string $wpdb_prefix, string $charset_collate ): array {
		$t = self::names( $wpdb_prefix );
		$c = $charset_collate;

		return array_merge(
			array(
				"CREATE TABLE {$t['appointments']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  location_id bigint(20) unsigned NOT NULL,
  client_id bigint(20) unsigned NULL,
  staff_id bigint(20) unsigned NULL,
  resource_id bigint(20) unsigned NULL,
  series_id bigint(20) unsigned NULL,
  group_id bigint(20) unsigned NULL,
  kind varchar(16) NOT NULL DEFAULT 'appointment',
  seats smallint(5) unsigned NOT NULL DEFAULT 1,
  start_at datetime NOT NULL,
  end_at datetime NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'requested',
  source varchar(16) NOT NULL DEFAULT 'online',
  client_notes text NULL,
  internal_notes text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY location_start (location_id,start_at),
  KEY staff_start (staff_id,start_at),
  KEY client_id (client_id),
  KEY order_id (order_id),
  KEY series_id (series_id),
  KEY group_id (group_id)
) {$c};",
				"CREATE TABLE {$t['appointment_items']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  appointment_id bigint(20) unsigned NOT NULL,
  order_item_id bigint(20) unsigned NULL,
  product_id bigint(20) unsigned NOT NULL,
  variation_id bigint(20) unsigned NULL,
  staff_id bigint(20) unsigned NULL,
  resource_id bigint(20) unsigned NULL,
  role varchar(10) NOT NULL DEFAULT 'lead',
  start_at datetime NOT NULL,
  end_at datetime NOT NULL,
  buffer_before smallint(5) unsigned NOT NULL DEFAULT 0,
  buffer_after smallint(5) unsigned NOT NULL DEFAULT 0,
  gap_start smallint(5) unsigned NOT NULL DEFAULT 0,
  gap_end smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY appointment_id (appointment_id),
  KEY staff_start (staff_id,start_at),
  KEY resource_start (resource_id,start_at),
  KEY order_item_id (order_item_id)
) {$c};",
				"CREATE TABLE {$t['clients']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  phone varchar(32) NOT NULL,
  customer_id bigint(20) unsigned NULL,
  name varchar(191) NOT NULL DEFAULT '',
  email varchar(191) NOT NULL DEFAULT '',
  preferred_staff_id bigint(20) unsigned NULL,
  allergies text NULL,
  tags_json longtext NULL,
  no_show_count smallint(5) unsigned NOT NULL DEFAULT 0,
  birthday date NULL,
  visit_count int(10) unsigned NOT NULL DEFAULT 0,
  last_visit_at datetime NULL,
  spend_total decimal(18,4) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY phone (phone),
  KEY customer_id (customer_id),
  KEY last_visit_at (last_visit_at),
  KEY birthday (birthday)
) {$c};",
				"CREATE TABLE {$t['client_notes']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id bigint(20) unsigned NOT NULL,
  appointment_id bigint(20) unsigned NULL,
  kind varchar(16) NOT NULL DEFAULT 'note',
  body longtext NOT NULL,
  visibility varchar(16) NOT NULL DEFAULT 'staff',
  author_user_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id),
  KEY appointment_id (appointment_id)
) {$c};",
				"CREATE TABLE {$t['client_phones']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  phone varchar(32) NOT NULL,
  client_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY phone (phone),
  KEY client_id (client_id)
) {$c};",
				"CREATE TABLE {$t['staff']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NULL,
  location_id bigint(20) unsigned NOT NULL,
  display_name varchar(191) NOT NULL DEFAULT '',
  level varchar(32) NOT NULL DEFAULT '',
  bio text NULL,
  photo_id bigint(20) unsigned NULL,
  skills_json longtext NULL,
  languages varchar(191) NOT NULL DEFAULT '',
  online_bookable tinyint(1) NOT NULL DEFAULT 1,
  show_on_website tinyint(1) NOT NULL DEFAULT 1,
  lead_time int(11) NULL,
  status varchar(16) NOT NULL DEFAULT 'active',
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_id (user_id),
  KEY location_id (location_id)
) {$c};",
				"CREATE TABLE {$t['staff_hours']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  staff_id bigint(20) unsigned NOT NULL,
  location_id bigint(20) unsigned NOT NULL,
  weekday tinyint(1) unsigned NULL,
  on_date date NULL,
  kind varchar(16) NOT NULL DEFAULT 'work',
  start_time time NOT NULL,
  end_time time NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY staff_weekday (staff_id,weekday),
  KEY staff_date (staff_id,on_date)
) {$c};",
				"CREATE TABLE {$t['staff_leave']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  staff_id bigint(20) unsigned NOT NULL,
  start_at datetime NOT NULL,
  end_at datetime NOT NULL,
  kind varchar(16) NOT NULL DEFAULT 'leave',
  status varchar(16) NOT NULL DEFAULT 'approved',
  reason varchar(255) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NULL,
  approved_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY staff_start (staff_id,start_at)
) {$c};",
				"CREATE TABLE {$t['locations']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(191) NOT NULL,
  address text NULL,
  timezone varchar(64) NOT NULL DEFAULT '',
  tax_class varchar(64) NOT NULL DEFAULT '',
  hours_json longtext NULL,
  status varchar(16) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) {$c};",
				"CREATE TABLE {$t['resources']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  location_id bigint(20) unsigned NOT NULL,
  name varchar(191) NOT NULL,
  type varchar(32) NOT NULL,
  capacity smallint(5) unsigned NOT NULL DEFAULT 1,
  status varchar(16) NOT NULL DEFAULT 'active',
  unavailable_until datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY location_type (location_id,type)
) {$c};",
				"CREATE TABLE {$t['waitlist']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  location_id bigint(20) unsigned NOT NULL,
  client_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  staff_id bigint(20) unsigned NULL,
  wanted_date date NOT NULL,
  window_start time NULL,
  window_end time NULL,
  basket longtext NULL,
  status varchar(16) NOT NULL DEFAULT 'waiting',
  offered_appointment_id bigint(20) unsigned NULL,
  offered_start datetime NULL,
  offer_expires_at datetime NULL,
  offers smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY location_date (location_id,wanted_date),
  KEY client_id (client_id)
) {$c};",
				"CREATE TABLE {$t['queue']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  location_id bigint(20) unsigned NOT NULL,
  business_date date NOT NULL,
  client_id bigint(20) unsigned NULL,
  name varchar(191) NOT NULL DEFAULT '',
  phone varchar(32) NOT NULL DEFAULT '',
  product_id bigint(20) unsigned NULL,
  preferred_staff_id bigint(20) unsigned NULL,
  assigned_staff_id bigint(20) unsigned NULL,
  appointment_id bigint(20) unsigned NULL,
  status varchar(16) NOT NULL DEFAULT 'waiting',
  joined_at datetime NOT NULL,
  called_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY location_date_status (location_id,business_date,status),
  KEY client_id (client_id)
) {$c};",
				// Change feed for the Operator App (wc-ops-core ADR-001 §5).
				"CREATE TABLE {$t['events']} (
  seq bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(48) NOT NULL,
  entity varchar(32) NOT NULL,
  entity_id bigint(20) unsigned NULL,
  scope_id bigint(20) unsigned NOT NULL DEFAULT 0,
  payload_json longtext NULL,
  actor_user_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (seq),
  KEY scope_seq (scope_id,seq)
) {$c};",
			),
			MessagingSchema::tables( self::prefix( $wpdb_prefix ), $c ),
			array( DayCloseSchema::business_days( $t['business_days'], $c ) )
		);
	}
}
