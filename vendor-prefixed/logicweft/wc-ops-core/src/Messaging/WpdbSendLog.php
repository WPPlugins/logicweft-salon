<?php
/**
 * The send log in the plugin's table.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use wpdb;

/**
 * Over `{prefix}_message_log` (Schema). Times are stored in UTC.
 */
final class WpdbSendLog implements SendLog {

	/**
	 * Creates the log.
	 *
	 * @param wpdb   $db    Database.
	 * @param string $table Full table name (Schema::names()['log']).
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly string $table,
	) {
	}

	/**
	 * Whether a message was sent on any channel.
	 *
	 * @param string $msg_key Message::dedupe_key().
	 */
	public function sent( string $msg_key ): bool {
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE msg_key = %s AND status = %s LIMIT 1', $this->table, $msg_key, LogEntry::SENT ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
	}

	/**
	 * The row of a message on a channel.
	 *
	 * @param string $msg_key Message::dedupe_key().
	 * @param string $channel Channel id.
	 * @return array{status: string, attempts: int}|null
	 */
	public function find( string $msg_key, string $channel ): ?array {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT status, attempts FROM %i WHERE msg_key = %s AND channel = %s', $this->table, $msg_key, $channel ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'status'   => (string) $row['status'],
			'attempts' => (int) $row['attempts'],
		);
	}

	/**
	 * Inserts or updates the row of `{msg_key, channel}`.
	 *
	 * @param LogEntry $entry Entry.
	 * @param int      $now   Unix time.
	 */
	public function record( LogEntry $entry, int $now ): void {
		$at = gmdate( 'Y-m-d H:i:s', $now );
		$this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
			$this->db->prepare(
				'INSERT INTO %i (msg_key, event, channel, subject_type, subject_id, recipient_kind, address_hash, address_hint, status, reason, provider_ref, attempts, created_at, updated_at)
				VALUES (%s, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s)
				ON DUPLICATE KEY UPDATE status = VALUES(status), reason = VALUES(reason), provider_ref = VALUES(provider_ref), attempts = VALUES(attempts), updated_at = VALUES(updated_at)',
				$this->table,
				$entry->msg_key,
				$entry->event,
				$entry->channel,
				$entry->subject_type,
				$entry->subject_id,
				$entry->recipient_kind,
				$entry->address_hash,
				$entry->address_hint,
				$entry->status,
				$entry->reason,
				$entry->provider_ref,
				$entry->attempts,
				$at,
				$at
			)
		);
	}

	/**
	 * Deletes rows older than a time.
	 *
	 * @param int $before Unix time.
	 */
	public function prune( int $before ): int {
		return (int) $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE created_at < %s', $this->table, gmdate( 'Y-m-d H:i:s', $before ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
	}

	/**
	 * Deletes every row of an address.
	 *
	 * @param string $address_hash Salted hash.
	 */
	public function erase( string $address_hash ): int {
		return (int) $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE address_hash = %s', $this->table, $address_hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
	}
}
