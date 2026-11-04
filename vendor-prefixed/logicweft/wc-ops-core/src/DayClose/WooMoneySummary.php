<?php
/**
 * The money of a set of WooCommerce orders.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use Closure;
use WC_Order;
use WC_Order_Item_Fee;
use LogicWeft\Salon\Vendor\WcOpsCore\Money\Money;

/**
 * Plattivo's DaySummary money section (its ADR-061 §4) for any plugin (ADR-003 §3): payments by method (paid
 * orders), discounts, fees by name with tips set apart, shipping, taxes by label and refunds. Orders are loaded
 * by id through wc_get_orders() in pages of 100 (HPOS-safe, no store scan) and summed exactly with Money, so the
 * totals equal WooCommerce's to the smallest unit.
 */
final class WooMoneySummary {

	public const PAGE = 100;

	/**
	 * Creates the summary.
	 *
	 * @param int                                             $decimals       Store decimals for the output strings.
	 * @param string                                          $shipping_label Translated label for shipping in the charges (Plattivo: "Delivery").
	 * @param Closure(WC_Order): bool|null                    $paid           Whether an order counts as paid; WooCommerce's is_paid() by default.
	 * @param Closure(WC_Order_Item_Fee): bool|null           $is_tip      Whether a fee is a tip (staff's money, not the shop's charges); none by default.
	 * @param Closure(WC_Order, WC_Order_Item_Fee): bool|null $counts_fee Whether a fee that is no tip counts as a charge (Plattivo leaves out a split share's own amount); every fee by default.
	 * @param Closure(WC_Order): void|null                    $on_order    Sees each loaded order, so the plugin can sum a figure of its own without loading the orders twice.
	 */
	public function __construct(
		private readonly int $decimals,
		private readonly string $shipping_label,
		private readonly ?Closure $paid = null,
		private readonly ?Closure $is_tip = null,
		private readonly ?Closure $counts_fee = null,
		private readonly ?Closure $on_order = null,
	) {
	}

	/**
	 * The money of some orders.
	 *
	 * @param list<int> $order_ids Order ids.
	 * @return array{orders: int, total: string, payments: array<string, array{label: string, orders: int, amount: string}>, discounts: string, tips: string, charges: list<array{label: string, amount: string}>, taxes: list<array{label: string, amount: string}>, refunds: array{count: int, amount: string}}
	 */
	public function for_orders( array $order_ids ): array {
		$orders    = 0;
		$total     = Money::zero();
		$payments  = array();
		$discounts = Money::zero();
		$tips      = Money::zero();
		$charges   = array();
		$taxes     = array();
		$refunds   = 0;
		$refunded  = Money::zero();

		$add = static function ( array &$bucket, string $key, string $label, Money $amount, int $count = 0 ): void {
			$bucket[ $key ]          ??= array(
				'label'  => $label,
				'orders' => 0,
				'amount' => Money::zero(),
			);
			$bucket[ $key ]['amount']  = $bucket[ $key ]['amount']->plus( $amount );
			$bucket[ $key ]['orders'] += $count;
		};

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $order_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		foreach ( array_chunk( $ids, self::PAGE ) as $page ) {
			// `post__in`, not `include`: the HPOS order query ignores `include` and returns every order.
			$found = wc_get_orders(
				array(
					'post__in' => $page,
					'limit'    => -1,
					'type'     => 'shop_order',
				)
			);
			// With `type` shop_order, wc_get_orders() returns WC_Order objects only (no refunds).
			foreach ( is_array( $found ) ? $found : array() as $order ) {
				++$orders;
				if ( null !== $this->on_order ) {
					( $this->on_order )( $order );
				}
				$total = $total->plus( self::money( $order->get_total() ) );
				if ( null === $this->paid ? $order->is_paid() : ( $this->paid )( $order ) ) {
					$method = '' === $order->get_payment_method() ? 'other' : $order->get_payment_method();
					$title  = '' === $order->get_payment_method_title() ? $method : $order->get_payment_method_title();
					$add( $payments, $method, $title, self::money( $order->get_total() ), 1 );
				}
				$discounts = $discounts->plus( self::money( $order->get_discount_total() ) );
				foreach ( $order->get_fees() as $fee ) {
					if ( null !== $this->is_tip && ( $this->is_tip )( $fee ) ) {
						$tips = $tips->plus( self::money( $fee->get_total() ) );
						continue;
					}
					if ( null !== $this->counts_fee && ! ( $this->counts_fee )( $order, $fee ) ) {
						continue;
					}
					$add( $charges, 'fee:' . $fee->get_name(), (string) $fee->get_name(), self::money( $fee->get_total() ) );
				}
				if ( ! self::money( $order->get_shipping_total() )->is_zero() ) {
					$add( $charges, 'shipping', $this->shipping_label, self::money( $order->get_shipping_total() ) );
				}
				foreach ( $order->get_tax_totals() as $code => $tax ) {
					$add( $taxes, (string) $code, (string) $tax->label, self::money( $tax->amount ) );
				}
				$refunds += count( $order->get_refunds() );
				$refunded = $refunded->plus( self::money( $order->get_total_refunded() ) );
			}
		}

		return array(
			'orders'    => $orders,
			'total'     => $total->to_decimal( $this->decimals ),
			'payments'  => array_map( fn( array $entry ): array => $this->out( $entry, true ), $payments ),
			'discounts' => $discounts->to_decimal( $this->decimals ),
			'tips'      => $tips->to_decimal( $this->decimals ),
			'charges'   => array_values( array_map( fn( array $entry ): array => $this->out( $entry, false ), $charges ) ),
			'taxes'     => array_values( array_map( fn( array $entry ): array => $this->out( $entry, false ), $taxes ) ),
			'refunds'   => array(
				'count'  => $refunds,
				'amount' => $refunded->to_decimal( $this->decimals ),
			),
		);
	}

	/**
	 * A bucket entry as output.
	 *
	 * @param array{label: string, orders: int, amount: Money} $entry  Entry.
	 * @param bool                                             $orders Whether to include the order count.
	 * @return array{label: string, orders?: int, amount: string}
	 */
	private function out( array $entry, bool $orders ): array {
		return array( 'label' => $entry['label'] ) + ( $orders ? array( 'orders' => $entry['orders'] ) : array() ) + array( 'amount' => $entry['amount']->to_decimal( $this->decimals ) );
	}

	/**
	 * A WooCommerce amount as Money (WooCommerce may hand floats or locale strings; wc_format_decimal makes a
	 * plain decimal at 4 places first).
	 *
	 * @param mixed $amount Amount.
	 */
	private static function money( mixed $amount ): Money {
		$decimal = wc_format_decimal( (string) $amount, Money::SCALE );
		return Money::of( '' === $decimal ? '0' : $decimal );
	}
}
