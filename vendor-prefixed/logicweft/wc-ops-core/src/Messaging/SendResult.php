<?php
/**
 * What a channel reports after trying to send.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * Sent; a temporary failure (retried, then the next channel); or a permanent one (the next channel).
 */
final class SendResult {

	public const SENT      = 'sent';
	public const TEMPORARY = 'temporary';
	public const PERMANENT = 'permanent';

	/**
	 * Creates the result.
	 *
	 * @param string $status       SENT, TEMPORARY or PERMANENT.
	 * @param string $reason       Short code for the log, e.g. "mail_failed", "disabled".
	 * @param string $provider_ref The provider's message id, if any.
	 */
	private function __construct(
		public readonly string $status,
		public readonly string $reason = '',
		public readonly string $provider_ref = '',
	) {
	}

	/**
	 * Sent.
	 *
	 * @param string $provider_ref The provider's message id.
	 */
	public static function sent( string $provider_ref = '' ): self {
		return new self( self::SENT, '', $provider_ref );
	}

	/**
	 * Failed, may work later (timeout, rate limit, mail server down).
	 *
	 * @param string $reason Short code.
	 */
	public static function temporary( string $reason ): self {
		return new self( self::TEMPORARY, $reason );
	}

	/**
	 * Failed for good on this channel (invalid number, email turned off).
	 *
	 * @param string $reason Short code.
	 */
	public static function permanent( string $reason ): self {
		return new self( self::PERMANENT, $reason );
	}
}
