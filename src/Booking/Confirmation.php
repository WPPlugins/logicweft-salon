<?php
/**
 * Add-to-calendar and the manage link on WooCommerce's order-received page (plan B6, ADR-028).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Rest\ManageController;
use Throwable;
use WC_Order;

/**
 * A prepaying client lands on the order-received page after paying; it gets the same calendar and manage links as
 * the widget's booked screen. Markup only, escaped; no script.
 */
final class Confirmation {

	/**
	 * Hooks registration.
	 */
	public static function register(): void {
		ManageController::register();
		add_action( 'woocommerce_thankyou', array( self::class, 'thank_you' ), 5 );
	}

	/**
	 * Prints the links for a booking order.
	 *
	 * @param mixed $order_id Order id.
	 */
	public static function thank_you( mixed $order_id ): void {
		$order = is_numeric( $order_id ) ? wc_get_order( (int) $order_id ) : false;
		if ( ! $order instanceof WC_Order || Booker::CREATED_VIA !== $order->get_created_via() ) {
			return;
		}
		$link = array(
			'class'    => true,
			'href'     => true,
			'download' => true,
			'target'   => true,
			'rel'      => true,
		);
		echo wp_kses(
			self::html( $order ),
			array(
				'section' => array( 'class' => true ),
				'h2'      => array(),
				'p'       => array(),
				'a'       => $link,
			),
			array_merge( wp_allowed_protocols(), array( 'data' ) )
		);
	}

	/**
	 * The links block, or '' when the order has no appointment.
	 *
	 * @param WC_Order $order Booking order.
	 */
	public static function html( WC_Order $order ): string {
		$manager = new Manager();
		try {
			$view = $manager->view( $order, $manager->appointment( $order ) );
		} catch ( Throwable ) {
			return '';
		}
		$ics = 'data:text/calendar;charset=utf-8,' . rawurlencode( (string) $view['ics'] );
		return sprintf(
			'<section class="lws-confirmation"><h2>%1$s</h2><p><a class="button" href="%2$s" download="%3$s">%4$s</a> <a class="button" href="%5$s" target="_blank" rel="noopener">%6$s</a></p><p><a href="%7$s">%8$s</a></p></section>',
			esc_html__( 'Add to calendar', 'logicweft-salon' ),
			// esc_url() would drop the file's encoded CRLFs; the URL is built here from a fixed scheme.
			esc_attr( $ics ),
			esc_attr( 'booking-' . $order->get_order_number() . '.ics' ),
			esc_html__( 'Download for Apple or Outlook', 'logicweft-salon' ),
			esc_attr( (string) $view['googleUrl'] ),
			esc_html__( 'Add to Google Calendar', 'logicweft-salon' ),
			esc_url( (string) $view['manageUrl'] ),
			esc_html__( 'Reschedule or cancel your booking', 'logicweft-salon' )
		);
	}
}
