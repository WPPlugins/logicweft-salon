<?php
/**
 * `logicweft-salon/v1` routes for the Today board.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\DayLocked;
use LogicWeft\Salon\Appointments\InvalidTransition;
use LogicWeft\Salon\Appointments\StaleStatus;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\DayClose\DayLock;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed\ChangeFeed;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET today`, `POST appointments/<id>/status` and `GET changes` (ADR-016), front desk only.
 */
final class TodayController {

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
		$location = array(
			'location' => array(
				'type' => 'int',
				'min'  => 0,
			),
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/today',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'today' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args( $location ),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/changes',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'changes' ),
				'permission_callback' => array( $this, 'can_feed' ),
				'args'                => Input::rest_args( $location ) + ChangeFeed::args(
					__( 'Feed position the app already has.', 'logicweft-salon' ),
					__( 'Only these event types.', 'logicweft-salon' )
				),
			)
		);
		$status = array(
			'type'     => 'key',
			'enum'     => StatusMachine::statuses(),
			'required' => true,
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/appointments/(?P<id>\d+)/status',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'move' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					array(
						'id'     => array(
							'type'     => 'int',
							'min'      => 1,
							'required' => true,
						),
						'to'     => $status,
						'from'   => $status,
						'by'     => array(
							'type' => 'key',
							'enum' => array( StatusMachine::BY_CLIENT, StatusMachine::BY_SALON ),
						),
						// Why the salon declined or cancelled, for the client's email (ADR-071).
						'reason' => array(
							'type' => 'text',
							'max'  => 200,
						),
					)
				),
			)
		);
	}

	/**
	 * Front desk staff only.
	 */
	public function can(): bool {
		return current_user_can( Role::CAP_FRONT_DESK );
	}

	/**
	 * The change feed carries ids and types only, so stylists read it too (My day, ADR-029).
	 */
	public function can_feed(): bool {
		return current_user_can( Role::CAP_FRONT_DESK ) || current_user_can( Role::CAP_STAFF );
	}

	/**
	 * The requested location, the primary one by default.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function location( WP_REST_Request $request ): ?Location {
		$id = (int) $request->get_param( 'location' );
		return $id > 0 ? LocationRepository::find( $id ) : LocationRepository::primary();
	}

	/**
	 * `GET today`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function today( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = self::location( $request );
		if ( null === $location ) {
			return new WP_Error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( ( new TodayBoard() )->day( $location ) );
	}

	/**
	 * `GET changes`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function changes( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = self::location( $request );
		if ( null === $location ) {
			return new WP_Error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		return ( new ChangeFeed( new EventRepository() ) )->respond( $request, $location->id );
	}

	/**
	 * `POST appointments/<id>/status`: idempotent when the stored status already is `to`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function move( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$repository  = new AppointmentRepository();
		$appointment = $repository->find( (int) $request->get_param( 'id' ) );
		if ( null === $appointment ) {
			return new WP_Error( 'logicweft_salon_no_appointment', __( 'That appointment does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		$to   = (string) $request->get_param( 'to' );
		$from = (string) $request->get_param( 'from' );
		if ( $appointment->status === $to ) {
			return new WP_REST_Response(
				array(
					'status'   => $to,
					'replayed' => true,
				)
			);
		}
		if ( $appointment->status !== $from ) {
			return self::stale();
		}
		$context = array();
		if ( null !== $request->get_param( 'by' ) ) {
			$context['by'] = (string) $request->get_param( 'by' );
		}
		$reason = trim( (string) $request->get_param( 'reason' ) );
		if ( StatusMachine::CANCELLED === $to && '' !== $reason ) {
			$context['reason'] = $reason;
		}
		try {
			$moved = $repository->transition( $appointment, $to, $context );
		} catch ( DayLocked ) {
			return DayLock::error();
		} catch ( StaleStatus ) {
			return self::stale();
		} catch ( InvalidTransition ) {
			return new WP_Error( 'logicweft_salon_invalid_transition', __( 'The appointment cannot move to that status.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		return new WP_REST_Response(
			array(
				'status'   => $moved->status,
				'replayed' => false,
			)
		);
	}

	/**
	 * 409 for a move another device beat.
	 */
	private static function stale(): WP_Error {
		return new WP_Error( 'logicweft_salon_stale_status', __( 'The appointment was changed on another device. The board has been refreshed.', 'logicweft-salon' ), array( 'status' => 409 ) );
	}
}
