<?php
/**
 * `logicweft-salon/v1` routes for day close.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Operator\App;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\DayCloseConflict;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET day-close` (checks and live summary, or the stored summary of a closed day) and `POST day-close`
 * (close it), owner only (ADR-038).
 */
final class DayCloseController {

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
		$args = array(
			'location' => array(
				'type' => 'int',
				'min'  => 0,
			),
			'date'     => array(
				'type' => 'text',
				'max'  => 10,
			),
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/day-close',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args( $args ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'close' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args(
						$args + array(
							'mark_due' => array( 'type' => 'bool' ),
							'input'    => array(
								'type'  => 'list',
								'max'   => 20,
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'key'   => array(
											'type'     => 'key',
											'required' => true,
										),
										'value' => array(
											'type' => 'textarea',
											'max'  => 500,
										),
									),
								),
							),
						)
					),
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/day-close/reopen',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'reopen' ),
				'permission_callback' => static fn(): bool => current_user_can( Role::CAP_OWNER ),
				'args'                => Input::rest_args(
					$args + array(
						'reason' => array(
							'type'     => 'text',
							'max'      => 250,
							'required' => true,
						),
					)
				),
			)
		);
	}

	/**
	 * Whoever may close the day: owners and managers, or a role an add-on gave it to (ADR-067).
	 */
	public function can(): bool {
		return current_user_can( Role::CAP_DAY_CLOSE );
	}

	/**
	 * The location and date asked for (today by default).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: Location, 1: string}|WP_Error
	 */
	private static function target( WP_REST_Request $request ): array|WP_Error {
		$id       = (int) $request->get_param( 'location' );
		$location = $id > 0 ? LocationRepository::find( $id ) : LocationRepository::primary();
		if ( null === $location ) {
			return new WP_Error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		$date = (string) ( $request->get_param( 'date' ) ?? '' );
		return array( $location, '' === $date ? DayCloser::today( $location->id ) : $date );
	}

	/**
	 * `GET day-close`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target = self::target( $request );
		if ( $target instanceof WP_Error ) {
			return $target;
		}
		[ $location, $date ] = $target;
		try {
			return new WP_REST_Response( DayCloseView::build( $location->id, ( new DayCloser() )->preview( $location->id, $date ) ) );
		} catch ( DayCloseConflict $e ) {
			return self::conflict( $e );
		}
	}

	/**
	 * `POST day-close`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function close( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target = self::target( $request );
		if ( $target instanceof WP_Error ) {
			return $target;
		}
		[ $location, $date ] = $target;
		try {
			$result = ( new DayCloser() )->close( $location->id, $date, true === $request->get_param( 'mark_due' ), ExtensionData::close_input( $request->get_param( 'input' ) ) );
		} catch ( DayCloseConflict $e ) {
			return self::conflict( $e );
		}
		return new WP_REST_Response( DayCloseView::build( $location->id, $result ) );
	}

	/**
	 * `POST day-close/reopen`: owners and managers, with a reason.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function reopen( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target = self::target( $request );
		if ( $target instanceof WP_Error ) {
			return $target;
		}
		[ $location, $date ] = $target;
		$closer              = new DayCloser();
		try {
			$closer->reopen( $location->id, $date, (string) $request->get_param( 'reason' ) );
			return new WP_REST_Response( DayCloseView::build( $location->id, $closer->preview( $location->id, $date ) ) );
		} catch ( DayCloseConflict $e ) {
			return self::conflict( $e );
		}
	}

	/**
	 * The core's refusal, worded.
	 *
	 * @param DayCloseConflict $e Conflict.
	 */
	private static function conflict( DayCloseConflict $e ): WP_Error {
		return match ( $e->reason ) {
			DayCloseConflict::INVALID_DATE => new WP_Error( 'logicweft_salon_bad_date', __( 'Pick a valid date.', 'logicweft-salon' ), array( 'status' => 422 ) ),
			DayCloseConflict::NOT_STARTED  => new WP_Error( 'logicweft_salon_day_not_started', __( 'A day cannot be closed before it starts.', 'logicweft-salon' ), array( 'status' => 422 ) ),
			DayCloseConflict::CLOSED       => new WP_Error( 'logicweft_salon_day_closed', __( 'This day is already closed.', 'logicweft-salon' ), array( 'status' => 409 ) ),
			DayCloseConflict::NOT_CLOSED   => new WP_Error( 'logicweft_salon_day_open', __( 'This day is not closed.', 'logicweft-salon' ), array( 'status' => 409 ) ),
			DayCloseConflict::NO_REASON    => new WP_Error( 'logicweft_salon_reason_required', __( 'Say why the day is reopened.', 'logicweft-salon' ), array( 'status' => 422 ) ),
			DayCloseConflict::NO_REOPEN    => new WP_Error( 'logicweft_salon_cannot_reopen', __( 'This day cannot be reopened.', 'logicweft-salon' ), array( 'status' => 409 ) ),
			default                        => new WP_Error( 'logicweft_salon_day_blocked', __( 'Resolve the items under "Before closing" first.', 'logicweft-salon' ), array( 'status' => 409 ) ),
		};
	}
}
