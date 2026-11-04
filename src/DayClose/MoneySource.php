<?php
/**
 * The day's money, for day close.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\Check;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\LedgerSource;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\WooMoneySummary;
use LogicWeft\Salon\Vendor\WcOpsCore\Money\Money;

/**
 * The core's WooMoneySummary over the orders of the day's appointments (ADR-038): payments by method title (C8's
 * Cash, Card and UPI labels, or the online gateway), discounts, taxes, refunds, plus what is still outstanding.
 */
final class MoneySource implements LedgerSource {

	public const ID = 'money';

	/**
	 * Builds it.
	 *
	 * @param AppointmentsSource $appointments The day's appointments.
	 */
	public function __construct( private readonly AppointmentsSource $appointments = new AppointmentsSource() ) {
	}

	/**
	 * Source id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * No money checks in Free (cash count is Pro).
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return list<Check>
	 */
	public function checks( int $scope, string $business_date ): array {
		return array();
	}

	/**
	 * The money section.
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>
	 */
	public function summary( int $scope, string $business_date ): array {
		$ids     = array_values( array_unique( array_map( static fn( Appointment $a ): int => $a->order_id, $this->appointments->day( $scope, $business_date ) ) ) );
		$money   = ( new WooMoneySummary( wc_get_price_decimals(), __( 'Shipping', 'logicweft-salon' ) ) )->for_orders( $ids );
		$sales   = Money::zero();
		$pending = Money::zero();
		foreach ( $money['payments'] as $payment ) {
			$sales = $sales->plus( Money::of( $payment['amount'] ) );
		}
		foreach ( $this->appointments->summary( $scope, $business_date )['due'] as $item ) {
			$pending = $pending->plus( Money::of( (string) $item['due'] ) );
		}
		return $money + array(
			'sales'       => $sales->to_decimal( wc_get_price_decimals() ),
			'outstanding' => $pending->to_decimal( wc_get_price_decimals() ),
		);
	}

	/**
	 * Nothing to mark.
	 *
	 * @param int                  $scope         Location.
	 * @param string               $business_date Y-m-d.
	 * @param array<string, mixed> $options       Close options.
	 */
	public function close( int $scope, string $business_date, array $options ): void {
	}
}
