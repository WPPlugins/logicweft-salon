<?php
/**
 * The nonced query of a list table screen.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * Search, sort and paging for the WP list tables (ADR-044). Every view carries the list table's own `bulk-<plural>`
 * nonce: a request without it is redirected to the same page with one, so the header and paging links WordPress
 * builds from the current URL keep it, and the screen reads nothing it has not verified.
 */
final class ListQuery {

	/**
	 * Redirects a view that has no valid nonce to the plain page with one; exits when it does.
	 *
	 * @param string $page   Page slug.
	 * @param string $plural List table plural.
	 */
	public static function ensure_nonce( string $page, string $plural ): void {
		if ( null !== self::verified( $plural ) ) {
			return;
		}
		wp_safe_redirect( self::url( $page, $plural ) );
		exit;
	}

	/**
	 * The plain, nonced page URL.
	 *
	 * @param string $page   Page slug.
	 * @param string $plural List table plural.
	 */
	public static function url( string $page, string $plural ): string {
		return add_query_arg( '_wpnonce', wp_create_nonce( 'bulk-' . $plural ), admin_url( 'admin.php?page=' . $page ) );
	}

	/**
	 * The sanitized query when its nonce is valid, else null.
	 *
	 * @param string   $plural List table plural.
	 * @param string[] $orders Sortable columns.
	 * @return array{s: string, orderby: string, order: string, paged: int, ids: int[], action: string}|null
	 */
	public static function verified( string $plural, array $orders = array() ): ?array {
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bulk-' . $plural ) ) {
			return null;
		}
		$schema = array(
			's'       => array(
				'type' => 'text',
				'max'  => 191,
			),
			'orderby' => 'key',
			'order'   => 'key',
			'paged'   => array(
				'type' => 'int',
				'min'  => 1,
			),
			'action'  => 'key',
			'action2' => 'key',
			'ids'     => array(
				'type'  => 'list',
				'max'   => 500,
				'items' => array(
					'type' => 'int',
					'min'  => 1,
				),
			),
		);
		// Each list query field on its own, sanitized as text; the schema then validates it.
		$raw = array();
		foreach ( array_keys( $schema ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$raw[ $key ] = is_array( $_GET[ $key ] ) ? map_deep( wp_unslash( $_GET[ $key ] ), 'sanitize_textarea_field' ) : sanitize_textarea_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		$result  = Input::fields( $raw, $schema );
		$values  = is_array( $result->value ) ? $result->value : array();
		$orderby = is_string( $values['orderby'] ?? null ) && in_array( $values['orderby'], $orders, true ) ? $values['orderby'] : '';
		$action  = is_string( $values['action'] ?? null ) && '' !== $values['action'] && '-1' !== $values['action'] ? $values['action'] : ( is_string( $values['action2'] ?? null ) ? $values['action2'] : '' );
		return array(
			's'       => is_string( $values['s'] ?? null ) ? trim( $values['s'] ) : '',
			'orderby' => $orderby,
			'order'   => 'desc' === ( $values['order'] ?? '' ) ? 'desc' : 'asc',
			'paged'   => is_int( $values['paged'] ?? null ) ? $values['paged'] : 1,
			'ids'     => array_values( array_filter( is_array( $values['ids'] ?? null ) ? $values['ids'] : array(), 'is_int' ) ),
			'action'  => $action,
		);
	}

	/**
	 * Filters, sorts and pages rows in memory (a salon has hundreds of services or staff, not thousands).
	 *
	 * @param array<int, array<string, mixed>> $rows   Rows.
	 * @param array<string, mixed>|null        $query  From verified().
	 * @param string                           $search Field the search matches.
	 * @param int                              $per    Rows per page.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function apply( array $rows, ?array $query, string $search, int $per ): array {
		$s = is_string( $query['s'] ?? null ) ? $query['s'] : '';
		if ( '' !== $s ) {
			$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => false !== mb_stripos( (string) ( $row[ $search ] ?? '' ), $s ) ) );
		}
		$orderby = is_string( $query['orderby'] ?? null ) && '' !== $query['orderby'] ? $query['orderby'] : '';
		if ( '' !== $orderby ) {
			$desc = 'desc' === ( $query['order'] ?? '' );
			usort(
				$rows,
				static function ( array $a, array $b ) use ( $orderby, $desc ): int {
					$x   = $a[ $orderby ] ?? '';
					$y   = $b[ $orderby ] ?? '';
					$cmp = is_numeric( $x ) && is_numeric( $y ) ? ( (float) $x <=> (float) $y ) : strnatcasecmp( (string) $x, (string) $y );
					return $desc ? -$cmp : $cmp;
				}
			);
		}
		$page = max( 1, is_int( $query['paged'] ?? null ) ? $query['paged'] : 1 );
		return array(
			'rows'  => array_slice( $rows, ( $page - 1 ) * $per, $per ),
			'total' => count( $rows ),
		);
	}
}
