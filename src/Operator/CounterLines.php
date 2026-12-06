<?php
/**
 * Editing an open ticket at the counter.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\DayLocked;
use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\DayClose\DayLock;
use LogicWeft\Salon\Settings\CheckoutSettings;
use WC_Coupon;
use WC_Discounts;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WP_Error;

/**
 * ADR-064. While a ticket is open (the client arrived, is in the chair or has finished, and the order is unpaid) and
 * its day is open, the counter can:
 *
 * - add a service, an add-on or retail, and change a counter-added line's quantity or remove it (booked services stay
 *   as booked: changing them is the calendar's job);
 * - apply one WooCommerce coupon, or remove it.
 *
 * A changed line is taxed on its own and the order totalled without calculate_totals(), so an add-on's fees and line
 * changes stay as they are (OrderTotals). A coupon needs an order nothing else has changed yet (no negative fee, every
 * line at its price), since WooCommerce reapplies coupons from the lines' prices; it can be removed while the lines
 * are still as the coupon left them. Every change notes the order and fires `logicweft_salon/checkout/lines_changed`.
 */
final class CounterLines {

	/** Line meta: who added the line at the counter (user id). Booked lines have none. */
	public const LINE_META = '_logicweft_salon_counter_line';

	/** Order meta: each line's total right after the counter's coupon, to know nothing changed them since. */
	public const COUPON_META = '_logicweft_salon_counter_coupon_totals';

	/** The most of one product on a line. */
	public const MAX_QUANTITY = 99;

