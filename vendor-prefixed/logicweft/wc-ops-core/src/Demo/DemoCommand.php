<?php
/**
 * `wp <plugin> demo seed|remove|reset`.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Demo;

use Closure;
use Throwable;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use WP_CLI;

/**
 * The demo under the plugin's own command name (ADR-004 §5), run as the user WP-CLI's global `--user` names, who
 * needs the plugin's capability; it never switches user itself (Plattivo 073e). `seed --reset` is `reset`, as
 * LogicWeft Salon's bin/seed-demo.sh calls it. Output is WP-CLI's, untranslated, as WP-CLI's own is.
 */
final class DemoCommand {

	/**
	 * Creates the command.
	 *
	 * @param DemoRunner                 $runner     The plugin's demo.
	 * @param string                     $command    Command name, e.g. "logicweft-salon demo".
	 * @param string                     $capability The capability the `--user` must hold, e.g. "logicweft_salon_manage_settings".
	 * @param Closure(int): AuditContext $context    The plugin's context for a user id.
	 */
	public function __construct(
		private readonly DemoRunner $runner,
		private readonly string $command,
		private readonly string $capability,
		private readonly Closure $context,
	) {
	}

	/**
	 * Registers the subcommands when WP-CLI runs.
	 */
	public function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( WP_CLI::class ) ) {
			return;
		}
		WP_CLI::add_command(
			$this->command . ' seed',
			array( $this, 'seed' ),
			array(
				'shortdesc' => 'Loads the demo data (nothing when it is loaded). Run with --user.',
				'synopsis'  => array(
					array(
						'type'        => 'flag',
						'name'        => 'reset',
						'description' => 'Remove the demo first, then load it again.',
						'optional'    => true,
					),
				),
			)
		);
		WP_CLI::add_command( $this->command . ' remove', array( $this, 'remove' ), array( 'shortdesc' => 'Removes everything the demo added, permanently. Run with --user.' ) );
		WP_CLI::add_command( $this->command . ' reset', array( $this, 'reset' ), array( 'shortdesc' => 'Removes the demo and loads it again. Run with --user.' ) );
	}

	/**
	 * `seed [--reset]`.
	 *
	 * @param list<string>               $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Flags.
	 */
	public function seed( array $args, array $assoc_args ): void {
		if ( isset( $assoc_args['reset'] ) ) {
			$this->reset( $args, $assoc_args );
			return;
		}
		$context = $this->context();
		try {
			$result = $this->runner->seed( $context );
		} catch ( Throwable $failure ) {
			WP_CLI::error( 'Demo not loaded, and nothing of it was kept: ' . $failure->getMessage() );
		}
		WP_CLI::success( $result['seeded'] ? 'Demo loaded: ' . self::counts( $result['counts'] ) . '.' : 'The demo is already loaded: ' . self::counts( $result['counts'] ) . '. Nothing added.' );
	}

	/**
	 * `remove`.
	 *
	 * @param list<string>               $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Flags.
	 */
	public function remove( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$result = $this->runner->remove( $this->context() );
		if ( $result['remaining'] > 0 ) {
			WP_CLI::error( self::left( $result ) );
		}
		WP_CLI::success( array() === $result['removed'] ? 'No demo is loaded.' : 'Demo removed: ' . self::counts( $result['removed'] ) . '.' );
	}

	/**
	 * `reset`.
	 *
	 * @param list<string>               $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Flags.
	 */
	public function reset( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$context = $this->context();
		try {
			$result = $this->runner->reset( $context );
		} catch ( Throwable $failure ) {
			WP_CLI::error( 'Demo removed but not loaded again: ' . $failure->getMessage() );
		}
		if ( $result['remaining'] > 0 ) {
			WP_CLI::error( self::left( $result ) . ' Nothing was loaded.' );
		}
		WP_CLI::success( 'Demo reset: ' . self::counts( $result['counts'] ) . '.' );
	}

	/**
	 * The plugin's context for WP-CLI's `--user`; stops unless that user holds the capability.
	 */
	private function context(): AuditContext {
		if ( get_current_user_id() <= 0 || ! current_user_can( $this->capability ) ) {
			WP_CLI::error( sprintf( 'Run this as a user with the %s capability, e.g. --user=admin.', $this->capability ) );
		}
		return ( $this->context )( get_current_user_id() );
	}

	/**
	 * "6 users, 40 products".
	 *
	 * @param array<string, int> $counts Counts by kind.
	 */
	private static function counts( array $counts ): string {
		$parts = array();
		foreach ( $counts as $kind => $count ) {
			$parts[] = $count . ' ' . $kind;
		}
		return array() === $parts ? 'nothing' : implode( ', ', $parts );
	}

	/**
	 * What removal left.
	 *
	 * @param array{remaining: int, left: array<string, int>} $result Removal result.
	 */
	private static function left( array $result ): string {
		$parts = array();
		foreach ( $result['left'] as $part => $count ) {
			$parts[] = $part . ': ' . $count;
		}
		return sprintf( 'The demo was removed, but %d records are left (%s). They stay listed: run remove again, or delete them by hand.', $result['remaining'], implode( ', ', $parts ) );
	}
}
