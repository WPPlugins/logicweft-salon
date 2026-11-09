<?php
/**
 * The Operator calendar's data, moves and front-desk bookings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Booking\Payment;
use LogicWeft\Salon\Booking\SlotFinder;
use LogicWeft\Salon\Appointments\AppointmentItem;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Resources\ResourceRow;
use LogicWeft\Salon\Resources\ResourceRepository;
use LogicWeft\Salon\Scheduling\Interval;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use LogicWeft\Salon\Storage\MysqlScheduleRepository;
use WC_Product;

/**
 * Days by stylist as location-local minutes, and the two writes the calendar makes (ADR-020).
 */
final class CalendarView {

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
	 * The location's active stylists, in their sort order.
	 *
	 * @param Location $location Location.
	 * @return StaffProfile[]
	 */
	public function stylists( Location $location ): array {
		return array_values( array_filter( $this->staff->all( true ), static fn( StaffProfile $s ): bool => $s->location_id === $location->id ) );
	}

	/**
	 * `$days` days from `$date` by stylist.
	 *
	 * @param Location               $location Location.
	 * @param string                 $date     First date, "Y-m-d" in location time.
	 * @param int                    $days     1 or 7.
	 * @param DateTimeImmutable|null $now      Now; the real time when null.
	 * @return array<string, mixed>
	 */
	public function range( Location $location, string $date, int $days, ?DateTimeImmutable $now = null ): array {
		$zone     = $location->zone( wp_timezone() );
		$now      = ( $now ?? new DateTimeImmutable( 'now' ) )->setTimezone( $zone );
		$first    = new DateTimeImmutable( $date . ' 00:00:00', $zone );
		$end      = $first->modify( sprintf( '+%d days', $days ) );
		$stylists = $this->stylists( $location );
		$dates    = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$day     = $first->modify( "+{$i} days" );
			$dates[] = array(
				'date'  => $day->format( 'Y-m-d' ),
				'label' => wp_date( 'D j M', $day->getTimestamp(), $zone ),
				'title' => wp_date( 'l j F', $day->getTimestamp(), $zone ),
			);
		}

		$work  = array();
		$staff = array();
		foreach ( $stylists as $stylist ) {
			$per = array();
			foreach ( $dates as $d ) {
				$midnight          = ( new DateTimeImmutable( $d['date'] . ' 00:00:00', $zone ) )->getTimestamp();
				$next              = ( new DateTimeImmutable( $d['date'] . ' 00:00:00', $zone ) )->modify( '+1 day' )->getTimestamp();
				$sd                = $this->staff->staff_day( $stylist, $d['date'], $zone );
				$per[ $d['date'] ] = array(
					'work'    => CalendarRules::minutes( $sd->working_hours, $midnight, $next ),
					'breaks'  => CalendarRules::minutes( $sd->breaks, $midnight, $next ),
					'leave'   => CalendarRules::minutes( $sd->leave, $midnight, $next ),
					'blocked' => CalendarRules::minutes( $sd->blocked, $midnight, $next ),
				);
				array_push( $work, ...$per[ $d['date'] ]['work'] );
			}
			$staff[] = array(
				'id'       => $stylist->id,
				'name'     => wp_specialchars_decode( $stylist->display_name, ENT_QUOTES ),
				'initials' => self::initials( $stylist->display_name ),
				'days'     => $per,
				'services' => $this->services( $stylist ),
			);
		}

		$list = array();
		foreach ( $this->appointments->starting_between( $location->id, $first, $end ) as $appointment ) {
			if ( CalendarRules::shown( $appointment->status ) ) {
				$list[] = $this->block( $appointment, $zone );
			}
		}
		[ $open, $close ] = CalendarRules::range( $work );
		/**
		 * Filters the calendar's extra blocks: time an add-on holds that is not an appointment, such as a class
		 * session, drawn read-only in its stylists' and room's columns. Each block is `{id, date, start, end,
		 * staffIds, resourceId, title, meta, tone}`: `id` a short key, `date` "Y-m-d", `start` and `end` minutes
		 * after the date's midnight, `tone` one of info, success, warning or danger.
		 *
		 * @since 1.5.0
		 *
		 * @param array  $blocks   Extra blocks, empty in Free.
		 * @param int    $location Location.
		 * @param string $from     First date, "Y-m-d".
		 * @param int    $days     Number of dates.
		 */
		$extra = ExtensionData::calendar_blocks( apply_filters( 'logicweft_salon/calendar/blocks', array(), $location->id, $first->format( 'Y-m-d' ), $days ), array_column( $dates, 'date' ) );

