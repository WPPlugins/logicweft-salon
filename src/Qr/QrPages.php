<?php
/**
 * The pages QR codes open.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Qr;

use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use LogicWeft\Salon\Booking\BookingApp;
use LogicWeft\Salon\Clients\Phone;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Operator\CalendarView;
use LogicWeft\Salon\Operator\QueueRepository;
use LogicWeft\Salon\Operator\QueueRules;
use LogicWeft\Salon\Operator\WalkInQueue;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Rest\RateLimit;
use LogicWeft\Salon\Settings\QrSettings;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;

/**
 * Serves `?logicweft_salon_qr=join` (join the walk-in queue, then see the wait) and `?logicweft_salon_qr=book` (the booking
 * flow) as standalone pages (ADR-037).
 */
final class QrPages {

	public const VAR    = 'logicweft_salon_qr';
	public const TICKET = 'logicweft_salon_ticket';
	public const JOIN   = 'join';
	public const BOOK   = 'book';
	public const NONCE  = 'logicweft_salon_qr_join';

	/**
	 * Hooks the query vars and the page.
	 */
	public static function register(): void {
		QrSettings::register();
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'template_redirect', array( self::class, 'serve' ) );
	}

	/**
	 * Registers the query vars, so WordPress parses them.
	 *
	 * @param string[] $vars Public query vars.
	 * @return string[]
	 */
	public static function query_vars( array $vars ): array {
		$vars[] = self::VAR;
		$vars[] = self::TICKET;
		return $vars;
	}

	/**
	 * A page's link.
	 *
	 * @param string $page `join` or `book`.
	 */
	public static function url( string $page ): string {
		return add_query_arg( self::VAR, $page, home_url( '/' ) );
	}

	/**
	 * The status link of a queue entry.
	 *
	 * @param int $entry Entry id.
	 */
	public static function ticket_url( int $entry ): string {
		return add_query_arg( self::TICKET, $entry . '.' . self::token( $entry ), self::url( self::JOIN ) );
	}

	/**
	 * The entry a ticket names, when its token matches.
	 *
	 * @param string $ticket `<id>.<token>`.
	 */
	public static function ticket_entry( string $ticket ): int {
		$parts = explode( '.', $ticket, 2 );
		$id    = (int) $parts[0];
		return $id > 0 && isset( $parts[1] ) && hash_equals( self::token( $id ), $parts[1] ) ? $id : 0;
	}

	/**
	 * A ticket's token.
	 *
	 * @param int $entry Entry id.
	 */
	private static function token( int $entry ): string {
		return substr( wp_hash( 'logicweft_salon_qr_ticket_' . $entry ), 0, 20 );
	}

	/**
	 * Serves a QR page and exits; leaves every other request alone.
	 */
	public static function serve(): void {
		$page = (string) get_query_var( self::VAR );
		if ( self::JOIN !== $page && self::BOOK !== $page ) {
			return;
		}
		$data = self::BOOK === $page ? self::book() : self::join();
		if ( isset( $data['redirect'] ) ) {
			wp_safe_redirect( $data['redirect'], 303 );
			exit;
		}
		nocache_headers();
		self::styles();
		$logicweft_salon_qr = $data;
		require plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'templates/qr-page.php';
		exit;
	}

	/**
	 * The book page's data.
	 *
	 * @return array<string, mixed>
	 */
	public static function book(): array {
		return array(
			'page'    => self::BOOK,
			'title'   => __( 'Book your next visit', 'logicweft-salon' ),
			'booking' => BookingApp::render(),
		);
	}

	/**
	 * The join page's data: the status of a ticket, the result of a post, or the form.
	 *
	 * @return array<string, mixed>
	 */
	public static function join(): array {
		$location = LocationRepository::primary();
		$data     = array(
			'page'  => self::JOIN,
			'title' => __( 'Join the queue', 'logicweft-salon' ),
		);
		$ticket   = self::ticket_entry( (string) get_query_var( self::TICKET ) );
		if ( $ticket > 0 ) {
			return $data + array(
				'status' => self::status( $location, $ticket ),
				'again'  => self::ticket_url( $ticket ),
			);
		}
		if ( ! QrSettings::join_open() ) {
			return $data + array( 'closed' => true );
		}
		$data += self::choices( $location );
		if ( isset( $_POST['_logicweft_salon_nonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_logicweft_salon_nonce'] ) ), self::NONCE ) ) {
				return $data + array( 'error' => __( 'This form has expired. Reload the page and try again.', 'logicweft-salon' ) );
			}
			$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			$fields  = array(
				'name'    => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'phone'   => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
				'service' => isset( $_POST['service'] ) ? absint( $_POST['service'] ) : 0,
				'staff'   => isset( $_POST['staff'] ) ? absint( $_POST['staff'] ) : 0,
			);
			$result  = self::submit( $location, $fields, RateLimit::client( $address ) );
			if ( is_int( $result ) ) {
				return array( 'redirect' => self::ticket_url( $result ) );
			}
			return $data + $result;
		}
		return $data;
	}

	/**
	 * Adds a walk-in from the posted form (after the nonce check).
	 *
	 * @param Location             $location Location.
	 * @param array<string, mixed> $post     Unslashed posted fields.
	 * @param string               $client   Rate limit key (IP address).
	 * @return int|array{error: string, values: array<string, mixed>} The entry id, or the error and what was typed.
	 */
	public static function submit( Location $location, array $post, string $client ): int|array {
		$input  = Input::fields(
			$post,
			array(
				'name'    => 'text',
				'phone'   => 'text',
				'service' => array(
					'type' => 'int',
					'min'  => 0,
				),
				'staff'   => array(
					'type' => 'int',
					'min'  => 0,
				),
			)
		);
		$values = is_array( $input->value ) ? $input->value : array();
		$fail   = static fn( string $error ): array => array(
			'error'  => $error,
			'values' => $values,
		);
		$name   = trim( (string) ( $values['name'] ?? '' ) );
		$phone  = trim( (string) ( $values['phone'] ?? '' ) );
		if ( '' === $name ) {
			return $fail( __( 'Enter your name.', 'logicweft-salon' ) );
		}
		if ( '' === Phone::normalize( $phone ) ) {
			return $fail( __( 'Enter a valid mobile number, so we can tell you when your chair is ready.', 'logicweft-salon' ) );
		}
		$service = wc_get_product( (int) ( $values['service'] ?? 0 ) );
		if ( ! $service instanceof ServiceProduct || ! in_array( $service->get_id(), array_column( self::choices( $location )['services'], 'id' ), true ) ) {
			return $fail( __( 'Choose a service.', 'logicweft-salon' ) );
		}
		$preferred = null;
		$staff_id  = (int) ( $values['staff'] ?? 0 );
		if ( $staff_id > 0 ) {
			$preferred = ( new StaffRepository() )->find( $staff_id );
			if ( null === $preferred || StaffProfile::ACTIVE !== $preferred->status || $preferred->location_id !== $location->id ) {
				return $fail( __( 'That stylist is not available. Choose another or anyone.', 'logicweft-salon' ) );
			}
			if ( ! in_array( $service->get_id(), array_column( ( new CalendarView() )->services( $preferred ), 'id' ), true ) ) {
				return $fail( __( 'That stylist does not offer this service. Choose another or anyone.', 'logicweft-salon' ) );
			}
		}
		$hit = ( new RateLimit( 'join', QrSettings::rate_limit() ) )->hit( $client );
		if ( true !== $hit ) {
			return $fail( $hit->get_error_message() );
		}
		$id = ( new WalkInQueue() )->add( $location, $name, $phone, $service, $preferred );
		return $id > 0 ? $id : $fail( __( 'You could not be added. Try again or ask at reception.', 'logicweft-salon' ) );
	}

	/**
	 * Services and stylists offered at the location.
	 *
	 * @param Location $location Location.
	 * @return array{services: array<array{id: int, name: string}>, staff: array<array{id: int, name: string}>}
	 */
	public static function choices( Location $location ): array {
		$calendar = new CalendarView();
		$services = array();
		$staff    = array();
		foreach ( $calendar->stylists( $location ) as $stylist ) {
			$staff[] = array(
				'id'   => $stylist->id,
				'name' => $stylist->display_name,
			);
			foreach ( $calendar->services( $stylist ) as $service ) {
				$services[ $service['id'] ] = array(
					'id'   => $service['id'],
					'name' => $service['name'],
				);
			}
		}
		return array(
			'services' => array_values( $services ),
			'staff'    => $staff,
		);
	}

	/**
	 * A walk-in's place: `waiting` (position, wait, at), `ready`, `seated` or `gone`.
	 *
	 * @param Location $location Location.
	 * @param int      $id       Entry id.
	 * @return array<string, mixed>
	 */
	public static function status( Location $location, int $id ): array {
		$entry = ( new QueueRepository() )->find( $id );
		if ( null === $entry || $entry['location_id'] !== $location->id ) {
			return array( 'state' => 'gone' );
		}
		if ( QueueRules::WAITING === $entry['status'] || QueueRules::CALLED === $entry['status'] ) {
			foreach ( ( new WalkInQueue() )->view( $location )['entries'] as $row ) {
				if ( $row['id'] !== $id ) {
					continue;
				}
				if ( QueueRules::WAITING !== $row['status'] ) {
					return array(
						'state' => 'ready',
						'staff' => $row['staff'],
					);
				}
				return array(
					'state'    => 'waiting',
					'position' => $row['position'],
					'wait'     => $row['wait'],
					'at'       => $row['at'],
				);
			}
		}
		return array( 'state' => QueueRules::SEATED === $entry['status'] ? 'seated' : 'gone' );
	}

	/**
	 * Enqueues the shared UI styles and the page's own layout.
	 */
	private static function styles(): void {
		$base = plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'apps/ui/';
		wp_enqueue_style( 'logicweft-salon-ui-tokens', $base . 'tokens.css', array(), LOGICWEFT_SALON_VERSION );
		wp_enqueue_style( 'logicweft-salon-ui-theme', $base . 'theme.css', array( 'logicweft-salon-ui-tokens' ), LOGICWEFT_SALON_VERSION );
		wp_enqueue_style( 'logicweft-salon-ui-components', $base . 'components.css', array( 'logicweft-salon-ui-theme' ), LOGICWEFT_SALON_VERSION );
		wp_register_style( 'logicweft-salon-qr', false, array( 'logicweft-salon-ui-components' ), LOGICWEFT_SALON_VERSION );
		wp_enqueue_style( 'logicweft-salon-qr' );
		wp_add_inline_style(
			'logicweft-salon-qr',
			'body.lws-qr-page{margin:0;background:var(--lws-surface)}'
			. '.lws-qr{max-width:30rem;margin:0 auto;padding:var(--lws-space-6) var(--lws-space-4);min-height:100vh}'
			. '.lws-qr__site{color:var(--lws-ink-muted);margin:0 0 var(--lws-space-2)}'
			. '.lws-qr__title{margin:0 0 var(--lws-space-5);font-family:var(--lws-font-display);font-size:1.75rem}'
			. '.lws-qr form{display:grid;gap:var(--lws-space-4)}'
			. '.lws-qr .lws-input{width:100%;min-height:var(--lws-touch)}'
			. '.lws-qr .lws-btn{min-height:var(--lws-touch);width:100%}'
			. '.lws-qr__error{background:var(--lws-danger-soft);color:var(--lws-danger);padding:var(--lws-space-3);border-radius:var(--lws-radius-md);margin:0 0 var(--lws-space-4)}'
			. '.lws-qr__big{font-family:var(--lws-font-display);font-size:3rem;margin:0}'
			. '.lws-qr__status p{margin:0 0 var(--lws-space-3)}'
		);
	}
}
