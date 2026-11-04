<?php
/**
 * A plugin's alert rules.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Alerts;

/**
 * Filled by the plugin's `rules` callable, which fires its own hook for add-ons.
 */
final class AlertRules {

	/**
	 * Rules by id, in registration order.
	 *
	 * @var array<string, AlertRule>
	 */
	private array $rules = array();

	/**
	 * Adds a rule, replacing one with the same id.
	 *
	 * @param AlertRule $rule Rule.
	 */
	public function register( AlertRule $rule ): void {
		$this->rules[ $rule->id() ] = $rule;
	}

	/**
	 * All rules.
	 *
	 * @return array<string, AlertRule>
	 */
	public function all(): array {
		return $this->rules;
	}
}
