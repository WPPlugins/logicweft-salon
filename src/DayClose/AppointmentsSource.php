<?php
/**
 * The day's appointments, for day close.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\Clients\ClientRepository;
use WC_Order;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\Check;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\LedgerSource;

/**
 * Counts the day's appointments and finds open tickets (ADR-038): a client still in the salon blocks the close;
 * a finished, unpaid ticket blocks it unless it is marked due (`mark_due`); a booking nobody resolved warns.
 */
final class AppointmentsSource implements LedgerSource {

	public const ID = 'appointments';

	/**
	 * Close option that lets unpaid tickets stay due.
	 */
	public const MARK_DUE = 'mark_due';

	/**
	 * Statuses of a client still in the salon.
	 */
	private const IN_PROGRESS = array( M::ARRIVED, M::IN_CHAIR );

	/**
	 * Statuses of a booking nobody resolved.
	 */
	private const NOT_ARRIVED = array( M::REQUESTED, M::CONFIRMED, M::REMINDED );

	/**
	 * Builds it.
	 *
	 * @param AppointmentRepository $appointments Repository.
	 */
	public function __construct( private readonly AppointmentRepository $appointments = new AppointmentRepository() ) {
	}

	/**
	 * Source id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * The day's appointments, rescheduled rows left out (their new row counts).
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return Appointment[]
	 */
	public function day( int $scope, string $business_date ): array {
		[ $from, $to ] = DayLock::bounds( $scope, $business_date );
		return array_values( array_filter( $this->appointments->starting_between( $scope, $from, $to ), static fn( Appointment $a ): bool => M::RESCHEDULED !== $a->status ) );
	}

	/**
	 * Pre-close checks.
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return list<Check>
	 */
	public function checks( int $scope, string $business_date ): array {
		$day    = $this->day( $scope, $business_date );
		$pick   = static fn( array $statuses ): array => array_values( array_filter( $day, static fn( Appointment $a ): bool => in_array( $a->status, $statuses, true ) ) );
		$items  = fn( array $found ): array => array_map( fn( Appointment $a ): array => $this->item( $a ), $found );
		$busy   = $pick( self::IN_PROGRESS );
		$unpaid = $pick( array( M::FINISHED ) );
		$booked = $pick( self::NOT_ARRIVED );
		return array(
			new Check( 'in_progress', Check::BLOCK, count( $busy ), $items( $busy ) ),
			new Check( 'unpaid', Check::BLOCK, count( $unpaid ), $items( $unpaid ), self::MARK_DUE ),
			new Check( 'not_arrived', Check::WARN, count( $booked ), $items( $booked ) ),
		);
	}

	/**
	 * Appointment counts.
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>
	 */
	public function summary( int $scope, string $business_date ): array {
		$counts = array(
			'total'     => 0,
			'done'      => 0,
			'no_show'   => 0,
			'cancelled' => 0,
			'open'      => 0,
			'walk_ins'  => 0,
		);
		$due    = array();
		foreach ( $this->day( $scope, $business_date ) as $a ) {
			++$counts['total'];
			$key = match ( true ) {
				in_array( $a->status, array( M::FINISHED, M::PAID, M::CLOSED ), true ) => 'done',
				M::NO_SHOW === $a->status => 'no_show',
				M::CANCELLED === $a->status => 'cancelled',
				default => 'open',
			};
			++$counts[ $key ];
			if ( Appointment::SOURCE_WALK_IN === $a->source ) {
				++$counts['walk_ins'];
			}
			if ( M::FINISHED === $a->status ) {
				$due[] = $this->item( $a );
			}
		}
		return $counts + array( 'due' => $due );
	}

	/**
	 * Nothing to mark: the closed day itself is the lock.
	 *
	 * @param int                  $scope         Location.
	 * @param string               $business_date Y-m-d.
	 * @param array<string, mixed> $options       Close options.
	 */
	public function close( int $scope, string $business_date, array $options ): void {
	}

	/**
	 * Ids, names and numbers of one appointment.
	 *
	 * @param Appointment $a Appointment.
	 * @return array<string, mixed>
	 */
	private function item( Appointment $a ): array {
		$client = null === $a->client_id ? null : ( new ClientRepository() )->find( $a->client_id );
		$order  = wc_get_order( $a->order_id );
		return array(
			'id'     => $a->id,
			'status' => $a->status,
			'client' => null === $client ? '' : $client->name,
			'start'  => $a->start_at->getTimestamp(),
			'due'    => $order instanceof WC_Order && ! $order->is_paid() ? (string) wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) : '0',
		);
	}
}
