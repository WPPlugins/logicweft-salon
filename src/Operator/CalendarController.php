<?php
/**
 * `logicweft-salon/v1` routes for the Operator calendar.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\DayLocked;
use LogicWeft\Salon\Appointments\InvalidTransition;
use LogicWeft\Salon\Appointments\StaleStatus;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\DayClose\DayLock;
use LogicWeft\Salon\Clients\Phone;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Scheduling\HoursRow;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use Throwable;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET calendar`, `POST appointments/<id>/move` and `POST appointments` (ADR-020), front desk only.
 */
final class CalendarController {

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
		$date   = array(
			'type' => 'key',
			'max'  => 10,
		);
		$minute = array(
			'type'     => 'int',
			'min'      => 0,
			'max'      => 1439,
			'required' => true,
		);
		$staff  = array(
			'type'     => 'int',
			'min'      => 1,
			'required' => true,
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/calendar',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'calendar' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					array(
						'location' => array(
							'type' => 'int',
							'min'  => 0,
						),
						'date'     => $date,
						'days'     => array(
							'type' => 'int',
							'min'  => 1,
							'max'  => 7,
						),
					)
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/appointments/(?P<id>\d+)/move',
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
						'from'   => array(
							'type'     => 'key',
							'enum'     => StatusMachine::statuses(),
							'required' => true,
						),
						'date'   => $date + array( 'required' => true ),
						'minute' => $minute,
						'staff'  => $staff,
					)
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/appointments',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					array(
						'location' => array(
							'type' => 'int',
							'min'  => 0,
						),
						'staff'    => $staff,
						'service'  => array(
							'type'     => 'int',
							'min'      => 1,
							'required' => true,
						),
						'date'     => $date + array( 'required' => true ),
						'minute'   => $minute,
						'source'   => array(
							'type'     => 'key',
							'enum'     => array( Appointment::SOURCE_PHONE, Appointment::SOURCE_WALK_IN ),
							'required' => true,
						),
						'phone'    => array(
							'type' => 'text',
							'max'  => 32,
						),
						'name'     => array(
							'type' => 'text',
							'max'  => 191,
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
	 * The requested location, the primary one by default.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function location( WP_REST_Request $request ): ?Location {
		$id = (int) $request->get_param( 'location' );
		return $id > 0 ? LocationRepository::find( $id ) : LocationRepository::primary();
	}

	/**
	 * `GET calendar`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function calendar( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = self::location( $request );
		if ( null === $location ) {
			return self::error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), 404 );
		}
		$date = (string) $request->get_param( 'date' );
		if ( '' === $date ) {
			$date = ( new DateTimeImmutable( 'now', $location->zone( wp_timezone() ) ) )->format( 'Y-m-d' );
		} elseif ( ! HoursRow::is_date( $date ) ) {
			return self::bad_date();
		}
		$days = 7 === (int) $request->get_param( 'days' ) ? 7 : 1;
		return new WP_REST_Response( ( new CalendarView() )->range( $location, $date, $days ) );
	}

	/**
	 * `POST appointments/<id>/move`: reschedules to a new start and stylist when the time fits.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function move( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$repository  = new AppointmentRepository();
		$appointment = $repository->find( (int) $request->get_param( 'id' ) );
		if ( null === $appointment ) {
			return self::error( 'logicweft_salon_no_appointment', __( 'That appointment does not exist.', 'logicweft-salon' ), 404 );
		}
		if ( $appointment->status !== (string) $request->get_param( 'from' ) ) {
			return self::stale();
		}
		if ( ! CalendarRules::movable( $appointment->status ) ) {
			return self::error( 'logicweft_salon_not_movable', __( 'An appointment that has started cannot be moved.', 'logicweft-salon' ), 422 );
		}
		$location = LocationRepository::find( $appointment->location_id );
		$stylist  = ( new StaffRepository() )->find( (int) $request->get_param( 'staff' ) );
		if ( null === $location || ! self::works_at( $stylist, $location ) ) {
			return self::error( 'logicweft_salon_no_staff', __( 'That stylist does not work at this location.', 'logicweft-salon' ), 404 );
		}
		$start = self::start( $location, $request );
		if ( null === $start ) {
			return self::bad_date();
		}
		$view    = new CalendarView();
		$minutes = intdiv( $appointment->end_at->getTimestamp() - $appointment->start_at->getTimestamp(), 60 );
		$refused = self::refused( $view->fit( $stylist, $start, $minutes, $appointment->id ) );
		if ( null !== $refused ) {
			return $refused;
		}
		// A team service keeps its assisting stylists (the old lead takes the place of one dragged in to lead), and
		// each of them, and the room, must be free at the new time too (ADR-069).
		$assists = array_map( static fn( $item ): int => $stylist->id === (int) $item->staff_id ? (int) $appointment->staff_id : (int) $item->staff_id, $appointment->assists );
		foreach ( $assists as $assist ) {
			$member  = ( new StaffRepository() )->find( $assist );
			$refused = null === $member ? null : self::refused( $view->fit( $member, $start, $minutes, $appointment->id ) );
			if ( null !== $refused ) {
				return $refused;
			}
		}
		if ( ! $view->room_free( $appointment, $start, $minutes ) ) {
			return self::error( 'logicweft_salon_room_taken', __( 'The room or device is booked at that time.', 'logicweft-salon' ), 409 );
		}
		try {
			$moved = $repository->reschedule( $appointment, $start, $stylist->id, array() === $assists ? null : $assists );
		} catch ( DayLocked ) {
			return DayLock::error();
		} catch ( StaleStatus ) {
			return self::stale();
		} catch ( InvalidTransition ) {
			return self::error( 'logicweft_salon_not_movable', __( 'An appointment that has started cannot be moved.', 'logicweft-salon' ), 422 );
		}
		return new WP_REST_Response( $view->block( $moved, $location->zone( wp_timezone() ) ) );
	}

	/**
	 * `POST appointments`: a phone or walk-in booking.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = self::location( $request );
		if ( null === $location ) {
			return self::error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), 404 );
		}
		$stylist = ( new StaffRepository() )->find( (int) $request->get_param( 'staff' ) );
		if ( ! self::works_at( $stylist, $location ) ) {
			return self::error( 'logicweft_salon_no_staff', __( 'That stylist does not work at this location.', 'logicweft-salon' ), 404 );
		}
		$service = wc_get_product( (int) $request->get_param( 'service' ) );
		if ( ! $service instanceof ServiceProduct ) {
			return self::error( 'logicweft_salon_no_service', __( 'That service does not exist.', 'logicweft-salon' ), 404 );
		}
		$source = (string) $request->get_param( 'source' );
		$phone  = trim( (string) $request->get_param( 'phone' ) );
		$name   = trim( (string) $request->get_param( 'name' ) );
		if ( '' !== $phone && '' === Phone::normalize( $phone ) ) {
			return self::error( 'logicweft_salon_bad_phone', __( 'Enter a valid phone number.', 'logicweft-salon' ), 400 );
		}
		if ( '' === $phone && Appointment::SOURCE_PHONE === $source ) {
			return self::error( 'logicweft_salon_bad_phone', __( 'A phone booking needs the client’s phone number.', 'logicweft-salon' ), 400 );
		}
		$start = self::start( $location, $request );
		if ( null === $start ) {
			return self::bad_date();
		}
		$view    = new CalendarView();
		$offered = array_column( $view->services( $stylist ), 'minutes', 'id' );
		if ( ! isset( $offered[ $service->get_id() ] ) ) {
			return self::error( 'logicweft_salon_not_offered', __( 'That stylist does not offer this service.', 'logicweft-salon' ), 422 );
		}
		$refused = self::refused( $view->fit( $stylist, $start, (int) $offered[ $service->get_id() ] ) );
		if ( null !== $refused ) {
			return $refused;
		}
		try {
			$appointment = $view->book( $location, $stylist, $service, $start, $source, $phone, $name );
		} catch ( DayLocked ) {
			return DayLock::error();
		} catch ( InvalidArgumentException ) {
			return self::error( 'logicweft_salon_not_offered', __( 'That stylist does not offer this service.', 'logicweft-salon' ), 422 );
		} catch ( NotFree $e ) {
			return self::error( 'logicweft_salon_not_free', $e->getMessage(), 409 );
		} catch ( Throwable ) {
			return self::error( 'logicweft_salon_not_saved', __( 'The booking could not be saved. Try again.', 'logicweft-salon' ), 500 );
		}
		return new WP_REST_Response( $view->block( $appointment, $location->zone( wp_timezone() ) ), 201 );
	}

	/**
	 * Whether the stylist exists, is active and works at the location.
	 *
	 * @param StaffProfile|null $stylist  Stylist.
	 * @param Location          $location Location.
	 * @phpstan-assert-if-true StaffProfile $stylist
	 */
	private static function works_at( ?StaffProfile $stylist, Location $location ): bool {
		return null !== $stylist && StaffProfile::ACTIVE === $stylist->status && $stylist->location_id === $location->id;
	}

	/**
	 * The requested start in location time, or null for a bad date.
	 *
	 * @param Location        $location Location.
	 * @param WP_REST_Request $request  Request with `date` and `minute`.
	 */
	private static function start( Location $location, WP_REST_Request $request ): ?DateTimeImmutable {
		$date = (string) $request->get_param( 'date' );
		if ( ! HoursRow::is_date( $date ) ) {
			return null;
		}
		$minute = (int) $request->get_param( 'minute' );
		return ( new DateTimeImmutable( $date . ' 00:00:00', $location->zone( wp_timezone() ) ) )->setTime( intdiv( $minute, 60 ), $minute % 60 );
	}

	/**
	 * 409 with the reason when a time does not fit, else null.
	 *
	 * @param string $reason CalendarRules::fit() result.
	 */
	private static function refused( string $reason ): ?WP_Error {
		return match ( $reason ) {
			CalendarRules::FITS        => null,
			CalendarRules::NOT_WORKING => self::error( 'logicweft_salon_not_working', __( 'The stylist is not working then (break, leave or outside their hours).', 'logicweft-salon' ), 409 ),
			default                    => self::error( 'logicweft_salon_overlaps', __( 'The stylist already has an appointment then.', 'logicweft-salon' ), 409 ),
		};
	}

	/**
	 * 400 for a date that is not Y-m-d.
	 */
	private static function bad_date(): WP_Error {
		return self::error( 'logicweft_salon_bad_date', __( 'The date must be a valid date (YYYY-MM-DD).', 'logicweft-salon' ), 400 );
	}

	/**
	 * 409 for a move another device beat.
	 */
	private static function stale(): WP_Error {
		return self::error( 'logicweft_salon_stale_status', __( 'The appointment was changed on another device. The calendar has been refreshed.', 'logicweft-salon' ), 409 );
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
