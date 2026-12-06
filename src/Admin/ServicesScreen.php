<?php
/**
 * LogicWeft Salon → Services.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Setup\Bookability;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Product;

/**
 * The services list (ADR-044): a WP list table over the `salon_service` products, with online booking bulk actions.
 * Services are edited in the product editor, where A3's panel holds duration, buffers and add-ons.
 */
final class ServicesScreen {

	public const SLUG = 'logicweft-salon-services';

	private const NOTICE = 'logicweft_salon_services_notice_';

	/**
	 * Hooks the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * LogicWeft Salon → Services.
	 */
	public static function menu(): void {
		Menu::add();
		$hook = add_submenu_page( Menu::SLUG, __( 'Services', 'logicweft-salon' ), __( 'Services', 'logicweft-salon' ), 'manage_woocommerce', self::SLUG, array( self::class, 'render' ) );
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * Admin rows at 32px.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			AdminStyle::rows();
			BookingChecks::enqueue();
		}
	}

	/**
	 * Gives the view its nonce and runs a bulk action.
	 */
	public static function load(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage services.', 'logicweft-salon' ), 403 );
		}
		ListQuery::ensure_nonce( self::SLUG, ServicesListTable::PLURAL );
		$query = ListQuery::verified( ServicesListTable::PLURAL );
		if ( null !== $query && in_array( $query['action'], array( 'bookable_on', 'bookable_off' ), true ) && array() !== $query['ids'] ) {
			$count = self::set_bookable( $query['ids'], 'bookable_on' === $query['action'] );
			set_transient(
				self::NOTICE . get_current_user_id(),
				/* translators: %s: number of services. */
				sprintf( _n( '%s service updated.', '%s services updated.', $count, 'logicweft-salon' ), number_format_i18n( $count ) ),
				60
			);
			wp_safe_redirect( ListQuery::url( self::SLUG, ServicesListTable::PLURAL ) );
			exit;
		}
	}

	/**
	 * Turns online booking on or off for services.
	 *
	 * @param int[] $ids      Product ids.
	 * @param bool  $bookable On or off.
	 * @return int Services changed.
	 */
	public static function set_bookable( array $ids, bool $bookable ): int {
		$count = 0;
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product instanceof ServiceProduct && current_user_can( 'edit_post', $id ) ) {
				$product->set_online_bookable( $bookable );
				$product->save();
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The rows of every service.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows(): array {
		$staff      = array();
		$repository = new StaffRepository();
		$doers      = Bookability::doers( $repository );
		foreach ( $repository->all() as $profile ) {
			foreach ( $profile->skills as $skill ) {
				$staff[ $skill->service_id ] = ( $staff[ $skill->service_id ] ?? 0 ) + 1;
			}
		}
		$products = wc_get_products(
			array(
				'type'    => ProductTypes::SERVICE,
				'status'  => array( 'publish', 'draft', 'pending', 'private' ),
				'limit'   => -1,
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		);
		$statuses = get_post_statuses();
		$rows     = array();
		foreach ( is_array( $products ) ? $products : array() as $product ) {
			if ( ! $product instanceof ServiceProduct ) {
				continue;
			}
			$terms  = wc_get_product_category_list( $product->get_id(), ', ' );
			$rows[] = array(
				'id'       => $product->get_id(),
				'name'     => $product->get_name(),
				'category' => wp_strip_all_tags( (string) $terms ),
				'duration' => $product->get_duration(),
				'price'    => (string) $product->get_regular_price(),
				'staff'    => $staff[ $product->get_id() ] ?? 0,
				'bookable' => $product->get_online_bookable(),
				// Why clients cannot book it online, or '' (ADR-084).
				'online'   => Bookability::of_service( $product, $doers[ $product->get_id() ] ?? 0 ),
				'status'   => $statuses[ $product->get_status() ] ?? $product->get_status(),
			);
		}
		return $rows;
	}

	/**
	 * Prints the list.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage services.', 'logicweft-salon' ), 403 );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		$query = ListQuery::verified( ServicesListTable::PLURAL, array( 'name', 'category', 'duration', 'price' ) );
		$table = new ServicesListTable( self::rows(), $query );
		$table->prepare_items();

		echo '<div class="wrap lws-admin"><h1 class="wp-heading-inline">' . esc_html__( 'Services', 'logicweft-salon' ) . '</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( admin_url( 'post-new.php?post_type=product' ) ) . '">' . esc_html__( 'Add service', 'logicweft-salon' ) . '</a> ';
		if ( current_user_can( Role::CAP_MANAGE ) ) {
			echo '<a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . ImportScreen::SLUG ) ) . '">' . esc_html__( 'Import from CSV', 'logicweft-salon' ) . '</a>';
		}
		echo '<hr class="wp-header-end">';
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_string( $notice ) ) {
			delete_transient( $key );
			wp_admin_notice(
				esc_html( $notice ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		}
		// What still stands between a client and a booking, if anything (ADR-084).
		BookingChecks::render();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		$table->search_box( __( 'Search services', 'logicweft-salon' ), 'logicweft-salon-services' );
		$table->display();
		echo '</form><p class="description">' . esc_html__( 'Choose "Salon service" as the product type when you add a service.', 'logicweft-salon' ) . '</p></div>';
	}
}
