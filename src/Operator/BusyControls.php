<?php
/**
 * Run-late, pauses and 86 on the `logicweft_salon_busy` option.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use DateTimeImmutable;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use LogicWeft\Salon\Storage\SlotCacheStore;

/**
 * Reads and writes the busy state (ADR-026) and builds the "Run late & pause" screen's view. The slot search,
 * the booking re-check and the service menu ask it what is held; the schedule repository asks it for run-late
 * windows.
 */
final class BusyControls {

	public const OPTION = 'logicweft_salon_busy';

	/**
	 * Setting: run-late preset minutes, comma-separated.
	 */
	public const PRESETS = 'run_late_presets';

	/**
	 * Creates the controls.
	 *
	 * @param StaffRepository       $staff        Staff.
	 * @param AppointmentRepository $appointments Appointments.
	 */
	public function __construct(
		private readonly StaffRepository $staff = new StaffRepository(),
		private readonly AppointmentRepository $appointments = new AppointmentRepository()
	) {
	}

	/**
	 * The stored state.
	 *
	 * @return array{holds: array<mixed>, late: array<mixed>}
	 */
	private static function state(): array {
		$value = get_option( self::OPTION, array() );
		$value = is_array( $value ) ? $value : array();
		return array(
			'holds' => is_array( $value['holds'] ?? null ) ? $value['holds'] : array(),
			'late'  => is_array( $value['late'] ?? null ) ? $value['late'] : array(),
		);
	}

	/**
	 * Saves the state.
	 *
	 * @param array<mixed> $holds Holds.
	 * @param array<mixed> $late  Run-late offsets.
	 */
	private static function save( array $holds, array $late ): void {
		update_option(
			self::OPTION,
			array(
				'holds' => $holds,
				'late'  => $late,
			),
			false
		);
		SlotCacheStore::bump();
	}

