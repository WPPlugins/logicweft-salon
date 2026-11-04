<?php
/**
 * My Account settings (plan B7, ADR-031).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * The My Account appointments tab: its URL slug and whether past visits offer rebooking.
 */
final class AccountSettings {

	/**
	 * Slug of the My Account endpoint.
	 */
	public const ENDPOINT = 'account_endpoint';

	/**
	 * Whether past visits show "Rebook".
	 */
	public const REBOOK = 'account_rebook';

	/**
	 * The endpoint slug, never empty.
	 */
	public static function endpoint(): string {
		$slug = sanitize_title( (string) Settings::get( self::ENDPOINT ) );
		return '' !== $slug ? $slug : 'appointments';
	}

	/**
	 * Whether rebooking is offered.
	 */
	public static function rebook(): bool {
		return (bool) Settings::get( self::REBOOK );
	}
}
