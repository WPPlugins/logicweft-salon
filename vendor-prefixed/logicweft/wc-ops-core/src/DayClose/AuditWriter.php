<?php
/**
 * Writes audit entries inside the command transaction.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * Plattivo ADR-017: an audit entry is written inside the transaction of the change it describes, so neither
 * commits without the other. The business date comes from the scope's day start and never opens a day.
 */
final class AuditWriter {

	/**
	 * Creates the writer.
	 *
	 * @param AuditStore      $store          Where entries go.
	 * @param BusinessDays    $days           Business dates.
	 * @param Closure(): bool $in_transaction Whether the plugin's command transaction is active.
	 */
	public function __construct(
		private readonly AuditStore $store,
		private readonly BusinessDays $days,
		private readonly Closure $in_transaction,
	) {
	}

	/**
	 * Records an entry.
	 *
	 * @param AuditContext $context     Who, where, when.
	 * @param string       $action      What happened: lowercase letters, digits, "_" and ".", at most 48.
	 * @param string       $entity      What it happened to: lowercase letters, digits and "_", at most 32.
	 * @param int|null     $entity_id   Its id.
	 * @param mixed        $before      State before, null for none.
	 * @param mixed        $after       State after, null for none.
	 * @param string|null  $reason_code Reason code: lowercase letters, digits and "_", at most 32.
	 * @param string|null  $reason_text Reason text; cut to 255 characters.
	 * @param int|null     $approved_by Approving user.
	 * @return int Row id; 0 when the store keeps nothing.
	 * @throws LogicException When no transaction is active.
	 * @throws InvalidArgumentException On a malformed action, entity or reason code.
	 */
	public function record( AuditContext $context, string $action, string $entity, ?int $entity_id, mixed $before, mixed $after, ?string $reason_code = null, ?string $reason_text = null, ?int $approved_by = null ): int {
		if ( ! ( $this->in_transaction )() ) {
			throw new LogicException( 'Audit entries must be written inside the command transaction.' );
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_.]{0,47}$/', $action ) ) {
			throw new InvalidArgumentException( 'Invalid audit action.' );
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}$/', $entity ) ) {
			throw new InvalidArgumentException( 'Invalid audit entity.' );
		}
		if ( null !== $reason_code && 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $reason_code ) ) {
			throw new InvalidArgumentException( 'Invalid audit reason code.' );
		}

		return $this->store->add(
			new AuditEntry(
				$context->scope_id,
				$this->days->business_date( $context->scope_id, $context->now ),
				$context->user_id > 0 ? $context->user_id : null,
				$context->device_id,
				$context->op_id,
				$action,
				$entity,
				$entity_id,
				$before,
				$after,
				$reason_code,
				null === $reason_text ? null : mb_substr( $reason_text, 0, 255 ),
				$approved_by,
				$context->ip,
				$context->now
			)
		);
	}
}
