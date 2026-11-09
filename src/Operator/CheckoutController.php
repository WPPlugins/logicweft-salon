<?php
/**
 * `logicweft-salon/v1` routes for the counter checkout.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\DayLocked;
use LogicWeft\Salon\Appointments\InvalidTransition;
use LogicWeft\Salon\Appointments\StaleStatus;
use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\DayClose\DayLock;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Settings\CheckoutSettings;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WC_Order;
use WP_Error;
use WC_Product;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET checkout`, `GET checkout/<id>`, `POST checkout/<id>/pay` and `POST checkout/<id>/receipt` (ADR-035),
 * front desk only.
 */
final class CheckoutController {

	/**
	 * Hooks the routes.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( new self(), 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$id = array(
			'id' => array(
				'type'     => 'int',
				'min'      => 1,
				'required' => true,
			),
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'open' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					array(
						'location' => array(
							'type' => 'int',
							'min'  => 0,
						),
					)
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'ticket' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args( $id ),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout/(?P<id>\d+)/pay',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'pay' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					$id + array(
						'method' => array(
							'type'     => 'key',
							'enum'     => CheckoutSettings::KNOWN,
							'required' => true,
						),
						'from'   => array(
							'type' => 'key',
							'enum' => M::statuses(),
						),
					)
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout/products',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'products' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					array(
						'search' => array(
							'type' => 'text',
							'max'  => 100,
						),
					)
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout/(?P<id>\d+)/lines',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'add_line' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					$id + array(
						'product'  => array(
							'type'     => 'int',
							'min'      => 1,
							'required' => true,
						),
						'quantity' => array(
							'type' => 'int',
							'min'  => 1,
							'max'  => CounterLines::MAX_QUANTITY,
						),
					)
				),
			)
		);
		$line = $id + array(
			'item' => array(
				'type'     => 'int',
				'min'      => 1,
				'required' => true,
			),
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout/(?P<id>\d+)/lines/(?P<item>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'quantity' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args(
						$line + array(
							'quantity' => array(
								'type'     => 'int',
								'min'      => 1,
								'max'      => CounterLines::MAX_QUANTITY,
								'required' => true,
							),
						)
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'remove_line' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args( $line ),
				),
			)
		);
		$coupon = $id + array(
			'code' => array(
				'type'     => 'text',
				'max'      => 50,
				'required' => true,
			),
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout/(?P<id>\d+)/coupon',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'apply_coupon' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args( $coupon ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'remove_coupon' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args( $coupon ),
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/checkout/(?P<id>\d+)/receipt',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'receipt' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					$id + array(
						'email' => array(
							'type' => 'email',
							'max'  => 100,
						),
					)
				),
			)
		);
	}

	/**
	 * Front desk only.
	 */
	public function can(): bool {
		return current_user_can( Role::CAP_FRONT_DESK );
	}

