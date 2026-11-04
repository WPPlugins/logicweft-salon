<?php
/**
 * Stylist My day settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * My day settings and their defaults (spec "Settings", Clients: allergy banner on/off; ADR-029), registered
 * through `logicweft_salon/settings/register`.
 */
final class MyDaySettings {

	/**
	 * Whether the stylist sees the allergy banner and text on the current client.
	 */
	public const ALLERGY_BANNER = 'clients_allergy_banner';

	/**
	 * How many of the client's latest staff notes My day shows.
	 */
	public const NOTES_SHOWN = 'my_day_notes_shown';

	/**
	 * Whether the allergy banner shows.
	 */
	public static function allergy_banner(): bool {
		return (bool) Settings::get( self::ALLERGY_BANNER );
	}

	/**
	 * Notes shown, 0–10.
	 */
	public static function notes_shown(): int {
		return min( 10, max( 0, (int) Settings::get( self::NOTES_SHOWN ) ) );
	}
}
