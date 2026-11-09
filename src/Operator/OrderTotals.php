<?php
/**
 * Totals an order after a line changes, without WooCommerce's calculate_totals().
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use WC_Order;
use WC_Order_Item_Product;

/**
 * An add-on may have changed a ticket's money before the counter does (ADR-056, ADR-064): a negative fee for a
 * deposit paid online or a gift card, a line paid with a package (total and tax 0), a member's discount on a line.
 * WooCommerce's calculate_totals() would undo them: it caps a negative fee at the untaxed subtotal and spreads tax
 * across it. So a changed line gets its own taxes, the order's tax rows are summed again from its items, and the
 * total is the sum of lines, fees, shipping and tax, as WooCommerce sums it. Other lines and every fee keep theirs.
 */
final class OrderTotals {

	/**
	 * Taxes one line (just added or changed) where the order is taxed.
	 *
	 * @param WC_Order              $order The order.
	 * @param WC_Order_Item_Product $item  The line.
	 */
	public static function tax_line( WC_Order $order, WC_Order_Item_Product $item ): void {
		if ( wc_tax_enabled() ) {
			$item->calculate_taxes( self::tax_location( $order ) );
		}
	}

	/**
	 * Sums the order's tax rows from its items and sets its total.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function retotal( WC_Order $order ): void {
		if ( wc_tax_enabled() ) {
			$order->update_taxes();
		}
		$total = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$total += (float) $item->get_total();
			}
		}
		foreach ( $order->get_fees() as $fee ) {
			$total += (float) $fee->get_total();
		}
		$total += (float) $order->get_shipping_total() + (float) $order->get_cart_tax() + (float) $order->get_shipping_tax();
		$order->set_total( wc_format_decimal( max( 0, $total ), wc_get_price_decimals() ) );
	}

	/**
	 * Whether WooCommerce may total the order itself: no negative fee, and every line at its price before discounts
	 * (nothing changed its money yet). Coupons need it: WooCommerce reapplies them from the lines' prices.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function untouched( WC_Order $order ): bool {
		foreach ( $order->get_fees() as $fee ) {
			if ( (float) $fee->get_total() < 0 ) {
				return false;
			}
		}
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && self::cents( $item->get_total() ) !== self::cents( $item->get_subtotal() ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Each line's total, by item id: what a coupon left, to check nothing changed since.
	 *
	 * @param WC_Order $order The order.
	 * @return array<int, string>
	 */
	public static function line_totals( WC_Order $order ): array {
		$out = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$out[ (int) $item_id ] = self::cents( $item->get_total() );
			}
		}
		return $out;
	}

	/**
	 * An amount at the store's decimals.
	 *
	 * @param mixed $amount Amount.
	 */
	private static function cents( mixed $amount ): string {
		return (string) wc_format_decimal( (string) $amount, wc_get_price_decimals() );
	}

	/**
	 * Where an order is taxed, as WooCommerce works it out for its own totals (its method for it is protected): the
	 * address the store's "Calculate tax based on" names, else the store's.
	 *
	 * @param WC_Order $order The order.
	 * @return array{country: string, state: string, postcode: string, city: string}
	 */
	public static function tax_location( WC_Order $order ): array {
		$based = (string) get_option( 'woocommerce_tax_based_on' );
		if ( 'shipping' === $based && '' === $order->get_shipping_country() ) {
			$based = 'billing';
		}
		$location = match ( $based ) {
			'billing'  => array( $order->get_billing_country(), $order->get_billing_state(), $order->get_billing_postcode(), $order->get_billing_city() ),
			'shipping' => array( $order->get_shipping_country(), $order->get_shipping_state(), $order->get_shipping_postcode(), $order->get_shipping_city() ),
			default    => array( '', '', '', '' ),
		};
		if ( 'base' === $based || '' === $location[0] ) {
			$location = array( WC()->countries->get_base_country(), WC()->countries->get_base_state(), WC()->countries->get_base_postcode(), WC()->countries->get_base_city() );
		}
		return array(
			'country'  => (string) $location[0],
			'state'    => (string) $location[1],
			'postcode' => (string) $location[2],
			'city'     => (string) $location[3],
		);
	}
}
