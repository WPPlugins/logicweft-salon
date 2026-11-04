<?php
/**
 * One cell row of the skills matrix.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Staff;

use InvalidArgumentException;
use LogicWeft\Salon\Products\Minutes;

/**
 * A service the stylist can do, with optional per-staff duration (minutes) and price (a decimal string, never a
 * float) overrides (spec "Staff management", Profiles).
 */
final class Skill {

	/**
	 * Creates the skill.
	 *
	 * @param int         $service_id `salon_service` product id.
	 * @param int|null    $duration   Duration override in minutes, or null for the service's.
	 * @param string|null $price      Price override, or null for the service's.
	 *
	 * @throws InvalidArgumentException On a bad id, duration or price.
	 */
	public function __construct(
		public readonly int $service_id,
		public readonly ?int $duration = null,
		public readonly ?string $price = null
	) {
		if ( $service_id < 1 ) {
			$error = new InvalidArgumentException( 'Service id must be positive.' );
			throw $error;
		}
		if ( null !== $duration && ( $duration < 1 || $duration > Minutes::MAX ) ) {
			$error = new InvalidArgumentException( 'Duration override is out of range.' );
			throw $error;
		}
		if ( null !== $price && 1 !== preg_match( '/^\d{1,12}(\.\d{1,4})?$/', $price ) ) {
			$error = new InvalidArgumentException( 'Price override must be a decimal string.' );
			throw $error;
		}
	}

	/**
	 * For skills_json.
	 *
	 * @return array{service_id: int, duration: int|null, price: string|null}
	 */
	public function to_array(): array {
		return array(
			'service_id' => $this->service_id,
			'duration'   => $this->duration,
			'price'      => $this->price,
		);
	}

	/**
	 * From skills_json; null when the entry is malformed.
	 *
	 * @param mixed $row Decoded entry.
	 */
	public static function from_array( mixed $row ): ?self {
		if ( ! is_array( $row ) || ! is_int( $row['service_id'] ?? null ) ) {
			return null;
		}
		try {
			return new self(
				$row['service_id'],
				is_int( $row['duration'] ?? null ) ? $row['duration'] : null,
				is_string( $row['price'] ?? null ) ? $row['price'] : null
			);
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}
}
