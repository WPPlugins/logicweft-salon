<?php
/**
 * The Operator App's URL, gate, shell and service worker.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator;

use Closure;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Screens\ScreenRegistry;

/**
 * `/{slug}/…` → the app shell (staff only), `/{slug}/sw.js` → the service worker (ADR-001, from Plattivo
 * ADR-015). The manifest is served by the plugin's public REST route (ManifestEndpoint).
 */
final class OperatorApp {

	public const SHELL  = 'shell';
	public const WORKER = 'sw';

	/**
	 * Bump when the rules change; sites rebuild their rewrite rules once.
	 */
	public const REWRITE_VERSION = '2';

	/**
	 * The one hook every copy of the core shares (ADR-001 Consequences): each adds its slug, and a copy
	 * whose slug another copy also claims adds no rules unless its prefix sorts first.
	 */
	public const SLUG_CLAIMS = 'logicweft_wc_ops_core_operator_slugs';

	/**
	 * Screens, filled on first use.
	 *
	 * @var ScreenRegistry|null
	 */
	private ?ScreenRegistry $screens = null;

	/**
	 * Registers the shell's assets.
	 *
	 * @var ShellAssets
	 */
	private readonly ShellAssets $assets;

	/**
	 * Creates the app.
	 *
	 * @param AppDefinition        $definition What the plugin provides.
	 * @param Closure(): void|null $terminate  Ends the request after a response; `exit` by default (tests pass a no-op).
	 */
	public function __construct(
		private readonly AppDefinition $definition,
		private readonly ?Closure $terminate = null,
	) {
		$this->assets = new ShellAssets( new Assets( $definition->prefix, $definition->version, $definition->assets ) );
	}

	/**
	 * Hooks the rewrites, the query var, the slug claim and the request handler.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_action( 'init', array( $this, 'maybe_flush_rewrites' ), 99 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_filter( 'logicweft_wc_ops_core_operator_slugs', array( $this, 'claim_slug' ) ); // Same name as SLUG_CLAIMS, spelled out for the prefix check.
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	/**
	 * The plugin's query var, e.g. "plattivo_app".
	 */
	public function query_var(): string {
		return $this->definition->prefix . '_app';
	}

	/**
	 * Option holding the rewrite version and slug the rules were built for.
	 */
	public function rewrite_option(): string {
		return $this->definition->prefix . '_rewrite_version';
	}

	/**
	 * The app's slug: the plugin's value as a URL segment, "{prefix}-app" when that is empty.
	 */
	public function slug(): string {
		$slug = sanitize_title( (string) ( $this->definition->slug )() );
		return '' === $slug ? str_replace( '_', '-', $this->definition->prefix ) . '-app' : $slug;
	}

	/**
	 * Absolute app URL.
	 */
	public function app_url(): string {
		return home_url( '/' . $this->slug() . '/' );
	}

	/**
	 * App URL path with a trailing slash, e.g. "/restaurant-app/" (or "/sub/restaurant-app/").
	 */
	public function app_path(): string {
		return trailingslashit( (string) wp_parse_url( $this->app_url(), PHP_URL_PATH ) );
	}

	/**
	 * The plugin's public manifest route.
	 */
	public function manifest_url(): string {
		return rest_url( $this->definition->rest_namespace . '/public/manifest' );
	}

	/**
	 * The screens, registered by the plugin (and through its hook, its add-ons) on first use.
	 */
	public function screens(): ScreenRegistry {
		if ( null === $this->screens ) {
			$this->screens = new ScreenRegistry();
			( $this->definition->screens )( $this->screens );
		}
		return $this->screens;
	}

	/**
	 * Adds this copy's slug to the shared claims.
	 *
	 * @param mixed $claims Claims so far.
	 * @return list<array{prefix: string, slug: string}>
	 */
	public function claim_slug( $claims ): array {
		$claims   = is_array( $claims ) ? array_values( $claims ) : array();
		$claims[] = array(
			'prefix' => $this->definition->prefix,
			'slug'   => $this->slug(),
		);
		return $claims;
	}

