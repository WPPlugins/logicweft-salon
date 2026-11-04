<?php
/**
 * Registers the salon product types with WooCommerce.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Products;

/**
 * Hooks salon_service and salon_addon into WooCommerce's product factory, data stores and type selector.
 */
final class ProductTypes {

	public const SERVICE = 'salon_service';

	public const ADDON = 'salon_addon';

	/**
	 * Hooks the filters.
	 */
	public static function register(): void {
		add_filter( 'product_type_selector', array( self::class, 'selector' ) );
		add_filter( 'woocommerce_product_class', array( self::class, 'product_class' ), 10, 2 );
		add_filter( 'woocommerce_data_stores', array( self::class, 'data_stores' ) );
	}

	/**
	 * Adds the types to the product type dropdown.
	 *
	 * @param array<string, string> $types Slug => label.
	 * @return array<string, string>
	 */
	public static function selector( array $types ): array {
		$types[ self::SERVICE ] = __( 'Salon service', 'logicweft-salon' );
		$types[ self::ADDON ]   = __( 'Salon add-on', 'logicweft-salon' );
		return $types;
	}

	/**
	 * Maps a type slug to its class.
	 *
	 * @param string $classname    Class WooCommerce chose.
	 * @param string $product_type Type slug.
	 */
	public static function product_class( $classname, $product_type ): string {
		return match ( $product_type ) {
			self::SERVICE => ServiceProduct::class,
			self::ADDON   => AddonProduct::class,
			default              => (string) $classname,
		};
	}

	/**
	 * Services use the variable store, so their variations load; add-ons fall back to the product store.
	 *
	 * @param array<string, mixed> $stores Object type => store class.
	 * @return array<string, mixed>
	 */
	public static function data_stores( array $stores ): array {
		$stores[ 'product-' . self::SERVICE ] = ServiceDataStore::class;
		return $stores;
	}
}
