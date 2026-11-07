<?php
/**
 * The walk-in queue.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Scheduling\Interval;
use LogicWeft\Salon\Scheduling\IntervalSet;
use LogicWeft\Salon\Settings\QueueSettings;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use Throwable;

/**
 * Adds walk-ins, estimates their wait, gives the next free chair to the head of the queue and announces it
 * (ADR-023).
 *
 * @phpstan-import-type Entry from QueueRepository
 */
final class WalkInQueue {

	/**
	 * The action fired when a walk-in's chair is ready.
	 */
	public const CHAIR_READY = 'logicweft_salon/queue/chair_ready';

	/**
	 * Set while assigning, so the appointment actions assignment fires do not start another round.
	 *
	 * @var bool
	 */
	private static bool $assigning = false;

	/**
	 * Statuses whose chair is free again.
	 */
	private const DONE = array( StatusMachine::FINISHED, StatusMachine::PAID, StatusMachine::CLOSED );

	/**
	 * Constructor.
	 *
	 * @param QueueRepository       $queue        Queue rows.
	 * @param CalendarView          $calendar     Stylists, services, fit and booking.
	 * @param AppointmentRepository $appointments Appointments.
	 * @param StaffRepository       $staff        Staff.
	 * @param ClientRepository      $clients      Clients.
	 */
	public function __construct(
		private readonly QueueRepository $queue = new QueueRepository(),
		private readonly CalendarView $calendar = new CalendarView(),
		private readonly AppointmentRepository $appointments = new AppointmentRepository(),
		private readonly StaffRepository $staff = new StaffRepository(),
		private readonly ClientRepository $clients = new ClientRepository(),
	) {
	}

	/**
	 * Re-assigns when a chair frees up: an appointment finishes, is cancelled or is a no-show.
	 */
	public static function register(): void {
		foreach ( array( StatusMachine::FINISHED, StatusMachine::CANCELLED, StatusMachine::NO_SHOW ) as $status ) {
			add_action( StatusMachine::action( $status ), array( self::class, 'on_chair_freed' ), 20 );
		}
	}

	/**
	 * Assigns waiting walk-ins at the appointment's location.
	 *
	 * @param Appointment $appointment Appointment that left a chair.
	 */
	public static function on_chair_freed( Appointment $appointment ): void {
		if ( self::$assigning || ! QueueSettings::enabled() ) {
			return;
		}
		$location = LocationRepository::find( $appointment->location_id );
		if ( null !== $location ) {
			( new self() )->assign( $location );
		}
	}

	/**
	 * Now in location time, to the minute.
	 *
	 * @param Location               $location Location.
	 * @param DateTimeImmutable|null $now      Now; the real time when null.
	 */
	private static function now( Location $location, ?DateTimeImmutable $now ): DateTimeImmutable {
		$now = ( $now ?? new DateTimeImmutable( 'now' ) )->setTimezone( $location->zone( wp_timezone() ) );
		return $now->setTime( (int) $now->format( 'G' ), (int) $now->format( 'i' ) );
	}

	/**
	 * Adds a walk-in, then assigns. Returns the entry id, or 0 when it could not be saved.
	 *
	 * @param Location               $location  Location.
	 * @param string                 $name      Name.
	 * @param string                 $phone     Phone ('' when not given).
	 * @param ServiceProduct         $service   Service.
	 * @param StaffProfile|null      $preferred Preferred stylist.
	 * @param DateTimeImmutable|null $now       Now.
	 */
	public function add( Location $location, string $name, string $phone, ServiceProduct $service, ?StaffProfile $preferred, ?DateTimeImmutable $now = null ): int {
		$now    = self::now( $location, $now );
		$client = '' === $phone ? null : $this->clients->find_or_create( $phone, $name );
		$id     = $this->queue->add( $location->id, $now->format( 'Y-m-d' ), $name, null === $client ? '' : $client->phone, $client?->id, $service->get_id(), $preferred?->id );
		if ( $id > 0 ) {
			$this->assign( $location, $now );
		}
		return $id;
	}

