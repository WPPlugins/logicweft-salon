<?php
/**
 * Applies the appearance to the booking widget, the Operator App and emails.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appearance;

use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;

/**
 * WordPress side of ADR-043. The CSS goes on the source-less `logicweft_salon-appearance` style with wp_add_inline_style()
 * (the core's Assets::inline_style); the Operator App shell prints only its own handles, so `print_styles_array`
 * adds ours after them there. Emails get the brand through `woocommerce_email_styles`, the manifest through App.
 */
final class AppearanceStyle {

	public const HANDLE = 'logicweft_salon-appearance';

	/**
	 * The appearance on this request.
	 *
	 * @var Appearance|null
	 */
	private static ?Appearance $current = null;

	/**
	 * Hooks the shell's style list, emails and the share image.
	 */
	public static function register(): void {
		add_filter( 'print_styles_array', array( self::class, 'shell_styles' ) );
		add_filter( 'woocommerce_email_styles', array( self::class, 'email_styles' ), 20, 2 );
		add_action( 'wp_head', array( self::class, 'share_image' ), 5 );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'forget' ) );
	}

	/**
	 * The current appearance.
	 */
	public static function current(): Appearance {
		if ( null === self::$current ) {
			self::$current = Appearance::from_settings( Settings::all(), self::theme_background(), self::theme_radius() );
		}
		return self::$current;
	}

	/**
	 * Drops the cached appearance (after a save).
	 */
	public static function forget(): void {
		self::$current = null;
	}

	/**
	 * Enqueues the CSS once on this request.
	 */
	public static function enqueue(): void {
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			return;
		}
		self::assets()->inline_style( 'appearance', self::current()->css() );
	}

	/**
	 * Adds the appearance style after the Operator App's stylesheets when the shell prints them.
	 *
	 * @param mixed $handles Style handles about to print.
	 * @return mixed
	 */
	public static function shell_styles( mixed $handles ): mixed {
		if ( ! is_array( $handles ) || in_array( self::HANDLE, $handles, true ) || array() === preg_grep( '/^logicweft_salon-operator-\d+$/', array_map( 'strval', $handles ) ) ) {
			return $handles;
		}
		self::enqueue();
		$handles[] = self::HANDLE;
		return $handles;
	}

	/**
	 * Brand colours on LogicWeft Salon's emails.
	 *
	 * @param mixed $css   Email CSS.
	 * @param mixed $email The WC_Email being styled.
	 * @return mixed
	 */
	public static function email_styles( mixed $css, mixed $email = null ): mixed {
		if ( ! is_string( $css ) || ! is_object( $email ) || ! isset( $email->id ) || ! is_string( $email->id ) || ! str_starts_with( $email->id, 'logicweft_salon_' ) ) {
			return $css;
		}
		return $css . "\n" . self::current()->email_css();
	}

	/**
	 * The booking-link preview image on a page with the booking widget.
	 */
	public static function share_image(): void {
		$id = (int) Settings::get( Appearance::SHARE );
		if ( $id <= 0 || ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post || ( ! has_block( 'logicweft-salon/booking', $post ) && ! has_shortcode( (string) $post->post_content, 'logicweft_salon_booking' ) ) ) {
			return;
		}
		$url = wp_get_attachment_image_url( $id, 'large' );
		if ( false !== $url ) {
			echo '<meta property="og:image" content="' . esc_url( $url ) . '" />' . "\n";
		}
	}

	/**
	 * An image setting's URL, or ''.
	 *
	 * @param string $key  Setting key.
	 * @param string $size Image size.
	 */
	public static function image_url( string $key, string $size = 'medium' ): string {
		$id  = (int) Settings::get( $key );
		$url = $id > 0 ? wp_get_attachment_image_url( $id, $size ) : false;
		return false === $url ? '' : $url;
	}

	/**
	 * The square app icon at a size, or ''.
	 *
	 * @param int $size Pixels.
	 */
	public static function app_icon( int $size ): string {
		$id  = (int) Settings::get( Appearance::APP_ICON );
		$src = $id > 0 ? wp_get_attachment_image_src( $id, array( $size, $size ) ) : false;
		return is_array( $src ) ? (string) $src[0] : '';
	}

	/**
	 * The theme's colour palette (theme.json), slug => [name, hex], for the brand picker.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function theme_palette(): array {
		$palette = function_exists( 'wp_get_global_settings' ) ? wp_get_global_settings( array( 'color', 'palette', 'theme' ) ) : array();
		$out     = array();
		foreach ( is_array( $palette ) ? $palette : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) && is_string( $entry['color'] ?? null ) && 1 === preg_match( Appearance::HEX, $entry['color'] ) ) {
				$out[ $entry['slug'] ] = array( (string) ( $entry['name'] ?? $entry['slug'] ), strtolower( $entry['color'] ) );
			}
		}
		return $out;
	}

	/**
	 * The theme's button background (theme.json), when it is a plain or palette colour.
	 */
	public static function theme_button_colour(): ?string {
		return self::global_colour( array( 'elements', 'button', 'color', 'background' ) );
	}

	/**
	 * The theme's page background, when it is a plain or palette colour.
	 */
	public static function theme_background(): ?string {
		return self::global_colour( array( 'color', 'background' ) );
	}

	/**
	 * The theme's button radius in px (px or rem), when it sets one.
	 */
	public static function theme_radius(): ?int {
		$value = function_exists( 'wp_get_global_styles' ) ? wp_get_global_styles( array( 'elements', 'button', 'border', 'radius' ) ) : null;
		if ( is_string( $value ) && 1 === preg_match( '/^(\d+(?:\.\d+)?)(px|rem|em)$/', trim( $value ), $m ) ) {
			return (int) round( (float) $m[1] * ( 'px' === $m[2] ? 1 : 16 ) );
		}
		return null;
	}

	/**
	 * A global style colour resolved to hex (a `var:preset|color|slug` or `var(--wp--preset--color--slug)` reference
	 * is looked up in the palette).
	 *
	 * @param string[] $path Global styles path.
	 */
	private static function global_colour( array $path ): ?string {
		$value = function_exists( 'wp_get_global_styles' ) ? wp_get_global_styles( $path ) : null;
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( 1 === preg_match( Appearance::HEX, $value ) ) {
			return strtolower( $value );
		}
		if ( 1 === preg_match( '/^(?:var:preset\|color\||var\(--wp--preset--color--)([a-z0-9-]+)\)?$/i', $value, $m ) ) {
			return self::theme_palette()[ strtolower( $m[1] ) ][1] ?? null;
		}
		return null;
	}

	/**
	 * The asset layer.
	 */
	private static function assets(): Assets {
		return new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
	}
}
