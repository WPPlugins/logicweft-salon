<?php
/**
 * The messaging tables' shape.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * `CREATE TABLE` statements for the plugin's own migration through dbDelta (ADR-002 §7); the core runs no
 * migrations. States are VARCHAR, never ENUM.
 */
final class Schema {

	/**
	 * Table names for a table prefix.
	 *
	 * @param string $table_prefix `$wpdb->prefix` plus the plugin prefix, e.g. "wp_slv".
	 * @return array{log: string, optouts: string}
	 */
	public static function names( string $table_prefix ): array {
		return array(
			'log'     => $table_prefix . '_message_log',
			'optouts' => $table_prefix . '_message_optouts',
		);
	}

	/**
	 * The statements, formatted for dbDelta (two spaces before PRIMARY KEY, one key per line).
	 *
	 * @param string $table_prefix    `$wpdb->prefix` plus the plugin prefix.
	 * @param string $charset_collate `$wpdb->get_charset_collate()`.
	 * @return list<string>
	 */
	public static function tables( string $table_prefix, string $charset_collate ): array {
		$names = self::names( $table_prefix );
		return array(
			"CREATE TABLE {$names['log']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  msg_key varchar(191) NOT NULL,
  event varchar(64) NOT NULL,
  channel varchar(32) NOT NULL,
  subject_type varchar(32) NOT NULL,
  subject_id bigint(20) unsigned NOT NULL DEFAULT 0,
  recipient_kind varchar(16) NOT NULL,
  address_hash char(64) NOT NULL DEFAULT '',
  address_hint varchar(64) NOT NULL DEFAULT '',
  status varchar(16) NOT NULL,
  reason varchar(64) NOT NULL DEFAULT '',
  provider_ref varchar(191) NOT NULL DEFAULT '',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY msg_channel (msg_key,channel),
  KEY subject (subject_type,subject_id),
  KEY created_at (created_at),
  KEY address_hash (address_hash)
) {$charset_collate};",
			"CREATE TABLE {$names['optouts']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  channel varchar(32) NOT NULL,
  address_hash char(64) NOT NULL,
  category varchar(16) NOT NULL,
  source varchar(32) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY channel_address_category (channel,address_hash,category),
  KEY address_hash (address_hash)
) {$charset_collate};",
		);
	}
}
