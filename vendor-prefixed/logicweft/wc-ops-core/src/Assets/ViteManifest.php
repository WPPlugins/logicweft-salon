<?php
/**
 * Resolves built app assets from Vite's manifest.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Assets;

/**
 * Reads `{assets}/{app}/.vite/manifest.json` (from Plattivo's ViteManifest, ADR-005 there). With a dev
 * server URL (e.g. http://localhost:5173) the entry is served by Vite with hot reload instead.
 */
final class ViteManifest {

	/**
	 * Decoded manifests by app.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private array $manifests = array();

	/**
	 * Creates the reader.
	 *
	 * @param string      $assets_path Directory holding one build directory per app (trailing slash).
	 * @param string      $assets_url  URL of that directory (trailing slash).
	 * @param string|null $dev_server  Vite dev server URL, or null for built assets.
	 */
	public function __construct(
		private readonly string $assets_path,
		private readonly string $assets_url,
		private readonly ?string $dev_server = null,
	) {
	}

	/**
	 * Entry module URL, stylesheet URLs and imports to preload, or null when the app is not built.
	 *
	 * @param string $app   App build directory, e.g. "operator".
	 * @param string $entry Source entry, e.g. "src/main.tsx".
	 * @return array{module: string, styles: list<string>, preload: list<string>, dev: bool}|null
	 */
	public function entry( string $app, string $entry = 'src/main.tsx' ): ?array {
		if ( null !== $this->dev_server ) {
			$base = rtrim( $this->dev_server, '/' );
			return array(
				'module'  => "{$base}/{$entry}",
				'styles'  => array(),
				'preload' => array( "{$base}/@vite/client" ),
				'dev'     => true,
			);
		}

		$manifest = $this->manifest( $app );
		$chunk    = $manifest[ $entry ] ?? null;
		if ( ! is_array( $chunk ) || ! isset( $chunk['file'] ) || ! is_string( $chunk['file'] ) ) {
			return null;
		}

		$base    = $this->asset_url( $app, '' );
		$styles  = array();
		$preload = array();
		foreach ( (array) ( $chunk['css'] ?? array() ) as $css ) {
			$styles[] = $base . (string) $css;
		}
		foreach ( (array) ( $chunk['imports'] ?? array() ) as $import ) {
			$imported = $manifest[ (string) $import ] ?? null;
			if ( is_array( $imported ) && isset( $imported['file'] ) ) {
				$preload[] = $base . (string) $imported['file'];
				foreach ( (array) ( $imported['css'] ?? array() ) as $css ) {
					$styles[] = $base . (string) $css;
				}
			}
		}

		return array(
			'module'  => $base . $chunk['file'],
			'styles'  => array_values( array_unique( $styles ) ),
			'preload' => $preload,
			'dev'     => false,
		);
	}

	/**
	 * Path of a built file (e.g. the service worker), or null when missing.
	 *
	 * @param string $app  App build directory.
	 * @param string $file File relative to it.
	 */
	public function file_path( string $app, string $file ): ?string {
		$path = $this->assets_path . "{$app}/{$file}";
		return is_readable( $path ) ? $path : null;
	}

	/**
	 * URL of a built asset.
	 *
	 * @param string $app  App build directory.
	 * @param string $file File relative to it.
	 */
	public function asset_url( string $app, string $file ): string {
		return $this->assets_url . "{$app}/{$file}";
	}

	/**
	 * Decoded manifest, or null when the app is not built.
	 *
	 * @param string $app App build directory.
	 * @return array<string, mixed>|null
	 */
	private function manifest( string $app ): ?array {
		if ( ! array_key_exists( $app, $this->manifests ) ) {
			$path                    = $this->assets_path . "{$app}/.vite/manifest.json";
			$decoded                 = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local build file, read before WP_Filesystem exists.
			$this->manifests[ $app ] = is_array( $decoded ) ? $decoded : null;
		}
		return $this->manifests[ $app ];
	}
}