	/**
	 * Today's date at the primary location (Free has one location).
	 *
	 * @param int|null $now Instant, for tests.
	 */
	public static function today( ?int $now = null ): string {
		$zone = LocationRepository::primary()->zone( wp_timezone() );
		return ( new DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
	}

	/**
	 * Whether online booking is paused for the whole salon.
	 *
	 * @param int|null $now Instant, for tests.
	 */
	public static function salon_paused( ?int $now = null ): bool {
		return null !== BusyRules::find( self::state()['holds'], self::today( $now ), BusyRules::SALON, 0 );
	}

	/**
	 * Ids held of one kind (staff, service, add-on).
	 *
	 * @param string   $kind Kind.
	 * @param int|null $now  Instant, for tests.
	 * @return int[]
	 */
	public static function held( string $kind, ?int $now = null ): array {
		return BusyRules::ids( self::state()['holds'], self::today( $now ), $kind );
	}

	/**
	 * A stylist's run-late window on a date, UTC seconds, or null.
	 *
	 * @param int    $staff_id Staff id.
	 * @param string $date     "Y-m-d" in location time.
	 * @return array{0: int, 1: int}|null
	 */
	public static function late_window( int $staff_id, string $date ): ?array {
		return BusyRules::window( self::state()['late'], $date, $staff_id );
	}

	/**
	 * Active stylists at a location.
	 *
	 * @param Location $location Location.
	 * @return StaffProfile[]
	 */
	private function stylists( Location $location ): array {
		return array_values( array_filter( $this->staff->all( true ), static fn( StaffProfile $s ): bool => $s->location_id === $location->id ) );
	}

	/**
	 * Staff ids for a request: one stylist, or 0 for everyone at the location; empty when the stylist is unknown.
	 *
	 * @param Location $location Location.
	 * @param int      $staff_id Staff id or 0.
	 * @return int[]
	 */
	public function targets( Location $location, int $staff_id ): array {
		$ids = array_map( static fn( StaffProfile $s ): int => $s->id, $this->stylists( $location ) );
		if ( 0 === $staff_id ) {
			return $ids;
		}
		return in_array( $staff_id, $ids, true ) ? array( $staff_id ) : array();
	}

	/**
	 * Sets (or with 0 clears) a run-late offset from now.
	 *
	 * @param int[]    $staff   Staff ids.
	 * @param int      $minutes Minutes.
	 * @param int|null $now     Instant, for tests.
	 */
	public function run_late( array $staff, int $minutes, ?int $now = null ): void {
		$now   = $now ?? time();
		$state = self::state();
		self::save( $state['holds'], BusyRules::set_late( $state['late'], self::today( $now ), $staff, $now, $minutes ) );
		/**
		 * Fires when staff start (or, with 0 minutes, stop) running late.
		 *
		 * @since 1.0.0
		 *
		 * @param int[] $staff   Staff ids.
		 * @param int   $minutes Minutes late.
		 */
		do_action( 'logicweft_salon/staff/run_late', $staff, $minutes );
	}

	/**
	 * Holds a thing from online booking.
	 *
	 * @param string      $kind  Kind.
	 * @param int         $id    Id (0 for the salon).
	 * @param string|null $until Last held date, or null until released.
	 * @param int|null    $now   Instant, for tests.
	 */
	public function hold( string $kind, int $id, ?string $until, ?int $now = null ): void {
		$state = self::state();
		self::save( BusyRules::hold( $state['holds'], self::today( $now ), $kind, $id, $until ), $state['late'] );
	}

	/**
	 * Releases a hold.
	 *
	 * @param string   $kind Kind.
	 * @param int      $id   Id.
	 * @param int|null $now  Instant, for tests.
	 */
	public function release( string $kind, int $id, ?int $now = null ): void {
		$state = self::state();
		self::save( BusyRules::release( $state['holds'], self::today( $now ), $kind, $id ), $state['late'] );
	}

	/**
	 * Tells the clients of late stylists' remaining appointments today; returns how many appointments.
	 *
	 * @param Location $location Location.
	 * @param int[]    $staff    Staff ids.
	 * @param int|null $now      Instant, for tests.
	 */
	public function notify( Location $location, array $staff, ?int $now = null ): int {
		$now   = $now ?? time();
		$today = self::today( $now );
		$late  = BusyRules::late( self::state()['late'], $today );
		$zone  = $location->zone( wp_timezone() );
		$end   = ( new DateTimeImmutable( $today . ' 00:00:00', $zone ) )->modify( '+1 day' );
		$count = 0;
		foreach ( $staff as $id ) {
			if ( ! isset( $late[ $id ] ) ) {
				continue;
			}
			$from = ( new DateTimeImmutable( '@' . $late[ $id ]['from'] ) );
			foreach ( $this->appointments->for_staff_between( $id, $from, $end ) as $appointment ) {
				if ( $appointment->start_at < $from || ! in_array( $appointment->status, array( StatusMachine::CONFIRMED, StatusMachine::REMINDED ), true ) ) {
					continue;
				}
				/**
				 * Fires when a client should be told their stylist is running late (spec "Notifications": running
				 * late); the email goes out from here (Notifications, ADR-034).
				 *
				 * @since 1.0.0
				 *
				 * @param Appointment $appointment Appointment.
				 * @param int         $minutes     Minutes late.
				 */
				do_action( 'logicweft_salon/notify/running_late', $appointment, $late[ $id ]['minutes'] );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The screen's view.
	 *
	 * @param Location $location Location.
	 * @param int|null $now      Instant, for tests.
	 * @return array<string, mixed>
	 */
	public function view( Location $location, ?int $now = null ): array {
		$now   = $now ?? time();
		$today = self::today( $now );
		$state = self::state();
		$zone  = $location->zone( wp_timezone() );
		$late  = BusyRules::late( $state['late'], $today );
		$clock = static fn( int $at ): string => ( new DateTimeImmutable( '@' . $at ) )->setTimezone( $zone )->format( 'H:i' );
		$hold  = static fn( string $kind, int $id ): ?array => self::hold_view( BusyRules::find( $state['holds'], $today, $kind, $id ) );
		$staff = array();
		foreach ( $this->stylists( $location ) as $member ) {
			$row     = $late[ $member->id ] ?? null;
			$staff[] = array(
				'id'   => $member->id,
				'name' => $member->display_name,
				'late' => null === $row ? null : array(
					'minutes' => $row['minutes'],
					'from'    => $clock( $row['from'] ),
					'to'      => $clock( $row['from'] + $row['minutes'] * MINUTE_IN_SECONDS ),
				),
				'hold' => $hold( BusyRules::STAFF, $member->id ),
			);
		}
		$products = static function ( string $type, string $product_class, string $kind ) use ( $hold ): array {
			$rows = array();
			foreach ( (array) wc_get_products(
				array(
					'type'    => $type,
					'status'  => 'publish',
					'limit'   => -1,
					'orderby' => 'title',
					'order'   => 'ASC',
				)
			) as $product ) {
				if ( $product instanceof $product_class ) {
					$rows[] = array(
						'id'   => $product->get_id(),
						'name' => html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ),
						'hold' => $hold( $kind, $product->get_id() ),
					);
				}
			}
			return $rows;
		};
		return array(
			'date'     => $today,
			'now'      => $clock( $now ),
			'location' => array(
				'id'   => $location->id,
				'name' => html_entity_decode( $location->name, ENT_QUOTES, 'UTF-8' ),
			),
			'presets'  => BusyRules::presets( (string) Settings::get( self::PRESETS ) ),
			'salon'    => $hold( BusyRules::SALON, 0 ),
			'staff'    => $staff,
			'services' => $products( ProductTypes::SERVICE, ServiceProduct::class, BusyRules::SERVICE ),
			'addons'   => $products( ProductTypes::ADDON, AddonProduct::class, BusyRules::ADDON ),
		);
	}

	/**
	 * A hold for the app: `{until}` (null until released), or null when not held.
	 *
	 * @param array{kind: string, id: int, until: string|null}|null $hold Hold.
	 * @return array{until: string|null}|null
	 */
	private static function hold_view( ?array $hold ): ?array {
		return null === $hold ? null : array( 'until' => $hold['until'] );
	}
}
