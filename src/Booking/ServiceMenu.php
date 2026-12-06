<?php
/**
 * The booking widget's service menu.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Operator\BusyControls;
use LogicWeft\Salon\Operator\BusyRules;
use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Product_Variation;

/**
 * Step 1 of the booking widget (plan B2, ADR-017): published, online-bookable services with their variants,
 * add-ons and categories, and the currency the widget formats money with. Money is a decimal string.
 */
final class ServiceMenu {

	/**
	 * Creates the menu builder.
	 *
	 * @param StaffRepository $staff Staff, for the "with Priya, Maya" line and staff price overrides.
	 */
	public function __construct( private readonly StaffRepository $staff = new StaffRepository() ) {}

	/**
	 * The menu.
	 *
	 * @param string $category Only this product_cat slug, or '' for all.
	 * @return array{currency: array<string, mixed>, categories: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>, addons: array<int, array<string, mixed>>}
	 */
	public function build( string $category = '' ): array {
		$args = array(
			'type'    => ProductTypes::SERVICE,
			'status'  => 'publish',
			'limit'   => -1,
			'orderby' => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
			'return'  => 'objects',
		);
		if ( '' !== $category ) {
			$args['category'] = array( $category );
		}
		$away     = BusyControls::held( BusyRules::STAFF );
		$held     = BusyControls::held( BusyRules::SERVICE );
		$staff    = array_filter( $this->staff->all( true ), static fn( StaffProfile $s ): bool => $s->online_bookable && ! in_array( $s->id, $away, true ) );
		$services = array();
		$terms    = array();
		foreach ( (array) wc_get_products( $args ) as $product ) {
			if ( ! $product instanceof ServiceProduct || ! $product->get_online_bookable() || 'hidden' === $product->get_catalog_visibility() || in_array( $product->get_id(), $held, true ) ) {
				continue;
			}
			$row = $this->service( $product, $staff );
			if ( null === $row ) {
				continue;
			}
			foreach ( $row['categories'] as $slug ) {
				$terms[ $slug ] = true;
			}
			$services[] = $row;
		}

		$addons = $this->addons( array_column( $services, 'id' ) );
		foreach ( $services as $i => $service ) {
			$services[ $i ]['addons'] = array_values(
				array_map(
					static fn( array $addon ): int => $addon['id'],
					array_filter( $addons, static fn( array $addon ): bool => in_array( $service['id'], $addon['services'], true ) )
				)
			);
		}

		$menu = array(
			'currency'   => self::currency(),
			'categories' => self::categories( array_keys( $terms ) ),
			'services'   => $services,
			'addons'     => array_values( $addons ),
		);
		/**
		 * Filters the booking widget's service menu before it is sent.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $menu     Menu.
		 * @param string $category Category slug asked for, or ''.
		 */
		return apply_filters( 'logicweft_salon/booking/menu', $menu, $category );
	}

