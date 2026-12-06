<?php
/**
 * GET logicweft-salon/v1/public/slots.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Rest;

use LogicWeft\Salon\Booking\SlotFinder;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Booking\BookingOptions;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Stylists and bookable starts for the widget's basket (plan B3, ADR-019). Public and read-only, so rate-limited
 * per client address with the menu's limit.
 */
final class SlotsController {

	public const ROUTE = '/public/slots';

	public const MAX_LINES = 10;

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
					'callback'            => array( self::class, 'get_items' ),
					// Public: the booking widget's free times for visitors; get_items() rate-limits it.
					'permission_callback' => '__return_true',
					'args'                => self::args(),
				),
				'schema' => array( self::class, 'get_item_schema' ),
			)
		);
	}

	/**
	 * Route args: the basket as JSON, a stylist, the first date and how many dates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		$args = Input::rest_args(
			array(
				'basket'  => array(
					'type'     => 'json',
					'required' => true,
					'max'      => 4096,
					'schema'   => array(
						'type'  => 'list',
						'max'   => self::MAX_LINES,
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'service' => array(
									'type'     => 'int',
									'min'      => 1,
									'required' => true,
								),
								'variant' => array(
									'type' => 'int',
									'min'  => 0,
								),
								'addons'  => array(
									'type'  => 'list',
									'max'   => 20,
									'items' => array(
										'type' => 'int',
										'min'  => 1,
									),
								),
							),
						),
					),
				),
				'staff'   => array(
					'type' => 'int',
					'min'  => 0,
				),
				'date'    => array(
					'type' => 'key',
					'max'  => 10,
				),
				'days'    => array(
					'type' => 'int',
					'min'  => 1,
					'max'  => SlotFinder::MAX_DAYS,
				),
				// An add-on's options (party, repeat, session), sanitized by the schema it declares (ADR-070).
				'options' => array(
					'type'   => 'json',
					'max'    => BookingOptions::MAX_BYTES,
					'schema' => BookingOptions::field(),
				),
			)
		);

		$args['staff']['default']          = 0;
		$args['date']['default']           = '';
		$args['days']['default']           = 7;
		$key                               = $args['date']['validate_callback'];
		$args['date']['validate_callback'] = static function ( mixed $value ) use ( $key ): bool|WP_Error {
			$valid = $key( $value );
			if ( true !== $valid || '' === $value ) {
				return $valid;
			}
			if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return new WP_Error( 'rest_invalid_param', __( 'The date must be YYYY-MM-DD.', 'logicweft-salon' ), array( 'status' => 400 ) );
			}
			return true;
		};
		return $args;
	}

	/**
	 * The per-visitor rate limit on the public slot search: true, or the 429 error.
	 *
	 * @return true|WP_Error
	 */
	public static function rate_limit(): bool|WP_Error {
		$limit   = new RateLimit( 'slots', (int) Settings::get( Settings::BOOKING_MENU_RATE_LIMIT ) );
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return $limit->hit( RateLimit::client( $address ) );
	}

	/**
	 * Stylists and slots.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_items( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$allowed = self::rate_limit();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$basket = $request->get_param( 'basket' );
		$lines  = array();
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
		$date    = $request->get_param( 'date' );
		$options = BookingOptions::sanitize( $request->get_param( 'options' ) );
		$found   = ( new SlotFinder() )->find( $lines, (int) $request->get_param( 'staff' ), is_string( $date ) ? $date : '', (int) $request->get_param( 'days' ), null, $options ?? array() );
		if ( null === $found ) {
			return new WP_Error( 'logicweft_salon_not_bookable', __( 'A service in your basket cannot be booked online.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		$response = new WP_REST_Response( $found );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The response schema.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_item_schema(): array {
		$text = array( 'type' => 'string' );
		$time = array(
			'type'   => 'string',
			'format' => 'date-time',
		);
		$ids  = array(
			'type'  => 'array',
			'items' => array( 'type' => 'integer' ),
		);
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'logicweft-salon-slots',
			'type'       => 'object',
			'properties' => array(
				'timezone'   => $text,
				'today'      => $text,
				'staff'      => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'    => array( 'type' => 'integer' ),
							'name'  => $text,
							'level' => $text,
							'photo' => $text,
						),
					),
				),
				'processing' => array( 'type' => 'boolean' ),
				'paused'     => array(
					'description' => __( 'Online booking is paused for the whole salon.', 'logicweft-salon' ),
					'type'        => 'boolean',
				),
				'next'       => array(
					'type'   => array( 'string', 'null' ),
					'format' => 'date-time',
				),
				'days'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'date'  => $text,
							'slots' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'start' => $time,
										'end'   => $time,
										'staff' => $ids,
									),
								),
							),
						),
					),
				),
				'extra'      => array(
					'description' => __( 'Plain data an add-on returned with its own slot search.', 'logicweft-salon' ),
					'type'        => 'object',
				),
			),
		);
	}
}
