<?php
/**
 * Filtered client lists.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

use LogicWeft\Salon\Install\Schema;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The plugin's own tables; every value goes through prepare() (the values are passed in one array) and the SQL is built only from fixed fragments.

/**
 * ADR-075 §4. Reads `logicweft_salon_clients` (read-only) by filters: the client search, and the lists and segments
 * of add-ons. Filters, all optional:
 *
 * - `search` (string): phone digits (3 or more; other numbers too), or text in the name or email;
 * - `tags` (string[]) with `tags_match` `any` (default) or `all`;
 * - `last_visit_before`, `last_visit_after` (UTC seconds): clients who visited, last before or after it;
 * - `never_visited` (bool);
 * - `min_visits`, `max_visits` (int); `min_spend` (decimal string);
 * - `birthday_month` (1–12); `min_no_shows` (int);
 * - `created_after`, `created_before` (UTC seconds).
 *
 * Unknown filters are ignored; an invalid value is left out.
 */
final class ClientQuery {

	public const ORDERS = array( 'name', 'last_visit', 'visits', 'spend', 'created' );

	private const COLUMNS = array(
		'name'       => 'name',
		'last_visit' => 'last_visit_at',
		'visits'     => 'visit_count',
		'spend'      => 'spend_total',
		'created'    => 'created_at',
	);

	/**
	 * Creates the query.
	 *
	 * @param array<string, mixed> $filters Filters (above).
	 */
	public function __construct( private readonly array $filters = array() ) {
	}

	/**
	 * A page of clients.
	 *
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Clients per page, 1–200.
	 * @param string $orderby  One of ORDERS.
	 * @param string $order    `asc` or `desc`.
	 * @return Client[]
	 */
	public function clients( int $page = 1, int $per_page = 20, string $orderby = 'name', string $order = 'asc' ): array {
		global $wpdb;
		$parts = array();
		$args  = array();
		$this->conditions( $parts, $args );
		$per_page = max( 1, min( 200, $per_page ) );
		$values   = array_merge( array( self::table( 'clients' ) ), $args, array( self::COLUMNS[ $orderby ] ?? 'name', $per_page, ( max( 1, $page ) - 1 ) * $per_page ) );
		$ids      = 'desc' === strtolower( $order )
			? $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE ' . implode( ' AND ', $parts ) . ' ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d', $values ) )
			: $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE ' . implode( ' AND ', $parts ) . ' ORDER BY %i ASC, id ASC LIMIT %d OFFSET %d', $values ) );
		return ( new ClientRepository() )->find_many( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * How many clients match.
	 */
	public function count(): int {
		global $wpdb;
		$parts = array();
		$args  = array();
		$this->conditions( $parts, $args );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . implode( ' AND ', $parts ), array_merge( array( self::table( 'clients' ) ), $args ) ) );
	}

