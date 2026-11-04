<?php
/**
 * One row of the send log.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * A message on one channel: sent, skipped with a reason, failed with a code, or waiting to retry
 * (ADR-002 §7). The address is only a hash and a hint.
 */
final class LogEntry {

	public const SENT    = 'sent';
	public const SKIPPED = 'skipped';
	public const FAILED  = 'failed';
	public const RETRY   = 'retry';

	/**
	 * Channel id for rows about the message as a whole (stale, gone, no channel left).
	 */
	public const NO_CHANNEL = 'none';

	/**
	 * Creates the entry.
	 *
	 * @param string $msg_key        Message::dedupe_key().
	 * @param string $event          Event id.
	 * @param string $channel        Channel id or NO_CHANNEL.
	 * @param string $subject_type   Subject type.
	 * @param int    $subject_id     Subject id.
	 * @param string $recipient_kind Recipient kind.
	 * @param string $address_hash   Salted hash, '' when none.
	 * @param string $address_hint   Hint, '' when none.
	 * @param string $status         SENT, SKIPPED, FAILED or RETRY.
	 * @param string $reason         Short code.
	 * @param string $provider_ref   Provider message id.
	 * @param int    $attempts       Attempts on this channel.
	 */
	public function __construct(
		public readonly string $msg_key,
		public readonly string $event,
		public readonly string $channel,
		public readonly string $subject_type,
		public readonly int $subject_id,
		public readonly string $recipient_kind,
		public readonly string $address_hash,
		public readonly string $address_hint,
		public readonly string $status,
		public readonly string $reason = '',
		public readonly string $provider_ref = '',
		public readonly int $attempts = 0,
	) {
	}
}
