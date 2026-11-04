<?php
/**
 * A plugin's setup wizard.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Setup;

use Closure;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * Get, save and skip over the plugin's steps (ADR-004 §2, from Plattivo's SetupWizard and ADR-039). Saved data is
 * sanitized leaf by leaf against the step's own fields by the input layer (ADR-006), so a single route for every
 * step still sanitizes every field, nested ones included. The plugin registers the routes, with its own setup
 * capability.
 */
final class Wizard {

	/**
	 * Steps, built on first use.
	 *
	 * @var SetupSteps|null
	 */
	private ?SetupSteps $registry = null;

	/**
	 * Creates the wizard.
	 *
	 * @param SetupProgress                    $progress       Progress.
	 * @param Closure(SetupSteps): void        $register_steps Registers the plugin's steps and fires its hook for add-ons.
	 * @param Closure(Closure(): mixed): mixed $transaction    Runs a callback in the plugin's transaction.
	 * @param Closure(string): bool            $can            Whether the current user holds a capability.
	 */
	public function __construct(
		private readonly SetupProgress $progress,
		private readonly Closure $register_steps,
		private readonly Closure $transaction,
		private readonly Closure $can,
	) {
	}

	/**
	 * The steps.
	 */
	public function steps(): SetupSteps {
		if ( null === $this->registry ) {
			$this->registry = new SetupSteps();
			( $this->register_steps )( $this->registry );
		}
		return $this->registry;
	}

	/**
	 * Every step's state and current values, in order, and whether setup is complete.
	 *
	 * @param int $scope Scope.
	 * @return array{steps: list<array{id: string, state: string, required: bool, values: array<string, mixed>}>, complete: bool, todo: list<string>}
	 */
	public function get( int $scope ): array {
		$steps = array();
		foreach ( $this->steps()->all() as $id => $step ) {
			$steps[] = array(
				'id'       => $id,
				'state'    => $this->progress->state( $id ),
				'required' => $step->required(),
				'values'   => $step->values( $scope ),
			);
		}
		return array( 'steps' => $steps ) + $this->progress->summary( array_keys( $this->steps()->all() ) );
	}

	/**
	 * Saves a step and marks it done; the final step finishes setup and needs every required step done first.
	 *
	 * @param AuditContext $context Who saves it, in which scope, when.
	 * @param string       $step_id Step id.
	 * @param mixed        $data    Raw data (the request body).
	 * @return array{steps: list<array{id: string, state: string, required: bool, values: array<string, mixed>}>, complete: bool, todo: list<string>}
	 * @throws SetupRefusal When the step is unknown, not allowed, invalid, or the final step comes too early.
	 */
	public function save( AuditContext $context, string $step_id, mixed $data ): array {
		$step = $this->allowed( $step_id );
		if ( $this->progress->final_step() === $step_id ) {
			$missing = $this->missing( $step_id );
			if ( array() !== $missing ) {
				$refusal = new SetupRefusal( SetupRefusal::INCOMPLETE, array( 'todo' => $missing ) );
				throw $refusal;
			}
		}
		$clean = $this->clean( $step, $data );

		( $this->transaction )(
			function () use ( $step, $step_id, $context, $clean ): void {
				$step->save( $context, $clean );
				$this->progress->mark( $step_id, SetupProgress::DONE );
			}
		);
		return $this->get( $context->scope_id );
	}

	/**
	 * Skips a step that setup can finish without.
	 *
	 * @param int    $scope   Scope.
	 * @param string $step_id Step id.
	 * @return array{steps: list<array{id: string, state: string, required: bool, values: array<string, mixed>}>, complete: bool, todo: list<string>}
	 * @throws SetupRefusal When the step is unknown, not allowed or required.
	 */
	public function skip( int $scope, string $step_id ): array {
		$step = $this->allowed( $step_id );
		if ( $step->required() ) {
			$refusal = new SetupRefusal( SetupRefusal::REQUIRED, array( 'step' => $step_id ) );
			throw $refusal;
		}
		$this->progress->mark( $step_id, SetupProgress::SKIPPED );
		return $this->get( $scope );
	}

	/**
	 * Required steps, other than the final one, still to do.
	 *
	 * @param string $final_step Final step id.
	 * @return list<string>
	 */
	private function missing( string $final_step ): array {
		$missing = array();
		foreach ( $this->steps()->all() as $id => $step ) {
			if ( $id !== $final_step && $step->required() && SetupProgress::DONE !== $this->progress->state( $id ) ) {
				$missing[] = $id;
			}
		}
		return $missing;
	}

	/**
	 * A step the current user may change.
	 *
	 * @param string $step_id Step id.
	 * @throws SetupRefusal When it is unknown or not allowed.
	 */
	private function allowed( string $step_id ): SetupStep {
		$step = $this->steps()->get( $step_id );
		if ( null === $step ) {
			$refusal = new SetupRefusal( SetupRefusal::UNKNOWN_STEP, array( 'step' => $step_id ) );
			throw $refusal;
		}
		if ( ! ( $this->can )( $step->capability() ) ) {
			$refusal = new SetupRefusal( SetupRefusal::FORBIDDEN, array( 'step' => $step_id ) );
			throw $refusal;
		}
		return $step;
	}

	/**
	 * Raw data sanitized by the step's fields: unknown fields are dropped, and any invalid leaf refuses the save.
	 * No body at all counts as no fields.
	 *
	 * @param SetupStep $step Step.
	 * @param mixed     $data Raw data.
	 * @return array<string, mixed>
	 * @throws SetupRefusal When a field is invalid or the body is not an object.
	 */
	private function clean( SetupStep $step, mixed $data ): array {
		$result = Input::sanitize(
			null === $data || '' === $data ? array() : $data,
			array(
				'type'       => 'object',
				'properties' => $step->args(),
			)
		);
		if ( ! $result->ok() ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => $result->errors ) );
			throw $refusal;
		}
		return (array) $result->value;
	}
}
