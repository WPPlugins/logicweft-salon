<?php
/**
 * The day's money, for day close.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\Check;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\LedgerSource;
use WC_Order;
use WC_Order_Item_Fee;
use LogicWeft\Salon\Operator\Checkout;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\WooMoneySummary;
use LogicWeft\Salon\Vendor\WcOpsCore\Money\Money;

/**
 * The core's WooMoneySummary over the orders of the day's appointments (ADR-038): payments by method title (C8's
 * Cash, Card and UPI labels, or the online gateway), discounts, taxes, refunds, plus what is still outstanding.
 */
final class MoneySource implements LedgerSource {

	public const ID = 'money';

	/**
	 * Builds it.
	 *
	 * @param AppointmentsSource $appointments The day's appointments.
	 */
	public function __construct( private readonly AppointmentsSource $appointments = new AppointmentsSource() ) {
	}

	/**
	 * Source id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * No money checks in Free (cash count is Pro).
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return list<Check>
	 */
	public function checks( int $scope, string $business_date ): array {
		return array();
	}

	/**
	 * The money section.
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>
	 */
	public function summary( int $scope, string $business_date ): array {
		$ids   = array_values( array_unique( array_map( static fn( Appointment $a ): int => $a->order_id, $this->appointments->day( $scope, $business_date ) ) ) );
		$split = array();
		$by    = array();
		$staff = array();
		$watch = static function ( WC_Order $order ) use ( &$split, &$staff ): void {
			foreach ( $order->get_fees() as $fee ) {
				$tip = (int) $fee->get_meta( Checkout::TIP_META );
				if ( $tip > 0 ) {
					$staff[ $tip ] = ( $staff[ $tip ] ?? Money::zero() )->plus( self::money( $fee->get_total() ) );
				}
			}
			if ( ! $order->is_paid() ) {
				return;
			}
			$rows = self::order_payments( $order );
			if ( null !== $rows ) {
				$split[ $order->get_id() ] = $rows;
			}
		};
		$money = ( new WooMoneySummary(
			wc_get_price_decimals(),
			__( 'Shipping', 'logicweft-salon' ),
			// By reference: the order is seen (and its split read) before the core asks whether it counts as paid.
			static function ( WC_Order $order ) use ( &$split ): bool {
				return $order->is_paid() && ! isset( $split[ $order->get_id() ] );
			},
			static fn( WC_Order_Item_Fee $fee ): bool => (int) $fee->get_meta( Checkout::TIP_META ) > 0,
			null,
			$watch
		) )->for_orders( $ids );
		// An add-on's split payments, each part under its own method.
		foreach ( $split as $rows ) {
			$counted = array();
			foreach ( $rows as $row ) {
				$payment                             = $money['payments'][ $row['method'] ] ?? array(
					'label'  => $row['label'],
					'orders' => 0,
					'amount' => '0',
				);
				$payment['amount']                   = Money::of( $payment['amount'] )->plus( Money::of( $row['amount'] ) )->to_decimal( wc_get_price_decimals() );
				$payment['orders']                  += isset( $counted[ $row['method'] ] ) ? 0 : 1;
				$counted[ $row['method'] ]           = true;
				$money['payments'][ $row['method'] ] = $payment;
			}
		}
		foreach ( $staff as $staff_id => $amount ) {
			$by[] = array(
				'staff'  => (int) $staff_id,
				'amount' => $amount->to_decimal( wc_get_price_decimals() ),
			);
		}
		$sales   = Money::zero();
		$pending = Money::zero();
		foreach ( $money['payments'] as $payment ) {
			$sales = $sales->plus( Money::of( $payment['amount'] ) );
		}
		foreach ( $this->appointments->summary( $scope, $business_date )['due'] as $item ) {
			$pending = $pending->plus( Money::of( (string) $item['due'] ) );
		}
		return $money + array(
			'sales'       => $sales->to_decimal( wc_get_price_decimals() ),
			'outstanding' => $pending->to_decimal( wc_get_price_decimals() ),
			'tips_staff'  => $by,
		);
	}

	/**
	 * How an add-on says a paid order was paid, part by part, or null when it was paid in one go.
	 *
	 * @param WC_Order $order A paid order.
	 * @return array<int, array{method: string, label: string, amount: string}>|null
	 */
	private static function order_payments( WC_Order $order ): ?array {
		/**
		 * Filters how a paid order of the day was paid: `{method, label, amount}` rows (a decimal-string amount),
		 * e.g. card 80.00 and cash 52.20 for a split payment (ADR-066). Leave it empty (the default) for an order
		 * paid in one go: day close then counts the order under its payment method, as before.
		 *
		 * @since 1.4.0
		 *
		 * @param array<int, array{method: string, label: string, amount: string}> $rows  Rows, empty by default.
		 * @param WC_Order                                                       $order The order.
		 */
		$rows = ExtensionData::payments( apply_filters( 'logicweft_salon/day_close/order_payments', array(), $order ) );
		return array() === $rows ? null : $rows;
	}

	/**
	 * A WooCommerce amount as Money.
	 *
	 * @param mixed $amount Amount.
	 */
	private static function money( mixed $amount ): Money {
		$decimal = wc_format_decimal( (string) $amount, 4 );
		return Money::of( '' === $decimal ? '0' : $decimal );
	}

	/**
	 * Nothing to mark.
	 *
	 * @param int                  $scope         Location.
	 * @param string               $business_date Y-m-d.
	 * @param array<string, mixed> $options       Close options.
	 */
	public function close( int $scope, string $business_date, array $options ): void {
	}
}
