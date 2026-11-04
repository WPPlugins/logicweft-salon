<?php
/**
 * A salon location.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Locations;

use DateTimeZone;
use Exception;
use LogicWeft\Salon\Scheduling\BusinessHours;

/**
 * One `logicweft_salon_locations` row. Free has exactly one (ADR-007).
 */
final class Location {

	/**
	 * Creates it.
	 *
	 * @param int           $id        Row id.
	 * @param string        $name      Name.
	 * @param string        $address   Address.
	 * @param string        $timezone  IANA time zone; empty means the site's.
	 * @param string        $tax_class WooCommerce tax class slug; empty is the standard class.
	 * @param BusinessHours $hours     Hours, closures and holidays.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $address,
		public readonly string $timezone,
		public readonly string $tax_class,
		public readonly BusinessHours $hours
	) {}

	/**
	 * The zone its times are shown in: its own, else the given site zone.
	 *
	 * @param DateTimeZone $site The site's zone (`wp_timezone()`).
	 */
	public function zone( DateTimeZone $site ): DateTimeZone {
		if ( '' === $this->timezone ) {
			return $site;
		}
		try {
			return new DateTimeZone( $this->timezone );
		} catch ( Exception ) {
			return $site;
		}
	}
}
