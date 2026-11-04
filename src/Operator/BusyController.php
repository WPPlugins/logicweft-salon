<?php
/**
 * `logicweft-salon/v1` routes for run-late, pauses and 86.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET busy`, `POST busy/run-late`, `POST busy/hold`, `POST busy/release` and `POST busy/notify` (ADR-026),
 * front desk only. Each answers with the whole state.
 */
final class BusyController {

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
		$staff = array(
			'type' => 'int',
			'min'  => 0,
		);
		$kind  = array(
			'type'     => 'key',
			'enum'     => BusyRules::KINDS,
			'required' => true,
		);
		$id    = array(
			'type' => 'int',
			'min'  => 0,
		);
		$this->route( '/busy', 'GET', 'index', array() );
		$this->route(
			'/busy/run-late',
			'POST',
			'run_late',
			array(
				'staff'   => $staff,
				'minutes' => array(
					'type'     => 'int',
					'min'      => 0,
					'max'      => BusyRules::MAX_LATE,
					'required' => true,
				),
			)
		);
		$this->route(
			'/busy/hold',
			'POST',
			'hold',
			array(
				'kind'  => $kind,
				'id'    => $id,
				'until' => array(
					'type' => 'text',
					'max'  => 10,
				),
			)
		);
		$this->route(
			'/busy/release',
			'POST',
			'release',
			array(
				'kind' => $kind,
				'id'   => $id,
			)
		);
		$this->route( '/busy/notify', 'POST', 'notify', array( 'staff' => $staff ) );
	}

	/**
	 * Registers one route.
	 *
	 * @param string                              $path     Path.
	 * @param string                              $method   HTTP method.
	 * @param string                              $callback Method on this class.
	 * @param array<string, array<string, mixed>> $args     Input::rest_args() schema.
	 */
	private function route( string $path, string $method, string $callback, array $args ): void {
		register_rest_route(
			App::REST_NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( $this, $callback ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args( $args ),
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
	 * `GET busy`.
	 */
	public function index(): WP_REST_Response {
		return new WP_REST_Response( ( new BusyControls() )->view( LocationRepository::primary() ) );
	}

	/**
	 * `POST busy/run-late`: one stylist (or 0 for all) runs `minutes` late from now; 0 clears.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function run_late( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$controls = new BusyControls();
		$location = LocationRepository::primary();
		$staff    = $controls->targets( $location, (int) $request->get_param( 'staff' ) );
		if ( array() === $staff ) {
			return self::error( 'logicweft_salon_no_staff', __( 'That stylist does not work at this location.', 'logicweft-salon' ), 404 );
		}
		$controls->run_late( $staff, (int) $request->get_param( 'minutes' ) );
		return new WP_REST_Response( $controls->view( $location ) );
	}

	/**
	 * `POST busy/hold`: pauses (no `until`) or 86s (until a date) the salon, a stylist, a service or an add-on.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function hold( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$kind  = (string) $request->get_param( 'kind' );
		$id    = (int) $request->get_param( 'id' );
		$until = trim( (string) $request->get_param( 'until' ) );
		$until = '' === $until ? null : $until;
		if ( null !== $until && ( ! BusyRules::is_date( $until ) || $until < BusyControls::today() ) ) {
			return self::error( 'logicweft_salon_bad_until', __( 'Choose today or a later date.', 'logicweft-salon' ), 400 );
		}
		$known = $this->known( $kind, $id );
		if ( $known instanceof WP_Error ) {
			return $known;
		}
		$controls = new BusyControls();
		$controls->hold( $kind, $id, $until );
		return new WP_REST_Response( $controls->view( LocationRepository::primary() ) );
	}

	/**
	 * `POST busy/release`: takes the thing back online.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function release( WP_REST_Request $request ): WP_REST_Response {
		$controls = new BusyControls();
		$controls->release( (string) $request->get_param( 'kind' ), (int) $request->get_param( 'id' ) );
		return new WP_REST_Response( $controls->view( LocationRepository::primary() ) );
	}

	/**
	 * `POST busy/notify`: tells the late stylists' remaining clients today.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function notify( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$controls = new BusyControls();
		$location = LocationRepository::primary();
		$staff    = $controls->targets( $location, (int) $request->get_param( 'staff' ) );
		if ( array() === $staff ) {
			return self::error( 'logicweft_salon_no_staff', __( 'That stylist does not work at this location.', 'logicweft-salon' ), 404 );
		}
		$count = $controls->notify( $location, $staff );
		return new WP_REST_Response( array( 'notified' => $count ) + $controls->view( $location ) );
	}

	/**
	 * Null when the held thing exists, else a 404.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Id.
	 */
	private function known( string $kind, int $id ): ?WP_Error {
		$ok = match ( $kind ) {
			BusyRules::SALON   => true,
			BusyRules::STAFF   => array() !== ( new BusyControls() )->targets( LocationRepository::primary(), $id ) && $id > 0,
			BusyRules::SERVICE => wc_get_product( $id ) instanceof ServiceProduct,
			BusyRules::ADDON   => wc_get_product( $id ) instanceof AddonProduct,
			default            => false,
		};
		return $ok ? null : self::error( 'logicweft_salon_not_found', __( 'That stylist, service or add-on does not exist.', 'logicweft-salon' ), 404 );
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
