<?php
/**
 * `logicweft-salon/v1` routes for the client card.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Clients\Client;
use LogicWeft\Salon\Clients\ClientNote;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Staff\StaffRepository;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET clients`, `GET|POST clients/<id>`, `POST clients/<id>/notes` (ADR-032), for the front desk.
 */
final class ClientCardController {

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
		$id = array(
			'id' => array(
				'type'     => 'int',
				'min'      => 1,
				'required' => true,
			),
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/clients',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'search' ),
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
		register_rest_route(
			App::REST_NAMESPACE,
			'/clients/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'card' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args( $id ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can' ),
					'args'                => Input::rest_args(
						$id + array(
							'allergies'       => array(
								'type' => 'textarea',
								'max'  => 1000,
							),
							'birthday'        => array(
								'type' => 'text',
								'max'  => 10,
							),
							'preferred_staff' => array(
								'type' => 'int',
								'min'  => 0,
							),
							'tags'            => array(
								'type'  => 'list',
								'max'   => 20,
								'items' => array(
									'type' => 'text',
									'max'  => 40,
								),
							),
						)
					),
				),
			)
		);
		register_rest_route(
			App::REST_NAMESPACE,
			'/clients/(?P<id>\d+)/notes',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'note' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => Input::rest_args(
					$id + array(
						'body'       => array(
							'type'     => 'textarea',
							'max'      => 2000,
							'required' => true,
						),
						'kind'       => array(
							'type' => 'key',
							'enum' => ClientNote::KINDS,
						),
						'visibility' => array(
							'type' => 'key',
							'enum' => array( ClientNote::STAFF, ClientNote::CLIENT ),
						),
					)
				),
			)
		);
	}

	/**
	 * Front desk only.
	 */
	public function can(): bool {
		return current_user_can( Role::CAP_FRONT_DESK );
	}

	/**
	 * `GET clients?search=`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function search( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'clients' => ( new ClientCard() )->search( (string) $request->get_param( 'search' ) ) ) );
	}

	/**
	 * The requested client, or 404.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function client( WP_REST_Request $request ): Client|WP_Error {
		$client = ( new ClientRepository() )->find( (int) $request->get_param( 'id' ) );
		return $client ?? new WP_Error( 'logicweft_salon_no_client', __( 'That client does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
	}

	/**
	 * `GET clients/<id>`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function card( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$client = self::client( $request );
		return $client instanceof WP_Error ? $client : new WP_REST_Response( ( new ClientCard() )->card( $client ) );
	}

	/**
	 * `POST clients/<id>`: birthday ("YYYY-MM-DD", "MM-DD" or "" to clear), allergies, preferred stylist (0 for
	 * none) and tags; absent fields are kept.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$client = self::client( $request );
		if ( $client instanceof WP_Error ) {
			return $client;
		}
		$changes = array();
		if ( null !== $request->get_param( 'allergies' ) ) {
			$changes['allergies'] = trim( (string) $request->get_param( 'allergies' ) );
		}
		if ( null !== $request->get_param( 'birthday' ) ) {
			$birthday = Client::birthday_from( (string) $request->get_param( 'birthday' ) );
			if ( null === $birthday ) {
				return new WP_Error( 'logicweft_salon_bad_birthday', __( 'Enter the birthday as a day and month, with the year if the client gives it.', 'logicweft-salon' ), array( 'status' => 422 ) );
			}
			$changes['birthday'] = $birthday;
		}
		if ( null !== $request->get_param( 'preferred_staff' ) ) {
			$staff_id = (int) $request->get_param( 'preferred_staff' );
			if ( $staff_id > 0 && null === ( new StaffRepository() )->find( $staff_id ) ) {
				return new WP_Error( 'logicweft_salon_no_staff', __( 'That stylist does not exist.', 'logicweft-salon' ), array( 'status' => 422 ) );
			}
			$changes['preferred_staff_id'] = $staff_id > 0 ? $staff_id : null;
		}
		$tags = $request->get_param( 'tags' );
		if ( is_array( $tags ) ) {
			$changes['tags'] = array_values( array_unique( array_filter( array_map( static fn ( $tag ): string => trim( (string) $tag ), $tags ), static fn ( string $tag ): bool => '' !== $tag ) ) );
		}
		$saved = ( new ClientRepository() )->save( $client->with( $changes ) );
		return new WP_REST_Response( ( new ClientCard() )->card( $saved ) );
	}

	/**
	 * `POST clients/<id>/notes`: a note or a free-text formula.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function note( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$client = self::client( $request );
		if ( $client instanceof WP_Error ) {
			return $client;
		}
		$body = trim( (string) $request->get_param( 'body' ) );
		if ( '' === $body ) {
			return new WP_Error( 'logicweft_salon_empty_note', __( 'Write the note first.', 'logicweft-salon' ), array( 'status' => 422 ) );
		}
		$kind       = (string) ( $request->get_param( 'kind' ) ?? 'note' );
		$visibility = 'formula' === $kind ? ClientNote::STAFF : (string) ( $request->get_param( 'visibility' ) ?? ClientNote::STAFF );
		( new ClientRepository() )->add_note( new ClientNote( 0, $client->id, $body, $kind, $visibility, null, get_current_user_id() ) );
		return new WP_REST_Response( ( new ClientCard() )->card( $client ) );
	}
}