	/**
	 * Whether a service has a price a client could pay: its own, or a purchasable variant's. One without is left out
	 * of the menu (service()); the Services screen and the first-run checks say so (ADR-084).
	 *
	 * @param ServiceProduct $product Service.
	 */
	public static function priced( ServiceProduct $product ): bool {
		if ( '' !== (string) $product->get_price() ) {
			return true;
		}
		foreach ( $product->get_visible_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( $variation instanceof WC_Product_Variation && $variation->is_purchasable() && '' !== (string) $variation->get_price() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One service row; null when it cannot be booked (no price).
	 *
	 * @param ServiceProduct      $product Service.
	 * @param array<StaffProfile> $staff  Active, online-bookable staff.
	 * @return array<string, mixed>|null
	 */
	private function service( ServiceProduct $product, array $staff ): ?array {
		$variants = array();
		foreach ( $product->get_visible_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation instanceof WC_Product_Variation || ! $variation->is_purchasable() || '' === (string) $variation->get_price() ) {
				continue;
			}
			$minutes    = $variation->get_meta( ServiceProduct::META_DURATION );
			$variants[] = array(
				'id'       => $variation->get_id(),
				'name'     => html_entity_decode( wc_get_formatted_variation( $variation, true, false ), ENT_QUOTES, 'UTF-8' ),
				'duration' => is_numeric( $minutes ) ? (int) $minutes : $product->get_duration(),
				'price'    => self::money( (string) $variation->get_price() ),
			);
		}
		$price = '' === (string) $product->get_price() ? null : self::money( (string) $product->get_price() );
		if ( array() === $variants && null === $price ) {
			return null;
		}

		$prices = array() === $variants ? array( $price ) : array_column( $variants, 'price' );
		$names  = array();
		foreach ( $staff as $member ) {
			$skill = $member->skill( $product->get_id() );
			if ( null === $skill ) {
				continue;
			}
			$names[] = $member->display_name;
			if ( null !== $skill->price ) {
				$prices[] = self::money( $skill->price );
			}
		}
		usort( $prices, static fn( string $a, string $b ): int => self::compare( $a, $b ) );

		$image = $product->get_image_id();
		return array(
			'id'          => $product->get_id(),
			'name'        => html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ),
			'description' => wp_strip_all_tags( $product->get_short_description() ),
			'categories'  => self::slugs( $product->get_category_ids() ),
			'duration'    => $product->get_duration(),
			'price'       => array() === $variants ? $price : $prices[0],
			'fromPrice'   => $prices[0],
			'from'        => count( array_unique( $prices ) ) > 1,
			'staff'       => count( $names ) <= 2 ? $names : array(),
			'image'       => $image ? (string) wp_get_attachment_image_url( (int) $image, 'thumbnail' ) : '',
			'variants'    => $variants,
			'addons'      => array(),
			// A team or room service is booked on its own: the engine chains neither (ADR-015 §4, ADR-069).
			'alone'       => self::alone( $product ),
		);
	}

	/**
	 * Whether a service is booked on its own, from its spec as add-ons fill it.
	 *
	 * @param ServiceProduct $product Service.
	 */
	public static function alone( ServiceProduct $product ): bool {
		$spec = SlotFinder::service_spec( $product );
		return $spec->staff_count > 1 || null !== $spec->resource_type;
	}

	/**
	 * Published add-ons allowed on any of these services, by id.
	 *
	 * @param array<int> $service_ids Service ids on the menu.
	 * @return array<int, array<string, mixed>>
	 */
	private function addons( array $service_ids ): array {
		$rows     = array();
		$held     = BusyControls::held( BusyRules::ADDON );
		$products = wc_get_products(
			array(
				'type'    => ProductTypes::ADDON,
				'status'  => 'publish',
				'limit'   => -1,
				'orderby' => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
			)
		);
		foreach ( (array) $products as $addon ) {
			if ( ! $addon instanceof AddonProduct || '' === (string) $addon->get_price() || in_array( $addon->get_id(), $held, true ) ) {
				continue;
			}
			$on = array_values( array_intersect( $addon->get_allowed_services(), $service_ids ) );
			if ( array() === $on ) {
				continue;
			}
			$rows[ $addon->get_id() ] = array(
				'id'       => $addon->get_id(),
				'name'     => html_entity_decode( $addon->get_name(), ENT_QUOTES, 'UTF-8' ),
				'minutes'  => $addon->get_extra_minutes(),
				'price'    => self::money( (string) $addon->get_price() ),
				'services' => $on,
			);
		}
		return $rows;
	}

	/**
	 * The categories in use, in the shop's term order.
	 *
	 * @param array<string> $slugs Slugs.
	 * @return array<int, array{slug: string, name: string}>
	 */
	private static function categories( array $slugs ): array {
		if ( array() === $slugs ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'slug'       => $slugs,
				'hide_empty' => false,
				'orderby'    => 'term_order',
			)
		);
		$rows  = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$rows[] = array(
				'slug' => $term->slug,
				'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $rows;
	}

	/**
	 * Category slugs for term ids.
	 *
	 * @param array<int> $ids Term ids.
	 * @return array<string>
	 */
	private static function slugs( array $ids ): array {
		$slugs = array();
		foreach ( $ids as $id ) {
			$term = get_term( (int) $id, 'product_cat' );
			if ( $term instanceof \WP_Term ) {
				$slugs[] = $term->slug;
			}
		}
		return $slugs;
	}

	/**
	 * The store currency, for formatting money in the widget.
	 *
	 * @return array{code: string, symbol: string, position: string, decimals: int, decimalSeparator: string, thousandSeparator: string}
	 */
	public static function currency(): array {
		return array(
			'code'              => get_woocommerce_currency(),
			'symbol'            => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'position'          => (string) get_option( 'woocommerce_currency_pos', 'left' ),
			'decimals'          => wc_get_price_decimals(),
			'decimalSeparator'  => wc_get_price_decimal_separator(),
			'thousandSeparator' => wc_get_price_thousand_separator(),
		);
	}

	/**
	 * A price as a decimal string in the store's decimals.
	 *
	 * @param string $amount Amount.
	 */
	private static function money( string $amount ): string {
		return (string) wc_format_decimal( $amount, wc_get_price_decimals() );
	}

	/**
	 * Compares two decimal strings without floats.
	 *
	 * @param string $a First.
	 * @param string $b Second.
	 */
	private static function compare( string $a, string $b ): int {
		return function_exists( 'bccomp' ) ? bccomp( $a, $b, 4 ) : ( self::cents( $a ) <=> self::cents( $b ) );
	}

	/**
	 * A decimal string in ten-thousandths, as an integer.
	 *
	 * @param string $amount Amount.
	 */
	private static function cents( string $amount ): int {
		$parts = explode( '.', $amount . '.' );
		return (int) $parts[0] * 10000 + (int) str_pad( substr( $parts[1], 0, 4 ), 4, '0' );
	}
}
