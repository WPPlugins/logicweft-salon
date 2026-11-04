<?php
/**
 * `logicweft-salon/v1` routes for the walk-in queue.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Clients\Phone;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Settings\QueueSettings;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET queue`, `POST queue`, `POST queue/<id>/seat` and `POST queue/<id>/leave` (ADR-023), front desk only,
 * while the queue setting is on.
 */
final class QueueController {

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
			'type' => 'int',
			'min'  => 0,
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/queue',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args( array( 'location' => $location ) ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'add' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args(
						array(
							'location' => $location,
							'name'     => array(
								'type'     => 'text',
								'max'      => 191,
								'required' => true,
							),
							'phone'    => array(
								'type' => 'text',
								'max'  => 32,
							),
							'service'  => array(
								'type'     => 'int',
								'min'      => 1,
								'required' => true,
							),
							'staff'    => array(
								'type' => 'int',
								'min'  => 0,
							),
						)
					),
				),
			)
		);
		foreach ( array( 'seat', 'leave' ) as $action ) {
			register_rest_route(
				App::REST_NAMESPACE,
				'/queue/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $action ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args(
						array(
							'id' => array(
								'type'     => 'int',
								'min'      => 1,
								'required' => true,
							),
						)
					),
				)
			);
		}
	}

	/**
	 * Front desk staff only.
	 */
	public function can(): bool {
		return current_user_can( Role::CAP_FRONT_DESK );
	}

	/**
	 * The requested location (the primary one by default), or an error; 404 while the queue is off.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function location( WP_REST_Request $request ): Location|WP_Error {
		if ( ! QueueSettings::enabled() ) {
			return self::error( 'logicweft_salon_queue_off', __( 'The walk-in queue is turned off.', 'logicweft-salon' ), 404 );
		}
		$id       = (int) $request->get_param( 'location' );
		$location = $id > 0 ? LocationRepository::find( $id ) : LocationRepository::primary();
		return $location ?? self::error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), 404 );
	}

	/**
	 * `GET queue`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = self::location( $request );
		if ( $location instanceof WP_Error ) {
			return $location;
		}
		return new WP_REST_Response( ( new WalkInQueue() )->view( $location ) );
	}

	/**
	 * `POST queue`: adds a walk-in and answers with the queue.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function add( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = self::location( $request );
		if ( $location instanceof WP_Error ) {
			return $location;
		}
		$name  = trim( (string) $request->get_param( 'name' ) );
		$phone = trim( (string) $request->get_param( 'phone' ) );
		if ( '' === $name ) {
			return self::error( 'logicweft_salon_no_name', __( 'Enter the client’s name.', 'logicweft-salon' ), 400 );
		}
		if ( '' !== $phone && '' === Phone::normalize( $phone ) ) {
			return self::error( 'logicweft_salon_bad_phone', __( 'Enter a valid phone number.', 'logicweft-salon' ), 400 );
		}
		$service = wc_get_product( (int) $request->get_param( 'service' ) );
		if ( ! $service instanceof ServiceProduct ) {
			return self::error( 'logicweft_salon_no_service', __( 'That service does not exist.', 'logicweft-salon' ), 404 );
		}
		$preferred = null;
		$staff_id  = (int) $request->get_param( 'staff' );
		$calendar  = new CalendarView();
		if ( $staff_id > 0 ) {
			$preferred = ( new StaffRepository() )->find( $staff_id );
			if ( null === $preferred || StaffProfile::ACTIVE !== $preferred->status || $preferred->location_id !== $location->id ) {
				return self::error( 'logicweft_salon_no_staff', __( 'That stylist does not work at this location.', 'logicweft-salon' ), 404 );
			}
			if ( ! in_array( $service->get_id(), array_column( $calendar->services( $preferred ), 'id' ), true ) ) {
				return self::error( 'logicweft_salon_not_offered', __( 'That stylist does not offer this service.', 'logicweft-salon' ), 422 );
			}
		}
		$queue = new WalkInQueue();
		$id    = $queue->add( $location, $name, $phone, $service, $preferred );
		if ( 0 === $id ) {
			return self::error( 'logicweft_salon_not_saved', __( 'The walk-in could not be added. Try again.', 'logicweft-salon' ), 500 );
		}
		return new WP_REST_Response( array( 'added' => $id ) + $queue->view( $location ), 201 );
	}

	/**
	 * `POST queue/<id>/seat`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function seat( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->act( $request, 'seat', __( 'This walk-in cannot be seated. The queue has been refreshed.', 'logicweft-salon' ) );
	}

	/**
	 * `POST queue/<id>/leave`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function leave( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->act( $request, 'leave', __( 'This walk-in was already removed. The queue has been refreshed.', 'logicweft-salon' ) );
	}

	/**
	 * Seats or removes an entry and answers with the queue.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $action  'seat' or 'leave'.
	 * @param string          $refused Message when the entry is no longer in a state that allows it.
	 */
	private function act( WP_REST_Request $request, string $action, string $refused ): WP_REST_Response|WP_Error {
		if ( ! QueueSettings::enabled() ) {
			return self::error( 'logicweft_salon_queue_off', __( 'The walk-in queue is turned off.', 'logicweft-salon' ), 404 );
		}
		$entry    = ( new QueueRepository() )->find( (int) $request->get_param( 'id' ) );
		$location = null === $entry ? null : LocationRepository::find( $entry['location_id'] );
		if ( null === $entry || null === $location ) {
			return self::error( 'logicweft_salon_no_entry', __( 'That walk-in is not in the queue.', 'logicweft-salon' ), 404 );
		}
		$queue = new WalkInQueue();
		$done  = 'seat' === $action ? $queue->seat( $entry ) : $queue->leave( $entry );
		if ( ! $done ) {
			return self::error( 'logicweft_salon_queue_stale', $refused, 409 );
		}
		return new WP_REST_Response( $queue->view( $location ) );
	}

	/**
	 * A REST error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
