<?php
/**
 * Walk-in queue settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Operator App walk-in queue settings and their defaults (spec "Settings", Operator App; ADR-023), registered
 * through `logicweft_salon/settings/register`.
 */
final class QueueSettings {

	/**
	 * Whether the walk-in queue is on.
	 */
	public const ENABLED = 'queue_enabled';

	/**
	 * Wait estimate rule: minutes kept free after each walk-in for changeover.
	 */
	public const WAIT_BUFFER = 'queue_wait_buffer';

	/**
	 * Whether the queue is on.
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( self::ENABLED );
	}

	/**
	 * The changeover buffer in minutes.
	 */
	public static function buffer(): int {
		return max( 0, (int) Settings::get( self::WAIT_BUFFER ) );
	}
}
