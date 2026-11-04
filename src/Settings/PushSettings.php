<?php
/**
 * Operator App push settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Whether the Operator App may hold an SSE stream (ADR-041), registered through `logicweft_salon/settings/register`.
 */
final class PushSettings {

	/**
	 * Live updates over Server-Sent Events; off by default because each open app holds a PHP worker.
	 */
	public const SSE = 'operator_push_sse';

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
		return $defaults + array( self::SSE => false );
	}

	/**
	 * Whether the owner turned SSE on.
	 */
	public static function sse(): bool {
		return (bool) Settings::get( self::SSE );
	}
}
