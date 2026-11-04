<?php
/**
 * LogicWeft Salon → Appearance.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Appearance\Appearance;
use LogicWeft\Salon\Appearance\AppearanceStyle;
use LogicWeft\Salon\Appearance\Presets;
use LogicWeft\Salon\Settings\Schema;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;

/**
 * The Appearance tab of the settings page (ADR-043): its own submenu, the palette, brand, image and CSS controls,
 * and the live preview. The preview script (apps/admin) re-derives the colours with the TypeScript twin of
 * Branding as the owner edits; nothing is stored until Save.
 */
final class AppearancePage {

	public const SLUG = 'logicweft_salon-appearance';

	public const CONFIG_GLOBAL = 'LOGICWEFT_SALON_APPEARANCE';

	/**
	 * Hooks the submenu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 11 );
	}

	/**
	 * Adds LogicWeft Salon → Appearance, next to Settings.
	 */
	public static function menu(): void {
		add_submenu_page( LocationPage::MENU, __( 'Appearance', 'logicweft-salon' ), __( 'Appearance', 'logicweft-salon' ), 'manage_woocommerce', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * The settings page on the Appearance tab.
	 */
	public static function render(): void {
		SettingsPage::render( Schema::TAB_APPEARANCE );
	}

	/**
	 * The preview script, the media library, the design system's CSS and the current appearance.
	 */
	public static function enqueue(): void {
		wp_enqueue_media();
		$assets = new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
		if ( null !== $assets->app( 'admin', 'src/appearance.ts' ) ) {
			$assets->config( 'admin', self::CONFIG_GLOBAL, self::config() );
		}
		AppearanceStyle::enqueue();
		$assets->inline_style( 'appearance-page', '.lws-appearance{display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:24px;align-items:start}@media (max-width:1100px){.lws-appearance{grid-template-columns:1fr}}.lws-appearance .lws-preview{position:sticky;top:48px;padding:16px;border-radius:var(--lws-radius-lg);display:grid;gap:12px}.lws-swatches{display:flex;flex-wrap:wrap;gap:8px}.lws-swatch{display:inline-flex;flex-direction:column;align-items:center;gap:4px;font-size:12px;cursor:pointer}.lws-swatch input{position:absolute;opacity:0}.lws-swatch span{display:block;width:44px;height:32px;border-radius:6px;border:1px solid var(--lws-line-strong)}.lws-swatch input:checked+span{outline:2px solid var(--lws-focus);outline-offset:2px}.lws-swatch input:focus-visible+span{outline:2px solid var(--lws-focus)}.lws-derived{display:flex;gap:12px;flex-wrap:wrap;margin-top:8px}.lws-derived figure{margin:0;text-align:center;font-size:12px}.lws-derived figure span{display:block;width:64px;height:32px;border-radius:6px;border:1px solid var(--lws-line-strong)}.lws-media img{display:block;max-width:160px;max-height:80px;margin-bottom:4px}.lws-preview-email{border-radius:var(--lws-radius-md);overflow:hidden;border:1px solid var(--lws-line)}.lws-preview-email header{padding:12px 16px;background:var(--lws-brand);color:var(--lws-on-brand);font-weight:600}.lws-preview-email p{margin:0;padding:12px 16px;background:var(--lws-surface-raised)}' );
	}

	/**
	 * The preview script's data: presets, the theme's colours and the words it shows.
	 *
	 * @return array<string, mixed>
	 */
	public static function config(): array {
		return array(
			'presets'      => Presets::all(),
			'themeSurface' => AppearanceStyle::theme_background(),
			'themeRadius'  => AppearanceStyle::theme_radius(),
			'labels'       => array(
				'button'    => __( 'Button', 'logicweft-salon' ),
				'pressed'   => __( 'Pressed', 'logicweft-salon' ),
				'soft'      => __( 'Soft', 'logicweft-salon' ),
				'text'      => __( 'Text', 'logicweft-salon' ),
				/* translators: %s: the corrected colour. */
				'corrected' => __( 'This colour is too light for readable text, so %s is used instead.', 'logicweft-salon' ),
				'fallback'  => __( 'This colour is too light for links; links use the text colour.', 'logicweft-salon' ),
				'passes'    => __( 'All derived colours meet 4.5:1 contrast in light and dark.', 'logicweft-salon' ),
				'choose'    => __( 'Choose image', 'logicweft-salon' ),
				'use'       => __( 'Use this image', 'logicweft-salon' ),
			),
		);
	}

	/**
	 * An appearance control.
	 *
	 * @param string                $key     Setting key.
	 * @param string                $id      Element id.
	 * @param array<string, mixed>  $field   Field.
	 * @param mixed                 $value   Current value.
	 * @param array<string, string> $options Options (palette labels).
	 */
	public static function control( string $key, string $id, array $field, mixed $value, array $options ): void {
		switch ( $field['control'] ) {
			case 'palette':
				echo '<div class="lws-swatches" role="radiogroup" aria-label="' . esc_attr( (string) $field['label'] ) . '">';
				foreach ( $options as $preset => $label ) {
					self::swatch( $key, $preset, $label, Presets::brand( $preset ), $preset === $value );
				}
				self::swatch( $key, Presets::CUSTOM, __( 'Custom', 'logicweft-salon' ), '', Presets::CUSTOM === $value );
				echo '</div>';
				break;
			case 'brand':
				$current = AppearanceStyle::current()->brand;
				echo '<input type="color" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( is_string( $value ) && '' !== $value ? $value : $current ) . '" data-lws-brand />';
				$sources = array();
				foreach ( AppearanceStyle::theme_palette() as $entry ) {
					/* translators: %s: a colour name from the theme's palette. */
					$sources[] = array( sprintf( __( 'Theme palette · %s', 'logicweft-salon' ), $entry[0] ), $entry[1] );
				}
				$button = AppearanceStyle::theme_button_colour();
				if ( null !== $button ) {
					$sources[] = array( __( 'WooCommerce button colour', 'logicweft-salon' ), $button );
				}
				if ( array() !== $sources ) {
					echo ' <span class="lws-swatches" style="display:inline-flex;vertical-align:middle">';
					foreach ( $sources as $source ) {
						echo '<button type="button" class="button" data-lws-take="' . esc_attr( $source[1] ) . '" title="' . esc_attr( $source[0] ) . '"><span class="screen-reader-text">' . esc_html( $source[0] ) . '</span><span aria-hidden="true" style="display:inline-block;width:16px;height:16px;vertical-align:middle;border-radius:3px;background:' . esc_attr( $source[1] ) . '"></span></button>';
					}
					echo '</span>';
				}
				$derived = AppearanceStyle::current()->branding();
				echo '<div class="lws-derived" data-lws-derived aria-live="polite">';
				foreach ( array(
					array( __( 'Button', 'logicweft-salon' ), $derived['light']['brand'], '' ),
					array( __( 'Pressed', 'logicweft-salon' ), $derived['light']['brandStrong'], '' ),
					array( __( 'Soft', 'logicweft-salon' ), $derived['light']['brandSoft'], '' ),
					array( __( 'Text', 'logicweft-salon' ), $derived['light']['brandText'], number_format_i18n( (float) $derived['light']['ratios']['text'], 1 ) . ':1' ),
				) as $swatch ) {
					echo '<figure><span style="background:' . esc_attr( $swatch[1] ) . '"></span><figcaption>' . esc_html( trim( $swatch[0] . ' ' . $swatch[2] ) ) . '<br /><code>' . esc_html( $swatch[1] ) . '</code></figcaption></figure>';
				}
				echo '</div><p class="description" data-lws-contrast>';
				if ( $derived['corrected'] ) {
					/* translators: %s: the corrected colour. */
					echo esc_html( sprintf( __( 'This colour is too light for readable text, so %s is used instead.', 'logicweft-salon' ), $derived['brand'] ) );
				} else {
					echo esc_html__( 'All derived colours meet 4.5:1 contrast in light and dark.', 'logicweft-salon' );
				}
				echo '</p>';
				break;
			case 'media':
				$attachment = is_numeric( $value ) ? (int) $value : 0;
				$url        = $attachment > 0 ? wp_get_attachment_image_url( $attachment, 'thumbnail' ) : false;
				echo '<div class="lws-media" data-lws-media>';
				echo '<input type="hidden" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $attachment ) . '" />';
				echo '<img src="' . esc_url( false === $url ? '' : $url ) . '" alt=""' . ( false === $url ? ' hidden' : '' ) . ' />';
				echo '<button type="button" class="button" data-lws-media-choose aria-label="' . esc_attr( sprintf( '%1$s: %2$s', (string) $field['label'], __( 'Choose image', 'logicweft-salon' ) ) ) . '">' . esc_html__( 'Choose image', 'logicweft-salon' ) . '</button> ';
				echo '<button type="button" class="button-link" data-lws-media-remove' . ( $attachment > 0 ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'logicweft-salon' ) . '</button>';
				echo '</div>';
				break;
		}
	}

	/**
	 * The live preview: booking page, an Operator card and an email header, in a `.lws-app` root so the
	 * appearance CSS applies.
	 */
	public static function preview(): void {
		$look = AppearanceStyle::current();
		echo '<aside class="lws-app lws-preview ' . esc_attr( $look->font_class() ) . '" data-lws-preview aria-label="' . esc_attr__( 'Live preview', 'logicweft-salon' ) . '">';
		echo '<h2 class="lws-title" style="margin:0">' . esc_html__( 'Live preview', 'logicweft-salon' ) . '</h2>';
		echo '<p style="margin:0"><button type="button" class="button" data-lws-reset>' . esc_html__( 'Reset to preset', 'logicweft-salon' ) . '</button></p>';
		echo '<p class="lws-caption lws-muted" style="margin:0">' . esc_html__( 'Booking page', 'logicweft-salon' ) . '</p>';
		echo '<div class="lws-card"><p class="lws-body-strong" style="margin:0 0 4px">' . esc_html__( 'Women’s cut and blow-dry', 'logicweft-salon' ) . '</p>';
		echo '<p class="lws-small lws-muted" style="margin:0 0 8px">' . esc_html__( '45 min', 'logicweft-salon' ) . ' <span class="lws-badge" data-tone="success-soft">' . esc_html__( 'Added', 'logicweft-salon' ) . '</span></p>';
		echo '<button type="button" class="lws-btn lws-btn--primary lws-btn--block" tabindex="-1">' . esc_html__( 'Choose stylist and time', 'logicweft-salon' ) . '</button>';
		echo '<p style="margin:8px 0 0"><a class="lws-link" href="#" tabindex="-1">' . esc_html__( 'View the booking policy', 'logicweft-salon' ) . '</a></p></div>';
		echo '<p class="lws-caption lws-muted" style="margin:0">' . esc_html__( 'Operator App card', 'logicweft-salon' ) . '</p>';
		echo '<div class="lws-card"><p class="lws-body-strong" style="margin:0">' . esc_html__( '2:30 · Divya Nair', 'logicweft-salon' ) . ' <span class="lws-badge" data-tone="success">' . esc_html__( 'Confirmed', 'logicweft-salon' ) . '</span></p>';
		echo '<p class="lws-small lws-muted" style="margin:4px 0 8px">' . esc_html__( 'Facial · 60 min · Maya', 'logicweft-salon' ) . '</p>';
		echo '<span class="lws-badge" data-tone="info-soft">' . esc_html__( 'Arrived', 'logicweft-salon' ) . '</span> <span class="lws-badge" data-tone="success-soft">' . esc_html__( 'In chair', 'logicweft-salon' ) . '</span> <span class="lws-badge" data-tone="warn">' . esc_html__( 'Late', 'logicweft-salon' ) . '</span> <span class="lws-badge" data-tone="unpaid">' . esc_html__( 'Unpaid', 'logicweft-salon' ) . '</span>';
		echo '<p class="lws-caption lws-muted" style="margin:8px 0 0">' . esc_html__( 'Status colours are fixed in every palette.', 'logicweft-salon' ) . '</p></div>';
		echo '<div class="lws-preview-email"><header>' . esc_html( get_bloginfo( 'name' ) ) . '</header><p>' . esc_html__( 'Your appointment is confirmed.', 'logicweft-salon' ) . ' <a class="lws-link" href="#" tabindex="-1">' . esc_html__( 'Manage booking', 'logicweft-salon' ) . '</a></p></div>';
		echo '</aside>';
	}

	/**
	 * One palette swatch.
	 *
	 * @param string $key     Setting key.
	 * @param string $preset  Preset id.
	 * @param string $label   Label.
	 * @param string $colour  Swatch colour ('' for Custom).
	 * @param bool   $checked Whether chosen.
	 */
	private static function swatch( string $key, string $preset, string $label, string $colour, bool $checked ): void {
		$fill = '' === $colour ? 'background:conic-gradient(red,orange,yellow,green,blue,purple,red)' : 'background:' . $colour;
		echo '<label class="lws-swatch"><input type="radio" name="' . esc_attr( $key ) . '" value="' . esc_attr( $preset ) . '" ' . checked( $checked, true, false ) . ' /><span style="' . esc_attr( $fill ) . '"></span>' . esc_html( $label ) . '</label>';
	}
}
