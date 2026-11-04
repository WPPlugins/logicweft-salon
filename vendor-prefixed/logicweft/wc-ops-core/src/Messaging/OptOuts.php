<?php
/**
 * Who asked not to get messages.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * Opt-outs by channel, address hash and category (ADR-002 §5). Category::ALL is a provider stop.
 */
interface OptOuts {

	/**
	 * Whether an address opted out of a category on a channel, or stopped the channel.
	 *
	 * @param string $channel      Channel id.
	 * @param string $address_hash Salted hash.
	 * @param string $category     Message category.
	 */
	public function blocks( string $channel, string $address_hash, string $category ): bool;

	/**
	 * Records an opt-out.
	 *
	 * @param string $channel      Channel id.
	 * @param string $address_hash Salted hash.
	 * @param string $category     Category, or Category::ALL for a provider stop.
	 * @param string $source       Where it came from, e.g. "link", "sms_stop", "staff".
	 * @param int    $now          Unix time.
	 */
	public function add( string $channel, string $address_hash, string $category, string $source, int $now ): void;

	/**
	 * Removes an opt-out (the recipient opted back in).
	 *
	 * @param string $channel      Channel id.
	 * @param string $address_hash Salted hash.
	 * @param string $category     Category.
	 */
	public function remove( string $channel, string $address_hash, string $category ): void;

	/**
	 * Deletes every opt-out of an address (privacy eraser).
	 *
	 * @param string $address_hash Salted hash.
	 * @return int Rows deleted.
	 */
	public function erase( string $address_hash ): int;
}
