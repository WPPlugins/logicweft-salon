<?php
/**
 * A room, chair, bed or device.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Resources;

use DateTimeImmutable;

/**
 * A `logicweft_salon_resources` row. Capacity is how many bookings it takes at once; a service consumes one of the
 * type it declares (ADR-069). `unavailable_until` (UTC) takes it out of use until then (86, "machine down").
 */
final class ResourceRow {

	public const ACTIVE   = 'active';
	public const INACTIVE = 'inactive';

	/**
	 * Constructor.
	 *
	 * @param int                    $id                Row id.
	 * @param int                    $location_id       Location.
	 * @param string                 $name              Name, e.g. "Room 1".
	 * @param string                 $type              Type slug, e.g. "room".
	 * @param int                    $capacity          Bookings at once, 1 or more.
	 * @param string                 $status            self::ACTIVE or self::INACTIVE.
	 * @param DateTimeImmutable|null $unavailable_until Out of use until (UTC), or null.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $location_id,
		public readonly string $name,
		public readonly string $type,
		public readonly int $capacity = 1,
		public readonly string $status = self::ACTIVE,
		public readonly ?DateTimeImmutable $unavailable_until = null,
	) {
	}

	/**
	 * Whether it is active and in use at an instant.
	 *
	 * @param DateTimeImmutable $at Instant.
	 */
	public function usable_at( DateTimeImmutable $at ): bool {
		return self::ACTIVE === $this->status && ( null === $this->unavailable_until || $this->unavailable_until <= $at );
	}
}
