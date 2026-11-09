<?php
/**
 * LogicWeft Salon's day close.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use Closure;
use DateTimeImmutable;
use LogicWeft\Salon\Operator\EventRepository;
use LogicWeft\Salon\Settings\DayCloseSettings;
use Throwable;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditWriter;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\BusinessDays;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\DayClose;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\LedgerSources;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\NullAuditStore;

/**
 * The core's DayClose (wc-ops-core ADR-003) with LogicWeft Salon's sources, transaction and events (ADR-038). Free
 * keeps no audit log (NullAuditStore, ADR-003 resolved 1); `day.closed` goes to the change feed after commit,
 * then the summary is emailed to the owner.
 */
final class DayCloser {

	/**
	 * Whether the close transaction is open.
	 *
	 * @var bool
	 */
	private bool $active = false;

	/**
	 * Events recorded inside the transaction, written after commit.
	 *
	 * @var array<int, array{0: string, 1: int, 2: int, 3: array<string, mixed>}>
	 */
	private array $pending = array();

	/**
	 * The core service.
	 *
	 * @var DayClose
	 */
	private DayClose $close;

	/**
	 * Add-ons' checks and closing, holding what the close screen sent them.
	 *
	 * @var AddonsSource
	 */
	private AddonsSource $addons;

	/**
	 * Builds it.
	 */
	public function __construct() {
		$active       = fn(): bool => $this->active;
		$event        = function ( string $type, int $scope, int $id, array $payload ): void {
			$this->pending[] = array( $type, $scope, $id, $payload );
		};
		$days         = new BusinessDays( DayLock::store(), static fn( int $scope ) => DayLock::day_start( $scope ), static fn(): bool => true, $active, $event );
		$this->addons = new AddonsSource();
		$addons       = $this->addons;
		$this->close  = new DayClose(
			$days,
			new AuditWriter( new NullAuditStore(), $days, $active ),
			static function ( LedgerSources $sources ) use ( $addons ): void {
				$appointments = new AppointmentsSource();
				$sources->register( $appointments );
				$sources->register( new MoneySource( $appointments ) );
				$sources->register( $addons );
				/**
				 * Fires when the day close ledger sources are registered (`LogicWeft\Salon\Vendor\WcOpsCore\DayClose\LedgerSource`):
				 * checks, summary sections and what a close marks.
				 *
				 * @since 1.0.0
				 *
				 * @param LedgerSources $sources The registry.
				 */
				do_action( 'logicweft_salon/day_close/sources', $sources );
			},
			Closure::fromCallable( array( $this, 'transaction' ) ),
			$event,
			static fn( array $summary ): array => array( 'sales' => (string) ( $summary[ MoneySource::ID ]['sales'] ?? '0' ) ),
		);
	}

	/**
	 * Today's business date at a location.
	 *
	 * @param int $location_id Location.
	 */
	public static function today( int $location_id ): string {
		return DayLock::business_date( $location_id, new DateTimeImmutable( 'now' ) );
	}

	/**
	 * The close screen's data.
	 *
	 * @param int    $location_id   Location.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>
	 */
	public function preview( int $location_id, string $business_date ): array {
		return $this->close->preview( $location_id, $business_date );
	}

	/**
	 * Closes a day.
	 *
	 * @param int                   $location_id   Location.
	 * @param string                $business_date Y-m-d.
	 * @param bool                  $mark_due      Close with unpaid tickets left due.
	 * @param array<string, string> $input         What the close screen sent for add-ons (a cash count, a note).
	 * @return array<string, mixed> The core's result, plus `emailed`.
	 * @throws \LogicWeft\Salon\Vendor\WcOpsCore\DayClose\DayCloseConflict When the core refuses the close.
	 */
	public function close( int $location_id, string $business_date, bool $mark_due, array $input = array() ): array {
		$this->pending       = array();
		$this->addons->input = $input;
		$result              = $this->close->close(
			new AuditContext( $location_id, get_current_user_id(), new DateTimeImmutable( 'now' ) ),
			$business_date,
			array( AppointmentsSource::MARK_DUE => $mark_due )
		);
		$this->flush();
		return $result + array( 'emailed' => DayCloseSettings::email() && self::email( $location_id, $result ) );
	}

	/**
	 * Reopens a closed day with a reason, so its tickets can change again; it closes again later with a fresh
	 * summary (ADR-067, core ADR-012).
	 *
	 * @param int    $location_id   Location.
	 * @param string $business_date Y-m-d.
	 * @param string $reason        Why.
	 * @return array<string, mixed> The core's result.
	 * @throws \LogicWeft\Salon\Vendor\WcOpsCore\DayClose\DayCloseConflict When the core refuses (not closed, no reason).
	 */
	public function reopen( int $location_id, string $business_date, string $reason ): array {
		$this->pending = array();
		$result        = $this->close->reopen( new AuditContext( $location_id, get_current_user_id(), new DateTimeImmutable( 'now' ) ), $business_date, $reason );
		$this->flush();
		/**
		 * Fires after a closed day was reopened.
		 *
		 * @since 1.4.0
		 *
		 * @param int    $location_id   Location.
		 * @param string $business_date The business date, Y-m-d.
		 * @param string $reason        Why.
		 */
		do_action( 'logicweft_salon/day_close/reopened', $location_id, $business_date, $reason );
		return $result;
	}

	/**
	 * Writes the events the close recorded to the change feed, after its commit.
	 */
	private function flush(): void {
		$events = new EventRepository();
		foreach ( $this->pending as [ $type, $scope, $id, $payload ] ) {
			$events->record( $type, 'business_day', $id, $scope, $payload );
		}
		$this->pending = array();
	}

	/**
	 * Runs a callback in one database transaction.
	 *
	 * @param Closure $work Work.
	 * @return mixed What it returns.
	 * @throws Throwable What it throws, after the rollback.
	 */
	public function transaction( Closure $work ): mixed {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
		$this->active = true;
		try {
			$result = $work();
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
			$this->active  = false;
			$this->pending = array();
			wp_cache_flush();
			throw $e;
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
		$this->active = false;
		return $result;
	}

	/**
	 * Emails the closed day's summary to the site's admin address.
	 *
	 * @param int                  $location_id Location.
	 * @param array<string, mixed> $result      The close result.
	 * @return bool Whether WordPress sent it.
	 */
	private static function email( int $location_id, array $result ): bool {
		$view  = DayCloseView::build( $location_id, $result );
		$lines = array(
			/* translators: %s: date. */
			sprintf( __( 'Day closed: %s', 'logicweft-salon' ), $view['dateText'] ),
			'',
			/* translators: %s: amount. */
			sprintf( __( 'Sales: %s', 'logicweft-salon' ), $view['salesText'] ),
			/* translators: %s: amount. */
			sprintf( __( 'Outstanding: %s', 'logicweft-salon' ), $view['outstandingText'] ),
			/* translators: 1: appointments, 2: done, 3: no-shows, 4: cancelled. */
			sprintf( __( 'Appointments: %1$d (%2$d done, %3$d no-show, %4$d cancelled)', 'logicweft-salon' ), $view['counts']['total'], $view['counts']['done'], $view['counts']['no_show'], $view['counts']['cancelled'] ),
			'',
			__( 'Payments by method', 'logicweft-salon' ),
		);
		foreach ( $view['payments'] as $payment ) {
			$lines[] = $payment['label'] . ': ' . $payment['amountText'];
		}
		/* translators: %s: date. */
		return wp_mail( (string) get_option( 'admin_email' ), sprintf( __( 'Day close summary for %s', 'logicweft-salon' ), $view['dateText'] ), implode( "\n", $lines ) );
	}
}
