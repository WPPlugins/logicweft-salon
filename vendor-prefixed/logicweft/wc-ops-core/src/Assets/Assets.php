<?php
/**
 * The one place that hands assets to WordPress.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Assets;

use InvalidArgumentException;

/**
 * ADR-005: every script, module and stylesheet goes through WordPress's register and enqueue functions; runtime
 * config is an inline script on a source-less handle (wp_add_inline_script), appearance CSS an inline style on a
 * source-less handle (wp_add_inline_style). Nothing is echoed. Handles are `{prefix}-{name}`, so two prefixed
 * copies of the core never share one. Every script and style carries the plugin version; script modules carry none
 * (ADR-010): their file names are hashed, and a chunk loaded on demand imports the entry by its bare URL, so a
 * `?ver=` on the entry would load the app, React included, a second time.
 *
 * Pages printed by wp_head() and wp_footer() use app(), config() and inline_style(). A standalone page that prints
 * its own assets (the Operator App shell) uses register_app(), register_config() and register_inline_style(), which
 * start each handle afresh and leave styles and the config registered for wp_print_styles() and wp_print_scripts().
 */
final class Assets {

	/**
	 * Apps handled on this request: name => entry and style handles.
	 *
	 * @var array<string, array{entry: array{module: string, styles: list<string>, preload: list<string>, dev: bool}, styles: list<string>}|null>
	 */
	private array $apps = array();

	/**
	 * Config handles added on this request, by name.
	 *
	 * @var array<string, string>
	 */
	private array $configs = array();

	/**
	 * Inline style handles added on this request, by name.
	 *
	 * @var array<string, true>
	 */
	private array $inline = array();

