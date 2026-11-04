<?php
/**
 * Colour maths for branding.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appearance;

/**
 * Port of Plattivo's Domain\Appearance\Color (itself from its `color.ts`); apps/admin/src/color.ts is the twin, so
 * the live site and the admin preview produce the same colours (ADR-043). Hex in, hex out.
 */
final class Color {

	/**
	 * `#rgb` or `#rrggbb` to channels.
	 *
	 * @param string $hex Hex colour.
	 * @return array{0: int, 1: int, 2: int}
	 */
	public static function hex_to_rgb( string $hex ): array {
		$h = str_replace( '#', '', $hex );
		if ( 3 === strlen( $h ) ) {
			$h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
		}
		$n = (int) hexdec( substr( $h, 0, 6 ) );
		return array( ( $n >> 16 ) & 255, ( $n >> 8 ) & 255, $n & 255 );
	}

	/**
	 * Channels (any floats) to `#rrggbb`, rounded and clamped like `Math.round`.
	 *
	 * @param array{0: float|int, 1: float|int, 2: float|int} $rgb Channels.
	 */
	public static function rgb_to_hex( array $rgb ): string {
		$out = '#';
		foreach ( $rgb as $channel ) {
			$v    = (int) max( 0, min( 255, floor( $channel + 0.5 ) ) );
			$out .= str_pad( dechex( $v ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	/**
	 * WCAG relative luminance.
	 *
	 * @param array{0: float|int, 1: float|int, 2: float|int} $rgb Channels.
	 */
	public static function luminance( array $rgb ): float {
		$linear = array_map(
			static function ( $channel ): float {
				$v = $channel / 255;
				return $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
			},
			$rgb
		);
		return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
	}

	/**
	 * WCAG contrast ratio between two hex colours.
	 *
	 * @param string $a Hex.
	 * @param string $b Hex.
	 */
	public static function contrast( string $a, string $b ): float {
		$l1 = self::luminance( self::hex_to_rgb( $a ) );
		$l2 = self::luminance( self::hex_to_rgb( $b ) );
		return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
	}

	/**
	 * Mixes two colours; `$t` is the share of `$a`.
	 *
	 * @param string $a Hex.
	 * @param string $b Hex.
	 * @param float  $t Share of $a (0–1).
	 */
	public static function mix( string $a, string $b, float $t ): string {
		$x = self::hex_to_rgb( $a );
		$y = self::hex_to_rgb( $b );
		return self::rgb_to_hex(
			array(
				$x[0] * $t + $y[0] * ( 1 - $t ),
				$x[1] * $t + $y[1] * ( 1 - $t ),
				$x[2] * $t + $y[2] * ( 1 - $t ),
			)
		);
	}

	/**
	 * Mixes in black.
	 *
	 * @param string $hex   Hex.
	 * @param float  $share Share of black.
	 */
	public static function darken( string $hex, float $share ): string {
		return self::mix( '#000000', $hex, $share );
	}

	/**
	 * Mixes in white.
	 *
	 * @param string $hex   Hex.
	 * @param float  $share Share of white.
	 */
	public static function lighten( string $hex, float $share ): string {
		return self::mix( '#ffffff', $hex, $share );
	}
}
