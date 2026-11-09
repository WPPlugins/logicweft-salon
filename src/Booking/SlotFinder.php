<?php
/**
 * The booking widget's stylist and time step (plan B3, ADR-019).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use DateTimeImmutable;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Operator\BusyControls;
use LogicWeft\Salon\Operator\BusyRules;
use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Scheduling\Availability;
use LogicWeft\Salon\Scheduling\BookingRules;
use LogicWeft\Salon\Scheduling\CachedAvailability;
use LogicWeft\Salon\Scheduling\ChainSearch;
use LogicWeft\Salon\Scheduling\ScheduleRepository;
use LogicWeft\Salon\Scheduling\ServiceSpec;
use LogicWeft\Salon\Scheduling\SlotCacheStore;
use LogicWeft\Salon\Scheduling\ServiceTiming;
use LogicWeft\Salon\Scheduling\StaffOverride;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Storage\MysqlScheduleRepository;
use LogicWeft\Salon\Storage\SlotCacheStore as WpSlotCacheStore;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Product_Variation;

/**
 * Turns a basket into ServiceSpecs and asks the engine for a run of days. Times go out as UTC ISO 8601 with the
 * location's zone alongside.
 */
final class SlotFinder {

	public const MAX_DAYS = 14;

	/**
	 * Creates the finder.
	 *
	 * @param ScheduleRepository $repository Storage.
	 * @param StaffRepository    $staff      Staff profiles and skills.
	 * @param SlotCacheStore     $cache      Location-day slot cache (plan 1.12); match() never reads it.
	 */
	public function __construct(
		private readonly ScheduleRepository $repository = new MysqlScheduleRepository(),
		private readonly StaffRepository $staff = new StaffRepository(),
		private readonly SlotCacheStore $cache = new WpSlotCacheStore()
	) {
	}

	/**
	 * The engine's booking rules from settings.
	 */
	public static function rules(): BookingRules {
		return new BookingRules(
			max( 5, (int) Settings::get( Settings::BOOKING_SLOT_STEP ) ) * MINUTE_IN_SECONDS,
			max( 0, (int) Settings::get( Settings::BOOKING_LEAD_TIME ) ) * MINUTE_IN_SECONDS,
			max( 1, (int) Settings::get( Settings::BOOKING_MAX_DAYS_AHEAD ) ) * DAY_IN_SECONDS
		);
	}

	/**
	 * The basket's rules and per-staff overrides (ADR-047, ADR-049). With overrides on, a service's own lead time
	 * replaces the salon's (in a basket the longest one applies to the start), and a staff member's own lead time
	 * applies to their slots when it is longer.
	 *
	 * @param array<int|null> $service_leads Each line's service lead time in minutes, null to use the salon's.
	 * @param StaffProfile[]  $people        Bookable staff.
	 * @return array{0: BookingRules, 1: array<int, BookingRules>}
	 */
	public static function rules_for( array $service_leads, array $people ): array {
		$rules = self::rules();
		if ( ! Settings::get( Settings::BOOKING_LEAD_TIME_OVERRIDES ) ) {
			return array( $rules, array() );
		}
		$own = array_filter( $service_leads, 'is_int' );
		if ( array() !== $own ) {
			$leads = array_map( static fn( ?int $minutes ): int => null === $minutes ? $rules->lead_time : $minutes * MINUTE_IN_SECONDS, $service_leads );
			$rules = $rules->with( max( $leads ), null );
		}
		$staff = array();
		foreach ( $people as $member ) {
			if ( null !== $member->lead_time ) {
				$staff[ $member->id ] = $rules->with( $member->lead_time * MINUTE_IN_SECONDS, null );
			}
		}
		return array( $rules, $staff );
	}

