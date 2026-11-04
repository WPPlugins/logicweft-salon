<?php
/**
 * Closes a business day.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use Closure;
use DateTimeImmutable;

/**
 * Plattivo's CloseDay (ADR-061) over ledger sources (ADR-003 §3). In the plugin's transaction: refuse a closed
 * day; create the row if no work opened it; run the checks (a block stops the close unless its override is
 * set); build the summary from every source; close with a guarded update; let each source mark what it
 * counted; write the audit entry and record `day.closed` for after commit. The capability check, the REST
 * route, printing and email stay with the plugin.
 */
final class DayClose {

	/**
	 * Sources, built on first use.
	 *
	 * @var LedgerSources|null
	 */
	private ?LedgerSources $registry = null;

	/**
	 * Creates the service.
	 *
	 * @param BusinessDays                                                            $days        Business days.
	 * @param AuditWriter                                                             $audit       Audit writer.
	 * @param Closure(LedgerSources): void                                            $register_sources Registers the plugin's sources and fires its hook for add-ons.
	 * @param Closure(Closure(): mixed): mixed                                        $transaction Runs a callback in the plugin's transaction (commits, or rolls back on an exception).
	 * @param Closure(string, int, int, array<string, mixed>): void                   $on_event    Records an event (type, scope, day row id, payload) for after commit.
	 * @param Closure(array<string, mixed>): array<string, mixed>|null                $headline    Totals for the audit entry and the event (e.g. sales, orders); none by default.
	 * @param Closure(array<string, array<string, mixed>>): array<string, mixed>|null $compose The stored summary from the sections keyed by source id; the sections themselves by default. Plattivo keeps its flat summary shape with it.
	 */
	public function __construct(
		private readonly BusinessDays $days,
		private readonly AuditWriter $audit,
		private readonly Closure $register_sources,
		private readonly Closure $transaction,
		private readonly Closure $on_event,
		private readonly ?Closure $headline = null,
		private readonly ?Closure $compose = null,
	) {
	}

	/**
	 * The sources.
	 */
	public function sources(): LedgerSources {
		if ( null === $this->registry ) {
			$this->registry = new LedgerSources();
			( $this->register_sources )( $this->registry );
		}
		return $this->registry;
	}

	/**
	 * Every source's checks for a day.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @return list<Check>
	 */
	public function checks( int $scope, string $business_date ): array {
		$checks = array();
		foreach ( $this->sources()->all() as $source ) {
			foreach ( $source->checks( $scope, $business_date ) as $check ) {
				$checks[] = $check;
			}
		}
		return $checks;
	}

	/**
	 * The summary of a day as it stands: every source's section, keyed by source id, through `compose` when given.
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>
	 */
	public function summary( int $scope, string $business_date ): array {
		$summary = array();
		foreach ( $this->sources()->all() as $id => $source ) {
			$summary[ $id ] = $source->summary( $scope, $business_date );
		}
		return null === $this->compose ? $summary : ( $this->compose )( $summary );
	}

	/**
	 * What the close screen shows: the stored summary of a closed day, or the checks and a live summary of an
	 * open one (nothing is marked).
	 *
	 * @param int    $scope         Scope.
	 * @param string $business_date Y-m-d.
	 * @return array{business_date: string, state: string, checks: list<array<string, mixed>>, summary: array<string, mixed>}
	 * @throws DayCloseConflict On a malformed date.
	 */
	public function preview( int $scope, string $business_date ): array {
		self::check_date( $business_date );
		$row = $this->days->store()->find( $scope, $business_date );
		if ( null !== $row && DayStore::CLOSED === ( $row['state'] ?? null ) ) {
			$stored = json_decode( (string) ( $row['summary_json'] ?? '' ), true );
			return array(
				'business_date' => $business_date,
				'state'         => DayStore::CLOSED,
				'checks'        => array(),
				'summary'       => is_array( $stored ) ? $stored : array(),
			);
		}
		return array(
			'business_date' => $business_date,
			'state'         => DayStore::OPEN,
			'checks'        => array_map( static fn( Check $check ): array => $check->to_array(), $this->checks( $scope, $business_date ) ),
			'summary'       => $this->summary( $scope, $business_date ),
		);
	}

