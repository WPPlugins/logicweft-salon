<?php
/**
 * One service line of an appointment.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use DateTimeImmutable;

/**
 * A `logicweft_salon_appointment_items` row; times are UTC. A team service has one row per stylist: the lead's row
 * carries the order line and the room, each assisting stylist's row has the same line and times with the role `assist`
 * (ADR-069).
 */
final class AppointmentItem {

	public const LEAD   = 'lead';
	public const ASSIST = 'assist';

	/**
	 * Constructor.
	 *
	 * @param int               $product_id    Service product.
	 * @param DateTimeImmutable $start_at      Start (UTC).
	 * @param DateTimeImmutable $end_at        End (UTC).
	 * @param int|null          $staff_id      Stylist.
	 * @param int|null          $variation_id  Variation.
	 * @param int|null          $resource_id   Room or chair.
	 * @param int               $buffer_before Minutes before.
	 * @param int               $buffer_after  Minutes after.
	 * @param int|null          $order_item_id WooCommerce line item, once saved.
	 * @param int               $id            Row id, 0 when new.
	 * @param string            $role          self::LEAD or self::ASSIST.
	 * @param int               $gap_start     Processing gap start, minutes after the start (0 when none).
	 * @param int               $gap_end       Processing gap end, minutes after the start (0 when none).
	 */
	public function __construct(
		public readonly int $product_id,
		public readonly DateTimeImmutable $start_at,
		public readonly DateTimeImmutable $end_at,
		public readonly ?int $staff_id = null,
		public readonly ?int $variation_id = null,
		public readonly ?int $resource_id = null,
		public readonly int $buffer_before = 0,
		public readonly int $buffer_after = 0,
		public readonly ?int $order_item_id = null,
		public readonly int $id = 0,
		public readonly string $role = self::LEAD,
		public readonly int $gap_start = 0,
		public readonly int $gap_end = 0,
	) {
	}

	/**
	 * Whether the stylist is free for part of the item (a processing gap).
	 */
	public function has_gap(): bool {
		return $this->gap_end > $this->gap_start;
	}

	/**
	 * The same row for another stylist, as an assisting one. It holds no room: the lead's row does, so a team takes
	 * one place of it.
	 *
	 * @param int $staff_id Stylist.
	 */
	public function assist( int $staff_id ): self {
		return new self( $this->product_id, $this->start_at, $this->end_at, $staff_id, $this->variation_id, null, $this->buffer_before, $this->buffer_after, $this->order_item_id, 0, self::ASSIST, $this->gap_start, $this->gap_end );
	}
}