	/**
	 * Stylists and slots for a basket over `$days` dates from `$from`.
	 *
	 * @param array<int, array{service: int, variant?: int, addons?: int[]}> $basket   Lines in basket order.
	 * @param int                                                            $staff_id Staff asked for, 0 for anyone.
	 * @param string                                                         $from     First date "Y-m-d" in location time, '' for today.
	 * @param int                                                            $days     Number of dates, 1 to MAX_DAYS.
	 * @param int|null                                                       $now      Current instant, for tests.
	 * @param array<string, mixed>                                           $options  Sanitized add-on options (BookingOptions).
	 * @return array<string, mixed>|null Null when a line is not bookable online.
	 */
	public function find( array $basket, int $staff_id, string $from, int $days, ?int $now = null, array $options = array() ): ?array {
		$location = LocationRepository::primary()->id;
		$now      = $now ?? time();
		$zone     = $this->repository->timezone( $location );
		$today    = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$from     = '' === $from || $from < $today ? $today : $from;
		$days     = max( 1, min( self::MAX_DAYS, $days ) );

		$prepared = $this->prepare( $basket );
		if ( null === $prepared ) {
			return null;
		}
		list( $people, $specs, $eligible, $leads ) = $prepared;
		list( $rules, $staff_rules )               = self::rules_for( $leads, $people );

		$paused   = BusyControls::salon_paused( $now );
		$everyone = array() === $eligible ? array() : array_values( array_intersect( $eligible[0], ...$eligible ) );
		$forced   = $staff_id > 0 && in_array( $staff_id, $everyone, true ) ? $staff_id : null;
		$engine   = new CachedAvailability( $this->repository, $rules, $this->cache, $staff_rules );
		$out      = array();
		$next     = null;
		$extra    = null;
		$current  = new DateTimeImmutable( $from . ' 12:00:00', $zone );
		/**
		 * Filters the slot search before Free runs it: return the dates and starts to show instead (a party, class
		 * sessions, a series' first dates), as `array{days: array, extra?: array}` in the shape of this route's
		 * `days`, or null to let Free search. Free checks the shape and keeps only well-formed rows; `extra` reaches
		 * the widget's add-on slots as plain data.
		 *
		 * @since 1.5.0
		 *
		 * @param array|null  $answer  Null.
		 * @param SlotRequest $request The search, with each line's spec and eligible staff.
		 */
		$answer = $paused ? null : apply_filters( 'logicweft_salon/booking/search', null, new SlotRequest( $basket, $staff_id, $from, $days, $options, $location, $now, $specs, $eligible, $rules, $staff_rules, $this->repository ) );
		if ( is_array( $answer ) ) {
			$out   = ExtensionData::days( $answer['days'] ?? array(), $from, $days );
			$extra = ExtensionData::extra( $answer['extra'] ?? array() );
			foreach ( $out as $day ) {
				$next = $next ?? ( $day['slots'][0]['start'] ?? null );
			}
		}
		for ( $i = 0; null === $extra && $i < $days; $i++ ) {
			$date  = $current->modify( "+{$i} day" )->format( 'Y-m-d' );
			$slots = $paused || ( $staff_id > 0 && null === $forced )
				? array()
				: $engine->day( $location, $date, $specs, $eligible, $forced, $now );
			$rows  = array();
			foreach ( $slots as $slot ) {
				$rows[] = array(
					'start' => gmdate( 'c', $slot['start'] ),
					'end'   => gmdate( 'c', $slot['end'] ),
					'staff' => $slot['staff'],
				);
				$next   = $next ?? gmdate( 'c', $slot['start'] );
			}
			$out[] = array(
				'date'  => $date,
				'slots' => $rows,
			);
		}

		$staff = array();
		foreach ( $people as $member ) {
			if ( ! in_array( $member->id, $everyone, true ) || ! $member->show_on_website ) {
				continue;
			}
			$photo   = $member->photo_id ? wp_get_attachment_image_url( $member->photo_id, 'thumbnail' ) : '';
			$staff[] = array(
				'id'    => $member->id,
				'name'  => $member->display_name,
				'level' => $member->level,
				'photo' => is_string( $photo ) ? $photo : '',
			);
		}

		$processing = false;
		foreach ( $specs as $spec ) {
			$processing = $processing || $spec->timing->has_gap();
		}
		return array(
			'timezone'   => $zone->getName(),
			'today'      => $today,
			'staff'      => $staff,
			'processing' => $processing,
			'paused'     => $paused,
			'next'       => $next,
			'days'       => $out,
		) + ( null === $extra ? array() : array( 'extra' => $extra ) );
	}

