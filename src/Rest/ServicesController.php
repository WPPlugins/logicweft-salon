<?php
/**
 * GET logicweft-salon/v1/public/services.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Rest;

use LogicWeft\Salon\Booking\ServiceMenu;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The booking widget's service menu (plan B2, ADR-017). Public and read-only, so rate-limited per client address.
 */
final class ServicesController {

	public const REST_NAMESPACE = 'logicweft-salon/v1';

	public const ROUTE = '/public/services';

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
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get_items' ),
					// Public: the booking widget's service menu for visitors; get_items() rate-limits it.
					'permission_callback' => '__return_true',
					'args'                => self::args(),
				),
				'schema' => array( self::class, 'get_item_schema' ),
			)
		);
	}

	/**
	 * Route args: an optional product_cat slug.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		$args                        = Input::rest_args(
			array(
				'category' => array(
					'type' => 'key',
					'max'  => 200,
				),
			)
		);
		$args['category']['default'] = '';
		return $args;
	}

	/**
	 * The per-visitor rate limit on the public menu: true, or the 429 error.
	 *
	 * @return true|WP_Error
	 */
	public static function rate_limit(): true|WP_Error {
		$limit   = new RateLimit( 'menu', (int) Settings::get( Settings::BOOKING_MENU_RATE_LIMIT ) );
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return $limit->hit( RateLimit::client( $address ) );
	}

	/**
	 * The menu, within the rate limit.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_items( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$allowed = self::rate_limit();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$category = $request->get_param( 'category' );
		$response = new WP_REST_Response( ( new ServiceMenu() )->build( is_string( $category ) ? $category : '' ) );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		return $response;
	}

	/**
	 * The response schema.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_item_schema(): array {
		$money = array(
			'type'    => 'string',
			'pattern' => '^\d+(\.\d+)?$',
		);
		$int   = array( 'type' => 'integer' );
		$text  = array( 'type' => 'string' );
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'logicweft-salon-service-menu',
			'type'       => 'object',
			'properties' => array(
				'currency'   => array(
					'type'       => 'object',
					'properties' => array(
						'code'              => $text,
						'symbol'            => $text,
						'position'          => array(
							'type' => 'string',
							'enum' => array( 'left', 'right', 'left_space', 'right_space' ),
						),
						'decimals'          => $int,
						'decimalSeparator'  => $text,
						'thousandSeparator' => $text,
					),
				),
				'categories' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'slug' => $text,
							'name' => $text,
						),
					),
				),
				'services'   => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => $int,
							'name'        => $text,
							'description' => $text,
							'categories'  => array(
								'type'  => 'array',
								'items' => $text,
							),
							'duration'    => $int,
							'price'       => $money,
							'fromPrice'   => $money,
							'from'        => array( 'type' => 'boolean' ),
							'alone'       => array(
								'description' => __( 'Booked on its own: a service that needs a team or a room.', 'logicweft-salon' ),
								'type'        => 'boolean',
							),
							'staff'       => array(
								'type'  => 'array',
								'items' => $text,
							),
							'image'       => $text,
							'variants'    => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'       => $int,
										'name'     => $text,
										'duration' => $int,
										'price'    => $money,
									),
								),
							),
							'addons'      => array(
								'type'  => 'array',
								'items' => $int,
							),
						),
					),
				),
				'addons'     => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'       => $int,
							'name'     => $text,
							'minutes'  => $int,
							'price'    => $money,
							'services' => array(
								'type'  => 'array',
								'items' => $int,
							),
						),
					),
				),
			),
		);
	}
}
