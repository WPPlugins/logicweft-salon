<?php
/**
 * One staff member's duration and price for a service (ADR-006).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * Null fields inherit the service's value.
 */
final class StaffOverride {

	/**
	 * Price as a decimal string, or null to inherit.
	 *
	 * @var string|null
	 */
	public readonly ?string $price;

	/**
	 * Creates the override.
	 *
	 * @param ServiceTiming|null $timing Full timing (all phases), or null to inherit.
	 * @param string|null        $price  Decimal price string, or null to inherit.
	 */
	public function __construct(
		public readonly ?ServiceTiming $timing = null,
		?string $price = null
	) {
		$this->price = null === $price ? null : Money::decimal( $price );
	}
}
