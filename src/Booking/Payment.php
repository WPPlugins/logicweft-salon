<?php
/**
 * Payment options for online bookings (plan B5, ADR-025).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Settings\PaymentSettings;
use LogicWeft\Salon\Settings\Settings;
use WC_Order;

/**
 * Free offers full prepayment through the WooCommerce order pay page (any checkout, block or classic) or pay at the
 * salon, as the salon's settings allow, and shows the cancellation policy. Deposits and fees are Pro.
 */
final class Payment {

	public const ONLINE = 'online';

	public const SALON = 'salon';

	/**
	 * Order meta: the client's payment choice.
	 */
	public const META = '_logicweft_salon_payment';

	/**
	 * Hooks registration.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'gateways' ) );
	}

	/**
	 * The choices the salon allows, prepay first and only when a gateway can take it; pay at salon when neither is
	 * left, so booking never dead-ends.
	 *
	 * @return string[]
	 */
	public static function methods(): array {
		$methods = array();
		if ( (bool) Settings::get( PaymentSettings::PREPAY ) && self::can_pay_online() ) {
			$methods[] = self::ONLINE;
		}
		if ( (bool) Settings::get( PaymentSettings::PAY_AT_SALON ) ) {
			$methods[] = self::SALON;
		}
		return array() === $methods ? array( self::SALON ) : $methods;
	}

	/**
	 * Whether a client can pay online at all: WooCommerce has an enabled gateway the salon allows for bookings. A
	 * new store has none, and prepaying would end on a pay page with no way to pay.
	 */
	public static function can_pay_online(): bool {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}
		$allowed = PaymentSettings::gateways();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( 'yes' === $gateway->enabled && ( array() === $allowed || in_array( (string) $id, $allowed, true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The method a booking gets: the one asked for when allowed, else the first allowed. A free booking is never
	 * sent to pay.
	 *
	 * @param string $requested Method asked for ('' for none).
	 * @param string $total     Order total, decimal string.
	 */
	public static function resolve( string $requested, string $total ): string {
		$methods = self::methods();
		$method  = in_array( $requested, $methods, true ) ? $requested : $methods[0];
		// Money stays a string: a total with no non-zero digit is free.
		return self::ONLINE === $method && 1 !== preg_match( '/[1-9]/', $total ) ? self::SALON : $method;
	}

	/**
	 * Applies the choice to the saved order, after the booking committed (status hooks and emails fire then).
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $method Resolved method.
	 * @return string The pay page URL for a prepaying client, else ''.
	 */
	public static function apply( WC_Order $order, string $method ): string {
		$order->update_meta_data( self::META, $method );
		if ( self::ONLINE === $method ) {
			$order->save();
			return $order->get_checkout_payment_url();
		}
		$order->set_payment_method_title( __( 'Pay at salon', 'logicweft-salon' ) );
		$order->update_status( 'on-hold', __( 'Booked online, to be paid at the salon.', 'logicweft-salon' ) );
		return '';
	}

	/**
	 * The policy the client accepts: the salon's text, the cancellation window and the late-cancel and no-show
	 * wording, one paragraph each.
	 *
	 * @return string[]
	 */
	public static function policy(): array {
		$text  = trim( (string) Settings::get( Settings::BOOKING_POLICY_TEXT ) );
		$lines = array( '' !== $text ? $text : __( 'Please arrive on time. If you cannot come, cancel or reschedule as early as you can so someone else can take your time.', 'logicweft-salon' ) );
		$hours = PaymentSettings::cancel_window();
		if ( $hours > 0 ) {
			/* translators: %d: hours before the appointment. */
			$lines[] = sprintf( _n( 'Free cancellation up to %d hour before your appointment.', 'Free cancellation up to %d hours before your appointment.', $hours, 'logicweft-salon' ), $hours );
		}
		foreach ( array( PaymentSettings::LATE_CANCEL_TEXT, PaymentSettings::NO_SHOW_TEXT ) as $key ) {
			$wording = trim( (string) Settings::get( $key ) );
			if ( '' !== $wording ) {
				$lines[] = $wording;
			}
		}
		return array_map( 'wp_strip_all_tags', $lines );
	}

	/**
	 * On the pay page of a booking, keeps only the gateways the salon allows for bookings.
	 *
	 * @param mixed $gateways Gateway id => gateway.
	 * @return mixed
	 */
	public static function gateways( mixed $gateways ): mixed {
		$allowed = PaymentSettings::gateways();
		if ( ! is_array( $gateways ) || array() === $allowed || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return $gateways;
		}
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		if ( ! $order instanceof WC_Order || Booker::CREATED_VIA !== $order->get_created_via() ) {
			return $gateways;
		}
		return array_intersect_key( $gateways, array_flip( $allowed ) );
	}
}
