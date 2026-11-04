<?php
/**
 * Brand colour → derived tokens with guaranteed contrast.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appearance;

/**
 * Port of Plattivo's `deriveBranding()` (its Domain\Appearance\Branding), with one addition (ADR-043): when neither
 * white nor the ink reaches 4.5:1 on the brand, the brand itself is darkened until white does, and that corrected
 * shade is what the owner is shown and what is used. apps/admin/src/branding.ts is the twin; the shared fixtures in
 * tests/fixtures/appearance keep the two identical.
 */
final class Branding {

	public const MIN_CONTRAST = 4.5;

	/** Text on the dark-mode brand when white is not readable. */
	public const DARK_ON_BRAND = '#0b1f17';

	/**
	 * Derives brand, strong, soft, on-brand and text colours for light and dark.
	 *
	 * @param string                $brand Brand hex.
	 * @param array<string, string> $opts  surfaceLight, surfaceDark, inkLight, inkDark.
	 * @return array{brand: string, corrected: bool, fallback: bool, light: array<string, mixed>, dark: array<string, mixed>}
	 */
	public static function derive( string $brand, array $opts = array() ): array {
		$surfaces = array(
			'light' => $opts['surfaceLight'] ?? '#faf7f2',
			'dark'  => $opts['surfaceDark'] ?? '#151311',
		);
		$inks     = array(
			'light' => $opts['inkLight'] ?? '#1e1a16',
			'dark'  => $opts['inkDark'] ?? '#f2ece4',
		);

		// The guard: a brand no text colour can sit on is corrected before anything is derived from it.
		$brand = strtolower( $brand );
		$asked = $brand;
		$guard = 0;
		while ( max( Color::contrast( '#ffffff', $brand ), Color::contrast( $inks['light'], $brand ) ) < self::MIN_CONTRAST && $guard++ < 20 ) {
			$brand = Color::darken( $brand, 0.06 );
		}

		$dark_brand = Color::lighten( $brand, 0.3 );
		$guard      = 0;
		while ( Color::contrast( self::DARK_ON_BRAND, $dark_brand ) < self::MIN_CONTRAST && $guard++ < 12 ) {
			$dark_brand = Color::lighten( $dark_brand, 0.06 );
		}

		$fallback = false;
		$derive   = static function ( string $theme ) use ( $brand, $dark_brand, $surfaces, $inks, &$fallback ): array {
			$is_dark  = 'dark' === $theme;
			$b        = $is_dark ? $dark_brand : $brand;
			$surface  = $surfaces[ $theme ];
			$ink      = $inks[ $theme ];
			$on_brand = Color::contrast( '#ffffff', $b ) >= self::MIN_CONTRAST ? '#ffffff' : ( $is_dark ? self::DARK_ON_BRAND : $ink );
			$text     = $b;
			$steps    = 0;
			while ( Color::contrast( $text, $surface ) < self::MIN_CONTRAST && $steps++ < 12 ) {
				$text = $is_dark ? Color::lighten( $text, 0.04 ) : Color::darken( $text, 0.04 );
			}
			if ( Color::contrast( $text, $surface ) < self::MIN_CONTRAST ) {
				$text     = $ink;
				$fallback = true;
			}
			return array(
				'brand'       => $b,
				'brandStrong' => $is_dark ? Color::lighten( $b, 0.12 ) : Color::darken( $b, 0.12 ),
				'brandSoft'   => Color::mix( $b, $surface, 0.12 ),
				'onBrand'     => $on_brand,
				'brandText'   => $text,
				'ratios'      => array(
					'onBrand' => self::round2( Color::contrast( $on_brand, $b ) ),
					'text'    => self::round2( Color::contrast( $text, $surface ) ),
				),
			);
		};

		// Derive first: $fallback is set while deriving.
		$light = $derive( 'light' );
		$dark  = $derive( 'dark' );
		return array(
			'brand'     => $brand,
			'corrected' => $asked !== $brand,
			'fallback'  => $fallback,
			'light'     => $light,
			'dark'      => $dark,
		);
	}

	/**
	 * `+n.toFixed(2)`.
	 *
	 * @param float $n Number.
	 */
	private static function round2( float $n ): float {
		return (float) sprintf( '%.2f', $n );
	}
}
