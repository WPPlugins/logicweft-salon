<?php
/**
 * The channels a plugin's messages may use.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * Filled by the plugin's `channels` callable, which fires its own hook for add-ons (ADR-002 §2).
 */
final class ChannelRegistry {

	/**
	 * Channels by id.
	 *
	 * @var array<string, Channel>
	 */
	private array $channels = array();

	/**
	 * Adds a channel, replacing one with the same id.
	 *
	 * @param Channel $channel Channel.
	 */
	public function register( Channel $channel ): void {
		$this->channels[ $channel->id() ] = $channel;
	}

	/**
	 * A channel by id.
	 *
	 * @param string $id Channel id.
	 */
	public function get( string $id ): ?Channel {
		return $this->channels[ $id ] ?? null;
	}

	/**
	 * All channels.
	 *
	 * @return array<string, Channel>
	 */
	public function all(): array {
		return $this->channels;
	}
}
