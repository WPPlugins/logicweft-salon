<?php
/**
 * One message to one recipient.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use InvalidArgumentException;

/**
 * An event, a recipient, the subject it is about and what the merge fields read (ADR-002 §3).
 *
 * `key` says what makes it unique, e.g. `appointment:42:reminder_24h:202610251000`; with the recipient it
 * is the once-only key. Putting what the message depends on into the key (the appointment time) makes a
 * reminder for a moved appointment stale, so it is skipped when it runs.
 */
final class Message {

	public const TEST_SUBJECT = 'test';

	/**
	 * Creates the message.
	 *
	 * @param string               $event        Event id.
	 * @param Recipient            $recipient    Recipient.
	 * @param string               $subject_type What it is about, e.g. "appointment", "order", "queue".
	 * @param int                  $subject_id   Its id.
	 * @param string               $key          Unique key: letters, digits and `:_.-`.
	 * @param array<string, mixed> $context      What merge fields read.
	 * @throws InvalidArgumentException On an invalid subject type or key.
	 */
	public function __construct(
		public readonly string $event,
		public readonly Recipient $recipient,
		public readonly string $subject_type,
		public readonly int $subject_id,
		public readonly string $key,
		public readonly array $context = array(),
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}$/', $subject_type ) ) {
			throw new InvalidArgumentException( 'Invalid subject type.' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9:_.-]{1,150}$/', $key ) ) {
			throw new InvalidArgumentException( 'Invalid message key.' );
		}
	}

	/**
	 * The once-only key: the message key and the recipient.
	 */
	public function dedupe_key(): string {
		return $this->key . '#' . $this->recipient->ref;
	}

	/**
	 * Whether this is a settings test send (merge fields use their samples).
	 */
	public function is_test(): bool {
		return self::TEST_SUBJECT === $this->subject_type;
	}

	/**
	 * Action Scheduler arguments: references only, never an address or a name.
	 *
	 * @return array{0: string, 1: string, 2: int, 3: string, 4: string}
	 */
	public function job_args(): array {
		return array( $this->event, $this->subject_type, $this->subject_id, $this->recipient->ref, $this->key );
	}
}
