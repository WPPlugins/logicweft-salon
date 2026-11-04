<?php
/**
 * How far the setup wizard has got.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Setup;

use Closure;
use InvalidArgumentException;

/**
 * Plattivo's SetupState for any plugin (ADR-004 §2), in the same option shape so its progress carries over:
 * `{prefix}_setup` holds `steps: {id: {state, at}}` and, as top-level keys, the values a step remembers (Plattivo's
 * delivery zone id); `{prefix}_setup_complete` holds when the final step was saved.
 */
final class SetupProgress {

	public const DONE    = 'done';
	public const SKIPPED = 'skipped';
	public const TODO    = 'todo';

	/**
	 * Creates the progress.
	 *
	 * @param string              $prefix     Plugin prefix, e.g. "plattivo".
	 * @param string              $final_step The step whose save finishes setup (Plattivo's "done").
	 * @param Closure(): int|null $clock      Unix time; time() by default.
	 * @throws InvalidArgumentException On an invalid prefix.
	 */
	public function __construct(
		private readonly string $prefix,
		private readonly string $final_step,
		private readonly ?Closure $clock = null,
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{1,31}$/', $prefix ) ) {
			throw new InvalidArgumentException( 'Invalid prefix.' );
		}
	}

	/**
	 * The plugin prefix.
	 */
	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * The option holding progress and remembered values.
	 */
	public function option(): string {
		return $this->prefix . '_setup';
	}

	/**
	 * The option holding when setup finished.
	 */
	public function complete_option(): string {
		return $this->prefix . '_setup_complete';
	}

	/**
	 * The step whose save finishes setup.
	 */
	public function final_step(): string {
		return $this->final_step;
	}

	/**
	 * A step's state: DONE, SKIPPED or TODO.
	 *
	 * @param string $step Step id.
	 */
	public function state( string $step ): string {
		$stored = $this->stored()['steps'][ $step ]['state'] ?? null;
		return in_array( $stored, array( self::DONE, self::SKIPPED ), true ) ? (string) $stored : self::TODO;
	}

	/**
	 * Marks a step done or skipped; marking the final step done finishes setup.
	 *
	 * @param string $step  Step id.
	 * @param string $state DONE or SKIPPED.
	 * @throws InvalidArgumentException On another state.
	 */
	public function mark( string $step, string $state ): void {
		if ( ! in_array( $state, array( self::DONE, self::SKIPPED ), true ) ) {
			throw new InvalidArgumentException( 'A step is marked done or skipped.' );
		}
		$stored          = $this->stored();
		$steps           = is_array( $stored['steps'] ?? null ) ? $stored['steps'] : array();
		$steps[ $step ]  = array(
			'state' => $state,
			'at'    => gmdate( 'Y-m-d H:i:s', $this->now() ),
		);
		$stored['steps'] = $steps;
		update_option( $this->option(), $stored, false );
		if ( $this->final_step === $step && self::DONE === $state ) {
			update_option( $this->complete_option(), gmdate( 'Y-m-d H:i:s', $this->now() ), true );
		}
	}

	/**
	 * A remembered value.
	 *
	 * @param string $key Key.
	 */
	public function value( string $key ): mixed {
		return 'steps' === $key ? null : ( $this->stored()[ $key ] ?? null );
	}

	/**
	 * Remembers a value (e.g. the id of something a step created).
	 *
	 * @param string $key   Key; "steps" is reserved.
	 * @param mixed  $value Value.
	 * @throws InvalidArgumentException On the reserved key.
	 */
	public function remember( string $key, mixed $value ): void {
		if ( 'steps' === $key ) {
			throw new InvalidArgumentException( 'The key "steps" is reserved.' );
		}
		$stored         = $this->stored();
		$stored[ $key ] = $value;
		update_option( $this->option(), $stored, false );
	}

	/**
	 * Whether setup is finished.
	 */
	public function complete(): bool {
		return '' !== (string) get_option( $this->complete_option(), '' );
	}

	/**
	 * For a health report: `{complete, todo}`.
	 *
	 * @param list<string> $steps Step ids, in order.
	 * @return array{complete: bool, todo: list<string>}
	 */
	public function summary( array $steps ): array {
		return array(
			'complete' => $this->complete(),
			'todo'     => array_values( array_filter( $steps, fn( string $step ): bool => self::TODO === $this->state( $step ) ) ),
		);
	}

	/**
	 * The stored option.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$stored = get_option( $this->option(), array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )();
	}
}