	/**
	 * Closes a day: today's business date or an earlier open one.
	 *
	 * @param AuditContext         $context       Who closes it, where, when.
	 * @param string               $business_date Y-m-d.
	 * @param array<string, mixed> $options       Close options for checks and sources (e.g. carry_forward).
	 * @return array{business_date: string, state: string, day_id: int, summary: array<string, mixed>, checks: list<array<string, mixed>>}
	 * @throws DayCloseConflict When the date is malformed or in the future, the day is closed, or a check blocks.
	 */
	public function close( AuditContext $context, string $business_date, array $options = array() ): array {
		self::check_date( $business_date );
		if ( $business_date > $this->days->business_date( $context->scope_id, $context->now ) ) {
			$conflict = new DayCloseConflict( DayCloseConflict::NOT_STARTED, array( 'business_date' => $business_date ) ); // Its message is a fixed literal; the data is never printed.
			throw $conflict;
		}

		$result = ( $this->transaction )(
			function () use ( $context, $business_date, $options ): array {
				$store = $this->days->store();
				$scope = $context->scope_id;
				$now   = $context->now->getTimestamp();
				$row   = $store->find( $scope, $business_date );
				if ( null !== $row && DayStore::CLOSED === ( $row['state'] ?? null ) ) {
					$conflict = new DayCloseConflict( DayCloseConflict::CLOSED, array( 'business_date' => $business_date ) ); // Its message is a fixed literal; the data is never printed.
					throw $conflict;
				}
				$day_id   = null === $row ? $store->open( $scope, $business_date, $context->user_id > 0 ? $context->user_id : null, $now ) : (int) $row['id'];
				$day_id ??= (int) ( $store->find( $scope, $business_date )['id'] ?? 0 );

				$checks   = $this->checks( $scope, $business_date );
				$blocking = array_values( array_filter( $checks, static fn( Check $check ): bool => $check->blocks( $options ) ) );
				if ( array() !== $blocking ) {
					$conflict = new DayCloseConflict( DayCloseConflict::BLOCKED, array( 'checks' => array_map( static fn( Check $check ): array => $check->to_array(), $blocking ) ) ); // Its message is a fixed literal; the data is never printed.
					throw $conflict;
				}

				$summary = $this->summary( $scope, $business_date );
				if ( ! $store->close_if_open( $scope, $business_date, (string) wp_json_encode( $summary ), $context->user_id, $now ) ) {
					$conflict = new DayCloseConflict( DayCloseConflict::CLOSED, array( 'business_date' => $business_date ) ); // Its message is a fixed literal; the data is never printed.
					throw $conflict;
				}
				foreach ( $this->sources()->all() as $source ) {
					$source->close( $scope, $business_date, $options );
				}

				$headline = array( 'business_date' => $business_date ) + ( null === $this->headline ? array() : ( $this->headline )( $summary ) );
				$this->audit->record( $context, 'day_closed', 'business_day', $day_id, array( 'state' => DayStore::OPEN ), array( 'state' => DayStore::CLOSED ) + $headline );
				( $this->on_event )( 'day.closed', $scope, $day_id, $headline );

				return array(
					'business_date' => $business_date,
					'state'         => DayStore::CLOSED,
					'day_id'        => $day_id,
					'summary'       => $summary,
					'checks'        => array_map( static fn( Check $check ): array => $check->to_array(), $checks ),
				);
			}
		);
		return $result;
	}

	/**
	 * Refuses a date that is not a real Y-m-d date.
	 *
	 * @param string $business_date Date.
	 * @throws DayCloseConflict When it is not.
	 */
	private static function check_date( string $business_date ): void {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $business_date );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $business_date ) {
			$conflict = new DayCloseConflict( DayCloseConflict::INVALID_DATE, array( 'business_date' => $business_date ) ); // Its message is a fixed literal; the data is never printed.
			throw $conflict;
		}
	}
}