	/**
	 * Creates the asset layer.
	 *
	 * @param string       $prefix   Plugin prefix, e.g. "plattivo"; handles are "{prefix}-{name}".
	 * @param string       $version  Plugin version, on every handle.
	 * @param ViteManifest $manifest The plugin's built apps.
	 * @throws InvalidArgumentException On an invalid prefix.
	 */
	public function __construct(
		private readonly string $prefix,
		private readonly string $version,
		private readonly ViteManifest $manifest,
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{1,31}$/', $prefix ) ) {
			throw new InvalidArgumentException( 'Invalid prefix.' );
		}
	}

	/**
	 * A handle, e.g. "plattivo-admin".
	 *
	 * @param string $name Name.
	 */
	public function handle( string $name ): string {
		return $this->prefix . '-' . $name;
	}

	/**
	 * Enqueues a built app for wp_head() and wp_footer(): its stylesheets, its imports as module dependencies (so
	 * WordPress preloads them) and its entry module. Calling it again on the same request changes nothing.
	 *
	 * @param string       $name   Handle name; also the build directory unless $build is given.
	 * @param string       $entry  Source entry in the Vite manifest.
	 * @param list<string> $before Script modules to enqueue before the app's (add-ons that register into it).
	 * @param string|null  $build  Build directory, when it differs from the name.
	 * @return string|null The module handle, or null when the app is not built.
	 */
	public function app( string $name, string $entry = 'src/main.tsx', array $before = array(), ?string $build = null ): ?string {
		if ( ! array_key_exists( $name, $this->apps ) ) {
			$this->apps[ $name ] = $this->add_app( $name, $build ?? $name, $entry, $before, false );
			foreach ( $this->styles( $name ) as $style ) {
				wp_enqueue_style( $style );
			}
		}
		return null === $this->apps[ $name ] ? null : $this->handle( $name );
	}

	/**
	 * Registers a built app for a standalone page that prints its own assets: stylesheets registered for
	 * wp_print_styles(), the module and the `$before` modules enqueued (WordPress prints modules only when
	 * enqueued). Each handle is registered afresh; a module WordPress already printed on this request is not printed
	 * again (WP_Script_Modules keeps that list privately), which matters only when one request renders two shells.
	 *
	 * @param string       $name   Handle name; also the build directory unless $build is given.
	 * @param string       $entry  Source entry in the Vite manifest.
	 * @param list<string> $before Script modules to enqueue before the app's.
	 * @param string|null  $build  Build directory, when it differs from the name.
	 * @return array{module: string, styles: list<string>, preload: list<string>, dev: bool}|null The built entry, or null when the app is not built.
	 */
	public function register_app( string $name, string $entry = 'src/main.tsx', array $before = array(), ?string $build = null ): ?array {
		$this->apps[ $name ] = $this->add_app( $name, $build ?? $name, $entry, $before, true );
		return null === $this->apps[ $name ] ? null : $this->apps[ $name ]['entry'];
	}

	/**
	 * The style handles of an app handled on this request, for wp_print_styles().
	 *
	 * @param string $name Handle name.
	 * @return list<string>
	 */
	public function styles( string $name ): array {
		return $this->apps[ $name ]['styles'] ?? array();
	}

	/**
	 * Page-wide config for wp_head(): `window.{global} = {json};` on the enqueued source-less handle
	 * `{prefix}-{name}-config`. The first call on a request wins. Per-mount values belong in an escaped `data-*`
	 * attribute on the mount instead.
	 *
	 * @param string               $name   Name.
	 * @param string               $config_global Window property, e.g. "PLATTIVO_CONFIG".
	 * @param array<string, mixed> $config Config.
	 * @return string The handle.
	 * @throws InvalidArgumentException On an invalid window property.
	 */
	public function config( string $name, string $config_global, array $config ): string {
		if ( ! isset( $this->configs[ $name ] ) ) {
			$this->configs[ $name ] = $this->add_config( $name, $config_global, $config, false );
			wp_enqueue_script( $this->configs[ $name ] );
		}
		return $this->configs[ $name ];
	}

	/**
	 * Page-wide config for a standalone page: as config(), registered afresh and not enqueued, for
	 * wp_print_scripts().
	 *
	 * @param string               $name   Name.
	 * @param string               $config_global Window property.
	 * @param array<string, mixed> $config Config.
	 * @return string The handle.
	 * @throws InvalidArgumentException On an invalid window property.
	 */
	public function register_config( string $name, string $config_global, array $config ): string {
		$this->configs[ $name ] = $this->add_config( $name, $config_global, $config, true );
		return $this->configs[ $name ];
	}

	/**
	 * CSS (e.g. Appearance's colours) on the enqueued source-less style `{prefix}-{name}`, tags stripped, once per
	 * request; nothing when it is empty.
	 *
	 * @param string $name Name, e.g. "appearance".
	 * @param string $css  CSS the plugin built.
	 */
	public function inline_style( string $name, string $css ): void {
		$css = trim( wp_strip_all_tags( $css ) );
		if ( isset( $this->inline[ $name ] ) || '' === $css ) {
			return;
		}
		$this->inline[ $name ] = true;
		wp_register_style( $this->handle( $name ), false, array(), $this->version );
		wp_enqueue_style( $this->handle( $name ) );
		wp_add_inline_style( $this->handle( $name ), $css );
	}

	/**
	 * CSS for a standalone page: as inline_style(), registered afresh on every call and not enqueued, for
	 * wp_print_styles(). An earlier registration of the handle is dropped even when the CSS is empty.
	 *
	 * @param string $name Name, e.g. "operator-brand".
	 * @param string $css  CSS the plugin built.
	 * @return string|null The handle, or null when the CSS is empty.
	 */
	public function register_inline_style( string $name, string $css ): ?string {
		$handle = $this->handle( $name );
		wp_deregister_style( $handle );
		wp_styles()->done = array_values( array_diff( wp_styles()->done, array( $handle ) ) );
		$css              = trim( wp_strip_all_tags( $css ) );
		if ( '' === $css ) {
			return null;
		}
		wp_register_style( $handle, false, array(), $this->version );
		wp_add_inline_style( $handle, $css );
		return $handle;
	}

	/**
	 * Registers an app's stylesheets, imports and module, enqueuing the modules.
	 *
	 * @param string       $name   Handle name.
	 * @param string       $build  Build directory.
	 * @param string       $entry  Source entry.
	 * @param list<string> $before Modules to enqueue first.
	 * @param bool         $fresh  Whether to drop earlier registrations of the same handles.
	 * @return array{entry: array{module: string, styles: list<string>, preload: list<string>, dev: bool}, styles: list<string>}|null
	 */
	private function add_app( string $name, string $build, string $entry, array $before, bool $fresh ): ?array {
		$built = $this->manifest->entry( $build, $entry );
		if ( null === $built ) {
			return null;
		}
		$handle = $this->handle( $name );

		$styles = array();
		foreach ( $built['styles'] as $i => $url ) {
			$style = $handle . '-' . $i;
			if ( $fresh ) {
				wp_deregister_style( $style );
				wp_styles()->done = array_values( array_diff( wp_styles()->done, array( $style ) ) );
			}
			wp_register_style( $style, $url, array(), $this->version );
			$styles[] = $style;
		}

		$imports = array();
		foreach ( $built['preload'] as $i => $url ) {
			$import = $handle . '-import-' . $i;
			if ( $fresh ) {
				wp_deregister_script_module( $import );
			}
			wp_register_script_module( $import, $url, array(), null );
			$imports[] = $import;
		}

		foreach ( $before as $module ) {
			wp_enqueue_script_module( $module );
		}

		if ( $fresh ) {
			wp_deregister_script_module( $handle );
		}
		// No version on modules (ADR-010): hashed names, and lazy chunks import the entry by its bare URL.
		wp_register_script_module( $handle, $built['module'], $imports, null );
		wp_enqueue_script_module( $handle );

		return array(
			'entry'  => $built,
			'styles' => $styles,
		);
	}

	/**
	 * Registers a config script.
	 *
	 * @param string               $name   Name.
	 * @param string               $config_global Window property.
	 * @param array<string, mixed> $config Config.
	 * @param bool                 $fresh  Whether to drop an earlier registration of the handle.
	 * @return string The handle.
	 * @throws InvalidArgumentException On an invalid window property.
	 */
	private function add_config( string $name, string $config_global, array $config, bool $fresh ): string {
		if ( 1 !== preg_match( '/^[A-Za-z_$][A-Za-z0-9_$]*$/', $config_global ) ) {
			throw new InvalidArgumentException( 'The config global must be a JavaScript identifier.' );
		}
		$handle = $this->handle( $name . '-config' );
		if ( $fresh ) {
			wp_deregister_script( $handle );
			wp_scripts()->done = array_values( array_diff( wp_scripts()->done, array( $handle ) ) );
		}
		wp_register_script( $handle, false, array(), $this->version, false );
		// The global is a checked identifier, still escaped where it is used; wp_json_encode() escapes "/", so a value
		// cannot close the script tag.
		wp_add_inline_script( $handle, 'window.' . esc_js( $config_global ) . ' = ' . wp_json_encode( $config ) . ';' );
		return $handle;
	}
}
