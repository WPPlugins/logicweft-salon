<?php
/**
 * Payment options for online bookings (plan B5, ADR-025).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Settings\PaymentSettings;
use LogicWeft\Salon\Settings\Settings;
use WC_Order;
use WC_Product;
use WC_Product_Variation;

/**
 * Free offers full prepayment through the WooCommerce order pay page (any checkout, block or classic) or pay at the
 * salon, as the salon's settings allow, and shows the cancellation policy. Add-ons may offer other options, apply
 * them to the order and describe what is paid and due, through data-only filters (ADR-056).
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
	 * What a basket would cost, for the payment options: each line at its list price, as the order will add it
	 * (before tax and coupons), the stylist, the start and, at booking, the client and the order's total.
	 *
	 * @param array<int, array{service: int, variant: int, addons: int[]}> $basket    Lines.
	 * @param int                                                          $staff     Stylist asked for, 0 for anyone.
	 * @param int                                                          $start     Start, UTC seconds; 0 when not chosen.
	 * @param int                                                          $client_id Client, at booking; 0 in public.
	 * @param string|null                                                  $total     The order's total, at booking.
	 * @param array<string, mixed>                                         $options   Add-on options (BookingOptions), sanitized.
	 * @return array{basket: array<int, array{service: int, variant: int, addons: int[], price: string, addonsPrice: string}>, staff: int, start: int, clientId: int, subtotal: string, total: string, options: array<string, mixed>, booked: bool}
	 */
	public static function quote( array $basket, int $staff, int $start, int $client_id = 0, ?string $total = null, array $options = array() ): array {
		$lines = array();
		$sum   = array();
		foreach ( $basket as $line ) {
			$product = self::priced( $line['service'], $line['variant'] );
			$price   = null === $product ? ExtensionData::money( '0' ) : ExtensionData::money( (string) $product->get_price() );
			$extras  = array();
			foreach ( null === $product ? array() : $line['addons'] as $addon_id ) {
				$addon = wc_get_product( $addon_id );
				if ( $addon instanceof AddonProduct && 'publish' === $addon->get_status() && $addon->allowed_on( $line['service'] ) ) {
					$extras[] = ExtensionData::money( (string) $addon->get_price() );
				}
			}
			$addons  = ExtensionData::sum( ...$extras );
			$sum[]   = $price;
			$sum[]   = $addons;
			$lines[] = $line + array(
				'price'       => $price,
				'addonsPrice' => $addons,
			);
		}
		$subtotal = ExtensionData::sum( ...$sum );
		$quote    = array(
			'basket'   => $lines,
			'staff'    => $staff,
			'start'    => $start,
			'clientId' => $client_id,
			'subtotal' => $subtotal,
			'total'    => null === $total ? $subtotal : ExtensionData::money( $total ),
			'options'  => $options,
			'booked'   => null !== $total,
		);
		/**
		 * Filters a booking's quote before its payment options are worked out: an add-on whose options change the
		 * price (a party of three, two places in a class) sets `subtotal` and, before booking, `total`. At booking
		 * (`booked`), `total` is the order's, already right. Only those two decimal strings are kept.
		 *
		 * @since 1.5.1
		 *
		 * @param array $quote Basket lines with prices, staff, start, clientId, subtotal, total, options and booked.
		 */
		$filtered = apply_filters( 'logicweft_salon/payment/quote', $quote );
		if ( is_array( $filtered ) ) {
			$quote['subtotal'] = ExtensionData::money( $filtered['subtotal'] ?? $quote['subtotal'] );
			$quote['total']    = $quote['booked'] ? $quote['total'] : ExtensionData::money( $filtered['total'] ?? $quote['total'] );
		}
		return $quote;
	}

	/**
	 * The product a basket line is priced from: a published service, or a variation of that service. Anything
	 * else (another product type, a draft, a variation of something else) is not priced: the quote is public.
	 *
	 * @param int $service_id Service.
	 * @param int $variant_id Variation, 0 for none.
	 */
	private static function priced( int $service_id, int $variant_id ): ?WC_Product {
		$service = wc_get_product( $service_id );
		if ( ! $service instanceof ServiceProduct || 'publish' !== $service->get_status() ) {
			return null;
		}
		if ( $variant_id <= 0 ) {
			return $service;
		}
		$variant = wc_get_product( $variant_id );
		return $variant instanceof WC_Product_Variation && $variant->get_parent_id() === $service_id && $variant->is_purchasable() ? $variant : null;
	}

	/**
	 * The payment options for a quote: the salon's own (pay now, pay at the salon) and any an add-on offers,
	 * each with what is paid now and what is left. Never empty: pay at the salon when nothing else is left.
	 *
	 * @param array<string, mixed> $quote Payment::quote().
	 * @return array<int, array{id: string, label: string, amount: string, amountText: string, balance: string, balanceText: string, notes: string[]}>
	 */
	public static function options( array $quote ): array {
		$total    = ExtensionData::money( $quote['total'] ?? '0' );
		$free     = 1 !== preg_match( '/[1-9]/', $total );
		$defaults = array();
		foreach ( self::methods() as $method ) {
			if ( self::ONLINE === $method && ! $free ) {
				$defaults[] = array(
					'id'      => self::ONLINE,
					'label'   => __( 'Pay now', 'logicweft-salon' ),
					'amount'  => $total,
					'balance' => '0',
				);
			} elseif ( self::SALON === $method ) {
				$defaults[] = array(
					'id'      => self::SALON,
					'label'   => __( 'Pay at the salon', 'logicweft-salon' ),
					'amount'  => '0',
					'balance' => $total,
				);
			}
		}
		/**
		 * Filters the payment options a booking offers. Each option is an array with `id` (a key, at most 32
		 * characters), `label`, `amount` (paid now) and `balance` (left to pay), both decimal strings, and optional
		 * `notes` (plain-text lines). The salon's own options are `online` and `salon`; an add-on may add others,
		 * such as a deposit, or remove them. The quote's prices are list prices before tax; at booking it also has
		 * the client and the order's total.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array<string, mixed>> $options Options, in the order offered.
		 * @param array<string, mixed>             $quote   Basket lines with prices, staff, start, clientId, subtotal, total, options (an add-on's, 1.5.1) and booked.
		 */
		$options = ExtensionData::options( apply_filters( 'logicweft_salon/payment/options', $defaults, $quote ) );
		if ( array() === $options ) {
			$options = ExtensionData::options(
				array(
					array(
						'id'      => self::SALON,
						'label'   => __( 'Pay at the salon', 'logicweft-salon' ),
						'balance' => $total,
					),
				)
			);
		}
		return $options;
	}

	/**
	 * The method a booking gets: the one asked for when allowed, else the first allowed. A free booking is never
	 * sent to pay. With a quote, the allowed methods are the quote's payment options.
	 *
	 * @param string                    $requested Method asked for ('' for none).
	 * @param string                    $total     Order total, decimal string.
	 * @param array<string, mixed>|null $quote     Payment::quote() at booking, or null for the salon's own methods.
	 */
	public static function resolve( string $requested, string $total, ?array $quote = null ): string {
		$methods = null === $quote ? self::methods() : array_column( self::options( $quote ), 'id' );
		$method  = in_array( $requested, $methods, true ) ? $requested : $methods[0];
		// Money stays a string: a total with no non-zero digit is free.
		return self::ONLINE === $method && 1 !== preg_match( '/[1-9]/', $total ) ? self::SALON : $method;
	}

	/**
	 * Applies the choice to the saved order, after the booking committed (status hooks and emails fire then). An
	 * option an add-on offered leaves the order on hold, like pay at the salon, for the add-on to take over.
	 *
	 * @param WC_Order         $order       Order.
	 * @param string           $method      Resolved method.
	 * @param Appointment|null $appointment The booked appointment.
	 * @return string The pay page URL for a prepaying client, else ''.
	 */
	public static function apply( WC_Order $order, string $method, ?Appointment $appointment = null ): string {
		$order->update_meta_data( self::META, $method );
		$url = '';
		if ( self::ONLINE === $method ) {
			$order->save();
			$url = $order->get_checkout_payment_url();
		} elseif ( self::SALON === $method ) {
			$order->set_payment_method_title( __( 'Pay at salon', 'logicweft-salon' ) );
			$order->update_status( 'on-hold', __( 'Booked online, to be paid at the salon.', 'logicweft-salon' ) );
		} else {
			$order->update_status( 'on-hold', __( 'Booked online, awaiting payment.', 'logicweft-salon' ) );
		}
		/**
		 * Filters where a client goes to pay after booking, once the payment choice is on the order. An add-on that
		 * offered its own option (`logicweft_salon/payment/options`) acts on the order here and returns a pay page
		 * URL, or '' to show the confirmation.
		 *
		 * @since 1.1.0
		 *
		 * @param string           $url         The pay page URL, or ''.
		 * @param WC_Order         $order       The booking's order.
		 * @param string           $method      The chosen option id.
		 * @param Appointment|null $appointment The booked appointment.
		 */
		return esc_url_raw( (string) apply_filters( 'logicweft_salon/payment/apply', $url, $order, $method, $appointment ), array( 'https', 'http' ) );
	}

	/**
	 * What is paid and due on an appointment, for the Today board, calendar, checkout ticket, manage page and My
	 * Account: by default the order's total, paid or due.
	 *
	 * @param Appointment $appointment Appointment.
	 * @return array{paid: string, paidText: string, due: string, dueText: string, lines: array<int, array{label: string, amount: string, amountText: string}>, notes: string[], payUrl: string}
	 */
	public static function summary( Appointment $appointment ): array {
		$order   = wc_get_order( $appointment->order_id );
		$summary = array(
			'paid'   => '0',
			'due'    => '0',
			'lines'  => array(),
			'notes'  => array(),
			'payUrl' => '',
		);
		if ( $order instanceof WC_Order && ! $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
			$total = ExtensionData::money( (string) $order->get_total() );
			$summary[ $order->is_paid() ? 'paid' : 'due' ] = $total;
		}
		/**
		 * Filters what is paid and due on an appointment. `paid` and `due` are decimal strings; `lines` are
		 * `{label, amount}` rows such as a deposit paid; `notes` are plain-text lines; `payUrl` is where the client
		 * can pay what is due online, or ''.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, mixed> $summary     The summary.
		 * @param Appointment          $appointment The appointment.
		 */
		return ExtensionData::summary( apply_filters( 'logicweft_salon/payment/summary', $summary, $appointment ) );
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
