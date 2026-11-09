<?php
/**
 * Stock for lines added to a ticket after its stock was taken.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * WooCommerce takes an order's stock once, when the order goes on hold or is paid, and marks the order as done. A
 * booking order is usually on hold already when the counter or My day adds retail to it, so WooCommerce would never
 * take that line from stock, and could not put it back on a refund or cancellation (it only restocks what its
 * `_reduced_stock` line meta says it took). So once an order's stock was taken, a line added later is taken at once,
 * and a quantity change or removal gives the difference back, keeping `_reduced_stock` right.
 */
final class CounterStock {

	/**
	 * Takes or gives back stock so the line has taken exactly its quantity, when the order's stock was taken.
	 *
	 * @param WC_Order              $order The order.
	 * @param WC_Order_Item_Product $item  The line (saved by the caller).
	 * @param int                   $want  What it should have taken: its quantity, or 0 before removing it.
	 */
	public static function sync( WC_Order $order, WC_Order_Item_Product $item, int $want ): void {
		$product = $item->get_product();
		if ( ! $product instanceof WC_Product || ! $product->managing_stock() || ! self::taken( $order ) ) {
			return;
		}
		$had  = (int) $item->get_meta( '_reduced_stock', true );
		$diff = $want - $had;
		if ( 0 === $diff ) {
			return;
		}
		$old = $product->get_stock_quantity();
		$new = wc_update_product_stock( $product, abs( $diff ), $diff > 0 ? 'decrease' : 'increase' );
		$item->update_meta_data( '_reduced_stock', (string) $want );
		/* translators: 1: product name, 2: stock before, 3: stock after. */
		$order->add_order_note( sprintf( __( 'Stock of %1$s changed from %2$s to %3$s for the ticket.', 'logicweft-salon' ), $product->get_name(), (string) $old, (string) $new ) );
	}

	/**
	 * Whether WooCommerce has already taken the order's stock.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function taken( WC_Order $order ): bool {
		return (bool) $order->get_order_stock_reduced();
	}
}
