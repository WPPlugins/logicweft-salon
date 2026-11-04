<?php
/**
 * An appointment: a WooCommerce order plus its `logicweft_salon_appointments` row.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use DateTimeImmutable;

/**
 * Read model of one row; change its status only through AppointmentRepository::transition().
 */
final class Appointment {

	public const SOURCE_ONLINE  = 'online';
	public const SOURCE_WALK_IN = 'walk_in';
	public const SOURCE_PHONE   = 'phone';

	/**
	 * Constructor.
	 *
	 * @param int               $id             Row id.
	 * @param int               $order_id       WooCommerce order.
	 * @param int               $location_id    Location.
	 * @param DateTimeImmutable $start_at       Start (UTC).
	 * @param DateTimeImmutable $end_at         End (UTC).
	 * @param string            $status         StatusMachine status.
	 * @param string            $source         Online, walk-in or phone.
	 * @param int|null          $client_id      Client.
	 * @param int|null          $staff_id       Lead stylist.
	 * @param int|null          $resource_id    Room or chair.
	 * @param int|null          $series_id      Recurring series.
	 * @param string            $client_notes   Client notes.
	 * @param string            $internal_notes Internal notes.
	 * @param AppointmentItem[] $items          Service lines.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $order_id,
		public readonly int $location_id,
		public readonly DateTimeImmutable $start_at,
		public readonly DateTimeImmutable $end_at,
		public readonly string $status = StatusMachine::CONFIRMED,
		public readonly string $source = self::SOURCE_ONLINE,
		public readonly ?int $client_id = null,
		public readonly ?int $staff_id = null,
		public readonly ?int $resource_id = null,
		public readonly ?int $series_id = null,
		public readonly string $client_notes = '',
		public readonly string $internal_notes = '',
		public readonly array $items = array(),
	) {
	}
}
