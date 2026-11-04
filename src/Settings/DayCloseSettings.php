<?php
/**
 * Day close settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Day close settings and their defaults (spec "Reports and day close", ADR-038), registered through
 * `logicweft_salon/settings/register`.
 */
final class DayCloseSettings {

	/**
	 * Whether closing a day emails its summary to the site's admin address.
	 */
	public const EMAIL = 'day_close_email';

	/**
	 * Hooks the defaults.
	 */
	public static function register(): void {
		add_filter( 'logicweft_salon/settings/register', array( self::class, 'defaults' ) );
	}

	/**
	 * Adds the defaults.
	 *
	 * @param array<string, mixed> $defaults Setting key => default.
	 * @return array<string, mixed>
	 */
	public static function defaults( array $defaults ): array {
		return $defaults + array( self::EMAIL => true );
	}

	/**
	 * Whether the summary is emailed.
	 */
	public static function email(): bool {
		return false !== Settings::get( self::EMAIL );
	}
}
