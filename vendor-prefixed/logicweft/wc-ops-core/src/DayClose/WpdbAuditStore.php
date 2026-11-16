<?php
/**
 * Audit rows in the plugin's table.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use wpdb;

/**
 * Over an audit table (Schema::audit_log()). Times in UTC; before/after as JSON; nullable columns stored as
 * NULL, not empty strings.
 */
final class WpdbAuditStore implements AuditStore {

	/**
	 * Creates the store.
	 *
	 * @param wpdb   $db           Database.
	 * @param string $table        Full table name.
	 * @param string $scope_column Scope column name, "scope_id" by default.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly string $table,
		private readonly string $scope_column = 'scope_id',
	) {
	}

	/**
	 * Stores an entry.
	 *
	 * @param AuditEntry $entry Entry.
	 */
	public function add( AuditEntry $entry ): int {
		$json     = static fn( mixed $value ): string => null === $value ? '' : (string) wp_json_encode( $value );
		$inserted = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			$this->db->prepare(
				'INSERT INTO %i (%i, business_date, actor_user_id, device_id, op_id, action, entity, entity_id, before_json, after_json, reason_code, reason_text, approved_by, ip, created_at)
				VALUES (%d, %s, NULLIF(%d, 0), NULLIF(%d, 0), NULLIF(%s, \'\'), %s, %s, NULLIF(%d, 0), NULLIF(%s, \'\'), NULLIF(%s, \'\'), NULLIF(%s, \'\'), NULLIF(%s, \'\'), NULLIF(%d, 0), NULLIF(%s, \'\'), %s)',
				$this->table,
				$this->scope_column,
				$entry->scope_id,
				$entry->business_date,
				$entry->actor_user_id ?? 0,
				$entry->device_id ?? 0,
				$entry->op_id ?? '',
				$entry->action,
				$entry->entity,
				$entry->entity_id ?? 0,
				$json( $entry->before ),
				$json( $entry->after ),
				$entry->reason_code ?? '',
				$entry->reason_text ?? '',
				$entry->approved_by ?? 0,
				$entry->ip ?? '',
				gmdate( 'Y-m-d H:i:s', $entry->at->getTimestamp() )
			)
		);
		return 1 === $inserted ? (int) $this->db->insert_id : 0;
	}

	/**
	 * Entries about one thing, newest first.
	 *
	 * @param string $entity    Entity.
	 * @param int    $entity_id Its id.
	 * @param int    $limit     At most this many.
	 * @return list<array<string, mixed>>
	 */
	public function for_entity( string $entity, int $entity_id, int $limit = 200 ): array {
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE entity = %s AND entity_id = %d ORDER BY id DESC LIMIT %d', $this->table, $entity, $entity_id, max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		return array_values( array_filter( (array) $rows, 'is_array' ) );
	}

	/**
	 * Deletes entries older than a time, 1000 at a time.
	 *
	 * @param int $before Unix time.
	 */
	public function prune( int $before ): int {
		$at      = gmdate( 'Y-m-d H:i:s', $before );
		$deleted = 0;
		do {
			$rows     = (int) $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE created_at < %s LIMIT 1000', $this->table, $at ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			$deleted += $rows;
		} while ( 1000 === $rows );
		return $deleted;
	}
}
