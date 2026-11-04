<?php
/**
 * Client card settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Client card settings and their defaults (spec "Client cards and CRM", ADR-032), registered through
 * `logicweft_salon/settings/register`. The allergy banner itself is `clients_allergy_banner` (MyDaySettings).
 */
final class ClientCardSettings {

	/**
	 * How many visits the card's history lists.
	 */
	public const VISITS_SHOWN = 'client_card_visits_shown';

	/**
	 * How many formulas the Formulas tab lists (spec: "the last three formulas are visible").
	 */
	public const FORMULAS_SHOWN = 'client_card_formulas_shown';

	/**
	 * Visits shown, 1–100.
	 */
	public static function visits_shown(): int {
		return min( 100, max( 1, (int) Settings::get( self::VISITS_SHOWN ) ) );
	}

	/**
	 * Formulas shown, 1–20.
	 */
	public static function formulas_shown(): int {
		return min( 20, max( 1, (int) Settings::get( self::FORMULAS_SHOWN ) ) );
	}
}
