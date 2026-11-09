<?php
/**
 * The counter checkout.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Booking\Payment;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\DayClose\DayLock;
use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Settings\CheckoutSettings;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Tickets, mark paid and receipts (ADR-035): the WooCommerce order is the ticket, a counter payment is a
 * method label plus WooCommerce's own payment_complete(), and the appointment moves through the status machine.
 */
final class Checkout {

	/**
	 * Order meta holding the counter method key.
	 */
	public const META = '_logicweft_salon_counter_method';

	/**
	 * Fee line meta that makes a fee a tip: the id of the staff member it is for (ADR-066). Day close counts these
	 * fees as tips, in total and per staff, not as the salon's charges.
	 *
	 * @since 1.4.0
	 */
	public const TIP_META = '_logicweft_salon_tip_staff';

	/**
	 * Appointments.
	 *
	 * @var AppointmentRepository
	 */
	private AppointmentRepository $appointments;

	/**
	 * Builds it.
	 *
	 * @param AppointmentRepository|null $appointments Repository.
	 */
	public function __construct( ?AppointmentRepository $appointments = null ) {
		$this->appointments = $appointments ?? new AppointmentRepository();
	}

	/**
	 * Today's finished, unpaid appointments at a location, earliest first, one per order.
	 *
	 * @param Location $location Location.
	 * @return array<int, array<string, mixed>>
	 */
	public function open( Location $location ): array {
		$zone  = $location->zone( wp_timezone() );
		$start = ( new DateTimeImmutable( 'today', $zone ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		$open  = array();
		$seen  = array();
		foreach ( $this->appointments->starting_between( $location->id, $start, $start->modify( '+1 day' ) ) as $appointment ) {
			// A party shares one order: its ticket is listed once, and paying it pays every finished guest (ADR-070 §8).
			if ( M::FINISHED === $appointment->status && ! isset( $seen[ $appointment->order_id ] ) ) {
				$seen[ $appointment->order_id ] = true;
				$ticket                         = $this->ticket( $appointment );
				$open[]                         = array_intersect_key( $ticket, array_flip( array( 'id', 'client', 'staff', 'time', 'dueText' ) ) );
			}
		}
		return $open;
	}

	/**
	 * One ticket.
	 *
	 * @param Appointment $appointment Appointment.
	 * @return array<string, mixed>
	 */
	public function ticket( Appointment $appointment ): array {
		$order  = wc_get_order( $appointment->order_id );
		$client = null === $appointment->client_id ? null : ( new ClientRepository() )->find( $appointment->client_id );
		$staff  = null === $appointment->staff_id ? null : ( new StaffRepository() )->find( $appointment->staff_id );
		$lines  = array();
		$paid   = $order instanceof WC_Order && $order->is_paid();
		if ( $order instanceof WC_Order ) {
			foreach ( $order->get_items() as $item ) {
				if ( $item instanceof WC_Order_Item_Product ) {
					$product = $item->get_product();
					$lines[] = array(
						'id'        => (int) $item->get_id(),
						'name'      => $item->get_name(),
						'quantity'  => $item->get_quantity(),
						'totalText' => self::price( (string) $item->get_total(), $order ),
						'kind'      => $product instanceof \WC_Product ? (string) ProductSearch::kind( $product ) : '',
						'counter'   => '' !== (string) $item->get_meta( CounterLines::LINE_META ),
					);
				}
			}
		}
		/**
		 * Filters the lines a checkout ticket shows (display only; the order holds the money).
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array{name: string, quantity: int, totalText: string}> $lines       Lines.
		 * @param Appointment                                                         $appointment Appointment.
		 */
		$lines    = (array) apply_filters( 'logicweft_salon/checkout/line_items', $lines, $appointment );
		$total    = $order instanceof WC_Order ? (string) wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) : '0';
		$location = LocationRepository::find( $appointment->location_id );
		$zone     = null === $location ? wp_timezone() : $location->zone( wp_timezone() );
		return array(
			'id'           => $appointment->id,
			'orderId'      => $appointment->order_id,
			'orderNumber'  => $order instanceof WC_Order ? $order->get_order_number() : '',
			'status'       => $appointment->status,
			'client'       => null === $client ? '' : $client->name,
			'staff'        => null === $staff ? '' : $staff->display_name,
			'time'         => wp_date( (string) get_option( 'time_format' ), $appointment->start_at->getTimestamp(), $zone ),
			'lines'        => $lines,
			'subtotalText' => $order instanceof WC_Order ? self::price( (string) $order->get_subtotal(), $order ) : '',
			'taxText'      => $order instanceof WC_Order && 1 === preg_match( '/[1-9]/', (string) $order->get_total_tax() ) ? self::price( (string) $order->get_total_tax(), $order ) : '',
			'total'        => $total,
			'totalText'    => $order instanceof WC_Order ? self::price( $total, $order ) : '',
			'paid'         => $paid,
			'paidOnline'   => $paid && '' === (string) $order->get_meta( self::META ),
			'method'       => $order instanceof WC_Order ? $order->get_payment_method_title() : '',
			'dueText'      => $order instanceof WC_Order ? self::price( $paid ? '0' : $total, $order ) : '',
			'money'        => Payment::summary( $appointment ),
			'actions'      => self::actions( $appointment ),
			'email'        => $order instanceof WC_Order ? $order->get_billing_email() : '',
			'methods'      => array_map(
				static fn ( string $id, string $label ): array => array(
					'id'    => $id,
					'label' => $label,
				),
				array_keys( CheckoutSettings::offered() ),
				CheckoutSettings::offered()
			),
			'editable'     => CheckoutSettings::editable() && $order instanceof WC_Order && ! $paid && in_array( $appointment->status, array( M::ARRIVED, M::IN_CHAIR, M::FINISHED ), true ) && ! DayLock::is_closed( $appointment->location_id, $appointment->start_at ),
			'coupons'      => $order instanceof WC_Order ? array_values( $order->get_coupon_codes() ) : array(),
		);
	}

	/**
	 * Actions an add-on offers on the ticket, e.g. applying a package credit or a gift card.
	 *
	 * @param Appointment $appointment Appointment.
	 * @return array<int, array{id: string, label: string, path: string, confirm: string, tone: string, input: array{type: string, label: string, hint: string, max: string, maxText: string, mode: string}}>
	 */
	public static function actions( Appointment $appointment ): array {
		/**
		 * Filters the actions on a counter checkout ticket. Each is `{id, label, path, confirm, tone, input}`: `path`
		 * is a REST route relative to the REST root (`my-addon/v1/things/5/do`), which the app POSTs to with the
		 * `wp_rest` nonce; `confirm` is a question asked first, or ''; `input` asks for something before it posts:
		 * `{type: 'none'}` (the default), `{type: 'code', label, hint, mode}` (sent as `code`; `mode` 'text' when it has letters, 'numeric' by default, since 1.3.0) or `{type: 'amount',
		 * label, hint, max}` (a decimal string, sent as `amount`). The app reloads the ticket after a success; when
		 * the route answers with `{next: action}`, the app opens that action next (send a code, then ask for it).
		 * The route checks its own capability and changes the order itself. Since 1.4.0 the app shows actions on
		 * paid tickets too (a refund, reopening): check `$appointment->status` and offer only what fits.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int, array<string, mixed>> $actions     Actions.
		 * @param Appointment                      $appointment The appointment.
		 */
		return ExtensionData::ticket_actions( apply_filters( 'logicweft_salon/checkout/actions', array(), $appointment ) );
	}

	/**
	 * Records a counter payment: the method label and payment_complete() on an unpaid order, then every
	 * finished appointment on the order moves to paid.
	 *
	 * @param Appointment $appointment Appointment, finished.
	 * @param string      $method      One of CheckoutSettings::methods().
	 * @return Appointment The appointment, paid.
	 * @throws \LogicWeft\Salon\Appointments\DayLocked When the appointment's day is closed (nothing is recorded).
	 * @throws \LogicWeft\Salon\Appointments\StaleStatus When another device moved it first.
	 * @throws \LogicWeft\Salon\Appointments\InvalidTransition When it is not finished.
	 */
	public function pay( Appointment $appointment, string $method ): Appointment {
		DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		$order = wc_get_order( $appointment->order_id );
		if ( $order instanceof WC_Order && ! $order->is_paid() ) {
			$order->set_payment_method( 'logicweft_salon_' . $method );
			$order->set_payment_method_title( CheckoutSettings::label( $method ) );
			$order->update_meta_data( self::META, $method );
			$order->save();
			$order->payment_complete();
		}
		return $this->paid( $appointment );
	}

	/**
	 * Records a ticket as paid by an add-on's own means (a split payment, a method it added): the order gets the
	 * method and title and WooCommerce's payment_complete(), and every finished appointment on it moves to paid. The
	 * add-on has taken the money itself and keeps its own record of it.
	 *
	 * @since 1.4.0
	 *
	 * @param Appointment $appointment Appointment, finished.
	 * @param string      $method_id   A short key (`a-z`, `0-9`, `_`), e.g. `split`.
	 * @param string      $title       What the order shows, e.g. "Split: Card $80.00 + Cash $52.20".
	 * @return Appointment The appointment, paid.
	 * @throws \LogicWeft\Salon\Appointments\DayLocked When the appointment's day is closed (nothing is recorded).
	 * @throws \LogicWeft\Salon\Appointments\StaleStatus When another device moved it first.
	 * @throws \LogicWeft\Salon\Appointments\InvalidTransition When it is not finished.
	 * @throws \InvalidArgumentException When the method id is not a short key.
	 */
	public function settle( Appointment $appointment, string $method_id, string $title ): Appointment {
		if ( 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $method_id ) ) {
			$error = new \InvalidArgumentException( 'The method id must be a short key.' );
			throw $error;
		}
		M::assert( $appointment->status, M::PAID );
		DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		$order = wc_get_order( $appointment->order_id );
		if ( $order instanceof WC_Order && ! $order->is_paid() ) {
			$order->set_payment_method( 'logicweft_salon_' . $method_id );
			$order->set_payment_method_title( mb_substr( wp_strip_all_tags( $title ), 0, 190 ) );
			$order->update_meta_data( self::META, $method_id );
			$order->save();
			$order->payment_complete();
		}
		return $this->paid( $appointment );
	}

