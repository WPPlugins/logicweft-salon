<?php
/**
 * Business days of a plugin.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

/**
 * Plattivo's BusinessDayService over a DayStore (ADR-003 §2). The plugin provides where each scope's day
 * starts, whether days open automatically, whether a transaction is active, and where `day.opened` goes
 * (its after-commit event bus).
 */
final class BusinessDays {

	/**
	 * Days to roll forward past closed days before giving up.
	 */
	public const MAX_ROLL_DAYS = 7;

	/**
	 * Creates the service.
	 *
	 * @param DayStore                                              $store          Business-day rows.
	 * @param Closure(int): ?DayStart                               $day_start      A scope's time zone and day start; null for an unknown scope.
	 * @param Closure(): bool                                       $auto_open      Whether days open automatically (the plugin's setting).
	 * @param Closure(): bool                                       $in_transaction Whether the plugin's command transaction is active.
	 * @param Closure(string, int, int, array<string, mixed>): void $on_event       Records an event (type, scope, day row id, payload) for after commit.
	 */
	public function __construct(
		private readonly DayStore $store,
		private readonly Closure $day_start,
		private readonly Closure $auto_open,
		private readonly Closure $in_transaction,
		private readonly Closure $on_event,
	) {
	}

	/**
	 * The store, for the close sequence and alerts.
	 */
	public function store(): DayStore {
		return $this->store;
	}

	/**
	 * Business date of an instant for a scope (no row lookup, never opens a day).
	 *
	 * @param int               $scope Scope.
	 * @param DateTimeImmutable $at    Instant.
	 * @throws InvalidArgumentException On an unknown scope.
	 */
	public function business_date( int $scope, DateTimeImmutable $at ): string {
		$start = $this->start( $scope );
		return BusinessDate::for_instant( $at, $start->timezone, $start->day_start );
	}

	/**
	 * The business day work at `$at` belongs to: a closed day rolls forward to the next date (up to 7), and a
	 * day without a row opens when auto-open is on, recording `day.opened` once. Must run inside the plugin's
	 * command transaction, so the event is flushed after that commit.
	 *
	 * @param int               $scope Scope.
	 * @param DateTimeImmutable $at    Instant.
	 * @throws LogicException When no transaction is active.
	 * @throws InvalidArgumentException On an unknown scope.
	 */
	public function resolve_for( int $scope, DateTimeImmutable $at ): BusinessDayResolution {
		if ( ! ( $this->in_transaction )() ) {
			throw new LogicException( 'BusinessDays::resolve_for() must run inside the command transaction.' );
		}
		$date = $this->business_date( $scope, $at );

		for ( $i = 0; $i < self::MAX_ROLL_DAYS; $i++ ) {
			$state = $this->store->state( $scope, $date );
			if ( DayStore::CLOSED === $state ) {
				$date = ( new DateTimeImmutable( $date ) )->modify( '+1 day' )->format( 'Y-m-d' );
				continue;
			}
			if ( DayStore::OPEN === $state ) {
				return new BusinessDayResolution( $date, true, false );
			}
			if ( true !== ( $this->auto_open )() ) {
				return new BusinessDayResolution( $date, false, false );
			}

			// A concurrent request may win the insert; the unique key keeps one row either way.
			$day_id = $this->store->open( $scope, $date, null, $at->getTimestamp() );
			if ( null !== $day_id ) {
				( $this->on_event )( 'day.opened', $scope, $day_id, array( 'business_date' => $date ) );
			}
			return new BusinessDayResolution( $date, true, null !== $day_id );
		}

		return new BusinessDayResolution( $date, false, false );
	}

	/**
	 * When the next business day starts: the scope's day start after the business date of `$at`, in UTC.
	 *
	 * @param int               $scope Scope.
	 * @param DateTimeImmutable $at    Instant.
	 * @throws InvalidArgumentException On an unknown scope.
	 */
	public function next_start( int $scope, DateTimeImmutable $at ): DateTimeImmutable {
		$start = $this->start( $scope );
		$date  = BusinessDate::for_instant( $at, $start->timezone, $start->day_start );
		$next  = new DateTimeImmutable( $date . ' ' . $start->day_start, $start->timezone );
		return $next->modify( '+1 day' )->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Whether a day is closed (Free refuses edits to a closed day, ADR-003 resolved 2).
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 */
	public function is_closed( int $scope, string $business_date ): bool {
		return DayStore::CLOSED === $this->store->state( $scope, $business_date );
	}

	/**
	 * A scope's day start.
	 *
	 * @param int $scope Scope.
	 * @throws InvalidArgumentException On an unknown scope.
	 */
	private function start( int $scope ): DayStart {
		$start = ( $this->day_start )( $scope );
		if ( null === $start ) {
			throw new InvalidArgumentException( 'Unknown scope.' );
		}
		return $start;
	}
}
