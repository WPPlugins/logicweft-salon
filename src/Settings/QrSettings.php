<?php
/**
 * QR link settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * QR join page settings and their defaults (ADR-037), registered through `logicweft_salon/settings/register`.
 */
final class QrSettings {

	/**
	 * Whether visitors may join the walk-in queue from the QR page.
	 */
	public const JOIN_ENABLED = 'qr_join_enabled';

	/**
	 * Joins allowed per minute per IP address.
	 */
	public const JOIN_RATE_LIMIT = 'qr_join_rate_limit';

	/**
	 * Hooks the defaults.
	 */
	public static function register(): void {
		add_filter( 'logicweft_salon/settings/register', array( self::class, 'defaults' ) );
	}

	/**
	 * Adds the QR defaults.
	 *
	 * @param array<string, mixed> $defaults Setting key => default.
	 * @return array<string, mixed>
	 */
	public static function defaults( array $defaults ): array {
		return $defaults + array(
			self::JOIN_ENABLED    => true,
			self::JOIN_RATE_LIMIT => 5,
		);
	}

	/**
	 * Whether the join page takes walk-ins: its own switch and the queue's.
	 */
	public static function join_open(): bool {
		return (bool) Settings::get( self::JOIN_ENABLED ) && QueueSettings::enabled();
	}

	/**
	 * Joins per minute per IP.
	 */
	public static function rate_limit(): int {
		return max( 0, (int) Settings::get( self::JOIN_RATE_LIMIT ) );
	}
}
