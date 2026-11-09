<?php
/**
 * Products the counter can add to a ticket.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Products\ServiceProduct;
use WC_Product;

/**
 * ADR-064: services (each bookable variation), add-ons and retail, by name, or exactly by SKU or GTIN (what a barcode
 * scanner types). Retail follows My day's rule (in stock, purchasable, published).
 */
final class ProductSearch {

	public const SERVICE = 'service';
	public const ADDON   = 'addon';
	public const RETAIL  = 'retail';

	/**
	 * Products matching a search, at most 20.
	 *
	 * @param string $search Name, SKU or GTIN.
	 * @return array<int, array{id: int, name: string, kind: string, sku: string, price: string, priceText: string, stock: int|null}>
	 */
	public static function search( string $search ): array {
		$exact = self::exact( $search );
		$found = null === $exact ? array() : array( $exact );
		$args  = array(
			'status'  => 'publish',
			'type'    => array( 'simple', 'variation', ProductTypes::ADDON ),
			'limit'   => 20,
			'orderby' => 'title',
			'order'   => 'ASC',
		);
		if ( '' !== trim( $search ) ) {
			$args['s'] = trim( $search );
		}
		foreach ( wc_get_products( $args ) as $product ) {
			if ( $product instanceof WC_Product && ( null === $exact || $product->get_id() !== $exact->get_id() ) ) {
				$found[] = $product;
			}
		}
		$out = array();
		foreach ( $found as $product ) {
			$kind = self::kind( $product );
			if ( null === $kind || count( $out ) >= 20 ) {
				continue;
			}
			$price = (string) wc_format_decimal( $product->get_price(), wc_get_price_decimals() );
			$out[] = array(
				'id'        => $product->get_id(),
				'name'      => wp_specialchars_decode( $product->get_name(), ENT_QUOTES ),
				'kind'      => $kind,
				'sku'       => $product->get_sku(),
				'price'     => $price,
				'priceText' => html_entity_decode( wp_strip_all_tags( wc_price( (float) $price ) ), ENT_QUOTES, 'UTF-8' ),
				'stock'     => $product->managing_stock() ? (int) $product->get_stock_quantity() : null,
			);
		}
		return $out;
	}

	/**
	 * The product a code names exactly: its SKU or its GTIN (UPC, EAN, ISBN), when the counter may add it.
	 *
	 * @param string $code What was typed or scanned.
	 */
	public static function exact( string $code ): ?WC_Product {
		$code = trim( $code );
		if ( '' === $code ) {
			return null;
		}
		$id = (int) wc_get_product_id_by_sku( $code );
		if ( 0 === $id && function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
			$id = (int) wc_get_product_id_by_global_unique_id( $code );
		}
		$product = $id > 0 ? wc_get_product( $id ) : null;
		return $product instanceof WC_Product && null !== self::kind( $product ) ? $product : null;
	}

	/**
	 * What a product is at the counter, or null when it cannot be added: a variable product itself (its variations
	 * can), a draft, something out of stock.
	 *
	 * @param WC_Product $product The product.
	 */
	public static function kind( WC_Product $product ): ?string {
		$parent = $product->get_parent_id() > 0 ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( ! $parent instanceof WC_Product || 'publish' !== $parent->get_status() || $product->is_type( 'variable' ) || ! $product->is_purchasable() ) {
			return null;
		}
		if ( $parent instanceof ServiceProduct ) {
			return self::SERVICE;
		}
		if ( $parent instanceof AddonProduct ) {
			return self::ADDON;
		}
		return MyDay::sellable( $product ) ? self::RETAIL : null;
	}
}