	/**
	 * The requested appointment, or 404.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function appointment( WP_REST_Request $request ): Appointment|WP_Error {
		$appointment = ( new AppointmentRepository() )->find( (int) $request->get_param( 'id' ) );
		return $appointment ?? new WP_Error( 'logicweft_salon_no_appointment', __( 'That appointment does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
	}

	/**
	 * `GET checkout`: today's finished, unpaid appointments.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function open( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = (int) $request->get_param( 'location' );
		$location = $id > 0 ? LocationRepository::find( $id ) : LocationRepository::primary();
		if ( null === $location ) {
			return new WP_Error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( array( 'tickets' => ( new Checkout() )->open( $location ) ) );
	}

	/**
	 * `GET checkout/<id>`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function ticket( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		return $appointment instanceof WP_Error ? $appointment : new WP_REST_Response( ( new Checkout() )->ticket( $appointment ) );
	}

	/**
	 * `POST checkout/<id>/pay`: idempotent once the appointment is paid.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function pay( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		if ( $appointment instanceof WP_Error ) {
			return $appointment;
		}
		$checkout = new Checkout();
		if ( M::PAID === $appointment->status ) {
			return new WP_REST_Response( $checkout->ticket( $appointment ) + array( 'replayed' => true ) );
		}
		$from = (string) ( $request->get_param( 'from' ) ?? M::FINISHED );
		if ( $appointment->status !== $from ) {
			return new WP_Error( 'logicweft_salon_stale_status', __( 'The appointment was changed on another device. The board has been refreshed.', 'logicweft-salon' ), array( 'status' => 409 ) );
		}
		$method = (string) $request->get_param( 'method' );
		if ( ! in_array( $method, CheckoutSettings::methods(), true ) ) {
			return new WP_Error( 'logicweft_salon_no_method', __( 'That payment method is not offered.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		if ( M::FINISHED !== $appointment->status ) {
			return new WP_Error( 'logicweft_salon_not_finished', __( 'Finish the appointment before taking payment.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		try {
			$paid = $checkout->pay( $appointment, $method );
		} catch ( DayLocked ) {
			return DayLock::error();
		} catch ( StaleStatus ) {
			return new WP_Error( 'logicweft_salon_stale_status', __( 'The appointment was changed on another device. The board has been refreshed.', 'logicweft-salon' ), array( 'status' => 409 ) );
		} catch ( InvalidTransition ) {
			return new WP_Error( 'logicweft_salon_invalid_transition', __( 'The appointment cannot move to that status.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		return new WP_REST_Response( $checkout->ticket( $paid ) + array( 'replayed' => false ) );
	}

	/**
	 * `GET checkout/products`: what the counter can add, by name, SKU or GTIN.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function products( WP_REST_Request $request ): WP_REST_Response {
		$search = (string) ( $request->get_param( 'search' ) ?? '' );
		$exact  = ProductSearch::exact( $search );
		return new WP_REST_Response(
			array(
				'products' => ProductSearch::search( $search ),
				'exact'    => null === $exact ? 0 : $exact->get_id(),
			)
		);
	}

	/**
	 * `POST checkout/<id>/lines`: adds a product.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function add_line( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		if ( $appointment instanceof WP_Error ) {
			return $appointment;
		}
		$product = wc_get_product( (int) $request->get_param( 'product' ) );
		if ( ! $product instanceof WC_Product ) {
			return new WP_Error( 'logicweft_salon_no_product', __( 'That product does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		return self::after( $appointment, ( new CounterLines() )->add( $appointment, $product, (int) ( $request->get_param( 'quantity' ) ?? 1 ) ) );
	}

	/**
	 * `PATCH checkout/<id>/lines/<item>`: a counter-added line's quantity.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function quantity( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		return $appointment instanceof WP_Error ? $appointment : self::after( $appointment, ( new CounterLines() )->quantity( $appointment, (int) $request->get_param( 'item' ), (int) $request->get_param( 'quantity' ) ) );
	}

	/**
	 * `DELETE checkout/<id>/lines/<item>`: removes a counter-added line.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function remove_line( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		return $appointment instanceof WP_Error ? $appointment : self::after( $appointment, ( new CounterLines() )->remove( $appointment, (int) $request->get_param( 'item' ) ) );
	}

	/**
	 * `POST checkout/<id>/coupon`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function apply_coupon( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		return $appointment instanceof WP_Error ? $appointment : self::after( $appointment, ( new CounterLines() )->apply_coupon( $appointment, (string) $request->get_param( 'code' ) ) );
	}

	/**
	 * `DELETE checkout/<id>/coupon`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function remove_coupon( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		return $appointment instanceof WP_Error ? $appointment : self::after( $appointment, ( new CounterLines() )->remove_coupon( $appointment, (string) $request->get_param( 'code' ) ) );
	}

	/**
	 * The ticket after a change, or why it was refused.
	 *
	 * @param Appointment $appointment The appointment.
	 * @param mixed       $outcome     The change's outcome.
	 */
	private static function after( Appointment $appointment, mixed $outcome ): WP_REST_Response|WP_Error {
		if ( $outcome instanceof WP_Error ) {
			return $outcome;
		}
		$fresh = ( new AppointmentRepository() )->find( $appointment->id ) ?? $appointment;
		return new WP_REST_Response( ( new Checkout() )->ticket( $fresh ) );
	}

	/**
	 * `POST checkout/<id>/receipt`: emails WooCommerce's customer invoice.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function receipt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$appointment = self::appointment( $request );
		if ( $appointment instanceof WP_Error ) {
			return $appointment;
		}
		$order = wc_get_order( $appointment->order_id );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'logicweft_salon_no_order', __( 'The appointment has no order.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		$email = (string) ( $request->get_param( 'email' ) ?? '' );
		if ( '' !== $email && ! is_email( $email ) ) {
			return new WP_Error( 'logicweft_salon_bad_email', __( 'Enter a valid email address.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		$outcome = ( new Checkout() )->email_receipt( $order, $email );
		if ( Checkout::RECEIPT_NO_ADDRESS === $outcome ) {
			return new WP_Error( 'logicweft_salon_no_email', __( 'Add the client\'s email address first.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		if ( Checkout::RECEIPT_FAILED === $outcome ) {
			return new WP_Error( 'logicweft_salon_receipt_failed', __( 'The email could not be sent. Check the site\'s email settings, or print the receipt.', 'logicweft-salon' ), array( 'status' => 502 ) );
		}
		return new WP_REST_Response( array( 'sent' => $order->get_billing_email() ) );
	}
}