		return array(
			'date'         => $first->format( 'Y-m-d' ),
			'days'         => $days,
			'today'        => $now->format( 'Y-m-d' ),
			'nowMinute'    => (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' ),
			'prev'         => $first->modify( sprintf( '-%d days', $days ) )->format( 'Y-m-d' ),
			'next'         => $end->format( 'Y-m-d' ),
			'dates'        => $dates,
			'open'         => $open,
			'close'        => $close,
			'location'     => array(
				'id'   => $location->id,
				'name' => wp_specialchars_decode( $location->name, ENT_QUOTES ),
			),
			'latestSeq'    => $this->events->latest_seq( $location->id ),
			'staff'        => $staff,
			// Rooms and devices for the Rooms view; empty when the location has none, so the view is not offered (ADR-069).
			'resources'    => array_map(
				static fn( ResourceRow $row ): array => array(
					'id'   => $row->id,
					'name' => wp_specialchars_decode( $row->name, ENT_QUOTES ),
					'type' => $row->type,
				),
				( new ResourceRepository() )->for_location( $location->id, true )
			),
			'appointments' => $list,
			'extraBlocks'  => $extra,
		);
	}

	/**
	 * One appointment as a calendar block.
	 *
	 * @param Appointment  $appointment Appointment.
	 * @param DateTimeZone $zone        Location zone.
	 * @return array<string, mixed>
	 */
	public function block( Appointment $appointment, DateTimeZone $zone ): array {
		$start    = $appointment->start_at->setTimezone( $zone );
		$midnight = $start->setTime( 0, 0 )->getTimestamp();
		$client   = null === $appointment->client_id ? null : $this->clients->find( $appointment->client_id );
		$services = array();
		foreach ( $appointment->items as $item ) {
			$product = wc_get_product( $item->variation_id ?? $item->product_id );
			if ( $product instanceof WC_Product ) {
				$services[] = $product->get_name();
			}
		}
		$labels = new TeamLabels( $this->staff );
		return array(
			'id'         => $appointment->id,
			'staffId'    => $appointment->staff_id,
			// Every stylist on a team service, lead first, and the room or device it holds (ADR-069).
			'staffIds'   => $appointment->team(),
			'resourceId' => $appointment->room(),
			'room'       => $labels->room( $appointment ),
			'team'       => $labels->names( $appointment ),
			'status'     => $appointment->status,
			'source'     => $appointment->source,
			'date'       => $start->format( 'Y-m-d' ),
			'start'      => intdiv( $appointment->start_at->getTimestamp() - $midnight, 60 ),
			'end'        => intdiv( $appointment->end_at->getTimestamp() - $midnight, 60 ),
			'time'       => wp_date( (string) get_option( 'time_format' ), $appointment->start_at->getTimestamp(), $zone ),
			'client'     => null === $client ? '' : $client->name,
			'services'   => $services,
			'movable'    => CalendarRules::movable( $appointment->status ),
			// Only when an add-on describes payments: the calendar loads no orders otherwise.
			'money'      => has_filter( 'logicweft_salon/payment/summary' ) ? Payment::summary( $appointment ) : null,
		);
	}

