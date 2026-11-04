<?php
/**
 * An audit store that keeps nothing.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

/**
 * For a plugin whose audit log is not part of it (LogicWeft Salon Free): commands still call the writer, which still
 * refuses to run outside a transaction, and an add-on can swap in a real store.
 */
final class NullAuditStore implements AuditStore {

	/**
	 * Keeps nothing.
	 *
	 * @param AuditEntry $entry Entry.
	 */
	public function add( AuditEntry $entry ): int {
		unset( $entry );
		return 0;
	}

	/**
	 * Nothing kept.
	 *
	 * @param string $entity    Entity.
	 * @param int    $entity_id Its id.
	 * @param int    $limit     Limit.
	 */
	public function for_entity( string $entity, int $entity_id, int $limit = 200 ): array {
		unset( $entity, $entity_id, $limit );
		return array();
	}

	/**
	 * Nothing to delete.
	 *
	 * @param int $before Unix time.
	 */
	public function prune( int $before ): int {
		unset( $before );
		return 0;
	}
}