	/**
	 * Who may serve each waiting entry, and in how many minutes: entry id => (stylist id => minutes).
	 *
	 * @param array<Entry>   $entries  Open entries.
	 * @param StaffProfile[] $stylists The location's stylists.
	 * @return array<int, array<int, int>>
	 */
	private function options( array $entries, array $stylists ): array {
		$offered = array();
		foreach ( $stylists as $stylist ) {
			$offered[ $stylist->id ] = array_column( $this->calendar->services( $stylist ), 'minutes', 'id' );
		}
		$out = array();
		foreach ( $entries as $entry ) {
			if ( QueueRules::WAITING !== $entry['status'] ) {
				continue;
			}
			$out[ $entry['id'] ] = array();
			foreach ( $offered as $staff_id => $services ) {
				$allowed = null === $entry['preferred_staff_id'] || $entry['preferred_staff_id'] === $staff_id;
				if ( $allowed && isset( $services[ (int) $entry['product_id'] ] ) ) {
					$out[ $entry['id'] ][ $staff_id ] = (int) $services[ (int) $entry['product_id'] ];
				}
			}
		}
		return $out;
	}

	/**
	 * Each stylist's free minutes today from their working day minus their active appointments.
	 *
	 * @param StaffProfile[]    $stylists Stylists.
	 * @param DateTimeImmutable $now      Now, location time.
	 * @return array<int, array<array{0: int, 1: int}>>
	 */
	private function free( array $stylists, DateTimeImmutable $now ): array {
		$midnight = $now->setTime( 0, 0 );
		$next     = $midnight->modify( '+1 day' );
		$out      = array();
		foreach ( $stylists as $stylist ) {
			$busy = array();
			foreach ( $this->appointments->for_staff_between( $stylist->id, $midnight, $next ) as $appointment ) {
				if ( in_array( $appointment->status, self::DONE, true ) ) {
					continue; // Finished early: the chair is free for the rest of the slot.
				}
				$busy[] = new Interval( $appointment->start_at->getTimestamp(), $appointment->end_at->getTimestamp() );
			}
			$free                = $this->staff->staff_day( $stylist, $midnight->format( 'Y-m-d' ), $now->getTimezone() )->free()->subtract( new IntervalSet( ...$busy ) );
			$out[ $stylist->id ] = CalendarRules::minutes( $free, $midnight->getTimestamp(), $next->getTimestamp() );
		}
		return $out;
	}