	/**
	 * Services a stylist offers: their skills, or every service when they list none (ADR-020).
	 *
	 * @param StaffProfile $stylist Stylist.
	 * @return array<array{id: int, name: string, minutes: int}>
	 */
	public function services( StaffProfile $stylist ): array {
		$ids = array_map( static fn( $skill ): int => $skill->service_id, $stylist->skills );
		$out = array();
		foreach ( wc_get_products(
			array(
				'type'    => ServiceProduct::TYPE,
				'status'  => 'publish',
				'limit'   => -1,
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		) as $product ) {
			if ( ! $product instanceof ServiceProduct || ( array() !== $ids && ! in_array( $product->get_id(), $ids, true ) ) ) {
				continue;
			}
			$out[] = array(
				'id'      => $product->get_id(),
				'name'    => $product->get_name(),
				'minutes' => self::minutes_for( $stylist, $product ),
			);
		}
		return $out;
	}

	/**
	 * The stylist's duration for a service: their override, else the service's.
	 *
	 * @param StaffProfile   $stylist Stylist.
	 * @param ServiceProduct $product Service.
	 */
	private static function minutes_for( StaffProfile $stylist, ServiceProduct $product ): int {
		return $stylist->skill( $product->get_id() )?->duration ?? max( 1, $product->get_duration() );
	}

	/**
	 * Why a stylist cannot take `[start, start + minutes)`, or CalendarRules::FITS.
	 *
	 * @param StaffProfile      $stylist Stylist.
	 * @param DateTimeImmutable $start   Start, in location time.
	 * @param int               $minutes Duration.
	 * @param int               $ignore  Appointment id to leave out (the one being moved).
	 */
	public function fit( StaffProfile $stylist, DateTimeImmutable $start, int $minutes, int $ignore = 0 ): string {
		$slot = new Interval( $start->getTimestamp(), $start->getTimestamp() + $minutes * 60 );
		$day  = $this->staff->staff_day( $stylist, $start->format( 'Y-m-d' ), $start->getTimezone() );
		$busy = array();
		foreach ( $this->appointments->for_staff_between( $stylist->id, $start->modify( '-1 day' ), $start->modify( '+2 days' ) ) as $other ) {
			if ( $other->id !== $ignore ) {
				$busy[] = new Interval( $other->start_at->getTimestamp(), $other->end_at->getTimestamp() );
			}
		}
		// What an add-on holds for the stylist (a class session they teach), ADR-070 §5.
		array_push( $busy, ...( ( new MysqlScheduleRepository() )->extra( $stylist->location_id, $start->format( 'Y-m-d' ) )['staff'][ $stylist->id ] ?? array() ) );
		return CalendarRules::fit( $day, $slot, $busy );
	}

	/**
	 * Whether the room or device an appointment holds has a place left at a new time (it has none: true).
	 *
	 * @param Appointment       $appointment Appointment being moved.
	 * @param DateTimeImmutable $start       New start.
	 * @param int               $minutes     Duration.
	 */
	public function room_free( Appointment $appointment, DateTimeImmutable $start, int $minutes ): bool {
		$room     = $appointment->room();
		$resource = null === $room ? null : ( new ResourceRepository() )->find( $room );
		if ( null === $resource ) {
			return true;
		}
		$end = $start->modify( sprintf( '+%d minutes', $minutes ) );
		return $resource->usable_at( $start ) && $this->holding( $resource->id, $appointment->location_id, $start, $end, $appointment->id ) < $resource->capacity;
	}

	/**
	 * Places of a room or device taken during a time: bookings, and what an add-on holds (a class session).
	 *
	 * @param int               $resource_id Room or device.
	 * @param int               $location_id Location.
	 * @param DateTimeImmutable $start       Start, location time.
	 * @param DateTimeImmutable $end         End.
	 * @param int               $ignore      Appointment to leave out.
	 */
	private function holding( int $resource_id, int $location_id, DateTimeImmutable $start, DateTimeImmutable $end, int $ignore = 0 ): int {
		$taken = $this->appointments->holding_resource( $resource_id, $start, $end, $ignore );
		$slot  = new Interval( $start->getTimestamp(), $end->getTimestamp() );
		foreach ( ( new MysqlScheduleRepository() )->extra( $location_id, $start->format( 'Y-m-d' ) )['resources'][ $resource_id ] ?? array() as $held ) {
			$taken += $held->overlaps( $slot ) ? 1 : 0;
		}
		return $taken;
	}

	/**
	 * A phone or walk-in booking made at the front desk: order and appointment in one transaction, confirmed.
	 *
	 * @param Location          $location Location.
	 * @param StaffProfile      $stylist  Stylist.
	 * @param ServiceProduct    $service  Service the stylist offers.
	 * @param DateTimeImmutable $start    Start, in location time.
	 * @param string            $source   Appointment::SOURCE_PHONE or SOURCE_WALK_IN.
	 * @param string            $phone    Client phone ('' for an anonymous walk-in).
	 * @param string            $name     Client name.
	 * @throws InvalidArgumentException When the stylist does not offer the service.
	 * @throws \LogicWeft\Salon\Appointments\DayLocked When that day is closed.
	 * @throws NotFree When a team service has too few free stylists, or a room service no free room.
	 */
	public function book( Location $location, StaffProfile $stylist, ServiceProduct $service, DateTimeImmutable $start, string $source, string $phone, string $name ): Appointment {
		$offered = array_map( static fn( array $s ): int => $s['id'], $this->services( $stylist ) );
		if ( ! in_array( $service->get_id(), $offered, true ) ) {
			$error = new InvalidArgumentException( 'The stylist does not offer that service.' );
			throw $error;
		}
		$minutes = self::minutes_for( $stylist, $service );
		$end     = $start->modify( sprintf( '+%d minutes', $minutes ) );
		// A team or room service gets its other stylists and its resource here too (ADR-069).
		$spec   = SlotFinder::service_spec( $service );
		$team   = $this->free_team( $location, $stylist, $service, $start, $minutes, $spec->staff_count - 1 );
		$room   = $this->free_room( $location, $spec->resource_type, $start, $minutes );
		$gap    = $spec->timing->has_gap() && $spec->duration() === $minutes * MINUTE_IN_SECONDS;
		$client = '' === $phone ? null : $this->clients->find_or_create( $phone, $name );
		$order  = new \WC_Order();
		$order->set_created_via( 'logicweft-salon-operator' );
		$order->set_billing_first_name( null === $client ? $name : ( '' === $client->name ? $name : $client->name ) );
		$order->set_billing_phone( null === $client ? '' : $client->phone );
		$order->set_status( 'pending' );
		$utc  = new DateTimeZone( 'UTC' );
		$item = new AppointmentItem(
			$service->get_id(),
			$start->setTimezone( $utc ),
			$end->setTimezone( $utc ),
			$stylist->id,
			null,
			$room,
			$service->get_buffer_before(),
			$service->get_buffer_after(),
			gap_start: $gap ? intdiv( $spec->timing->active, MINUTE_IN_SECONDS ) : 0,
			gap_end: $gap ? intdiv( $spec->timing->active + $spec->timing->gap, MINUTE_IN_SECONDS ) : 0
		);
		return $this->appointments->create(
			$order,
			new Appointment(
				0,
				0,
				$location->id,
				$start->setTimezone( $utc ),
				$end->setTimezone( $utc ),
				StatusMachine::CONFIRMED,
				$source,
				$client?->id,
				$stylist->id,
				items: array( $item ),
				assists: array_map( static fn( int $id ): AppointmentItem => $item->assist( $id ), $team )
			)
		);
	}

	/**
	 * Other stylists free for a team service at a time, by name order: as many as it needs.
	 *
	 * @param Location          $location Location.
	 * @param StaffProfile      $lead     The stylist booked.
	 * @param ServiceProduct    $service  Service.
	 * @param DateTimeImmutable $start    Start, location time.
	 * @param int               $minutes  Duration.
	 * @param int               $needed   Other stylists needed.
	 * @return int[]
	 * @throws NotFree When too few are free.
	 */
	private function free_team( Location $location, StaffProfile $lead, ServiceProduct $service, DateTimeImmutable $start, int $minutes, int $needed ): array {
		if ( $needed <= 0 ) {
			return array();
		}
		$team = array();
		foreach ( $this->stylists( $location ) as $other ) {
			if ( count( $team ) < $needed && $other->id !== $lead->id && in_array( $service->get_id(), array_column( $this->services( $other ), 'id' ), true ) && CalendarRules::FITS === $this->fit( $other, $start, $minutes ) ) {
				$team[] = $other->id;
			}
		}
		if ( count( $team ) < $needed ) {
			$error = new NotFree( __( 'Not enough stylists are free for this service at that time.', 'logicweft-salon' ) );
			throw $error;
		}
		return $team;
	}

	/**
	 * A room or device of a type with a place left at a time, or null when the service needs none.
	 *
	 * @param Location          $location Location.
	 * @param string|null       $type     Resource type, or null.
	 * @param DateTimeImmutable $start    Start, location time.
	 * @param int               $minutes  Duration.
	 * @throws NotFree When none is free.
	 */
	private function free_room( Location $location, ?string $type, DateTimeImmutable $start, int $minutes ): ?int {
		if ( null === $type ) {
			return null;
		}
		$end = $start->modify( sprintf( '+%d minutes', $minutes ) );
		foreach ( ( new ResourceRepository() )->for_location( $location->id, true ) as $row ) {
			if ( $row->type === $type && $row->usable_at( $start ) && $this->holding( $row->id, $location->id, $start, $end ) < $row->capacity ) {
				return $row->id;
			}
		}
		$error = new NotFree( __( 'No room or device for this service is free at that time.', 'logicweft-salon' ) );
		throw $error;
	}

	/**
	 * Up to two initials of a name.
	 *
	 * @param string $name Name.
	 */
	private static function initials( string $name ): string {
		$words = preg_split( '/\s+/u', trim( wp_specialchars_decode( $name, ENT_QUOTES ) ) );
		$out   = '';
		foreach ( array_slice( is_array( $words ) ? array_filter( $words ) : array(), 0, 2 ) as $word ) {
			$out .= mb_strtoupper( mb_substr( $word, 0, 1 ) );
		}
		return $out;
	}
}
