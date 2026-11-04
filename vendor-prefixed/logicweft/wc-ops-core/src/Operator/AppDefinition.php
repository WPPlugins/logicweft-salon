<?php
/**
 * Everything the core needs from a plugin to run its Operator App shell.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator;

use Closure;
use InvalidArgumentException;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Screens\ScreenRegistry;

/**
 * One per plugin (ADR-001 §2). Two prefixed copies of the core can run on one site, so every name the
 * shell uses (query var, options, script handles) is derived from `prefix`, never shared.
 *
 * Closures run when a request needs them, so their strings are translated in the right locale: `strings`
 * after the shell switches to the user's locale, `manifest` in the site's.
 */
final class AppDefinition {

	/**
	 * Creates the definition.
	 *
	 * @param string                          $prefix             Plugin prefix, e.g. "plattivo"; lowercase letters, digits, underscores.
	 * @param string                          $rest_namespace     The plugin's REST namespace, e.g. "plattivo/v1" (manifest route).
	 * @param Closure(): string               $slug               The app's URL slug, read from the plugin's settings.
	 * @param list<string>                    $staff_capabilities Holding any one of these opens the shell.
	 * @param ViteManifest                    $assets             The plugin's built assets.
	 * @param string                          $version            Plugin version (config and handles).
	 * @param string                          $config_global      Window property the config is assigned to, e.g. "PLATTIVO_CONFIG".
	 * @param Closure(): array<string, mixed> $config             Extra config keys, merged over the core's.
	 * @param Closure(): ManifestData         $manifest           Manifest names, colours and icons.
	 * @param Closure(): ShellStrings         $strings            The shell's words.
	 * @param Closure(ScreenRegistry): void   $screens            Registers the plugin's screens and fires its own hook for add-ons.
	 * @param string                          $app                App build directory under the assets path.
	 * @param string                          $entry              Vite source entry.
	 * @param string                          $root_id            Id of the element the app mounts on.
	 * @param string                          $body_class         Class of the shell's body (the token root).
	 * @param string|null                     $template           Shell template; null for the core's.
	 * @param Closure(): string|null          $shell_css          CSS the plugin builds for the shell (e.g. its brand colours), printed as the inline style `{prefix}-operator-brand`; null for none.
	 * @throws InvalidArgumentException On an invalid prefix, namespace, global, id, class or an empty capability list.
	 */
	public function __construct(
		public readonly string $prefix,
		public readonly string $rest_namespace,
		public readonly Closure $slug,
		public readonly array $staff_capabilities,
		public readonly ViteManifest $assets,
		public readonly string $version,
		public readonly string $config_global,
		public readonly Closure $config,
		public readonly Closure $manifest,
		public readonly Closure $strings,
		public readonly Closure $screens,
		public readonly string $app = 'operator',
		public readonly string $entry = 'src/main.tsx',
		public readonly string $root_id = 'app-root',
		public readonly string $body_class = 'app-shell',
		public readonly ?string $template = null,
		public readonly ?Closure $shell_css = null,
	) {
		if ( ! self::matches( '/^[a-z][a-z0-9_]{1,31}$/', $prefix ) ) {
			throw new InvalidArgumentException( 'Invalid prefix.' );
		}
		if ( ! self::matches( '#^[a-z0-9-]+/v[0-9]+$#', $rest_namespace ) ) {
			throw new InvalidArgumentException( 'Invalid rest_namespace.' );
		}
		if ( ! self::matches( '/^[A-Za-z_$][A-Za-z0-9_$]*$/', $config_global ) ) {
			throw new InvalidArgumentException( 'Invalid config_global.' );
		}
		if ( ! self::matches( '/^[a-z][a-z0-9_-]*$/', $app ) ) {
			throw new InvalidArgumentException( 'Invalid app.' );
		}
		if ( ! self::matches( '/^[A-Za-z][A-Za-z0-9_-]*$/', $root_id ) ) {
			throw new InvalidArgumentException( 'Invalid root_id.' );
		}
		if ( ! self::matches( '/^[A-Za-z][A-Za-z0-9_ -]*$/', $body_class ) ) {
			throw new InvalidArgumentException( 'Invalid body_class.' );
		}
		if ( array() === $staff_capabilities ) {
			throw new InvalidArgumentException( 'staff_capabilities must name at least one capability.' );
		}
	}

	/**
	 * Whether a value matches its pattern.
	 *
	 * @param string $pattern Regular expression.
	 * @param string $value   Value.
	 */
	private static function matches( string $pattern, string $value ): bool {
		return 1 === preg_match( $pattern, $value );
	}
}
