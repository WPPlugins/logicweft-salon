<?php
/**
 * The staff list table.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Setup\Bookability;
use WP_List_Table;

/**
 * LogicWeft Salon → Staff rows (ADR-044). Load wp-admin/includes/class-wp-list-table.php before using it.
 */
final class StaffListTable extends WP_List_Table {

	public const PLURAL = 'staff-members';

	public const SORTABLE = array( 'name', 'level', 'services', 'status' );

	private const PER_PAGE = 20;

	/**
	 * Rows from StaffScreen.
	 *
	 * @param array<int, array<string, mixed>> $all   Rows.
	 * @param array<string, mixed>|null        $query Verified query.
	 */
	public function __construct( private array $all, private ?array $query ) {
		parent::__construct(
			array(
				'singular' => 'staff-member',
				'plural'   => self::PLURAL,
				'ajax'     => false,
				'screen'   => StaffScreen::SLUG,
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'name'     => __( 'Name', 'logicweft-salon' ),
			'level'    => __( 'Level', 'logicweft-salon' ),
			'services' => __( 'Services', 'logicweft-salon' ),
			'bookable' => __( 'Bookable online', 'logicweft-salon' ),
			'status'   => __( 'Status', 'logicweft-salon' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns() {
		return array_combine( self::SORTABLE, array_map( static fn ( string $column ): array => array( $column, false ), self::SORTABLE ) );
	}

	/**
	 * Filters, sorts and pages the rows.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'name' );
		$page                  = ListQuery::apply( $this->all, $this->query, 'name', self::PER_PAGE );
		$this->items           = $page['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $page['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function no_items(): void {
		esc_html_e( 'No staff yet. Add a user below to start.', 'logicweft-salon' );
	}

	/**
	 * The name, linked to the profile.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_name( $item ): string {
		return '<strong><a class="row-title" href="' . esc_url( (string) $item['url'] ) . '">' . esc_html( (string) $item['name'] ) . '</a></strong>';
	}

	/**
	 * Bookable online: yes, no, or why clients find no times with this person although they are switched on, with a
	 * link to their profile (ADR-084).
	 *
	 * @param array<string, mixed> $item Row.
	 */
	private static function bookable( array $item ): string {
		$reason = (string) ( $item['online'] ?? '' );
		$label  = Bookability::label( $reason );
		if ( '' === $label ) {
			return esc_html( $item['bookable'] ? __( 'Yes', 'logicweft-salon' ) : __( 'No', 'logicweft-salon' ) );
		}
		return '<strong>' . esc_html( $label ) . '</strong><br><a href="' . esc_url( (string) $item['url'] ) . '">' . esc_html( Bookability::fix( $reason ) ) . '</a>';
	}

	/**
	 * The other columns.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		return match ( $column_name ) {
			'services' => esc_html( number_format_i18n( (int) $item['services'] ) ),
			'bookable' => self::bookable( $item ),
			'level', 'status' => esc_html( (string) $item[ $column_name ] ),
			default    => '',
		};
	}
}
