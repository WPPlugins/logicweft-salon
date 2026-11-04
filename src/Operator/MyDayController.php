<?php
/**
 * `logicweft-salon/v1` routes for the stylist's My day.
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
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Product;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET my-day`, `POST my-day/<id>/start|finish|retail`, `GET my-day/products` (ADR-029), for the signed-in
 * stylist's own appointments.
 */
final class MyDayController {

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
		$id     = array(
			'id' => array(
				'type'     => 'int',
				'min'      => 1,
				'required' => true,
			),
		);
		$status = array(
			'type'     => 'key',
			'enum'     => M::statuses(),
			'required' => true,
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/my-day',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'day' ),
				'permission_callback' => array( $this, 'can' ),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/my-day/products',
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
		foreach ( array( 'start', 'finish' ) as $action ) {
			register_rest_route(
				App::REST_NAMESPACE,
				'/my-day/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $action ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args( $id + array( 'from' => $status ) ),
				)
			);
		}
		register_rest_route(
			App::REST_NAMESPACE,
			'/my-day/(?P<id>\d+)/retail',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'retail' ),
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
							'max'  => 20,
						),
					)
				),
			)
		);
	}

	/**
	 * Staff only.
	 */
	public function can(): bool {
		return current_user_can( Role::CAP_STAFF );
	}

	/**
	 * The signed-in user's staff profile.
	 */
	private static function me(): ?StaffProfile {
		return ( new StaffRepository() )->find_by_user( get_current_user_id() );
	}

	/**
	 * `GET my-day`; `staff` null when the user has no staff profile.
	 */
	public function day(): WP_REST_Response {
		$staff = self::me();
		return new WP_REST_Response( null === $staff ? array( 'staff' => null ) : ( new MyDay() )->day( $staff ) );
	}

	/**
	 * `GET my-day/products`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function products( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'products' => MyDay::products( (string) $request->get_param( 'search' ) ) ) );
	}

	/**
	 * The stylist and their appointment, or the error to answer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: StaffProfile, 1: Appointment}|WP_Error
	 */
	private static function mine( WP_REST_Request $request ): array|WP_Error {
		$staff = self::me();
		if ( null === $staff ) {
			return new WP_Error( 'logicweft_salon_not_staff', __( 'Your account has no staff profile.', 'logicweft-salon' ), array( 'status' => 403 ) );
		}
		$appointment = ( new AppointmentRepository() )->find( (int) $request->get_param( 'id' ) );
		if ( null === $appointment ) {
			return new WP_Error( 'logicweft_salon_no_appointment', __( 'That appointment does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		if ( $appointment->staff_id !== $staff->id ) {
			return new WP_Error( 'logicweft_salon_not_yours', __( 'That appointment is with another stylist.', 'logicweft-salon' ), array( 'status' => 403 ) );
		}
		return array( $staff, $appointment );
	}

	/**
	 * `POST my-day/<id>/start`: idempotent when already in the chair.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$mine = self::mine( $request );
		if ( $mine instanceof WP_Error ) {
			return $mine;
		}
		[ $staff, $appointment ] = $mine;
		if ( M::IN_CHAIR !== $appointment->status ) {
			if ( $appointment->status !== (string) $request->get_param( 'from' ) ) {
				return self::stale();
			}
			if ( MyDayRules::START !== MyDayRules::action( $appointment->status ) ) {
				return self::invalid();
			}
			try {
				( new MyDay() )->start( $appointment, time() );
			} catch ( DayLocked ) {
				return DayLock::error();
			} catch ( StaleStatus ) {
				return self::stale();
			} catch ( InvalidTransition ) {
				return self::invalid();
			}
		}
		return new WP_REST_Response( ( new MyDay() )->day( $staff ) );
	}

	/**
	 * `POST my-day/<id>/finish`: idempotent when already finished.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function finish( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$mine = self::mine( $request );
		if ( $mine instanceof WP_Error ) {
			return $mine;
		}
		[ $staff, $appointment ] = $mine;
		if ( M::FINISHED !== $appointment->status ) {
			if ( $appointment->status !== (string) $request->get_param( 'from' ) ) {
				return self::stale();
			}
			try {
				( new AppointmentRepository() )->transition( $appointment, M::FINISHED );
			} catch ( DayLocked ) {
				return DayLock::error();
			} catch ( StaleStatus ) {
				return self::stale();
			} catch ( InvalidTransition ) {
				return self::invalid();
			}
		}
		return new WP_REST_Response( ( new MyDay() )->day( $staff ) );
	}

	/**
	 * `POST my-day/<id>/retail`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function retail( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$mine = self::mine( $request );
		if ( $mine instanceof WP_Error ) {
			return $mine;
		}
		[ $staff, $appointment ] = $mine;
		if ( ! in_array( $appointment->status, MyDayRules::RETAIL, true ) ) {
			return new WP_Error( 'logicweft_salon_ticket_closed', __( 'Retail can only be added while the ticket is open.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		$product = wc_get_product( (int) $request->get_param( 'product' ) );
		if ( ! $product instanceof WC_Product || ! MyDay::sellable( $product ) ) {
			return new WP_Error( 'logicweft_salon_not_retail', __( 'That product cannot be added.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		try {
			( new MyDay() )->add_retail( $appointment, $product, max( 1, (int) $request->get_param( 'quantity' ) ), $staff->display_name );
		} catch ( DayLocked ) {
			return DayLock::error();
		}
		return new WP_REST_Response( ( new MyDay() )->day( $staff ) );
	}

	/**
	 * 409 for a move another device beat.
	 */
	private static function stale(): WP_Error {
		return new WP_Error( 'logicweft_salon_stale_status', __( 'The appointment was changed on another device. Your day has been refreshed.', 'logicweft-salon' ), array( 'status' => 409 ) );
	}

	/**
	 * 422 for a move the machine refuses.
	 */
	private static function invalid(): WP_Error {
		return new WP_Error( 'logicweft_salon_invalid_transition', __( 'The appointment cannot move to that status.', 'logicweft-salon' ), array( 'status' => 422 ) );
	}
}
