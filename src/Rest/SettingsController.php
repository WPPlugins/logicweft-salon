<?php
/**
 * The settings endpoint.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Rest;

use LogicWeft\Salon\Settings\Schema;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `logicweft-salon/v1/settings` (ADR-039): the Operator App reads the fields marked `operator`; a shop manager reads every
 * field with its schema and saves values sanitized by it.
 */
final class SettingsController {

	public const ROUTE = '/settings';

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
					// Anyone who works in the salon reads the values the Operator App needs.
					'permission_callback' => static fn(): bool => current_user_can( 'manage_woocommerce' ) || current_user_can( Role::CAP_FRONT_DESK ) || current_user_can( Role::CAP_STAFF ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'update_item' ),
					'permission_callback' => static fn(): bool => current_user_can( 'manage_woocommerce' ),
					'args'                => Input::rest_args(
						array(
							'values' => array(
								'type'       => 'object',
								'properties' => array_map( static fn( array $field ): mixed => $field['input'], Settings::schema() ),
								'required'   => true,
							),
						)
					),
				),
			)
		);
	}

	/**
	 * Shop managers save.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * The values; with the schema for a shop manager.
	 */
	public static function get_item(): WP_REST_Response {
		if ( ! self::can_manage() ) {
			return new WP_REST_Response( array( 'values' => Settings::operator_values() ) );
		}
		$fields = array();
		foreach ( Settings::schema() as $key => $field ) {
			if ( 'none' === $field['control'] ) {
				continue;
			}
			$options        = $field['options'] ?? null;
			$fields[ $key ] = array(
				'tab'     => (string) $field['tab'],
				'label'   => (string) $field['label'],
				'help'    => (string) $field['help'],
				'control' => (string) $field['control'],
				'default' => $field['default'],
				'options' => is_callable( $options ) ? $options() : ( is_array( $options ) ? $options : null ),
			);
		}
		return new WP_REST_Response(
			array(
				'values' => Settings::all(),
				'tabs'   => Schema::tabs(),
				'fields' => $fields,
			)
		);
	}

	/**
	 * Saves the values given; answers 400 with the invalid paths and saves nothing when any is invalid.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_item( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$values = $request->get_param( 'values' );
		$result = Settings::sanitize( is_array( $values ) ? $values : array() );
		if ( array() !== $result['errors'] ) {
			return new WP_Error(
				'logicweft_salon_settings_invalid',
				__( 'Some settings were not valid.', 'logicweft-salon' ),
				array(
					'status' => 400,
					'errors' => $result['errors'],
				)
			);
		}
		Settings::save( $result['values'] );
		/**
		 * Fires after settings are saved through the REST endpoint.
		 *
		 * @since 1.0.0
		 *
		 * @param string               $tab    Always `rest`.
		 * @param array<string, mixed> $values Saved values.
		 */
		do_action( 'logicweft_salon/settings/saved', 'rest', $result['values'] );
		return new WP_REST_Response( array( 'values' => Settings::all() ) );
	}
}
