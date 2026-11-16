<?php
/**
 * Stylist My day data and actions.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\Clients\ClientNote;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Settings\MyDaySettings;
use LogicWeft\Salon\Staff\StaffProfile;
use WC_Order;
use WC_Product;

/**
 * One stylist's day (ADR-029): the current client card, up next, Start/Finish and retail on the ticket.
 */
final class MyDay {

	public const META_STARTED = '_logicweft_salon_started_at';

	/**
	 * Constructor.
	 *
	 * @param AppointmentRepository $appointments Appointments.
	 * @param ClientRepository      $clients      Clients.
	 * @param EventRepository       $events       Change feed.
	 */
	public function __construct(
		private readonly AppointmentRepository $appointments = new AppointmentRepository(),
		private readonly ClientRepository $clients = new ClientRepository(),
		private readonly EventRepository $events = new EventRepository(),
	) {
	}

	/**
	 * The stylist's day.
	 *
	 * @param StaffProfile           $staff Stylist.
	 * @param DateTimeImmutable|null $now   Now; the real time when null.
	 * @return array<string, mixed>
	 */
	public function day( StaffProfile $staff, ?DateTimeImmutable $now = null ): array {
		$location = LocationRepository::find( $staff->location_id ) ?? LocationRepository::primary();
		$zone     = $location->zone( wp_timezone() );
		$now      = ( $now ?? new DateTimeImmutable( 'now' ) )->setTimezone( $zone );
		$start    = $now->setTime( 0, 0 );
		$list     = array_values(
			array_filter(
				$this->appointments->for_staff_between( $staff->id, $start, $start->modify( '+1 day' ) ),
				static fn ( Appointment $a ): bool => ! in_array( $a->status, MyDayRules::GONE, true ) && $a->start_at >= $start
			)
		);
		$done     = count( array_filter( $list, static fn ( Appointment $a ): bool => in_array( $a->status, MyDayRules::DONE, true ) ) );
		$current  = MyDayRules::current( array_map( static fn ( Appointment $a ): string => $a->status, $list ) );
		$next     = array();
		foreach ( $list as $i => $appointment ) {
			if ( $i !== $current && ! in_array( $appointment->status, MyDayRules::DONE, true ) ) {
				$next[] = $this->row( $appointment, $zone, $staff->id );
			}
		}
		return array(
			'date'      => $start->format( 'Y-m-d' ),
			'dateLabel' => wp_date( (string) get_option( 'date_format' ), $now->getTimestamp(), $zone ),
			'now'       => $now->format( DATE_ATOM ),
			'location'  => $location->id,
			'latestSeq' => $this->events->latest_seq( $location->id ),
			'staff'     => array(
				'id'   => $staff->id,
				'name' => $staff->display_name,
			),
			'total'     => count( $list ),
			'done'      => $done,
			'current'   => null === $current ? null : $this->card( $list[ $current ], $zone, $staff->id ),
			'next'      => $next,
		);
	}

	/**
	 * The current client's card.
	 *
	 * @param Appointment   $appointment Appointment.
	 * @param \DateTimeZone $zone        Location zone.
	 * @param int           $reader      The stylist reading My day, left out of "with" (0 for none).
	 * @return array<string, mixed>
	 */
	public function card( Appointment $appointment, \DateTimeZone $zone, int $reader = 0 ): array {
		$row    = $this->row( $appointment, $zone, $reader );
		$client = null === $appointment->client_id ? null : $this->clients->find( $appointment->client_id );
		$order  = wc_get_order( $appointment->order_id );
		$notes  = array();
		if ( null !== $client && MyDaySettings::notes_shown() > 0 ) {
			foreach ( array_slice( $this->clients->notes( $client->id, ClientNote::STAFF ), 0, MyDaySettings::notes_shown() ) as $note ) {
				$notes[] = array(
					'id'   => $note->id,
					'kind' => $note->kind,
					'body' => $note->body,
					'date' => '' === $note->created_at ? '' : wp_date( (string) get_option( 'date_format' ), (int) strtotime( $note->created_at . ' UTC' ), $zone ),
				);
			}
		}
		$started = $order instanceof WC_Order ? (int) $order->get_meta( self::META_STARTED ) : 0;
		$retail  = array();
		if ( $order instanceof WC_Order ) {
			foreach ( $order->get_items() as $item ) {
				$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
				if ( $item instanceof \WC_Order_Item_Product && $product instanceof WC_Product && ! in_array( $product->get_type(), array( ProductTypes::SERVICE, ProductTypes::ADDON ), true ) ) {
					$retail[] = array(
						'name'     => $item->get_name(),
						'quantity' => $item->get_quantity(),
						'total'    => (string) wc_format_decimal( $item->get_total(), wc_get_price_decimals() ),
					);
				}
			}
		}
		$banner = null !== $client && MyDaySettings::allergy_banner() && $client->has_allergies();
		return $row + array(
			'end'       => wp_date( (string) get_option( 'time_format' ), $appointment->end_at->getTimestamp(), $zone ),
			'startedAt' => $started > 0 ? gmdate( DATE_ATOM, $started ) : null,
			'allergies' => $banner ? $client->allergies : '',
			'notes'     => $notes,
			'retail'    => $retail,
			'canRetail' => in_array( $appointment->status, MyDayRules::RETAIL, true ),
		);
	}