	/**
	 * Reopens a ticket paid at the counter, while its day is open: the order goes back to pending payment and every
	 * paid appointment on it back to finished, firing `logicweft_salon/appointment/reopened` (not `finished`, so
	 * nothing applied when it finished runs twice). An add-on reverses its own payment records first; an order a
	 * gateway charged online is refunded instead.
	 *
	 * @since 1.4.0
	 *
	 * @param Appointment $appointment Appointment, paid.
	 * @param string      $reason      Why, for the order note.
	 * @return Appointment The appointment, finished again.
	 * @throws \LogicWeft\Salon\Appointments\DayLocked When the appointment's day is closed.
	 * @throws \LogicWeft\Salon\Appointments\InvalidTransition When it is not paid, or was not paid at the counter.
	 * @throws \LogicWeft\Salon\Appointments\StaleStatus When another device moved it first.
	 */
	public function reopen( Appointment $appointment, string $reason ): Appointment {
		DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		$order = wc_get_order( $appointment->order_id );
		if ( M::PAID !== $appointment->status || ! $order instanceof WC_Order || '' === (string) $order->get_meta( self::META ) ) {
			$error = new \LogicWeft\Salon\Appointments\InvalidTransition( 'Only a ticket paid at the counter can be reopened.' );
			throw $error;
		}
		$order->set_date_paid( null );
		$order->delete_meta_data( self::META );
		$order->set_payment_method( '' );
		$order->set_payment_method_title( '' );
		/* translators: %s: why it was reopened. */
		$order->update_status( 'pending', sprintf( __( 'Ticket reopened at the counter: %s', 'logicweft-salon' ), $reason ) );
		$reopened = $this->appointments->reopen( $appointment, $reason );
		foreach ( $this->appointments->for_order( $appointment->order_id ) as $other ) {
			if ( $other->id !== $appointment->id && M::PAID === $other->status ) {
				$this->appointments->reopen( $other, $reason );
			}
		}
		return $reopened;
	}