	/**
	 * Matching ids after an id, in id order (batches).
	 *
	 * @param int $after_id Last id done.
	 * @param int $limit    Most ids.
	 * @return int[]
	 */
	public function ids_after( int $after_id, int $limit = 100 ): array {
		global $wpdb;
		$parts = array();
		$args  = array();
		$this->conditions( $parts, $args );
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE ' . implode( ' AND ', $parts ) . ' AND id > %d ORDER BY id LIMIT %d', array_merge( array( self::table( 'clients' ) ), $args, array( $after_id, max( 1, $limit ) ) ) ) );
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * The conditions, each a fixed SQL fragment with placeholders, and their values in order.
	 *
	 * @param string[]               $parts Fragments, joined with AND.
	 * @param array<int, int|string> $args  Values.
	 */
	private function conditions( array &$parts, array &$args ): void {
		global $wpdb;
		$f = $this->filters;
		// Erased cards (a privacy request) are left out of every list.
		$parts[] = 'phone NOT LIKE %s';
		$args[]  = ClientRepository::ERASED . '%';
		$int     = static fn( string $key ): ?int => isset( $f[ $key ] ) && is_numeric( $f[ $key ] ) ? (int) $f[ $key ] : null;
		$time    = static fn( ?int $ts ): string => gmdate( 'Y-m-d H:i:s', (int) $ts );

		$search = isset( $f['search'] ) && is_string( $f['search'] ) ? trim( $f['search'] ) : '';
		if ( '' !== $search ) {
			$digits = Phone::digits( $search );
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			if ( strlen( $digits ) >= 3 ) {
				$phone   = '%' . $wpdb->esc_like( $digits ) . '%';
				$parts[] = '(phone LIKE %s OR name LIKE %s OR id IN (SELECT client_id FROM %i WHERE phone LIKE %s))';
				array_push( $args, $phone, $like, self::table( 'client_phones' ), $phone );
			} else {
				$parts[] = '(name LIKE %s OR email LIKE %s)';
				array_push( $args, $like, $like );
			}
		}
		$tags = isset( $f['tags'] ) && is_array( $f['tags'] ) ? array_values( array_filter( array_map( static fn( $tag ): string => is_scalar( $tag ) ? trim( (string) $tag ) : '', $f['tags'] ), static fn( string $tag ): bool => '' !== $tag ) ) : array();
		if ( array() !== $tags ) {
			$each = array();
			foreach ( $tags as $tag ) {
				// Tags are stored as a JSON list: match the tag with its quotes, encoded as the repository writes it.
				$each[] = 'tags_json LIKE %s';
				$args[] = '%' . $wpdb->esc_like( (string) wp_json_encode( $tag ) ) . '%';
			}
			$parts[] = '(' . implode( 'all' === ( $f['tags_match'] ?? 'any' ) ? ' AND ' : ' OR ', $each ) . ')';
		}
		if ( null !== $int( 'last_visit_before' ) ) {
			$parts[] = 'last_visit_at IS NOT NULL AND last_visit_at < %s';
			$args[]  = $time( $int( 'last_visit_before' ) );
		}
		if ( null !== $int( 'last_visit_after' ) ) {
			$parts[] = 'last_visit_at >= %s';
			$args[]  = $time( $int( 'last_visit_after' ) );
		}
		if ( ! empty( $f['never_visited'] ) ) {
			$parts[] = 'last_visit_at IS NULL';
		}
		if ( null !== $int( 'min_visits' ) ) {
			$parts[] = 'visit_count >= %d';
			$args[]  = (int) $int( 'min_visits' );
		}
		if ( null !== $int( 'max_visits' ) ) {
			$parts[] = 'visit_count <= %d';
			$args[]  = (int) $int( 'max_visits' );
		}
		$spend = isset( $f['min_spend'] ) && is_scalar( $f['min_spend'] ) ? trim( (string) $f['min_spend'] ) : '';
		if ( 1 === preg_match( '/^\d{1,14}(\.\d{1,4})?$/', $spend ) ) {
			$parts[] = 'spend_total >= %s';
			$args[]  = $spend;
		}
		$month = $int( 'birthday_month' );
		if ( null !== $month && $month >= 1 && $month <= 12 ) {
			$parts[] = 'MONTH(birthday) = %d';
			$args[]  = $month;
		}
		if ( null !== $int( 'min_no_shows' ) ) {
			$parts[] = 'no_show_count >= %d';
			$args[]  = (int) $int( 'min_no_shows' );
		}
		if ( null !== $int( 'created_after' ) ) {
			$parts[] = 'created_at >= %s';
			$args[]  = $time( $int( 'created_after' ) );
		}
		if ( null !== $int( 'created_before' ) ) {
			$parts[] = 'created_at < %s';
			$args[]  = $time( $int( 'created_before' ) );
		}
	}

	/**
	 * Full table name.
	 *
	 * @param string $table Short name.
	 */
	private static function table( string $table ): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )[ $table ];
	}
}
