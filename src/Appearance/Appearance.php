<?php
/**
 * The appearance settings as values and CSS.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appearance;

/**
 * Normalised appearance (ADR-043) and the CSS it compiles to. Pure: the theme's background and button radius are
 * passed in. Selectors are raised so the block wins over the core's tokens.css and components.css in any order:
 * light `:is(.lws-app,.lws-shell):not([data-theme="dark"])` (0,2,0), dark doubled (0,3,0), cards (0,3,1).
 */
final class Appearance {

	public const PRESET   = 'appearance_preset';
	public const BRAND    = 'appearance_brand';
	public const SURFACE  = 'appearance_surface';
	public const MODE     = 'appearance_mode';
	public const OP_MODE  = 'appearance_operator_mode';
	public const SHAPE    = 'appearance_shape';
	public const CARDS    = 'appearance_cards';
	public const DENSITY  = 'appearance_density';
	public const FONTS    = 'appearance_fonts';
	public const LOGO     = 'appearance_logo';
	public const COVER    = 'appearance_cover';
	public const APP_ICON = 'appearance_app_icon';
	public const SHARE    = 'appearance_share_image';

	public const SURFACES = array( 'cream', 'white', 'theme' );

	public const MODES = array( 'light', 'dark', 'auto', 'theme' );

	public const OP_MODES = array( 'auto', 'light', 'dark' );

	public const SHAPES = array(
		'rounded' => 10,
		'pill'    => 999,
		'square'  => 2,
		'theme'   => null,
	);

	public const CARD_STYLES = array( 'bordered', 'soft', 'flat' );

	public const DENSITIES = array( 'comfortable', 'compact' );

	public const FONT_MODES = array( 'theme', 'bundled', 'system' );

	public const HEX = '/^#[0-9a-fA-F]{6}$/';

	/** The light ink surfaces are mixed with. */
	private const INK = '#1e1a16';

	private const ROOT = ':is(.lws-app,.lws-shell)';

	/**
	 * Normalised values.
	 *
	 * @param string $preset     Preset id or `custom`.
	 * @param string $brand      Brand hex as chosen (lowercase).
	 * @param string $surface    Light surface hex.
	 * @param string $mode       Booking page colour mode.
	 * @param string $op_mode    Operator App colour mode.
	 * @param int    $radius     Control radius in px.
	 * @param string $cards      Card style.
	 * @param string $density    Staff screen density.
	 * @param string $fonts      Font mode.
	 */
	private function __construct(
		public readonly string $preset,
		public readonly string $brand,
		public readonly string $surface,
		public readonly string $mode,
		public readonly string $op_mode,
		public readonly int $radius,
		public readonly string $cards,
		public readonly string $density,
		public readonly string $fonts,
	) {
	}

	/**
	 * From the settings; anything invalid falls back to its default.
	 *
	 * @param array<string, mixed> $values       Settings (only the appearance keys are read).
	 * @param string|null          $theme_bg     The theme's background hex, when it has one.
	 * @param int|null             $theme_radius The theme's button radius in px, when it has one.
	 */
	public static function from_settings( array $values, ?string $theme_bg = null, ?int $theme_radius = null ): self {
		$pick   = static fn( mixed $value, array $allowed ): string => is_string( $value ) && in_array( $value, $allowed, true ) ? $value : (string) $allowed[0];
		$preset = $pick( $values[ self::PRESET ] ?? null, array_merge( array_keys( Presets::all() ), array( Presets::CUSTOM ) ) );
		$custom = is_string( $values[ self::BRAND ] ?? null ) && 1 === preg_match( self::HEX, $values[ self::BRAND ] ) ? strtolower( $values[ self::BRAND ] ) : null;
		$brand  = Presets::CUSTOM === $preset && null !== $custom ? $custom : Presets::brand( $preset );

		$surface = match ( $pick( $values[ self::SURFACE ] ?? null, self::SURFACES ) ) {
			'white' => '#ffffff',
			// A theme background must keep the ink readable; otherwise the warm tint stays.
			'theme' => null !== $theme_bg && 1 === preg_match( self::HEX, $theme_bg ) && Color::contrast( self::INK, $theme_bg ) >= Branding::MIN_CONTRAST ? strtolower( $theme_bg ) : Presets::tint( $preset ),
			default => Presets::tint( $preset ),
		};

		$shape  = $pick( $values[ self::SHAPE ] ?? null, array_keys( self::SHAPES ) );
		$radius = self::SHAPES[ $shape ] ?? max( 0, min( 999, $theme_radius ?? 10 ) );

		return new self(
			$preset,
			$brand,
			$surface,
			$pick( $values[ self::MODE ] ?? null, self::MODES ),
			$pick( $values[ self::OP_MODE ] ?? null, self::OP_MODES ),
			$radius,
			$pick( $values[ self::CARDS ] ?? null, self::CARD_STYLES ),
			$pick( $values[ self::DENSITY ] ?? null, self::DENSITIES ),
			$pick( $values[ self::FONTS ] ?? null, self::FONT_MODES )
		);
	}

