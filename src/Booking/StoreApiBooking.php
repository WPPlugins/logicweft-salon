<?php
/**
 * Booking through the WooCommerce Store API (plan B4, ADR-022).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use DateTimeImmutable;
use Exception;
use LogicWeft\Salon\I18n\BookingLocale;
use LogicWeft\Salon\Rest\RateLimit;
use LogicWeft\Salon\Rest\SlotsController;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\Role;
use Throwable;
use WC_Order;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * `POST wc/store/v1/cart/extensions` with namespace `logicweft-salon` books the widget's basket. The Store API checks its
 * nonce (`wc_store_api`); the callback sanitizes every leaf of `data` by schema and answers with the cart, whose
 * `extensions['logicweft-salon'].booking` holds the new appointment.
 */
final class StoreApiBooking {

	public const NAMESPACE = 'logicweft-salon';

	/**
	 * The appointment booked in this request, for the cart response.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $booked = null;

	/**
	 * Hooks registration once the Store API is loaded.
	 */
	public static function register(): void {
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_data();
			return;
		}
		add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_data' ) );
	}

	/**
	 * Registers the update callback and the cart data.
	 */
	public static function register_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NAMESPACE,
				'callback'  => array( self::class, 'update' ),
			)
		);
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE,
				'data_callback'   => array( self::class, 'data' ),
				'schema_callback' => array( self::class, 'schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * The request's fields.
	 *
	 * @return array<string, mixed>
	 */
	public static function fields(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'basket'  => array(
					'type'     => 'list',
					'required' => true,
					'max'      => SlotsController::MAX_LINES,
					'items'    => array(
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
				'staff'   => array(
					'type' => 'int',
					'min'  => 0,
				),
				'start'   => array(
					'type'     => 'text',
					'max'      => 40,
					'required' => true,
				),
				'name'    => array(
					'type'     => 'text',
					'max'      => 100,
					'required' => true,
				),
				'phone'   => array(
					'type'     => 'text',
					'max'      => 30,
					'required' => true,
				),
				'email'   => 'email',
				'notes'   => array(
					'type' => 'textarea',
					'max'  => 500,
				),
				'policy'  => array(
					'type'     => 'bool',
					'required' => true,
				),
				'payment' => array(
					'type' => 'key',
					'max'  => 32,
				),
				'page'    => 'url',
				'locale'  => array(
					'type' => 'text',
					'max'  => 20,
				),
				// An add-on's options, by the schema it declares (ADR-070).
				'options' => BookingOptions::field(),
			),
		);
	}

	/**
	 * Books from the extension data.
	 *
	 * @param mixed $data Raw `data` of the request.
	 * @throws RouteException When the booking is refused or cannot be saved.
	 */
	public static function update( mixed $data ): void {
		$limit   = new RateLimit( 'book', (int) Settings::get( Settings::BOOKING_MENU_RATE_LIMIT ) );
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$hit     = $limit->hit( RateLimit::client( $address ) );
		if ( true !== $hit ) {
			$error = new RouteException( 'logicweft_salon_rate_limited', $hit->get_error_message(), 429 );
			throw $error;
		}

		$input = Input::sanitize( $data, self::fields() );
		$value = is_array( $input->value ) ? $input->value : array();
		if ( ! $input->ok() ) {
			$field = (string) strtok( (string) array_key_first( $input->errors ), '.' );
			$error = new RouteException( 'logicweft_salon_invalid_' . sanitize_key( $field ), self::invalid( $field ), 400 );
			throw $error;
		}
		// Answers and later emails in the language the client booked in (ADR-046).
		$locale   = BookingLocale::installed( (string) ( $value['locale'] ?? '' ) );
		$switched = BookingLocale::switch_to( $locale );
		try {
			self::book( $value, $locale );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Books sanitized extension data.
	 *
	 * @param array<string, mixed> $value  Sanitized data.
	 * @param string               $locale Installed booking locale, or ''.
	 * @throws RouteException When the booking is refused or cannot be saved.
	 */
	private static function book( array $value, string $locale ): void {
		if ( true !== $value['policy'] ) {
			$error = new RouteException( 'logicweft_salon_policy_required', __( 'Accept the booking policy to continue.', 'logicweft-salon' ), 400 );
			throw $error;
		}
		$start = self::instant( (string) $value['start'] );
		if ( null === $start ) {
			$error = new RouteException( 'logicweft_salon_invalid_start', self::invalid( 'start' ), 400 );
			throw $error;
		}
		$basket = array();
		foreach ( (array) $value['basket'] as $line ) {
			$basket[] = array(
				'service' => (int) $line['service'],
				'variant' => (int) ( $line['variant'] ?? 0 ),
				'addons'  => array_values( array_map( 'intval', (array) ( $line['addons'] ?? array() ) ) ),
			);
		}

		$booker = new Booker();
		try {
			$appointment = $booker->book(
				$basket,
				(int) ( $value['staff'] ?? 0 ),
				$start,
				array(
					'name'  => (string) $value['name'],
					'phone' => (string) $value['phone'],
					'email' => (string) ( $value['email'] ?? '' ),
					'notes' => (string) ( $value['notes'] ?? '' ),
				),
				self::account( (string) ( $value['email'] ?? '' ) ),
				null,
				is_array( $value['options'] ?? null ) ? $value['options'] : array()
			);
		} catch ( BookingRefused $e ) {
			$error = new RouteException( $e->error_code, $e->getMessage(), $e->status );
			throw $error;
		} catch ( RouteException $e ) {
			throw $e;
		} catch ( Throwable ) {
			$error = new RouteException( 'logicweft_salon_not_saved', __( 'Your booking could not be saved. Try again.', 'logicweft-salon' ), 500 );
			throw $error;
		}
		$order  = wc_get_order( $appointment->order_id );
		$method = Payment::SALON;
		$pay    = '';
		$view   = $booker->summary( $appointment );
		if ( $order instanceof WC_Order ) {
			// The manage link returns to the page the client booked on, when it is on this site (ADR-028).
			$page = wp_validate_redirect( (string) ( $value['page'] ?? '' ), '' );
			if ( '' !== $page ) {
				$order->update_meta_data( ManageLink::META_PAGE, esc_url_raw( (string) strtok( $page, '#' ) ) );
			}
			$order->update_meta_data( ManageLink::META_BASKET, (string) wp_json_encode( $basket ) );
			BookingLocale::store( $order, $locale );
			$quote  = Payment::quote( $basket, (int) ( $value['staff'] ?? 0 ), $start, (int) $appointment->client_id, (string) $order->get_total(), is_array( $value['options'] ?? null ) ? $value['options'] : array() );
			$method = Payment::resolve( (string) ( $value['payment'] ?? '' ), (string) $order->get_total(), $quote );
			$pay    = Payment::apply( $order, $method, $appointment );
			$view   = ( new Manager() )->view( $order, $appointment );
		}
		self::$booked = $view + array(
			'payment' => $method,
			'payUrl'  => esc_url_raw( $pay ),
		);
	}

	/**
	 * The account a booking is linked to: the signed-in user's, only when they are not staff and the booking's email
	 * is their account's. Staff who book for a client, or anyone who books for someone else, link nothing: a linked
	 * account sees the client's appointments in My Account, and an add-on may trust it (ADR-060 as amended, P3.1c).
	 *
	 * @param string $email The booking's email.
	 */
	public static function account( string $email ): int {
		$user = wp_get_current_user();
		if ( 0 === $user->ID || user_can( $user, Role::CAP_OPERATOR ) || '' === trim( $email ) || 0 !== strcasecmp( trim( (string) $user->user_email ), trim( $email ) ) ) {
			return 0;
		}
		return (int) $user->ID;
	}

	/**
	 * The client's message for a field that failed sanitizing.
	 *
	 * @param string $field Field name.
	 */
	private static function invalid( string $field ): string {
		return match ( $field ) {
			'name'   => __( 'Enter your name.', 'logicweft-salon' ),
			'phone'  => __( 'Enter a valid phone number.', 'logicweft-salon' ),
			'email'  => __( 'Enter a valid email address or leave it empty.', 'logicweft-salon' ),
			'notes'  => __( 'Notes can be up to 500 characters.', 'logicweft-salon' ),
			'policy' => __( 'Accept the booking policy to continue.', 'logicweft-salon' ),
			'start'  => __( 'Choose a time first.', 'logicweft-salon' ),
			default  => __( 'Choose a service first.', 'logicweft-salon' ),
		};
	}

	/**
	 * An ISO 8601 instant as UTC seconds, or null.
	 *
	 * @param string $value Date-time with offset.
	 */
	public static function instant( string $value ): ?int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			return null;
		}
		try {
			return ( new DateTimeImmutable( $value ) )->getTimestamp();
		} catch ( Exception ) {
			return null;
		}
	}

	/**
	 * Cart data: the appointment booked in this request, else null.
	 *
	 * @return array{booking: array<string, mixed>|null}
	 */
	public static function data(): array {
		return array( 'booking' => self::$booked );
	}

	/**
	 * Cart data schema.
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		return array(
			'booking' => array(
				'description' => __( 'The appointment booked by this request, or null.', 'logicweft-salon' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}
}
