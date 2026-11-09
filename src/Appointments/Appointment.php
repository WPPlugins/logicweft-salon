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

	public const KIND_APPOINTMENT = 'appointment';
	public const KIND_CLASS       = 'class';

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
	 * @param AppointmentItem[] $items          Service lines (the lead stylist's rows).
	 * @param AppointmentItem[] $assists        Assisting stylists' rows of team services (ADR-069).
	 * @param int|null          $group_id       Group (the lead appointment) or class session, else null.
	 * @param string            $kind           self::KIND_APPOINTMENT or self::KIND_CLASS.
	 * @param int               $seats          Places booked (a class), else 1.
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
		public readonly array $assists = array(),
		public readonly ?int $group_id = null,
		public readonly string $kind = self::KIND_APPOINTMENT,
		public readonly int $seats = 1,
	) {
	}

	/**
	 * The same fields with another status (a draft's initial status, ADR-070 §4).
	 *
	 * @param string $status Status.
	 */
	public function with_status( string $status ): self {
		return new self( $this->id, $this->order_id, $this->location_id, $this->start_at, $this->end_at, $status, $this->source, $this->client_id, $this->staff_id, $this->resource_id, $this->series_id, $this->client_notes, $this->internal_notes, $this->items, $this->assists, $this->group_id, $this->kind, $this->seats );
	}

	/**
	 * Every stylist on the appointment: the lead first, then assisting stylists, once each.
	 *
	 * @return int[]
	 */
	public function team(): array {
		$ids = null === $this->staff_id ? array() : array( $this->staff_id );
		foreach ( array_merge( $this->items, $this->assists ) as $item ) {
			if ( null !== $item->staff_id ) {
				$ids[] = $item->staff_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The first room or device the appointment holds, or null.
	 */
	public function room(): ?int {
		foreach ( $this->items as $item ) {
			if ( null !== $item->resource_id ) {
				return $item->resource_id;
			}
		}
		return $this->resource_id;
	}
}