	/**
	 * The estimate for today's waiting entries.
	 *
	 * @param DateTimeImmutable $now      Now, location time.
	 * @param array<Entry>      $entries  Open entries.
	 * @param StaffProfile[]    $stylists Stylists.
	 * @return array<int, array{staff: int|null, start: int|null, wait: int|null}>
	 */
	private function estimate( DateTimeImmutable $now, array $entries, array $stylists ): array {
		$minute = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );
		return QueueRules::estimate( $minute, $this->free( $stylists, $now ), $this->options( $entries, $stylists ), QueueSettings::buffer() );
	}

	/**
	 * Gives a chair to every waiting walk-in whose estimated start is now, in queue order.
	 *
	 * @param Location               $location Location.
	 * @param DateTimeImmutable|null $now      Now.
	 * @return int[] Ids of the entries called.
	 */
	public function assign( Location $location, ?DateTimeImmutable $now = null ): array {
		$now             = self::now( $location, $now );
		$stylists        = $this->calendar->stylists( $location );
		$called          = array();
		self::$assigning = true;
		try {
			// One at a time: each booking changes the free time the next estimate sees.
			do {
				$entries  = $this->queue->open( $location->id, $now->format( 'Y-m-d' ) );
				$estimate = $this->estimate( $now, $entries, $stylists );
				$next     = null;
				foreach ( $entries as $entry ) {
					if ( QueueRules::WAITING === $entry['status'] && 0 === ( $estimate[ $entry['id'] ]['wait'] ?? null ) ) {
						$next = $entry;
						break;
					}
				}
				if ( null !== $next && $this->call( $location, $next, (int) $estimate[ $next['id'] ]['staff'], $now ) ) {
					$called[] = $next['id'];
				} else {
					$next = null;
				}
			} while ( null !== $next );
		} finally {
			self::$assigning = false;
		}
		return $called;
	}

	/**
	 * Claims an entry for a stylist, books its walk-in appointment and announces it; false when it was not called.
	 *
	 * @param Location             $location Location.
	 * @param array<string, mixed> $entry    Waiting entry.
	 * @phpstan-param Entry $entry
	 * @param int                  $staff_id Stylist.
	 * @param DateTimeImmutable    $now      Now, location time.
	 */
	private function call( Location $location, array $entry, int $staff_id, DateTimeImmutable $now ): bool {
		$stylist = $this->staff->find( $staff_id );
		$service = wc_get_product( (int) $entry['product_id'] );
		if ( null === $stylist || ! $service instanceof ServiceProduct ) {
			return false;
		}
		$offered = array_column( $this->calendar->services( $stylist ), 'minutes', 'id' );
		$minute  = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );
		$fits    = isset( $offered[ $service->get_id() ] ) ? QueueRules::first_fit( $this->free( array( $stylist ), $now )[ $stylist->id ], $minute, (int) $offered[ $service->get_id() ] ) : null;
		if ( $fits !== $minute ) {
			return false;
		}
		$utc = new DateTimeZone( 'UTC' );
		if ( ! $this->queue->move(
			$entry['id'],
			QueueRules::WAITING,
			QueueRules::CALLED,
			array(
				'assigned_staff_id' => $stylist->id,
				'called_at'         => $now->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			)
		) ) {
			return false;
		}
		try {
			$appointment = $this->calendar->book( $location, $stylist, $service, $now, Appointment::SOURCE_WALK_IN, $entry['phone'], $entry['name'] );
		} catch ( Throwable ) {
			$this->queue->move(
				$entry['id'],
				QueueRules::CALLED,
				QueueRules::WAITING,
				array(
					'assigned_staff_id' => null,
					'called_at'         => null,
				)
			);
			return false;
		}
		$this->queue->update( $entry['id'], array( 'appointment_id' => $appointment->id ) );
		$called = $this->queue->find( $entry['id'] ) ?? $entry;
		/**
		 * Fires when a walk-in's chair is ready: their appointment is booked with the stylist, starting now. The
		 * "chair ready" email goes out from here (Notifications, ADR-034).
		 *
		 * @since 1.0.0
		 *
		 * @param array       $entry       The queue entry (status `called`).
		 * @param Appointment $appointment The walk-in appointment.
		 */
		do_action( 'logicweft_salon/queue/chair_ready', $called, $appointment );
		return true;
	}


	/**
	 * Seats a called walk-in: their appointment goes confirmed → arrived → in chair; false when it was not.
	 *
	 * @param array<string, mixed> $entry Called entry.
	 * @phpstan-param Entry $entry
	 */
	public function seat( array $entry ): bool {
		if ( QueueRules::CALLED !== $entry['status'] || null === $entry['appointment_id'] ) {
			return false;
		}
		$appointment = $this->appointments->find( $entry['appointment_id'] );
		if ( null === $appointment ) {
			return false;
		}
		try {
			if ( StatusMachine::ARRIVED !== $appointment->status && StatusMachine::IN_CHAIR !== $appointment->status ) {
				$appointment = $this->appointments->transition( $appointment, StatusMachine::ARRIVED );
			}
			if ( StatusMachine::ARRIVED === $appointment->status ) {
				$this->appointments->transition( $appointment, StatusMachine::IN_CHAIR );
			}
		} catch ( Throwable ) {
			return false;
		}
		return $this->queue->move( $entry['id'], QueueRules::CALLED, QueueRules::SEATED );
	}

	/**
	 * Removes an entry; a called walk-in's appointment is cancelled by the salon. False when it was not removed.
	 *
	 * @param array<string, mixed> $entry Waiting or called entry.
	 * @phpstan-param Entry $entry
	 */
	public function leave( array $entry ): bool {
		if ( ! in_array( $entry['status'], array( QueueRules::WAITING, QueueRules::CALLED ), true ) ) {
			return false;
		}
		if ( ! $this->queue->move( $entry['id'], $entry['status'], QueueRules::LEFT ) ) {
			return false;
		}
		$appointment = null === $entry['appointment_id'] ? null : $this->appointments->find( $entry['appointment_id'] );
		if ( null !== $appointment && StatusMachine::can( $appointment->status, StatusMachine::CANCELLED ) ) {
			try {
				$this->appointments->transition( $appointment, StatusMachine::CANCELLED, array( 'by' => StatusMachine::BY_SALON ) );
			} catch ( Throwable ) {
				// The entry is gone either way; the Today board still shows the appointment to cancel by hand.
				return true;
			}
		}
		return true;
	}

	/**
	 * Today's queue for the screen, after assigning.
	 *
	 * @param Location               $location Location.
	 * @param DateTimeImmutable|null $now      Now.
	 * @return array<string, mixed>
	 */
	public function view( Location $location, ?DateTimeImmutable $now = null ): array {
		$now = self::now( $location, $now );
		$this->assign( $location, $now );
		$stylists = $this->calendar->stylists( $location );
		$entries  = $this->queue->open( $location->id, $now->format( 'Y-m-d' ) );
		$estimate = $this->estimate( $now, $entries, $stylists );
		$names    = array();
		$services = array();
		$staff    = array();
		foreach ( $stylists as $stylist ) {
			$names[ $stylist->id ] = wp_specialchars_decode( $stylist->display_name, ENT_QUOTES );
			$offered               = $this->calendar->services( $stylist );
			foreach ( $offered as $service ) {
				$services[ $service['id'] ] = array(
					'id'   => $service['id'],
					'name' => wp_specialchars_decode( $service['name'], ENT_QUOTES ),
				);
			}
			$staff[] = array(
				'id'       => $stylist->id,
				'name'     => $names[ $stylist->id ],
				'services' => array_column( $offered, 'id' ),
			);
		}
		$zone     = $now->getTimezone();
		$midnight = $now->setTime( 0, 0 );
		$list     = array();
		$position = 0;
		foreach ( $entries as $entry ) {
			$waiting  = QueueRules::WAITING === $entry['status'];
			$guess    = $estimate[ $entry['id'] ] ?? null;
			$product  = null === $entry['product_id'] ? null : wc_get_product( $entry['product_id'] );
			$staff_id = $waiting ? ( $guess['staff'] ?? null ) : $entry['assigned_staff_id'];
			$list[]   = array(
				'id'          => $entry['id'],
				'position'    => $waiting ? ++$position : 0,
				'status'      => $entry['status'],
				'name'        => wp_specialchars_decode( $entry['name'], ENT_QUOTES ),
				'phone'       => $entry['phone'],
				'service'     => null === $product || false === $product ? '' : wp_specialchars_decode( $product->get_name(), ENT_QUOTES ),
				'preferred'   => null === $entry['preferred_staff_id'] ? null : ( $names[ $entry['preferred_staff_id'] ] ?? null ),
				'staff'       => null === $staff_id ? null : ( $names[ $staff_id ] ?? null ),
				'wait'        => $waiting ? ( $guess['wait'] ?? null ) : 0,
				'at'          => $waiting && null !== ( $guess['start'] ?? null ) ? $midnight->modify( sprintf( '+%d minutes', (int) $guess['start'] ) )->format( 'H:i' ) : null,
				'joined'      => ( new DateTimeImmutable( $entry['joined_at'], new DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'H:i' ),
				'appointment' => $entry['appointment_id'],
			);
		}
		return array(
			'date'     => $now->format( 'Y-m-d' ),
			'now'      => $now->format( 'H:i' ),
			'location' => array(
				'id'   => $location->id,
				'name' => wp_specialchars_decode( $location->name, ENT_QUOTES ),
			),
			'waiting'  => $position,
			'entries'  => $list,
			'services' => array_values( $services ),
			'staff'    => $staff,
		);
	}
}