	/**
	 * The derived brand colours against this surface.
	 *
	 * @return array{brand: string, corrected: bool, fallback: bool, light: array<string, mixed>, dark: array<string, mixed>}
	 */
	public function branding(): array {
		return Branding::derive( $this->brand, array( 'surfaceLight' => $this->surface ) );
	}

	/**
	 * The font class for a root: the booking page follows the setting; the Operator App has no theme, so "match
	 * theme" means LogicWeft Salon fonts there.
	 *
	 * @param bool $operator Whether for the Operator App.
	 */
	public function font_class( bool $operator = false ): string {
		$mode = $operator && 'theme' === $this->fonts ? 'bundled' : $this->fonts;
		return match ( $mode ) {
			'bundled' => 'lws-font-lws',
			'system'   => 'lws-font-system',
			default    => 'lws-font-theme',
		};
	}

	/**
	 * The CSS for the booking widget and the Operator App roots.
	 */
	public function css(): string {
		$root    = self::ROOT;
		$derived = $this->branding();
		$light   = self::brand_vars( $derived['light'] ) . sprintf(
			';--lws-surface:%1$s;--lws-surface-sunken:%2$s;--lws-line:%3$s;--lws-line-strong:%4$s;--lws-focus:%5$s',
			$this->surface,
			Color::mix( self::INK, $this->surface, 0.06 ),
			Color::mix( self::INK, $this->surface, 0.12 ),
			Color::mix( self::INK, $this->surface, 0.28 ),
			$derived['light']['brandText']
		);
		$parts   = array(
			$root . ':not([data-theme="dark"]){' . $light . '}',
			$root . $root . '[data-theme="dark"]{' . self::brand_vars( $derived['dark'] ) . '}',
			$root . $root . '{--lws-radius-ctl:' . $this->radius . 'px}',
			$root . '.lws-font-system{--lws-font-display:system-ui,-apple-system,"Segoe UI",sans-serif;--lws-font-sans:system-ui,-apple-system,"Segoe UI",sans-serif}',
		);
		if ( 'soft' === $this->cards ) {
			$parts[] = 'body ' . $root . $root . ' .lws-card{border-color:transparent;box-shadow:var(--lws-shadow-sm)}';
		} elseif ( 'flat' === $this->cards ) {
			$parts[] = 'body ' . $root . $root . ' .lws-card{border-color:transparent;box-shadow:none;background:var(--lws-surface-sunken)}';
		}
		if ( 'compact' === $this->density ) {
			$parts[] = '.lws-shell.lws-shell{--lws-space-2:6px;--lws-space-3:8px;--lws-space-4:12px;--lws-space-5:16px;--lws-space-6:18px}';
		}
		return implode( "\n", $parts );
	}

	/**
	 * The email header and button colours (WooCommerce's email template ids), so emails match the widget.
	 */
	public function email_css(): string {
		$light = $this->branding()['light'];
		return sprintf(
			'#template_header{background-color:%1$s;color:%2$s;border-bottom:0}#template_header h1,#template_header h1 a{color:%2$s;text-shadow:none}a{color:%3$s}h2,h3{color:%3$s}.lws-email-button,a.button{background-color:%1$s;color:%2$s;border-radius:%4$dpx}',
			$light['brand'],
			$light['onBrand'],
			$light['brandText'],
			min( $this->radius, 24 )
		);
	}

	/**
	 * The five brand variables.
	 *
	 * @param array<string, mixed> $theme One theme of Branding::derive().
	 */
	private static function brand_vars( array $theme ): string {
		return sprintf(
			'--lws-brand:%1$s;--lws-brand-strong:%2$s;--lws-brand-soft:%3$s;--lws-on-brand:%4$s;--lws-brand-text:%5$s',
			$theme['brand'],
			$theme['brandStrong'],
			$theme['brandSoft'],
			$theme['onBrand'],
			$theme['brandText']
		);
	}
}