	/**
	 * One appointment as a list row.
	 *
	 * @param Appointment   $appointment Appointment.
	 * @param \DateTimeZone $zone        Location zone.
	 * @param int           $reader      The stylist reading My day, left out of "with" (0 for none).
	 * @return array<string, mixed>
	 */
	private function row( Appointment $appointment, \DateTimeZone $zone, int $reader = 0 ): array {
		$labels   = new TeamLabels();
		$client   = null === $appointment->client_id ? null : $this->clients->find( $appointment->client_id );
		$services = array();
		foreach ( $appointment->items as $item ) {
			$product = wc_get_product( $item->variation_id ?? $item->product_id );
			if ( $product instanceof WC_Product ) {
				$services[] = $product->get_name();
			}
		}
		return array(
			'id'       => $appointment->id,
			'status'   => $appointment->status,
			'source'   => $appointment->source,
			'start'    => $appointment->start_at->format( DATE_ATOM ),
			'time'     => wp_date( (string) get_option( 'time_format' ), $appointment->start_at->getTimestamp(), $zone ),
			'minutes'  => intdiv( $appointment->end_at->getTimestamp() - $appointment->start_at->getTimestamp(), 60 ),
			'client'   => null === $client ? '' : $client->name,
			'clientId' => null === $client ? null : $client->id,
			'services' => $services,
			// A team service: who else works on it; a room or device service: where (ADR-069).
			'with'     => TeamLabels::join( $labels->names( $appointment, $reader ) ),
			'room'     => $labels->room( $appointment ),
			'action'   => MyDayRules::action( $appointment->status ),
		);
	}

	/**
	 * Start: through Arrived when needed, to In chair; records when.
	 *
	 * @param Appointment $appointment Appointment.
	 * @param int         $now         Unix time.
	 * @return Appointment The appointment in the chair.
	 */
	public function start( Appointment $appointment, int $now ): Appointment {
		foreach ( MyDayRules::start_path( $appointment->status ) as $to ) {
			$appointment = $this->appointments->transition( $appointment, $to );
		}
		$order = wc_get_order( $appointment->order_id );
		if ( $order instanceof WC_Order && M::IN_CHAIR === $appointment->status ) {
			$order->update_meta_data( self::META_STARTED, (string) $now );
			$order->save();
		}
		return $appointment;
	}

	/**
	 * Retail products a stylist may add, matching a search.
	 *
	 * @param string $search Name or SKU.
	 * @return array<int, array<string, mixed>>
	 */
	public static function products( string $search ): array {
		$args = array(
			'status'       => 'publish',
			'type'         => array( 'simple', 'variation' ),
			'stock_status' => 'instock',
			'limit'        => 20,
			'orderby'      => 'title',
			'order'        => 'ASC',
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		$found = array();
		foreach ( wc_get_products( $args ) as $product ) {
			if ( $product instanceof WC_Product && self::sellable( $product ) ) {
				$price   = (string) wc_format_decimal( $product->get_price(), wc_get_price_decimals() );
				$found[] = array(
					'id'        => $product->get_id(),
					'name'      => wp_specialchars_decode( $product->get_name(), ENT_QUOTES ),
					'sku'       => $product->get_sku(),
					'price'     => $price,
					'priceText' => html_entity_decode( wp_strip_all_tags( wc_price( (float) $price ) ), ENT_QUOTES, 'UTF-8' ),
				);
			}
		}
		return $found;
	}

	/**
	 * Whether a product is retail a stylist may add.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function sellable( WC_Product $product ): bool {
		$parent = $product->get_parent_id() > 0 ? wc_get_product( $product->get_parent_id() ) : $product;
		return in_array( $product->get_type(), array( 'simple', 'variation' ), true )
			&& $parent instanceof WC_Product
			&& ! in_array( $parent->get_type(), array( ProductTypes::SERVICE, ProductTypes::ADDON ), true )
			&& 'publish' === $parent->get_status()
			&& $product->is_purchasable()
			&& $product->is_in_stock();
	}

	/**
	 * Adds retail to the appointment's order.
	 *
	 * @param Appointment $appointment Appointment.
	 * @param WC_Product  $product     Retail product.
	 * @param int         $quantity    Quantity.
	 * @param string      $by          Stylist name for the order note.
	 * @throws \RuntimeException When the appointment has no order.
	 * @throws \LogicWeft\Salon\Appointments\DayLocked When the appointment's day is closed.
	 */
	public function add_retail( Appointment $appointment, WC_Product $product, int $quantity, string $by ): void {
		\LogicWeft\Salon\DayClose\DayLock::assert_open( $appointment->location_id, $appointment->start_at );
		$order = wc_get_order( $appointment->order_id );
		if ( ! $order instanceof WC_Order ) {
			$error = new \RuntimeException( 'The appointment has no order.' );
			throw $error;
		}
		$item = $order->get_item( (int) $order->add_product( $product, $quantity ), false );
		if ( $item instanceof \WC_Order_Item_Product ) {
			// Editable at the counter, like a line added there.
			$item->update_meta_data( CounterLines::LINE_META, (string) get_current_user_id() );
			OrderTotals::tax_line( $order, $item );
			CounterStock::sync( $order, $item, $quantity );
			$item->save();
		}
		// Not calculate_totals(): it would undo an add-on's deposit or credit on the order (OrderTotals).
		OrderTotals::retotal( $order );
		/* translators: 1: quantity, 2: product name, 3: stylist name. */
		$order->add_order_note( sprintf( __( '%1$d × %2$s added by %3$s.', 'logicweft-salon' ), $quantity, $product->get_name(), $by ) );
		$order->save();
	}
}
