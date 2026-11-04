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
 * A `logicweft_salon_appointment_items` row; times are UTC.
 */
final class AppointmentItem {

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
	) {
	}
}
