<?php
/**
 * A plugin's setup steps.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Setup;

/**
 * Filled by the plugin's `steps` callable, which fires its own hook for add-ons.
 */
final class SetupSteps {

	/**
	 * Steps by id, in registration order.
	 *
	 * @var array<string, SetupStep>
	 */
	private array $steps = array();

	/**
	 * Adds a step, replacing one with the same id.
	 *
	 * @param SetupStep $step Step.
	 */
	public function register( SetupStep $step ): void {
		$this->steps[ $step->id() ] = $step;
	}

	/**
	 * A step.
	 *
	 * @param string $id Step id.
	 */
	public function get( string $id ): ?SetupStep {
		return $this->steps[ $id ] ?? null;
	}

	/**
	 * All steps.
	 *
	 * @return array<string, SetupStep>
	 */
	public function all(): array {
		return $this->steps;
	}
}
