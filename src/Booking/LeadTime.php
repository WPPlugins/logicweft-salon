<?php
/**
 * The lead time field on the service and staff screens (ADR-049).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * Reads a posted lead time: empty means "use the salon's", a whole number of minutes is the override.
 */
final class LeadTime {

	/**
	 * Field schema for the raw posted value.
	 *
	 * @return array<string, mixed>
	 */
	public static function field(): array {
		return array(
			'type' => 'text',
			'max'  => 5,
		);
	}

	/**
	 * A sanitized posted value as minutes; null clears the override, false leaves it as it is (absent or invalid).
	 *
	 * @param mixed $raw Value sanitized with field().
	 */
	public static function parse( mixed $raw ): int|null|false {
		if ( ! is_string( $raw ) ) {
			return false;
		}
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}
		$minutes = Input::sanitize(
			$raw,
			array(
				'type' => 'int',
				'min'  => 0,
				'max'  => ServiceProduct::MAX_LEAD_TIME,
			)
		);
		return $minutes->ok() && is_int( $minutes->value ) ? $minutes->value : false;
	}
}
