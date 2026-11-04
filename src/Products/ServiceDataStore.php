<?php
/**
 * Data store for salon_service.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Products;

use WC_Product_Variable_Data_Store_CPT;

/**
 * WooCommerce's variable store, except that a service without visible variations keeps its own price (ADR-005).
 */
class ServiceDataStore extends WC_Product_Variable_Data_Store_CPT {

	/**
	 * Reads the product; prices are cleared only when variations set them.
	 *
	 * @param \WC_Product $product Product.
	 */
	protected function read_product_data( &$product ): void {
		$own = array(
			'regular' => get_post_meta( $product->get_id(), '_regular_price', true ),
			'sale'    => get_post_meta( $product->get_id(), '_sale_price', true ),
		);
		parent::read_product_data( $product );
		if ( ! $this->has_variations( $product ) ) {
			$product->set_regular_price( $own['regular'] );
			$product->set_sale_price( $own['sale'] );
		}
	}

	/**
	 * Syncs prices from the variations, if there are any.
	 *
	 * @param \WC_Product $product Product.
	 */
	public function sync_price( &$product ): void {
		if ( $this->has_variations( $product ) ) {
			parent::sync_price( $product );
		}
	}

	/**
	 * Whether the service has visible variations.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function has_variations( \WC_Product $product ): bool {
		$children = $this->read_children( $product );
		return array() !== ( $children['visible'] ?? array() );
	}
}
