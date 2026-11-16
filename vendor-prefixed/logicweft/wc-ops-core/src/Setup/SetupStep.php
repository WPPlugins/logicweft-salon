<?php
/**
 * One step of a plugin's setup wizard.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Setup;

use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;

/**
 * Registered by the plugin, or by its add-on through the plugin's own hook (ADR-004 §2). The step owns its form's
 * schema, reads its current values from live configuration (so a re-run prefills), and saves through the
 * plugin's own command.
 */
interface SetupStep {

	/**
	 * Stable id, e.g. "hours".
	 */
	public function id(): string;

	/**
	 * Capability needed for this step's data, on top of the plugin's setup capability.
	 */
	public function capability(): string;

	/**
	 * Whether setup can finish without it being done (false: skipping is allowed).
	 */
	public function required(): bool;

	/**
	 * The step's fields in the input layer's vocabulary (ADR-006): name => type ("text") or field (type, max, min,
	 * enum, required, properties, items…). The wizard sanitizes saved data by it; Input::rest_args() describes it.
	 *
	 * @return array<string, string|array<string, mixed>>
	 */
	public function args(): array;

	/**
	 * Current values from live configuration.
	 *
	 * @param int $scope Scope (the plugin's partition key).
	 * @return array<string, mixed>
	 */
	public function values( int $scope ): array;

	/**
	 * Saves validated, sanitized data through the plugin's command (inside the wizard's transaction).
	 *
	 * @param AuditContext         $context Who saves it, in which scope, when.
	 * @param array<string, mixed> $data    Data.
	 */
	public function save( AuditContext $context, array $data ): void;
}