	/**
	 * Whether this copy may serve its slug: no other copy claims it, or this prefix sorts first.
	 */
	public function owns_slug(): bool {
		/**
		 * Slugs claimed by each copy of wc-ops-core on the site.
		 *
		 * @since 0.2.0
		 * @param array<mixed> $claims Claims from every copy, each `array{prefix: string, slug: string}`; checked, since other copies add them.
		 */
		$claims = (array) apply_filters( 'logicweft_wc_ops_core_operator_slugs', array() ); // Same name as SLUG_CLAIMS.
		foreach ( $claims as $claim ) {
			if ( ! is_array( $claim ) ) {
				continue;
			}
			$prefix = (string) ( $claim['prefix'] ?? '' );
			if ( (string) ( $claim['slug'] ?? '' ) === $this->slug() && $prefix !== $this->definition->prefix && strcmp( $prefix, $this->definition->prefix ) < 0 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Adds the worker and shell rules for the slug.
	 */
	public function add_rewrite_rules(): void {
		if ( ! $this->owns_slug() ) {
			return;
		}
		$slug  = preg_quote( $this->slug(), '#' );
		$query = 'index.php?' . $this->query_var() . '=';
		add_rewrite_rule( "^{$slug}/sw\\.js$", $query . self::WORKER, 'top' );
		add_rewrite_rule( "^{$slug}(/.*)?$", $query . self::SHELL, 'top' );
	}

	/**
	 * Rebuilds rewrite rules once when the rule version or the slug changed (after the rules are added).
	 */
	public function maybe_flush_rewrites(): void {
		$state = self::REWRITE_VERSION . ':' . $this->slug();
		if ( get_option( $this->rewrite_option() ) === $state ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( $this->rewrite_option(), $state, true );
	}

	/**
	 * Registers the query var.
	 *
	 * @param mixed $vars Public query vars.
	 * @return list<string>
	 */
	public function query_vars( $vars ): array {
		$vars   = array_values( array_map( 'strval', (array) $vars ) );
		$vars[] = $this->query_var();
		return $vars;
	}

	/**
	 * Answers an app request and ends it; leaves other requests alone.
	 */
	public function serve(): void {
		$response = $this->respond( (string) get_query_var( $this->query_var() ) );
		if ( null !== $response ) {
			$this->send( $response );
		}
	}

	/**
	 * The response for an app request, or null when the request is not for the app.
	 *
	 * @param string $what SHELL or WORKER.
	 */
	public function respond( string $what ): ?ShellResponse {
		return match ( $what ) {
			self::SHELL  => $this->shell(),
			self::WORKER => $this->worker(),
			default      => null,
		};
	}

	/**
	 * Login gate, staff gate, then the shell.
	 */
	public function shell(): ShellResponse {
		if ( ! is_user_logged_in() ) {
			return ShellResponse::redirect( wp_login_url( $this->app_url() ) );
		}

		$manifest = ( $this->definition->manifest )();
		$staff    = $this->is_staff();
		$built    = null !== $this->definition->assets->entry( $this->definition->app, $this->definition->entry );
		$config   = null;
		$page     = $this->in_user_locale(
			function () use ( $manifest, $staff, $built, &$config ): array {
				if ( $staff ) {
					$config = $this->config( $built );
				}
				return array(
					'lang'        => str_replace( '_', '-', get_user_locale() ),
					'dir'         => is_rtl() ? 'rtl' : 'ltr',
					'strings'     => ( $this->definition->strings )(),
					'theme_color' => $manifest->theme_color,
				);
			}
		);

		if ( ! $staff || null === $config ) {
			return ShellResponse::template(
				403,
				$this->template( 'operator-forbidden.php' ),
				$page + array( 'logout_url' => wp_logout_url( $this->app_url() ) ),
				array( 'Cache-Control' => 'no-store' )
			);
		}

		$can   = static fn( string $capability ): bool => current_user_can( $capability );
		$css   = null === $this->definition->shell_css ? '' : (string) ( $this->definition->shell_css )();
		$shell = $this->assets->register( $this->definition->app, $this->definition->entry, $this->definition->config_global, $config, $this->screens()->modules_for_user( $can ), $css );

		return ShellResponse::template(
			200,
			$this->definition->template ?? $this->template( 'operator-shell.php' ),
			$page + array(
				'manifest_url'  => $this->manifest_url(),
				'icon_url'      => $manifest->icons[0]['src'],
				'styles'        => $shell['styles'],
				'config_handle' => $this->assets->config_handle(),
				'entry'         => $shell['entry'],
				'root_id'       => $this->definition->root_id,
				'body_class'    => $this->definition->body_class,
			),
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * The shell config: the core's keys, the user's screens and the plugin's extra keys over them.
	 *
	 * @param bool $built Whether the app is built (no service worker otherwise).
	 * @return array<string, mixed>
	 */
	public function config( bool $built ): array {
		$can = static fn( string $capability ): bool => current_user_can( $capability );
		return array_merge(
			array(
				'siteUrl'     => home_url( '/' ),
				'restRoot'    => esc_url_raw( rest_url() ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'appSlug'     => $this->slug(),
				'appPath'     => $this->app_path(),
				'appUrl'      => $this->app_url(),
				'manifestUrl' => $this->manifest_url(),
				'swUrl'       => $built ? $this->app_path() . 'sw.js?base=' . rawurlencode( $this->definition->assets->asset_url( $this->definition->app, '' ) ) : null,
				'version'     => $this->definition->version,
				'screens'     => $this->screens()->for_user( $can ),
			),
			( $this->definition->config )()
		);
	}

	/**
	 * The built service worker with its scope header, or 404 when the app is not built.
	 */
	public function worker(): ShellResponse {
		$file = $this->definition->assets->file_path( $this->definition->app, 'sw.js' );
		if ( null === $file ) {
			return ShellResponse::empty( 404 );
		}
		return ShellResponse::file(
			$file,
			array(
				'Content-Type'           => 'application/javascript; charset=utf-8',
				'Service-Worker-Allowed' => $this->app_path(),
				'Cache-Control'          => 'no-cache',
			)
		);
	}

	/**
	 * Web app manifest fields (served by ManifestEndpoint).
	 *
	 * @return array<string, mixed>
	 */
	public function manifest(): array {
		$data = ( $this->definition->manifest )();
		$path = $this->app_path();
		return array(
			'id'               => $path,
			'name'             => $data->name,
			'short_name'       => $data->short_name,
			'start_url'        => $path,
			'scope'            => $path,
			'display'          => 'standalone',
			'orientation'      => 'any',
			'background_color' => $data->background_color,
			'theme_color'      => $data->theme_color,
			'icons'            => $data->icons,
		);
	}

	/**
	 * Sends a response and ends the request.
	 *
	 * @param ShellResponse $response Response.
	 */
	public function send( ShellResponse $response ): void {
		if ( ShellResponse::REDIRECT === $response->kind ) {
			wp_safe_redirect( $response->target, $response->status );
			$this->end();
			return;
		}

		status_header( $response->status );
		nocache_headers();
		foreach ( $response->headers as $name => $value ) {
			header( "{$name}: {$value}" );
		}
		if ( ShellResponse::TEMPLATE === $response->kind ) {
			self::render( $response->target, $response->vars );
		} elseif ( ShellResponse::FILE === $response->kind ) {
			readfile( $response->target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams the plugin's own built service worker.
		}
		$this->end();
	}

	/**
	 * Includes a template; it escapes everything it prints.
	 *
	 * @param string               $template Template path.
	 * @param array<string, mixed> $vars     Its variables.
	 */
	private static function render( string $template, array $vars ): void {
		$wc_ops_core_shell = $vars;
		include $template;
	}

	/**
	 * Path of a core template.
	 *
	 * @param string $file File name.
	 */
	private function template( string $file ): string {
		return dirname( __DIR__, 2 ) . '/templates/' . $file;
	}

	/**
	 * Runs $build in the current user's locale (ADR-009). A language plugin can filter `locale` over the
	 * switch: Polylang's front end adds `get_locale()` → the page language at priority 10, after
	 * WP_Locale_Switcher's own filter, so the switch alone leaves `get_locale()` (and whatever reads it) in
	 * the page language. The switched locale is pinned last for as long as $build runs.
	 *
	 * @template T
	 * @param Closure(): T $build Builds the shell's words.
	 * @return T
	 */
	private function in_user_locale( Closure $build ): mixed {
		if ( ! switch_to_user_locale( get_current_user_id() ) ) {
			return $build();
		}

		$locale = get_user_locale();
		$pin    = static fn(): string => $locale;
		add_filter( 'locale', $pin, PHP_INT_MAX );
		try {
			return $build();
		} finally {
			remove_filter( 'locale', $pin, PHP_INT_MAX );
			restore_previous_locale();
		}
	}

	/**
	 * Whether the current user holds any of the plugin's staff capabilities.
	 */
	private function is_staff(): bool {
		foreach ( $this->definition->staff_capabilities as $capability ) {
			if ( current_user_can( $capability ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Ends the request.
	 */
	private function end(): void {
		if ( null !== $this->terminate ) {
			( $this->terminate )();
			return;
		}
		exit;
	}
}
