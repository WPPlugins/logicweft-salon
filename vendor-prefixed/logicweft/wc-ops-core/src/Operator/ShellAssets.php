<?php
/**
 * Registers the shell's styles, config and script modules with WordPress.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator;

use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;

/**
 * As Plattivo ADR-073 §5, through the core's asset layer (ADR-005): styles registered, the config an inline script
 * on a source-less handle, the app a script module whose imports are its dependencies. The template prints them
 * with wp_print_styles(), wp_print_scripts() and wp_script_modules(); no tag is echoed.
 */
final class ShellAssets {

	public const NAME = 'operator';

	/**
	 * Creates the registrar.
	 *
	 * @param Assets $assets The plugin's asset layer.
	 */
	public function __construct( private readonly Assets $assets ) {
	}

	/**
	 * Handle of the app's script module and prefix of its style handles.
	 */
	public function handle(): string {
		return $this->assets->handle( self::NAME );
	}

	/**
	 * Handle that carries the config inline script.
	 */
	public function config_handle(): string {
		return $this->assets->handle( self::NAME . '-config' );
	}

	/**
	 * Registers everything and enqueues the app module after the screens' own modules.
	 *
	 * @param string               $build         The app's build directory.
	 * @param string               $entry         Source entry in its Vite manifest.
	 * @param string               $config_global Window property for the config.
	 * @param array<string, mixed> $config        Config.
	 * @param list<string>         $modules       Script modules of the user's screens (registered by their plugins).
	 * @param string               $css           The plugin's shell CSS, printed after the app's styles; empty for none.
	 * @return array{entry: array{module: string, styles: list<string>, preload: list<string>, dev: bool}|null, styles: list<string>} The built entry (null when not built) and the style handles to print.
	 */
	public function register( string $build, string $entry, string $config_global, array $config, array $modules, string $css = '' ): array {
		$this->assets->register_config( self::NAME, $config_global, $config );
		$built  = $this->assets->register_app( self::NAME, $entry, $modules, $build );
		$styles = $this->assets->styles( self::NAME );
		$inline = $this->assets->register_inline_style( self::NAME . '-brand', $css );
		if ( null !== $inline ) {
			$styles[] = $inline;
		}
		return array(
			'entry'  => $built,
			'styles' => $styles,
		);
	}
}