	/**
	 * The engine's slot at one start, re-read now (plan B4: a booking re-checks its time before it commits).
	 *
	 * `staff` is, for one service, every staff member free at the start; for a basket, the staff member per service
	 * in chain order. `order` maps chain position to basket position.
	 *
	 * @param array<int, array{service: int, variant?: int, addons?: int[]}> $basket   Lines in basket order.
	 * @param int                                                            $staff_id Staff asked for, 0 for anyone.
	 * @param int                                                            $start    Start, UTC seconds.
	 * @param int|null                                                       $now      Current instant, for tests.
	 * @return array{start: int, end: int, staff: int[], resources: int[], order: int[], specs: ServiceSpec[], location: int}|null Null when
	 *         a line is not bookable or the start is not free.
	 */
	public function match( array $basket, int $staff_id, int $start, ?int $now = null ): ?array {
		$prepared = $this->prepare( $basket );
		if ( null === $prepared || array() === $basket || BusyControls::salon_paused( $now ) ) {
			return null;
		}
		list( $people, $specs, $eligible, $leads ) = $prepared;
		list( $rules, $staff_rules )               = self::rules_for( $leads, $people );
		$location                                  = LocationRepository::primary()->id;
		$date                                      = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $this->repository->timezone( $location ) )->format( 'Y-m-d' );
		$engine                                    = new Availability( $this->repository, $rules, $staff_rules );
		foreach ( $engine->day( $location, $date, $specs, $eligible, $staff_id > 0 ? $staff_id : null, $now ?? time() ) as $slot ) {
			if ( $slot['start'] === $start ) {
				return $slot + array(
					'order'    => count( $specs ) > 1 ? array_keys( ChainSearch::order( $specs ) ) : array( 0 ),
					'specs'    => $specs,
					'location' => $location,
				);
			}
		}
		return null;
	}

	/**
	 * Each line's spec and eligible staff, as the slot search sees them (a waitlist entry's basket, ADR-074); null
	 * when a line is not bookable online.
	 *
	 * @param array<int, array{service: int, variant?: int, addons?: int[]}> $basket Lines in basket order.
	 * @return array{0: ServiceSpec[], 1: array<int[]>}|null
	 */
	public function specs_for( array $basket ): ?array {
		$prepared = array() === $basket ? null : $this->prepare( $basket );
		return null === $prepared ? null : array( $prepared[1], $prepared[2] );
	}

	/**
	 * Bookable staff, specs and eligible staff per line; null when a line is not bookable online. Paused and
	 * 86'd staff, services and add-ons are not bookable online (ADR-026).
	 *
	 * @param array<int, array{service: int, variant?: int, addons?: int[]}> $basket Lines in basket order.
	 * @return array{0: StaffProfile[], 1: ServiceSpec[], 2: array<int[]>, 3: array<int|null>}|null
	 */
	private function prepare( array $basket ): ?array {
		$held     = BusyControls::held( BusyRules::STAFF );
		$people   = array_values(
			array_filter(
				$this->staff->all( true ),
				static fn( StaffProfile $s ): bool => $s->online_bookable && ! in_array( $s->id, $held, true )
			)
		);
		$services = BusyControls::held( BusyRules::SERVICE );
		$addons   = BusyControls::held( BusyRules::ADDON );
		$specs    = array();
		$eligible = array();
		$leads    = array();
		foreach ( $basket as $line ) {
			if ( in_array( (int) $line['service'], $services, true ) || array() !== array_intersect( array_map( 'intval', $line['addons'] ?? array() ), $addons ) ) {
				return null;
			}
			$built = $this->spec( $line, $people );
			if ( null === $built ) {
				return null;
			}
			$specs[]    = $built[0];
			$eligible[] = $built[1];
			$leads[]    = $built[2];
		}
		return array( $people, $specs, $eligible, $leads );
	}

	/**
	 * One line's spec and the staff who can do it; null when it is not bookable online.
	 *
	 * @param array{service: int, variant?: int, addons?: int[]} $line   Basket line.
	 * @param StaffProfile[]                                     $people Bookable staff at the location.
	 * @return array{0: ServiceSpec, 1: int[], 2: int|null}|null
	 */
	private function spec( array $line, array $people ): ?array {
		$product = wc_get_product( (int) $line['service'] );
		if ( ! $product instanceof ServiceProduct || 'publish' !== $product->get_status() || ! $product->get_online_bookable() ) {
			return null;
		}
		$minutes = $product->get_duration();
		$variant = (int) ( $line['variant'] ?? 0 );
		if ( $variant > 0 ) {
			$variation = wc_get_product( $variant );
			if ( ! $variation instanceof WC_Product_Variation || $variation->get_parent_id() !== $product->get_id() ) {
				return null;
			}
			$meta    = $variation->get_meta( ServiceProduct::META_DURATION );
			$minutes = is_numeric( $meta ) ? (int) $meta : $minutes;
		}
		$extra = 0;
		foreach ( array_unique( array_map( 'intval', $line['addons'] ?? array() ) ) as $addon_id ) {
			$addon = wc_get_product( $addon_id );
			if ( $addon instanceof AddonProduct && 'publish' === $addon->get_status() && in_array( $product->get_id(), $addon->get_allowed_services(), true ) ) {
				$extra += $addon->get_extra_minutes();
			}
		}

		$overrides = array();
		$eligible  = array();
		foreach ( $people as $member ) {
			$skill = $member->skill( $product->get_id() );
			if ( null === $skill ) {
				continue;
			}
			$eligible[] = $member->id;
			if ( null !== $skill->duration && 0 === $variant ) {
				$overrides[ $member->id ] = new StaffOverride( new ServiceTiming( ( $skill->duration + $extra ) * MINUTE_IN_SECONDS ) );
			}
		}
		$spec = new ServiceSpec(
			new ServiceTiming( ( $minutes + $extra ) * MINUTE_IN_SECONDS ),
			'0',
			$product->get_buffer_before() * MINUTE_IN_SECONDS,
			$product->get_buffer_after() * MINUTE_IN_SECONDS,
			array(),
			null,
			1,
			$overrides
		);
		/**
		 * Filters the schedule inputs of one basket line before the slot search (Pro adds processing gaps,
		 * resources and multi-staff services here).
		 *
		 * @since 1.0.0
		 *
		 * @param ServiceSpec    $spec    Spec.
		 * @param ServiceProduct $product Service.
		 * @param array          $line    Basket line.
		 */
		$filtered = apply_filters( 'logicweft_salon/booking/service_spec', $spec, $product, $line );
		return array( self::spec_or( $filtered, $spec ), $eligible, $product->get_lead_time() );
	}

	/**
	 * A service's spec as add-ons fill it (team, room, processing gap), without per-staff overrides or add-ons: what
	 * a front-desk booking of the service needs (ADR-069).
	 *
	 * @param ServiceProduct $product Service.
	 */
	public static function service_spec( ServiceProduct $product ): ServiceSpec {
		$spec = new ServiceSpec(
			new ServiceTiming( max( 1, $product->get_duration() ) * MINUTE_IN_SECONDS ),
			'0',
			$product->get_buffer_before() * MINUTE_IN_SECONDS,
			$product->get_buffer_after() * MINUTE_IN_SECONDS
		);
		/**
		 * This filter is documented in src/Booking/SlotFinder.php
		 *
		 * @since 1.0.0
		 */
		$filtered = apply_filters(
			'logicweft_salon/booking/service_spec',
			$spec,
			$product,
			array(
				'service' => $product->get_id(),
				'variant' => 0,
				'addons'  => array(),
			)
		);
		return self::spec_or( $filtered, $spec );
	}

	/**
	 * A filtered value when it is a ServiceSpec, else the unfiltered one.
	 *
	 * @param mixed       $value    Filtered value.
	 * @param ServiceSpec $fallback Unfiltered spec.
	 */
	private static function spec_or( mixed $value, ServiceSpec $fallback ): ServiceSpec {
		return $value instanceof ServiceSpec ? $value : $fallback;
	}
}
