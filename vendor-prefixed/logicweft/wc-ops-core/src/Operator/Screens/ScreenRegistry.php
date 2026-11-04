<?php
/**
 * The Operator App's screens.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator\Screens;

/**
 * Screens a plugin and its add-ons register (ADR-001 §4). There is no global register function: the plugin
 * hands this registry out through a hook of its own (`plattivo_operator_screens`, `logicweft_salon/operator/screens`),
 * because two prefixed copies of the core can run on one site.
 *
 * Tabs follow capabilities only (Plattivo ADR-022): visible screens in priority order, the first four
 * bar screens in the bar, the other bar screens and every More screen under More.
 */
final class ScreenRegistry {

	public const MAX_BAR = 4;

	public const DEFAULT_PRIORITY = 100;

	/**
	 * Screens by id, in registration order.
	 *
	 * @var array<string, Screen>
	 */
	private array $screens = array();

	/**
	 * Registers a screen, replacing one with the same id. An invalid screen is skipped with a notice, so a
	 * faulty add-on cannot take the shell down.
	 *
	 * @param string                                                                                                      $id   Key: lowercase letters, digits, dashes.
	 * @param array{path?: mixed, label?: mixed, capability?: mixed, placement?: mixed, priority?: mixed, module?: mixed} $args Screen fields.
	 * @return bool Whether it was registered.
	 */
	public function register( string $id, array $args ): bool {
		$path       = $args['path'] ?? null;
		$label      = $args['label'] ?? null;
		$capability = $args['capability'] ?? null;
		$placement  = $args['placement'] ?? Screen::BAR;
		$priority   = $args['priority'] ?? self::DEFAULT_PRIORITY;
		$module     = $args['module'] ?? null;

		$valid = 1 === preg_match( '/^[a-z][a-z0-9-]{0,63}$/', $id )
			&& is_string( $path ) && 1 === preg_match( '#^/[a-z0-9][a-z0-9/-]*$#', $path )
			&& is_string( $label ) && '' !== trim( $label )
			&& is_string( $capability ) && 1 === preg_match( '/^[a-z][a-z0-9_]*$/', $capability )
			&& in_array( $placement, array( Screen::BAR, Screen::MORE ), true )
			&& is_int( $priority )
			&& ( null === $module || ( is_string( $module ) && 1 === preg_match( '#^[a-z0-9@][a-z0-9@/_.-]*$#', $module ) ) );

		if ( ! $valid ) {
			_doing_it_wrong( __METHOD__, 'A screen needs a lowercase id, a path like "/today", a label, a capability, placement "bar" or "more", an integer priority and an optional script module id.', '0.2.0' );
			return false;
		}

		unset( $this->screens[ $id ] );
		$this->screens[ $id ] = new Screen( $id, $path, trim( $label ), $capability, $placement, $priority, $module );
		return true;
	}

	/**
	 * Removes a screen.
	 *
	 * @param string $id Screen id.
	 */
	public function remove( string $id ): void {
		unset( $this->screens[ $id ] );
	}

	/**
	 * A registered screen.
	 *
	 * @param string $id Screen id.
	 */
	public function get( string $id ): ?Screen {
		return $this->screens[ $id ] ?? null;
	}

	/**
	 * Every registered screen in priority order (ties keep registration order).
	 *
	 * @return list<Screen>
	 */
	public function all(): array {
		$order   = array_flip( array_keys( $this->screens ) );
		$screens = array_values( $this->screens );
		usort(
			$screens,
			static fn( Screen $a, Screen $b ): int => array( $a->priority, $order[ $a->id ] ) <=> array( $b->priority, $order[ $b->id ] )
		);
		return $screens;
	}

	/**
	 * The screens a user may open, each with the slot it shows in: bar screens first, then More.
	 *
	 * @param callable(string): bool $can Whether the user holds a capability.
	 * @return list<array{id: string, path: string, label: string, capability: string, slot: string, module: string|null}>
	 */
	public function for_user( callable $can ): array {
		$bar  = array();
		$more = array();
		$rest = array();
		foreach ( $this->all() as $screen ) {
			if ( ! $can( $screen->capability ) ) {
				continue;
			}
			if ( Screen::MORE === $screen->placement ) {
				$rest[] = $screen;
			} elseif ( count( $bar ) < self::MAX_BAR ) {
				$bar[] = $screen;
			} else {
				$more[] = $screen;
			}
		}
		return array_merge(
			array_map( static fn( Screen $screen ): array => $screen->to_array( Screen::BAR ), $bar ),
			array_map( static fn( Screen $screen ): array => $screen->to_array( Screen::MORE ), array_merge( $more, $rest ) )
		);
	}

	/**
	 * Script modules of the screens a user may open, without duplicates.
	 *
	 * @param callable(string): bool $can Whether the user holds a capability.
	 * @return list<string>
	 */
	public function modules_for_user( callable $can ): array {
		$modules = array();
		foreach ( $this->for_user( $can ) as $screen ) {
			if ( null !== $screen['module'] ) {
				$modules[] = $screen['module'];
			}
		}
		return array_values( array_unique( $modules ) );
	}
}