	/**
	 * Adds a product.
	 *
	 * @param Appointment $appointment The ticket's appointment.
	 * @param WC_Product  $product     A product the counter may add (ProductSearch::kind()).
	 * @param int         $quantity    How many.
	 * @return int|WP_Error The new line's id.
	 */
	public function add( Appointment $appointment, WC_Product $product, int $quantity ): int|WP_Error {
		$order = $this->open_order( $appointment );
		if ( $order instanceof WP_Error ) {
			return $order;
		}
		if ( null === ProductSearch::kind( $product ) ) {
			return self::refused( 'logicweft_salon_cannot_add', __( 'That product cannot be added to a ticket.', 'logicweft-salon' ) );
		}
		$quantity = max( 1, min( self::MAX_QUANTITY, $quantity ) );
		$item_id  = (int) $order->add_product( $product, $quantity );
		$item     = $order->get_item( $item_id, false );
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return self::refused( 'logicweft_salon_cannot_add', __( 'That product cannot be added to a ticket.', 'logicweft-salon' ) );
		}
		$item->update_meta_data( self::LINE_META, (string) get_current_user_id() );
		OrderTotals::tax_line( $order, $item );
		CounterStock::sync( $order, $item, $quantity );
		$item->save();
		/* translators: 1: quantity, 2: product name. */
		$this->changed( $appointment, $order, sprintf( __( '%1$d × %2$s added at the counter.', 'logicweft-salon' ), $quantity, $product->get_name() ) );
		return $item_id;
	}

	/**
	 * Changes a counter-added line's quantity.
	 *
	 * @param Appointment $appointment The ticket's appointment.
	 * @param int         $item_id     The line.
	 * @param int         $quantity    How many now.
	 * @return true|WP_Error
	 */
	public function quantity( Appointment $appointment, int $item_id, int $quantity ): bool|WP_Error {
		$order = $this->open_order( $appointment );
		$item  = $order instanceof WP_Error ? $order : $this->counter_line( $order, $item_id );
		if ( $item instanceof WP_Error ) {
			return $item;
		}
		$quantity = max( 1, min( self::MAX_QUANTITY, $quantity ) );
		$unit     = (float) $item->get_subtotal() / max( 1, (int) $item->get_quantity() );
		$item->set_quantity( $quantity );
		$item->set_subtotal( wc_format_decimal( $unit * $quantity ) );
		$item->set_total( wc_format_decimal( $unit * $quantity ) );
		OrderTotals::tax_line( $order, $item );
		CounterStock::sync( $order, $item, $quantity );
		$item->save();
		/* translators: 1: product name, 2: quantity. */
		$this->changed( $appointment, $order, sprintf( __( 'Quantity of %1$s changed to %2$d at the counter.', 'logicweft-salon' ), $item->get_name(), $quantity ) );
		return true;
	}

	/**
	 * Removes a counter-added line.
	 *
	 * @param Appointment $appointment The ticket's appointment.
	 * @param int         $item_id     The line.
	 * @return true|WP_Error
	 */
	public function remove( Appointment $appointment, int $item_id ): bool|WP_Error {
		$order = $this->open_order( $appointment );
		$item  = $order instanceof WP_Error ? $order : $this->counter_line( $order, $item_id );
		if ( $item instanceof WP_Error ) {
			return $item;
		}
		$name = $item->get_name();
		CounterStock::sync( $order, $item, 0 );
		$order->remove_item( $item_id );
		/* translators: %s: product name. */
		$this->changed( $appointment, $order, sprintf( __( '%s removed at the counter.', 'logicweft-salon' ), $name ) );
		return true;
	}

	/**
	 * Applies a WooCommerce coupon.
	 *
	 * @param Appointment $appointment The ticket's appointment.
	 * @param string      $code        The coupon's code.
	 * @return true|WP_Error
	 */
	public function apply_coupon( Appointment $appointment, string $code ): bool|WP_Error {
		$order = $this->open_order( $appointment );
		if ( $order instanceof WP_Error ) {
			return $order;
		}
		$code = wc_format_coupon_code( $code );
		if ( array() !== $order->get_coupon_codes() ) {
			return self::refused( 'logicweft_salon_one_coupon', __( 'This ticket already has a coupon. Remove it first.', 'logicweft-salon' ) );
		}
		if ( ! OrderTotals::untouched( $order ) ) {
			return self::refused( 'logicweft_salon_coupon_after_credits', __( 'A coupon cannot be added after a deposit, credit or discount is on the ticket.', 'logicweft-salon' ) );
		}
		$coupon = new WC_Coupon( $code );
		$valid  = '' === $code || 0 === $coupon->get_id() ? new WP_Error( 'invalid_coupon', '' ) : ( new WC_Discounts( $order ) )->is_coupon_valid( $coupon );
		if ( $valid instanceof WP_Error ) {
			return self::refused( 'logicweft_salon_bad_coupon', __( 'That coupon cannot be used on this ticket.', 'logicweft-salon' ) );
		}
		$applied = $order->apply_coupon( $coupon );
		if ( $applied instanceof WP_Error ) {
			return self::refused( 'logicweft_salon_bad_coupon', __( 'That coupon cannot be used on this ticket.', 'logicweft-salon' ) );
		}
		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof WC_Order ) {
			return self::refused( 'logicweft_salon_no_order', __( 'The appointment has no order.', 'logicweft-salon' ) );
		}
		$order->update_meta_data( self::COUPON_META, OrderTotals::line_totals( $order ) );
		/* translators: %s: coupon code. */
		$this->changed( $appointment, $order, sprintf( __( 'Coupon %s applied at the counter.', 'logicweft-salon' ), $code ) );
		return true;
	}

	/**
	 * Removes the ticket's coupon, while nothing else changed its lines since.
	 *
	 * @param Appointment $appointment The ticket's appointment.
	 * @param string      $code        The coupon's code.
	 * @return true|WP_Error
	 */
	public function remove_coupon( Appointment $appointment, string $code ): bool|WP_Error {
		$order = $this->open_order( $appointment );
		if ( $order instanceof WP_Error ) {
			return $order;
		}
		$code = wc_format_coupon_code( $code );
		if ( ! in_array( $code, $order->get_coupon_codes(), true ) ) {
			return self::refused( 'logicweft_salon_no_coupon', __( 'That coupon is not on this ticket.', 'logicweft-salon' ) );
		}
		$kept = $order->get_meta( self::COUPON_META );
		foreach ( $order->get_fees() as $fee ) {
			if ( (float) $fee->get_total() < 0 ) {
				$kept = null;
			}
		}
		if ( ! is_array( $kept ) || OrderTotals::line_totals( $order ) !== $kept ) {
			return self::refused( 'logicweft_salon_coupon_after_credits', __( 'Remove the credits or discounts added after the coupon first.', 'logicweft-salon' ) );
		}
		$order->remove_coupon( $code );
		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof WC_Order ) {
			return self::refused( 'logicweft_salon_no_order', __( 'The appointment has no order.', 'logicweft-salon' ) );
		}
		$order->delete_meta_data( self::COUPON_META );
		/* translators: %s: coupon code. */
		$this->changed( $appointment, $order, sprintf( __( 'Coupon %s removed at the counter.', 'logicweft-salon' ), $code ) );
		return true;
	}

	/**
	 * The appointment's order while the ticket may change, or why not.
	 *
	 * @param Appointment $appointment The appointment.
	 */
	private function open_order( Appointment $appointment ): WC_Order|WP_Error {
		if ( ! CheckoutSettings::editable() ) {
			return self::refused( 'logicweft_salon_editing_off', __( 'Editing tickets at the counter is turned off in the settings.', 'logicweft-salon' ), 403 );
		}
		try {
			DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		} catch ( DayLocked $locked ) {
			return DayLock::error();
		}
		$order = wc_get_order( $appointment->order_id );
		if ( ! $order instanceof WC_Order ) {
			return self::refused( 'logicweft_salon_no_order', __( 'The appointment has no order.', 'logicweft-salon' ), 404 );
		}
		if ( $order->is_paid() || ! in_array( $appointment->status, array( M::ARRIVED, M::IN_CHAIR, M::FINISHED ), true ) || $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
			return self::refused( 'logicweft_salon_ticket_closed', __( 'This ticket is paid or closed, so it cannot change.', 'logicweft-salon' ) );
		}
		return $order;
	}

	/**
	 * A line added at the counter, or why it cannot change.
	 *
	 * @param WC_Order $order   The order.
	 * @param int      $item_id The line.
	 */
	private function counter_line( WC_Order $order, int $item_id ): WC_Order_Item_Product|WP_Error {
		$item = $order->get_item( $item_id, false );
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return self::refused( 'logicweft_salon_no_line', __( 'That line is not on this ticket.', 'logicweft-salon' ), 404 );
		}
		if ( '' === (string) $item->get_meta( self::LINE_META ) ) {
			return self::refused( 'logicweft_salon_booked_line', __( 'Booked services change in the calendar, not at the counter.', 'logicweft-salon' ) );
		}
		if ( self::cents( (string) $item->get_total() ) !== self::cents( (string) $item->get_subtotal() ) ) {
			return self::refused( 'logicweft_salon_line_adjusted', __( 'This line has a credit or discount on it. Remove that first.', 'logicweft-salon' ) );
		}
		return $item;
	}

	/**
	 * Totals the order, notes the change and tells add-ons.
	 *
	 * @param Appointment $appointment The appointment.
	 * @param WC_Order    $order       The changed order.
	 * @param string      $note        The order note.
	 */
	private function changed( Appointment $appointment, WC_Order $order, string $note ): void {
		OrderTotals::retotal( $order );
		$order->save();
		$order->add_order_note( $note );
		/**
		 * Fires after the counter changed a ticket's lines or coupon (ADR-064), with the order saved and totalled. An
		 * add-on whose discount depends on the lines (a member's percentage) can apply it to new lines here.
		 *
		 * @since 1.4.0
		 *
		 * @param Appointment $appointment The ticket's appointment.
		 * @param WC_Order    $order       The order.
		 */
		do_action( 'logicweft_salon/checkout/lines_changed', $appointment, $order );
	}

	/**
	 * A refusal.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function refused( string $code, string $message, int $status = 409 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * An amount at the store's decimals.
	 *
	 * @param string $amount Amount.
	 */
	private static function cents( string $amount ): string {
		return (string) wc_format_decimal( $amount, wc_get_price_decimals() );
	}
}
