<?php
/**
 * An Action Center rule.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Alerts;

use DateTimeImmutable;

/**
 * Registered by the plugin, or by its add-on through the plugin's own hook (ADR-003 §4).
 */
interface AlertRule {

	/**
	 * Stable id: the snooze key and what the app words.
	 */
	public function id(): string;

	/**
	 * The alert for a scope now, or null.
	 *
	 * @param int               $scope Scope (the plugin's partition key).
	 * @param DateTimeImmutable $now   Now.
	 */
	public function evaluate( int $scope, DateTimeImmutable $now ): ?Alert;
}
