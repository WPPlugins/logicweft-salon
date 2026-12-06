<?php
/**
 * The services list table.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Setup\Bookability;
use WP_List_Table;

/**
 * LogicWeft Salon → Services rows (ADR-044). Load wp-admin/includes/class-wp-list-table.php before using it.
 */
final class ServicesListTable extends WP_List_Table {

	public const PLURAL = 'services';

	private const PER_PAGE = 20;

	/**
	 * Rows from ServicesScreen::rows().
	 *
	 * @param array<int, array<string, mixed>> $all   Rows.
	 * @param array<string, mixed>|null        $query Verified query.
	 */
	public function __construct( private array $all, private ?array $query ) {
		parent::__construct(
			array(
				'singular' => 'service',
				'plural'   => self::PLURAL,
				'ajax'     => false,
				'screen'   => ServicesScreen::SLUG,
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
			'cb'       => '<input type="checkbox">',
			'name'     => __( 'Name', 'logicweft-salon' ),
			'category' => __( 'Category', 'logicweft-salon' ),
			'duration' => __( 'Duration', 'logicweft-salon' ),
			'price'    => __( 'Price', 'logicweft-salon' ),
			'staff'    => __( 'Staff', 'logicweft-salon' ),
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
		return array(
			'name'     => array( 'name', false ),
			'category' => array( 'category', false ),
			'duration' => array( 'duration', false ),
			'price'    => array( 'price', false ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return array(
			'bookable_on'  => __( 'Allow online booking', 'logicweft-salon' ),
			'bookable_off' => __( 'Stop online booking', 'logicweft-salon' ),
		);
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
		esc_html_e( 'No services yet. Add one, or import a CSV file.', 'logicweft-salon' );
	}

	/**
	 * The checkbox.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="ids[]" value="' . esc_attr( (string) (int) $item['id'] ) . '" aria-label="' . esc_attr( (string) $item['name'] ) . '">';
	}

	/**
	 * The name, linked to the product editor.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_name( $item ): string {
		$link = get_edit_post_link( (int) $item['id'], 'raw' );
		$name = esc_html( (string) $item['name'] );
		return '<strong>' . ( is_string( $link ) ? '<a class="row-title" href="' . esc_url( $link ) . '">' . $name . '</a>' : $name ) . '</strong>';
	}

	/**
	 * Bookable online: yes, no, or why clients cannot book it although it is switched on, with the link that fixes
	 * it (ADR-084). A service without a price is left out of the booking page; one nobody does shows no times.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	private static function bookable( array $item ): string {
		$reason = (string) ( $item['online'] ?? '' );
		$label  = Bookability::label( $reason );
		if ( '' === $label ) {
			return esc_html( $item['bookable'] ? __( 'Yes', 'logicweft-salon' ) : __( 'No', 'logicweft-salon' ) );
		}
		$url = Bookability::NO_STAFF === $reason ? admin_url( 'admin.php?page=' . StaffScreen::SLUG ) : get_edit_post_link( (int) $item['id'], 'raw' );
		return '<strong>' . esc_html( $label ) . '</strong>' . ( is_string( $url ) && '' !== $url ? '<br><a href="' . esc_url( $url ) . '">' . esc_html( Bookability::fix( $reason ) ) . '</a>' : '' );
	}

	/**
	 * The other columns.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		return match ( $column_name ) {
			/* translators: %s: number of minutes. */
			'duration' => esc_html( sprintf( __( '%s min', 'logicweft-salon' ), number_format_i18n( (int) $item['duration'] ) ) ),
			'price'    => '' === $item['price'] ? '&mdash;' : wp_kses_post( wc_price( (float) $item['price'] ) ),
			'staff'    => esc_html( number_format_i18n( (int) $item['staff'] ) ),
			'bookable' => self::bookable( $item ),
			'category', 'status' => '' === $item[ $column_name ] ? '&mdash;' : esc_html( (string) $item[ $column_name ] ),
			default    => '',
		};
	}
}
