<?php
/**
 * My Account → Appointments (plan B7, ADR-031).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Account;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Booking\Booker;
use LogicWeft\Salon\Booking\ManageLink;
use LogicWeft\Salon\Booking\Manager;
use LogicWeft\Salon\Booking\Payment;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Settings\AccountSettings;
use Throwable;
use WC_Order;

/**
 * A WooCommerce My Account endpoint listing the customer's upcoming and past appointments. Reschedule and cancel
 * lead to B6's signed manage screen (same window, same status machine); rebook opens the booking widget prefilled.
 */
final class MyAccount {

	/**
	 * URL fragment the booking widget reads to prefill a rebooking.
	 */
	public const REBOOK_FRAGMENT = 'logicweft-salon-rebook';

	/**
	 * Option holding the endpoint slug rewrite rules were last flushed for.
	 */
	public const FLUSHED_OPTION = 'logicweft_salon_account_endpoint_flushed';

	/**
	 * Statuses still to come, while the start is ahead.
	 */
	private const UPCOMING = array( StatusMachine::REQUESTED, StatusMachine::CONFIRMED, StatusMachine::REMINDED, StatusMachine::ARRIVED, StatusMachine::IN_CHAIR );

	/**
	 * Statuses of a visit that took place (rebookable).
	 */
	private const VISITED = array( StatusMachine::FINISHED, StatusMachine::PAID, StatusMachine::CLOSED, StatusMachine::ARRIVED, StatusMachine::IN_CHAIR, StatusMachine::CONFIRMED, StatusMachine::REMINDED );

	/**
	 * Orders read per customer.
	 */
	private const LIMIT = 100;

	/**
	 * Hooks registration.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( self::class, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu' ) );
		add_action( 'init', array( self::class, 'endpoint_hooks' ), 5 );
		add_action( 'init', array( self::class, 'maybe_flush' ), 99 );
	}

	/**
	 * Adds the endpoint to WooCommerce's query vars (WooCommerce adds the rewrite endpoint on init).
	 *
	 * @param mixed $vars Query vars, key => slug.
	 * @return mixed
	 */
	public static function query_vars( mixed $vars ): mixed {
		if ( is_array( $vars ) ) {
			$vars[ AccountSettings::endpoint() ] = AccountSettings::endpoint();
		}
		return $vars;
	}

	/**
	 * Content and title hooks, named after the endpoint slug.
	 */
	public static function endpoint_hooks(): void {
		$slug = AccountSettings::endpoint();
		add_action( 'woocommerce_account_' . $slug . '_endpoint', array( self::class, 'render' ) );
		add_filter( 'woocommerce_endpoint_' . $slug . '_title', array( self::class, 'title' ) );
	}

	/**
	 * Flushes rewrite rules once per endpoint slug, so the tab works right after activation or a slug change.
	 */
	public static function maybe_flush(): void {
		if ( get_option( self::FLUSHED_OPTION ) !== AccountSettings::endpoint() ) {
			flush_rewrite_rules( false );
			update_option( self::FLUSHED_OPTION, AccountSettings::endpoint(), false );
		}
	}

	/**
	 * Adds "Appointments" after "Orders" (or before "Log out").
	 *
	 * @param mixed $items Menu items, endpoint => label.
	 * @return mixed
	 */
	public static function menu( mixed $items ): mixed {
		if ( ! is_array( $items ) ) {
			return $items;
		}
		$out   = array();
		$added = false;
		$entry = array( AccountSettings::endpoint() => __( 'Appointments', 'logicweft-salon' ) );
		foreach ( $items as $key => $label ) {
			if ( ! $added && 'customer-logout' === $key ) {
				$out  += $entry;
				$added = true;
			}
			$out[ $key ] = $label;
			if ( ! $added && 'orders' === $key ) {
				$out  += $entry;
				$added = true;
			}
		}
		return $added ? $out : $out + $entry;
	}

	/**
	 * The page title.
	 *
	 * @return string
	 */
	public static function title(): string {
		return __( 'Appointments', 'logicweft-salon' );
	}

