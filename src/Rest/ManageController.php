<?php
/**
 * The client's booking link: logicweft-salon/v1/public/appointment (plan B6, ADR-028).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Rest;

use LogicWeft\Salon\Booking\BookingRefused;
use LogicWeft\Salon\Booking\Manager;
use LogicWeft\Salon\Booking\ManageLink;
use LogicWeft\Salon\Booking\StoreApiBooking;
use LogicWeft\Salon\Settings\Settings;
use Throwable;
use WC_Order;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET public/appointment`, `POST public/appointment/cancel` and `POST public/appointment/reschedule`. The signed
 * token is the capability (a guest has none); the POSTs also need the `wp_rest` nonce.
 */
final class ManageController {

	public const ROUTE = '/public/appointment';

	/**
	 * Hooks the routes.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			ServicesController::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_item' ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => self::args(),
			)
		);
		register_rest_route(
			ServicesController::REST_NAMESPACE,
			self::ROUTE . '/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'cancel' ),
				'permission_callback' => array( self::class, 'can_change' ),
				'args'                => self::args( false, true ),
			)
		);
		register_rest_route(
			ServicesController::REST_NAMESPACE,
			self::ROUTE . '/reschedule',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'reschedule' ),
				'permission_callback' => array( self::class, 'can_change' ),
				'args'                => self::args( true ),
			)
		);
	}

	/**
	 * Route args: the order and its token, and for a reschedule the new start and stylist.
	 *
	 * @param bool $move   Whether the route moves the booking.
	 * @param bool $cancel Whether the route cancels it (a late cancellation's fee must be accepted).
	 * @return array<string, array<string, mixed>>
	 */
	public static function args( bool $move = false, bool $cancel = false ): array {
		$schema = array(
			'order' => array(
				'type'     => 'int',
				'min'      => 1,
				'required' => true,
			),
			'token' => array(
				'type'     => 'key',
				'max'      => 64,
				'required' => true,
			),
		);
		if ( $move ) {
			$schema['start'] = array(
				'type'     => 'text',
				'max'      => 40,
				'required' => true,
			);
			$schema['staff'] = array(
				'type' => 'int',
				'min'  => 0,
			);
		}
		if ( $cancel ) {
			$schema['acceptFee'] = array( 'type' => 'bool' );
		}
		$args = Input::rest_args( $schema );
		if ( $cancel ) {
			$args['acceptFee']['default'] = false;
		}
		if ( $move ) {
			$args['staff']['default'] = 0;
		}
		return $args;
	}

	/**
	 * Rate limit and a valid token.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_read( WP_REST_Request $request ): true|WP_Error {
		$limit   = new RateLimit( 'manage', (int) Settings::get( Settings::BOOKING_MENU_RATE_LIMIT ) );
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$hit     = $limit->hit( RateLimit::client( $address ) );
		if ( true !== $hit ) {
			return $hit;
		}
		return null === self::order( $request )
			? new WP_Error( 'logicweft_salon_bad_link', __( 'This booking link is not valid.', 'logicweft-salon' ), array( 'status' => 403 ) )
			: true;
	}

	/**
	 * As can_read(), plus the REST nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_change( WP_REST_Request $request ): true|WP_Error {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'rest_cookie_invalid_nonce', __( 'This page has expired. Reload it and try again.', 'logicweft-salon' ), array( 'status' => 403 ) );
		}
		return self::can_read( $request );
	}

	/**
	 * The manage screen's data.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_item( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::run(
			$request,
			static function ( Manager $manager, WC_Order $order ): array {
				return $manager->view( $order, $manager->appointment( $order ) );
			}
		);
	}

	/**
	 * Cancels the booking.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$accept = true === $request->get_param( 'acceptFee' );
		return self::run(
			$request,
			static function ( Manager $manager, WC_Order $order ) use ( $accept ): array {
				$manager->cancel( $order, null, $accept );
				return $manager->view( $order, $manager->appointment( $order ) );
			}
		);
	}

	/**
	 * Moves the booking.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function reschedule( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$start = StoreApiBooking::instant( (string) $request->get_param( 'start' ) );
		if ( null === $start ) {
			return new WP_Error( 'logicweft_salon_invalid_start', __( 'Choose a time first.', 'logicweft-salon' ), array( 'status' => 400 ) );
		}
		$staff = (int) $request->get_param( 'staff' );
		return self::run(
			$request,
			static function ( Manager $manager, WC_Order $order ) use ( $start, $staff ): array {
				$manager->reschedule( $order, $start, $staff );
				return $manager->view( $order, $manager->appointment( $order ) );
			}
		);
	}

	/**
	 * Runs an action on the request's order and answers with the manage data, or the refusal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param callable        $action  fn( Manager, WC_Order ): array.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function run( WP_REST_Request $request, callable $action ): WP_REST_Response|WP_Error {
		$order = self::order( $request );
		if ( null === $order ) {
			return new WP_Error( 'logicweft_salon_bad_link', __( 'This booking link is not valid.', 'logicweft-salon' ), array( 'status' => 403 ) );
		}
		try {
			$response = new WP_REST_Response( $action( new Manager(), $order ) );
		} catch ( BookingRefused $e ) {
			return new WP_Error( $e->error_code, $e->getMessage(), array( 'status' => $e->status ) );
		} catch ( Throwable ) {
			return new WP_Error( 'logicweft_salon_not_saved', __( 'Your change could not be saved. Try again.', 'logicweft-salon' ), array( 'status' => 500 ) );
		}
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The order the request's token opens, or null.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function order( WP_REST_Request $request ): ?WC_Order {
		return ManageLink::order( (int) $request->get_param( 'order' ), (string) $request->get_param( 'token' ) );
	}
}