	/**
	 * Moves the appointment and the order's other finished appointments to paid.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	private function paid( Appointment $appointment ): Appointment {
		$paid = $this->appointments->transition( $appointment, M::PAID );
		foreach ( $this->appointments->for_order( $appointment->order_id ) as $other ) {
			if ( $other->id !== $appointment->id && M::FINISHED === $other->status ) {
				$this->appointments->transition( $other, M::PAID );
			}
		}
		return $paid;
	}

	/**
	 * Receipt outcomes.
	 */
	public const RECEIPT_SENT       = 'sent';
	public const RECEIPT_NO_ADDRESS = 'no_address';
	public const RECEIPT_FAILED     = 'failed';

	/**
	 * Emails WooCommerce's customer invoice (the receipt for a paid order), after storing a billing email the
	 * order lacked. Sent only when WooCommerce reports it sent (`woocommerce_email_sent`).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $email Email typed at the counter, '' for the order's.
	 * @return string One of the RECEIPT_* outcomes.
	 */
	public function email_receipt( WC_Order $order, string $email ): string {
		if ( '' !== $email && '' === $order->get_billing_email() ) {
			$order->set_billing_email( $email );
			$order->save();
		}
		if ( '' === $order->get_billing_email() ) {
			return self::RECEIPT_NO_ADDRESS;
		}
		$sent  = false;
		$watch = static function ( $result, $id ) use ( &$sent ): void {
			if ( 'customer_invoice' === $id ) {
				$sent = (bool) $result;
			}
		};
		add_action( 'woocommerce_email_sent', $watch, 10, 2 );
		WC()->mailer()->customer_invoice( $order );
		remove_action( 'woocommerce_email_sent', $watch, 10 );
		if ( ! $sent ) {
			return self::RECEIPT_FAILED;
		}
		$order->add_order_note( __( 'Receipt emailed to the client from the Operator App.', 'logicweft-salon' ) );
		return self::RECEIPT_SENT;
	}

	/**
	 * Plain-text price in the order's currency.
	 *
	 * @param string   $amount Decimal.
	 * @param WC_Order $order  Order.
	 */
	private static function price( string $amount, WC_Order $order ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
	}
}
