<?php
/**
 * One audit row.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use DateTimeImmutable;

/**
 * What changed, by whom, on which business day (Plattivo ADR-017 §3's fields, with a scope for the location).
 */
final class AuditEntry {

	/**
	 * Creates the entry.
	 *
	 * @param int               $scope_id      Scope.
	 * @param string            $business_date Y-m-d.
	 * @param int|null          $actor_user_id User, null for the system.
	 * @param int|null          $device_id     Device.
	 * @param string|null       $op_id         Op id.
	 * @param string            $action        What happened, e.g. "day_closed".
	 * @param string            $entity        What it happened to, e.g. "business_day".
	 * @param int|null          $entity_id     Its id.
	 * @param mixed             $before        State before (JSON-encodable), null for none.
	 * @param mixed             $after         State after, null for none.
	 * @param string|null       $reason_code   Reason code.
	 * @param string|null       $reason_text   Reason text (at most 255 characters).
	 * @param int|null          $approved_by   Approving user.
	 * @param string|null       $ip            Client IP.
	 * @param DateTimeImmutable $at            When.
	 */
	public function __construct(
		public readonly int $scope_id,
		public readonly string $business_date,
		public readonly ?int $actor_user_id,
		public readonly ?int $device_id,
		public readonly ?string $op_id,
		public readonly string $action,
		public readonly string $entity,
		public readonly ?int $entity_id,
		public readonly mixed $before,
		public readonly mixed $after,
		public readonly ?string $reason_code,
		public readonly ?string $reason_text,
		public readonly ?int $approved_by,
		public readonly ?string $ip,
		public readonly DateTimeImmutable $at,
	) {
	}
}
