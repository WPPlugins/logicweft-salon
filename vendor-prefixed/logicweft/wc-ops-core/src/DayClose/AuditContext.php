<?php
/**
 * Who did something, where and when.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use DateTimeImmutable;

/**
 * The plugin's command context, in the shape the audit writer needs (Plattivo's CommandContext fields).
 */
final class AuditContext {

	/**
	 * Creates the context.
	 *
	 * @param int               $scope_id  Scope (the plugin's partition key).
	 * @param int               $user_id   Acting user; 0 for the system.
	 * @param DateTimeImmutable $now       When.
	 * @param int|null          $device_id The plugin's device, if known.
	 * @param string|null       $op_id     Idempotency op id, if any.
	 * @param string|null       $ip        Client IP, if known.
	 */
	public function __construct(
		public readonly int $scope_id,
		public readonly int $user_id,
		public readonly DateTimeImmutable $now,
		public readonly ?int $device_id = null,
		public readonly ?string $op_id = null,
		public readonly ?string $ip = null,
	) {
	}
}
