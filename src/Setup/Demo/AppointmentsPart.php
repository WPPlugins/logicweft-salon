<?php
/**
 * Demo part: two weeks of appointments.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Demo;

use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentItem;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Notifications\Notifications;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Order;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoPart;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoRecorder;

/**
 * One appointment a stylist on each open day: the 7 days before the seed day finished and paid, the seed day and the
 * 6 after it booked. Orders carry the demo flag; removal deletes only flagged orders and their appointment rows, so
 * an order a real customer placed for a demo service is kept.
 */
final class AppointmentsPart implements DemoPart {

	public const CREATED_VIA = 'logicweft-salon-demo';

	public const DAYS_BACK = 7;

	public const DAYS_AHEAD = 7;

	/**
	 * Part id.
	 */
	public function id(): string {
		return 'appointments';
	}

	/**
	 * Manifest kinds.
	 *
	 * @return list<string>
	 */
	public function kinds(): array {
		return array( 'orders' );
	}

	/**
	 * Creates the appointments.
	 *
	 * @param AuditContext $context  Context.
	 * @param DemoRecorder $recorder Recorder.
	 */
	public function seed( AuditContext $context, DemoRecorder $recorder ): void {
		Setup::quietly(
			function () use ( $context, $recorder ): void {
				$this->book( $context, $recorder );
			}
		);
	}

	/**
	 * Books the two weeks.
	 *
	 * @param AuditContext $context  Context.
	 * @param DemoRecorder $recorder Recorder.
	 */
	private function book( AuditContext $context, DemoRecorder $recorder ): void {
		$location     = LocationRepository::primary();
		$zone         = $location->zone( wp_timezone() );
		$weekly       = $location->hours->to_array()['weekly'];
		$staff        = new StaffRepository();
		$clients      = new ClientRepository();
		$appointments = new AppointmentRepository();
		$client_ids   = Setup::demo_ids( 'clients' );
		$team         = array_values( array_filter( array_map( array( $staff, 'find' ), Setup::demo_ids( 'staff' ) ) ) );
		if ( array() === $client_ids || array() === $team ) {
			return;
		}
		$seed_day = $context->now->setTimezone( $zone )->setTime( 0, 0 );
		$next     = 0;
		for ( $offset = -self::DAYS_BACK; $offset < self::DAYS_AHEAD; $offset++ ) {
			$day   = $seed_day->modify( sprintf( '%+d days', $offset ) );
			$range = $weekly[ (int) $day->format( 'w' ) ][0] ?? null;
			if ( ! is_array( $range ) ) {
				continue;
			}
			$open  = self::at( $day, (string) $range['start'], $zone );
			$close = self::at( $day, (string) $range['end'], $zone );
			foreach ( $team as $i => $member ) {
				$skills = $member->skills;
				if ( array() === $skills ) {
					continue;
				}
				$service = wc_get_product( $skills[ abs( $offset + $i ) % count( $skills ) ]->service_id );
				if ( ! $service instanceof ServiceProduct ) {
					continue;
				}
				$start = $open->modify( '+' . ( 60 + ( $i % 3 ) * 90 ) . ' minutes' );
				$end   = $start->modify( '+' . $service->get_duration() . ' minutes' );
				if ( $end > $close ) {
					continue;
				}
				$client = $clients->find( $client_ids[ $next % count( $client_ids ) ] );
				++$next;
				if ( null === $client ) {
					continue;
				}
				$utc   = new DateTimeZone( 'UTC' );
				$order = new WC_Order();
				$order->set_created_via( self::CREATED_VIA );
				$order->set_billing_first_name( (string) strtok( $client->name, ' ' ) );
				$order->set_billing_last_name( (string) strtok( '' ) );
				$order->set_billing_phone( $client->phone );
				$order->set_status( 'pending' );
				$order->update_meta_data( Setup::demo()->flag()->key(), 'yes' );
				$booked = $appointments->create(
					$order,
					new Appointment(
						0,
						0,
						$location->id,
						$start->setTimezone( $utc ),
						$end->setTimezone( $utc ),
						StatusMachine::CONFIRMED,
						Appointment::SOURCE_PHONE,
						$client->id,
						$member->id,
						items: array( new AppointmentItem( $service->get_id(), $start->setTimezone( $utc ), $end->setTimezone( $utc ), $member->id ) )
					)
				);
				$saved  = wc_get_order( $booked->order_id );
				if ( $saved instanceof WC_Order ) {
					$recorder->flag_object( 'orders', $saved ); // Again after the commit, so the flag survives a retried write.
				} else {
					$recorder->record( 'orders', $booked->order_id );
				}
				if ( $offset < 0 ) {
					foreach ( array( StatusMachine::ARRIVED, StatusMachine::IN_CHAIR, StatusMachine::FINISHED, StatusMachine::PAID ) as $status ) {
						$booked = $appointments->transition( $booked, $status );
					}
					$paid = wc_get_order( $booked->order_id );
					if ( $paid instanceof WC_Order ) {
						$paid->set_created_via( self::CREATED_VIA ); // The reloaded order can come back without it.
						$paid->set_date_paid( $end->getTimestamp() );
						$paid->set_status( 'completed' );
						$paid->save();
					}
				}
			}
		}
	}

	/**
	 * A local wall-clock time on a day.
	 *
	 * @param DateTimeImmutable $day  Local midnight.
	 * @param string            $time "HH:MM".
	 * @param DateTimeZone      $zone Zone.
	 */
	private static function at( DateTimeImmutable $day, string $time, DateTimeZone $zone ): DateTimeImmutable {
		[ $hour, $minute ] = array_map( 'intval', explode( ':', $time ) + array( 0, 0 ) );
		return $day->setTimezone( $zone )->setTime( $hour, $minute );
	}

	/**
	 * Deletes flagged orders, their appointment rows and their reminders.
	 *
	 * @param AuditContext             $context Context.
	 * @param array<string, list<int>> $ids     Ids.
	 */
	public function remove( AuditContext $context, array $ids ): void {
		$flag         = Setup::demo()->flag();
		$appointments = new AppointmentRepository();
		foreach ( $ids['orders'] ?? array() as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order || ! $flag->is_object( $order ) ) {
				continue;
			}
			foreach ( $appointments->for_order( $id ) as $appointment ) {
				Notifications::messenger()->cancel( Notifications::key_prefix( $appointment->id ) );
			}
			$appointments->delete_for_order( $id );
			$order->delete( true );
		}
	}

	/**
	 * How many flagged orders are left.
	 *
	 * @param array<string, list<int>> $ids Ids.
	 */
	public function remaining( array $ids ): int {
		$flag = Setup::demo()->flag();
		return count(
			array_filter(
				$ids['orders'] ?? array(),
				static function ( int $id ) use ( $flag ): bool {
					$order = wc_get_order( $id );
					return $order instanceof WC_Order && $flag->is_object( $order );
				}
			)
		);
	}
}
