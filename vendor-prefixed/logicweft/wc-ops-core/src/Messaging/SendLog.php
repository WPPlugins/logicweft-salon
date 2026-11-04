<?php
/**
 * Where sends are recorded.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * The once-only record and the owner's log (ADR-002 §4, §7). WpdbSendLog implements it over the plugin's
 * `{prefix}_message_log` table.
 */
interface SendLog {

	/**
	 * Whether a message was sent on any channel.
	 *
	 * @param string $msg_key Message::dedupe_key().
	 */
	public function sent( string $msg_key ): bool;

	/**
	 * The row of a message on a channel, if any.
	 *
	 * @param string $msg_key Message::dedupe_key().
	 * @param string $channel Channel id.
	 * @return array{status: string, attempts: int}|null
	 */
	public function find( string $msg_key, string $channel ): ?array;

	/**
	 * Inserts or updates the row of `{msg_key, channel}`.
	 *
	 * @param LogEntry $entry Entry.
	 * @param int      $now   Unix time.
	 */
	public function record( LogEntry $entry, int $now ): void;

	/**
	 * Deletes rows older than a time.
	 *
	 * @param int $before Unix time.
	 * @return int Rows deleted.
	 */
	public function prune( int $before ): int;

	/**
	 * Deletes every row of an address (privacy eraser).
	 *
	 * @param string $address_hash Salted hash.
	 * @return int Rows deleted.
	 */
	public function erase( string $address_hash ): int;
}
