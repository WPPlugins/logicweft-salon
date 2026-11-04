<?php
/**
 * The opt-out list in the plugin's table.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use wpdb;

/**
 * Over `{prefix}_message_optouts` (Schema).
 */
final class WpdbOptOuts implements OptOuts {

	/**
	 * Creates the list.
	 *
	 * @param wpdb   $db    Database.
	 * @param string $table Full table name (Schema::names()['optouts']).
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly string $table,
	) {
	}

	/**
	 * Whether an address opted out of a category on a channel, or stopped the channel. A transactional
	 * message is blocked only by a stop (ADR-002 §5).
	 *
	 * @param string $channel      Channel id.
	 * @param string $address_hash Salted hash.
	 * @param string $category     Message category.
	 */
	public function blocks( string $channel, string $address_hash, string $category ): bool {
		$categories = Category::TRANSACTIONAL === $category ? array( Category::ALL ) : array( Category::ALL, $category );
		return null !== $this->db->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
			$this->db->prepare(
				'SELECT id FROM %i WHERE channel = %s AND address_hash = %s AND category IN (%s, %s) LIMIT 1',
				$this->table,
				$channel,
				$address_hash,
				$categories[0],
				$categories[1] ?? $categories[0]
			)
		);
	}

	/**
	 * Records an opt-out; a repeat keeps the first.
	 *
	 * @param string $channel      Channel id.
	 * @param string $address_hash Salted hash.
	 * @param string $category     Category or Category::ALL.
	 * @param string $source       Where it came from.
	 * @param int    $now          Unix time.
	 */
	public function add( string $channel, string $address_hash, string $category, string $source, int $now ): void {
		$this->db->query( $this->db->prepare( 'INSERT IGNORE INTO %i (channel, address_hash, category, source, created_at) VALUES (%s, %s, %s, %s, %s)', $this->table, $channel, $address_hash, $category, $source, gmdate( 'Y-m-d H:i:s', $now ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
	}

	/**
	 * Removes an opt-out.
	 *
	 * @param string $channel      Channel id.
	 * @param string $address_hash Salted hash.
	 * @param string $category     Category.
	 */
	public function remove( string $channel, string $address_hash, string $category ): void {
		$this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE channel = %s AND address_hash = %s AND category = %s', $this->table, $channel, $address_hash, $category ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
	}

	/**
	 * Deletes every opt-out of an address.
	 *
	 * @param string $address_hash Salted hash.
	 */
	public function erase( string $address_hash ): int {
		return (int) $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE address_hash = %s', $this->table, $address_hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; nothing to cache.
	}
}
