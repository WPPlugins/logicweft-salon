<?php
/**
 * GET logicweft-salon/v1/public/quote: the payment options for a basket at a time (ADR-056).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Rest;

use LogicWeft\Salon\Booking\BookingOptions;
use LogicWeft\Salon\Booking\Payment;
use LogicWeft\Salon\Booking\StoreApiBooking;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Public, like the slot search, and rate-limited the same way. It takes the basket, the stylist and the start the
 * client chose and answers with the payment options (with what is paid now and what is left) and the policy lines,
 * for the booking widget's last step. It knows nothing about the client: no phone or email is sent or looked up.
 */
final class QuoteController {

	public const ROUTE = '/public/quote';

	/**
	 * Hooks the route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public static function register_routes(): void {
		register_rest_route(
			ServicesController::REST_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get_item' ),
					// Public: the booking widget's payment step for visitors; get_item() rate-limits it.
					'permission_callback' => '__return_true',
					'args'                => self::args(),
				),
				'schema' => array( self::class, 'get_item_schema' ),
			)
		);
	}

	/**
	 * Route args: the basket as JSON (as for slots), a stylist and the start (ISO 8601).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		$slots = SlotsController::args();
		$args  = array(
			'basket'  => $slots['basket'],
			'staff'   => $slots['staff'],
			// An add-on's options, as with the slot search (ADR-070).
			'options' => $slots['options'],
		);
		$start = Input::rest_args(
			array(
				'start' => array(
					'type'     => 'text',
					'max'      => 40,
					'required' => true,
				),
			)
		);
		return $args + $start;
	}

	/**
	 * The options and the policy.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_item( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$limit   = new RateLimit( 'quote', (int) Settings::get( Settings::BOOKING_MENU_RATE_LIMIT ) );
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$allowed = $limit->hit( RateLimit::client( $address ) );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$start = StoreApiBooking::instant( (string) $request->get_param( 'start' ) );
		if ( null === $start ) {
			return new WP_Error( 'logicweft_salon_invalid_start', __( 'Choose a time first.', 'logicweft-salon' ), array( 'status' => 400 ) );
		}
		$lines  = array();
		$basket = $request->get_param( 'basket' );
		foreach ( is_array( $basket ) ? $basket : array() as $line ) {
			if ( ! is_array( $line ) || ! is_int( $line['service'] ?? null ) ) {
				continue;
			}
			$lines[] = array(
				'service' => $line['service'],
				'variant' => is_int( $line['variant'] ?? null ) ? $line['variant'] : 0,
				'addons'  => array_values( array_filter( (array) ( $line['addons'] ?? array() ), 'is_int' ) ),
			);
		}
		if ( array() === $lines ) {
			return new WP_Error( 'logicweft_salon_empty_basket', __( 'Choose a service first.', 'logicweft-salon' ), array( 'status' => 400 ) );
		}
		$quote    = Payment::quote( $lines, (int) $request->get_param( 'staff' ), $start, self::client_id(), null, BookingOptions::sanitize( $request->get_param( 'options' ) ) ?? array() );
		$response = new WP_REST_Response(
			array(
				'subtotal'     => $quote['subtotal'],
				'subtotalText' => ExtensionData::price( $quote['subtotal'] ),
				'options'      => Payment::options( $quote ),
				'policy'       => Payment::policy(),
			)
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The response schema.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_item_schema(): array {
		$text  = array( 'type' => 'string' );
		$lines = array(
			'type'  => 'array',
			'items' => $text,
		);
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'logicweft-salon-quote',
			'type'       => 'object',
			'properties' => array(
				'subtotal'     => $text,
				'subtotalText' => $text,
				'options'      => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => $text,
							'label'       => $text,
							'amount'      => $text,
							'amountText'  => $text,
							'balance'     => $text,
							'balanceText' => $text,
							'notes'       => $lines,
						),
					),
				),
				'policy'       => $lines,
			),
		);
	}

	/**
	 * The signed-in client the quote is for, so an add-on's options can be theirs (their packages, their deposit): the
	 * client linked to the current account, when it is not staff; 0 for everyone else. The quote's answer carries no
	 * client detail.
	 */
	private static function client_id(): int {
		$user = wp_get_current_user();
		if ( 0 === $user->ID || user_can( $user, Role::CAP_OPERATOR ) ) {
			return 0;
		}
		$client = ( new ClientRepository() )->find_by_customer( (int) $user->ID );
		return null === $client ? 0 : $client->id;
	}
}
