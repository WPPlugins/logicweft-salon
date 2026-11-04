<?php
/**
 * Where audit rows go.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

/**
 * NullAuditStore keeps nothing (LogicWeft Salon Free, whose audit log is Pro); WpdbAuditStore keeps rows in the
 * plugin's table (Plattivo Free; LogicWeft Salon Pro supplies one through a LogicWeft Salon hook). ADR-003 §5, resolved 1.
 */
interface AuditStore {

	/**
	 * Stores an entry.
	 *
	 * @param AuditEntry $entry Entry.
	 * @return int Row id; 0 when nothing was kept.
	 */
	public function add( AuditEntry $entry ): int;

	/**
	 * Entries about one thing, newest first.
	 *
	 * @param string $entity    Entity.
	 * @param int    $entity_id Its id.
	 * @param int    $limit     At most this many.
	 * @return list<array<string, mixed>>
	 */
	public function for_entity( string $entity, int $entity_id, int $limit = 200 ): array;

	/**
	 * Deletes entries older than a time.
	 *
	 * @param int $before Unix time.
	 * @return int Rows deleted.
	 */
	public function prune( int $before ): int;
}
