<?php
/**
 * Message categories.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * What a message is for decides opt-out and quiet hours (ADR-002 §4–5).
 */
final class Category {

	/**
	 * The recipient just acted or is waiting: booking confirmed, chair ready. Ignores quiet hours; only a
	 * provider-required stop blocks it.
	 */
	public const TRANSACTIONAL = 'transactional';

	/**
	 * A reminder: waits out quiet hours; the recipient may opt out per channel.
	 */
	public const REMINDER = 'reminder';

	/**
	 * Review requests, campaigns, rebook nudges: waits out quiet hours; opt-out always honoured.
	 */
	public const MARKETING = 'marketing';

	/**
	 * Opt-out category for a provider stop (an SMS "STOP"): blocks every category on that channel.
	 */
	public const ALL = 'all';

	/**
	 * Categories a message can have.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::TRANSACTIONAL, self::REMINDER, self::MARKETING );
	}
}
