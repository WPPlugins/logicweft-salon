<?php
/**
 * The Today board's data.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Booking\Payment;
use LogicWeft\Salon\Clients\ClientFlags;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Order;
use WC_Product;

/**
 * A location's day as tiles and cards (ADR-016). Money leaves as decimal strings plus display text.
 */
final class TodayBoard {

	/**
	 * Constructor.
	 *
	 * @param AppointmentRepository $appointments Appointments.
	 * @param ClientRepository      $clients      Clients.
	 * @param StaffRepository       $staff        Staff.
	 * @param EventRepository       $events       Change feed.
	 */
	public function __construct(
		private readonly AppointmentRepository $appointments = new AppointmentRepository(),
		private readonly ClientRepository $clients = new ClientRepository(),
		private readonly StaffRepository $staff = new StaffRepository(),
		private readonly EventRepository $events = new EventRepository(),
	) {
	}

	/**
	 * The board for a location's current day.
	 *
	 * @param Location               $location Location.
	 * @param DateTimeImmutable|null $now      Now; the real time when null.
	 * @return array<string, mixed>
	 */
	public function day( Location $location, ?DateTimeImmutable $now = null ): array {
		$zone  = $location->zone( wp_timezone() );
		$now   = ( $now ?? new DateTimeImmutable( 'now' ) )->setTimezone( $zone );
		$start = $now->setTime( 0, 0 );
		$end   = $start->modify( '+1 day' );
		$seq   = $this->events->latest_seq( $location->id );
		$list  = $this->appointments->starting_between( $location->id, $start, $end );

		$sales = '0';
		$tiles = array(
			'appointments' => 0,
			'done'         => 0,
			'inChair'      => 0,
			'late'         => 0,
			'unpaid'       => 0,
			'online'       => $this->appointments->count_created( $location->id, Appointment::SOURCE_ONLINE, $start, $end ),
		);
		$cards = array();
		foreach ( $list as $appointment ) {
			$status = $appointment->status;
			if ( in_array( $status, TodayRules::GONE, true ) ) {
				continue;
			}
			++$tiles['appointments'];
			$order = wc_get_order( $appointment->order_id );
			$total = $order instanceof WC_Order ? (string) wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) : '0';
			if ( in_array( $status, TodayRules::DONE, true ) ) {
				++$tiles['done'];
			}
			if ( in_array( $status, array( M::PAID, M::CLOSED ), true ) ) {
				$sales = self::add( $sales, $total );
			}
			$late              = TodayRules::late_minutes( $status, $appointment->start_at, $now );
			$tiles['late']    += $late > 0 ? 1 : 0;
			$tiles['unpaid']  += M::FINISHED === $status ? 1 : 0;
			$tiles['inChair'] += M::IN_CHAIR === $status ? 1 : 0;
			$column            = TodayRules::column( $status );
			if ( null !== $column ) {
				$cards[] = $this->card( $appointment, $column, $late, $total, $now, $zone );
			}
		}
		$tiles['sales']        = $sales;
		$tiles['salesDisplay'] = self::price( $sales );

