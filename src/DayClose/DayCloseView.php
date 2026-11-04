<?php
/**
 * The close screen's data.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use DateTimeImmutable;

/**
 * Turns the core's preview or close result into what the Operator App shows: formatted money, worded checks.
 */
final class DayCloseView {

	/**
	 * Builds the view.
	 *
	 * @param int                  $location_id Location.
	 * @param array<string, mixed> $result      DayClose::preview() or close().
	 * @return array<string, mixed>
	 */
	public static function build( int $location_id, array $result ): array {
		$summary = is_array( $result['summary'] ?? null ) ? $result['summary'] : array();
		$money   = is_array( $summary[ MoneySource::ID ] ?? null ) ? $summary[ MoneySource::ID ] : array();
		$appts   = is_array( $summary[ AppointmentsSource::ID ] ?? null ) ? $summary[ AppointmentsSource::ID ] : array();
		$date    = (string) $result['business_date'];
		$zone    = DayLock::zone( $location_id );
		$counts  = array();
		foreach ( array( 'total', 'done', 'no_show', 'cancelled', 'open', 'walk_ins' ) as $key ) {
			$counts[ $key ] = (int) ( $appts[ $key ] ?? 0 );
		}
		$payments = array();
		foreach ( (array) ( $money['payments'] ?? array() ) as $payment ) {
			$payments[] = array(
				'label'      => (string) $payment['label'],
				'orders'     => (int) ( $payment['orders'] ?? 0 ),
				'amountText' => self::price( (string) $payment['amount'] ),
			);
		}
		$checks = array();
		foreach ( (array) ( $result['checks'] ?? array() ) as $check ) {
			$checks[] = array(
				'id'       => (string) $check['id'],
				'severity' => (string) $check['severity'],
				'count'    => (int) $check['count'],
				'label'    => self::label( (string) $check['id'], (int) $check['count'] ),
				'items'    => array_map(
					static fn( array $item ): array => array(
						'id'      => (int) $item['id'],
						'client'  => (string) $item['client'],
						'time'    => wp_date( (string) get_option( 'time_format' ), (int) $item['start'], $zone ),
						'dueText' => self::price( (string) $item['due'] ),
					),
					(array) $check['items']
				),
				'override' => $check['override'],
			);
		}
		return array(
			'date'            => $date,
			'dateText'        => wp_date( (string) get_option( 'date_format' ), ( new DateTimeImmutable( $date . ' 12:00', $zone ) )->getTimestamp(), $zone ),
			'today'           => DayCloser::today( $location_id ),
			'state'           => (string) $result['state'],
			'counts'          => $counts,
			'salesText'       => self::price( (string) ( $money['sales'] ?? '0' ) ),
			'outstandingText' => self::price( (string) ( $money['outstanding'] ?? '0' ) ),
			'refundsText'     => self::price( (string) ( $money['refunds']['amount'] ?? '0' ) ),
			'payments'        => $payments,
			'checks'          => $checks,
			'emailed'         => true === ( $result['emailed'] ?? false ),
		);
	}

	/**
	 * A check's sentence.
	 *
	 * @param string $id    Check id.
	 * @param int    $count How many.
	 */
	private static function label( string $id, int $count ): string {
		return match ( $id ) {
			/* translators: %d: number of clients. */
			'in_progress' => 0 === $count ? __( 'No one is still in the salon', 'logicweft-salon' ) : sprintf( _n( '%d client is still in the salon: finish them first', '%d clients are still in the salon: finish them first', $count, 'logicweft-salon' ), $count ),
			/* translators: %d: number of tickets. */
			'unpaid'      => 0 === $count ? __( 'All tickets paid', 'logicweft-salon' ) : sprintf( _n( '%d ticket unpaid: take payment or mark as due', '%d tickets unpaid: take payment or mark as due', $count, 'logicweft-salon' ), $count ),
			/* translators: %d: number of appointments. */
			'not_arrived' => 0 === $count ? __( 'All appointments resolved', 'logicweft-salon' ) : sprintf( _n( '%d booking never arrived: it stays as booked', '%d bookings never arrived: they stay as booked', $count, 'logicweft-salon' ), $count ),
			default       => $id,
		};
	}

	/**
	 * Plain-text price in the store currency.
	 *
	 * @param string $amount Decimal.
	 */
	private static function price( string $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