	/**
	 * Prints the tab through an overridable template (theme: `logicweft_salon/myaccount/appointments.php`).
	 */
	public static function render(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		wc_get_template(
			'myaccount/appointments.php',
			self::visits( $user_id ) + array( 'rebook_enabled' => AccountSettings::rebook() ),
			'logicweft-salon/',
			plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'templates/'
		);
	}

	/**
	 * The customer's visits: orders placed on the account plus bookings made as a guest by the linked client.
	 *
	 * @param int      $user_id Customer (WordPress user) id.
	 * @param int|null $now     Current instant, for tests.
	 * @return array{upcoming: array<int, array<string, mixed>>, past: array<int, array<string, mixed>>, last: array<string, mixed>|null, book_url: string, timezone: \DateTimeZone}
	 */
	public static function visits( int $user_id, ?int $now = null ): array {
		$now          = $now ?? time();
		$appointments = new AppointmentRepository();
		$orders       = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => self::LIMIT,
				'orderby'     => 'date',
				'order'       => 'DESC',
				// created_via is not a wc_get_orders() argument; booking orders are filtered below.
			)
		);
		$ids = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof WC_Order ) {
				$ids[] = $order->get_id();
			}
		}
		$client = ( new ClientRepository() )->find_by_customer( $user_id );
		if ( null !== $client ) {
			$ids = array_merge( $ids, $appointments->order_ids_for_client( $client->id ) );
		}
		$upcoming = array();
		$past     = array();
		$manager  = new Manager();
		$booker   = new Booker();
		foreach ( array_unique( $ids ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || Booker::CREATED_VIA !== $order->get_created_via() || ! self::owns( $order, $user_id, $client?->id ) ) {
				continue;
			}
			$appointment = ManageLink::appointment( $order_id, $appointments );
			if ( null === $appointment ) {
				continue;
			}
			$row = self::row( $order, $appointment, $booker, $manager, $now );
			if ( $row['upcoming'] ) {
				$upcoming[] = $row;
			} else {
				$past[] = $row;
			}
		}
		usort( $upcoming, static fn( array $a, array $b ): int => $a['start'] <=> $b['start'] );
		usort( $past, static fn( array $a, array $b ): int => $b['start'] <=> $a['start'] );
		$last = null;
		foreach ( $past as $row ) {
			if ( '' !== $row['rebook_url'] ) {
				$last = $row;
				break;
			}
		}
		$latest = $upcoming[0]['order'] ?? $past[0]['order'] ?? null;
		return array(
			'upcoming' => $upcoming,
			'past'     => $past,
			'last'     => $last,
			'book_url' => self::booking_page( $latest ),
			'timezone' => LocationRepository::primary()->zone( wp_timezone() ),
		);
	}

	/**
	 * Whether the order is the customer's: placed on the account, or a guest order of the linked client.
	 *
	 * @param WC_Order $order     Order.
	 * @param int      $user_id   Customer id.
	 * @param int|null $client_id Linked client.
	 */
	private static function owns( WC_Order $order, int $user_id, ?int $client_id ): bool {
		$customer = $order->get_customer_id();
		if ( $customer > 0 ) {
			return $customer === $user_id;
		}
		return null !== $client_id;
	}

	/**
	 * One visit as the template shows it.
	 *
	 * @param WC_Order    $order       Order.
	 * @param Appointment $appointment Live appointment.
	 * @param Booker      $booker      Summary builder.
	 * @param Manager     $manager     Manage helper.
	 * @param int         $now         Current instant.
	 * @return array<string, mixed>
	 */
	private static function row( WC_Order $order, Appointment $appointment, Booker $booker, Manager $manager, int $now ): array {
		$summary  = $booker->summary( $appointment );
		$start    = $appointment->start_at->getTimestamp();
		$upcoming = in_array( $appointment->status, self::UPCOMING, true ) && $appointment->end_at->getTimestamp() > $now;
		$ics      = '';
		if ( $upcoming ) {
			try {
				$ics = 'data:text/calendar;charset=utf-8,' . rawurlencode( $manager->ics( $order, $appointment ) );
			} catch ( Throwable ) {
				$ics = '';
			}
		}
		$visited = ! $upcoming && in_array( $appointment->status, self::VISITED, true );
		return array(
			'order'       => $order,
			'number'      => (string) $order->get_order_number(),
			'start'       => $start,
			'minutes'     => (int) round( ( $appointment->end_at->getTimestamp() - $start ) / 60 ),
			'status'      => $appointment->status,
			'status_text' => self::status_text( $appointment->status ),
			'staff'       => (string) $summary['staff'],
			'services'    => array_values( array_filter( array_map( 'strval', (array) $summary['services'] ) ) ),
			'total'       => $order->get_total(),
			'currency'    => $order->get_currency(),
			'upcoming'    => $upcoming,
			'can_change'  => $upcoming && ManageLink::can_change( $appointment, $now ),
			'late_cancel' => $upcoming && $manager->late_cancel( $appointment, $now )['allowed'],
			'deadline'    => ManageLink::deadline( $appointment ),
			'money'       => Payment::summary( $appointment ),
			'manage_url'  => $upcoming ? ManageLink::url( $order ) : '',
			'ics'         => $ics,
			'rebook_url'  => $visited ? self::rebook_url( $order, $appointment ) : '',
			'flagged'     => ! in_array( $appointment->status, array( StatusMachine::FINISHED, StatusMachine::PAID, StatusMachine::CLOSED ), true ),
			// A guest order is not in My Account → Orders; WooCommerce refuses its view page.
			'order_url'   => $order->get_customer_id() > 0 ? $order->get_view_order_url() : '',
		);
	}

	/**
	 * The booking page with the basket and stylist to prefill: `#logicweft-salon-rebook=<staff>:<service>.<variant>.<addon,addon>;…`.
	 *
	 * @param WC_Order    $order       Order.
	 * @param Appointment $appointment Appointment.
	 */
	public static function rebook_url( WC_Order $order, Appointment $appointment ): string {
		$lines = array();
		foreach ( ManageLink::basket( $order, $appointment ) as $line ) {
			$lines[] = $line['service'] . '.' . $line['variant'] . '.' . implode( ',', $line['addons'] );
		}
		if ( array() === $lines ) {
			return '';
		}
		return self::booking_page( $order ) . '#' . self::REBOOK_FRAGMENT . '=' . (int) $appointment->staff_id . ':' . implode( ';', $lines );
	}

	/**
	 * The page the customer last booked on, else the shop.
	 *
	 * @param WC_Order|null $order Latest order.
	 */
	private static function booking_page( ?WC_Order $order ): string {
		$page = null === $order ? '' : (string) $order->get_meta( ManageLink::META_PAGE );
		$page = '' !== $page ? $page : wc_get_page_permalink( 'shop' );
		return (string) strtok( $page, '#' );
	}

	/**
	 * The status as the customer reads it.
	 *
	 * @param string $status Appointment status.
	 */
	private static function status_text( string $status ): string {
		return match ( $status ) {
			StatusMachine::REQUESTED => __( 'Awaiting confirmation', 'logicweft-salon' ),
			StatusMachine::CONFIRMED, StatusMachine::REMINDED => __( 'Confirmed', 'logicweft-salon' ),
			StatusMachine::ARRIVED, StatusMachine::IN_CHAIR => __( 'In progress', 'logicweft-salon' ),
			StatusMachine::FINISHED, StatusMachine::PAID, StatusMachine::CLOSED => __( 'Completed', 'logicweft-salon' ),
			StatusMachine::NO_SHOW => __( 'Missed', 'logicweft-salon' ),
			StatusMachine::CANCELLED => __( 'Cancelled', 'logicweft-salon' ),
			default => __( 'Rescheduled', 'logicweft-salon' ),
		};
	}
}