		return array(
			'date'      => $start->format( 'Y-m-d' ),
			'dateLabel' => wp_date( (string) get_option( 'date_format' ), $now->getTimestamp(), $zone ),
			'timeLabel' => wp_date( (string) get_option( 'time_format' ), $now->getTimestamp(), $zone ),
			'now'       => $now->format( DATE_ATOM ),
			'location'  => array(
				'id'   => $location->id,
				'name' => wp_specialchars_decode( $location->name, ENT_QUOTES ), // Stored escaped (get_bloginfo()); the app escapes on render.
			),
			'latestSeq' => $seq,
			'tiles'     => $tiles,
			'cards'     => $cards,
		);
	}

	/**
	 * One card.
	 *
	 * @param Appointment       $appointment Appointment.
	 * @param string            $column      Board column.
	 * @param int               $late        Minutes late.
	 * @param string            $total       Order total, decimal.
	 * @param DateTimeImmutable $now         Now.
	 * @param \DateTimeZone     $zone        Location zone.
	 * @return array<string, mixed>
	 */
	public function card( Appointment $appointment, string $column, int $late, string $total, DateTimeImmutable $now, \DateTimeZone $zone ): array {
		$client   = null === $appointment->client_id ? null : $this->clients->find( $appointment->client_id );
		$staff    = null === $appointment->staff_id ? null : $this->staff->find( $appointment->staff_id );
		$services = array();
		foreach ( $appointment->items as $item ) {
			$product = wc_get_product( $item->variation_id ?? $item->product_id );
			if ( $product instanceof WC_Product ) {
				$services[] = $product->get_name();
			}
		}
		$minutes = intdiv( $appointment->end_at->getTimestamp() - $appointment->start_at->getTimestamp(), 60 );
		return array(
			'id'        => $appointment->id,
			'orderId'   => $appointment->order_id,
			'status'    => $appointment->status,
			'column'    => $column,
			'source'    => $appointment->source,
			'start'     => $appointment->start_at->format( DATE_ATOM ),
			'time'      => wp_date( (string) get_option( 'time_format' ), $appointment->start_at->getTimestamp(), $zone ),
			'minutes'   => $minutes,
			'client'    => null === $client ? '' : $client->name,
			'services'  => $services,
			'staff'     => null === $staff ? '' : $staff->display_name,
			'allergy'   => null !== $client && $client->has_allergies(),
			'late'      => $late,
			'total'     => $total,
			'totalText' => self::price( $total ),
			'actions'   => TodayRules::actions( $appointment->status, $appointment->start_at, $now ),
			'money'     => Payment::summary( $appointment ),
			'extra'     => self::extra_actions( $appointment ),
			'flags'     => null === $client ? array() : ClientFlags::for_client( $client ),
		);
	}

	/**
	 * Actions an add-on puts on a card, sent by the app to the add-on's REST route.
	 *
	 * @param Appointment $appointment Appointment.
	 * @return array<int, array{id: string, label: string, path: string, confirm: string, reason: bool, tone: string}>
	 */
	public static function extra_actions( Appointment $appointment ): array {
		/**
		 * Filters the extra actions on an appointment's Today card. Each is `{id, label, path, confirm, reason,
		 * tone}`: `path` is a REST route relative to the REST root (`my-addon/v1/things/5/do`), which the app POSTs
		 * to with the `wp_rest` nonce and, when `reason` is true, a `reason` the user typed; `confirm` is a question
		 * asked first, or ''. The route checks its own capability.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array<string, mixed>> $actions     Actions.
		 * @param Appointment                      $appointment The appointment.
		 */
		return ExtensionData::actions( apply_filters( 'logicweft_salon/today/actions', array(), $appointment ) );
	}

	/**
	 * Sum of two decimal strings at the store's precision.
	 *
	 * @param string $a Decimal.
	 * @param string $b Decimal.
	 */
	private static function add( string $a, string $b ): string {
		$decimals = wc_get_price_decimals();
		$sum      = self::minor( $a, $decimals ) + self::minor( $b, $decimals );
		$whole    = intdiv( $sum, 10 ** $decimals );
		$part     = str_pad( (string) ( $sum % ( 10 ** $decimals ) ), $decimals, '0', STR_PAD_LEFT );
		return $decimals > 0 ? "{$whole}.{$part}" : (string) $whole;
	}

	/**
	 * A non-negative decimal string in minor units, without floats.
	 *
	 * @param string $amount   Decimal, e.g. "40.5".
	 * @param int    $decimals Store precision.
	 */
	private static function minor( string $amount, int $decimals ): int {
		$parts = explode( '.', $amount . '.' );
		$frac  = substr( str_pad( $parts[1], $decimals, '0' ), 0, $decimals );
		return (int) $parts[0] * ( 10 ** $decimals ) + (int) $frac;
	}

	/**
	 * Plain-text price for the app.
	 *
	 * @param string $amount Decimal.
	 */
	private static function price( string $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
