<?php
/**
 * A QR code encoder.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Qr;

use InvalidArgumentException;

/**
 * Encodes text as a QR code locally (ISO/IEC 18004: byte mode, error correction level M, versions 1 to 10, the mask
 * with the lowest penalty) and draws it as SVG (ADR-037). Pure PHP: no WordPress call, no external service.
 */
final class QrCode {

	/**
	 * Per version (1-10), level M: [ data codewords per block, blocks in group 1, blocks in group 2 ] and the
	 * error correction codewords per block. Group 2 blocks hold one more data codeword.
	 */
	private const BLOCKS = array(
		1  => array( 16, 1, 0, 10 ),
		2  => array( 28, 1, 0, 16 ),
		3  => array( 44, 1, 0, 26 ),
		4  => array( 32, 2, 0, 18 ),
		5  => array( 43, 2, 0, 24 ),
		6  => array( 27, 4, 0, 16 ),
		7  => array( 31, 4, 0, 18 ),
		8  => array( 38, 2, 2, 22 ),
		9  => array( 36, 3, 2, 22 ),
		10 => array( 43, 4, 1, 26 ),
	);

	/**
	 * Alignment pattern centres per version.
	 */
	private const ALIGN = array(
		1  => array(),
		2  => array( 6, 18 ),
		3  => array( 6, 22 ),
		4  => array( 6, 26 ),
		5  => array( 6, 30 ),
		6  => array( 6, 34 ),
		7  => array( 6, 22, 38 ),
		8  => array( 6, 24, 42 ),
		9  => array( 6, 26, 46 ),
		10 => array( 6, 28, 50 ),
	);

	/**
	 * Modules: true is dark.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private array $modules = array();

	/**
	 * Function pattern modules, which masks skip.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private array $reserved = array();

	/**
	 * Side length in modules.
	 *
	 * @var int
	 */
	public readonly int $size;

	/**
	 * Version used.
	 *
	 * @var int
	 */
	public readonly int $version;

	/**
	 * Mask used (0-7).
	 *
	 * @var int
	 */
	public readonly int $mask;

	/**
	 * Encodes the text.
	 *
	 * @param string $text Text, UTF-8; up to 213 bytes.
	 * @throws InvalidArgumentException When the text is too long.
	 */
	public function __construct( string $text ) {
		$length  = strlen( $text );
		$version = 0;
		foreach ( self::BLOCKS as $candidate => $blocks ) {
			$capacity = $blocks[0] * $blocks[1] + ( $blocks[0] + 1 ) * $blocks[2];
			$header   = $candidate < 10 ? 12 : 20;
			if ( $header + 8 * $length <= 8 * $capacity ) {
				$version = $candidate;
				break;
			}
		}
		if ( 0 === $version ) {
			$error = new InvalidArgumentException( 'The text is too long for a QR code.' );
			throw $error;
		}
		$this->version = $version;
		$this->size    = 17 + 4 * $version;
		$codewords     = self::interleave( $version, self::data( $version, $text ) );

		$best    = PHP_INT_MAX;
		$picked  = array();
		$chosen  = 0;
		$pattern = $this->patterns();
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$this->modules = $pattern;
			$this->place( $codewords, $mask );
			$this->format( $mask );
			$score = $this->penalty();
			if ( $score < $best ) {
				$best   = $score;
				$picked = $this->modules;
				$chosen = $mask;
			}
		}
		$this->modules = $picked;
		$this->mask    = $chosen;
	}

	/**
	 * Whether a module is dark.
	 *
	 * @param int $x Column.
	 * @param int $y Row.
	 */
	public function dark( int $x, int $y ): bool {
		return $this->modules[ $y ][ $x ] ?? false;
	}

	/**
	 * The code as an SVG document, one path, with a four-module quiet zone.
	 *
	 * @param int $scale Pixels per module.
	 */
	public function svg( int $scale = 8 ): string {
		$side = ( $this->size + 8 ) * max( 1, $scale );
		$path = '';
		for ( $y = 0; $y < $this->size; $y++ ) {
			for ( $x = 0; $x < $this->size; $x++ ) {
				if ( $this->modules[ $y ][ $x ] ) {
					$path .= 'M' . ( $x + 4 ) . ' ' . ( $y + 4 ) . 'h1v1h-1z';
				}
			}
		}
		$box = $this->size + 8;
		return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $side . '" height="' . $side . '" viewBox="0 0 ' . $box . ' ' . $box . '" shape-rendering="crispEdges">'
			. '<rect width="' . $box . '" height="' . $box . '" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
	}

	/**
	 * Data codewords: byte mode header, the text, terminator and padding.
	 *
	 * @param int    $version Version.
	 * @param string $text    Text.
	 * @return int[]
	 */
	private static function data( int $version, string $text ): array {
		$blocks   = self::BLOCKS[ $version ];
		$capacity = $blocks[0] * $blocks[1] + ( $blocks[0] + 1 ) * $blocks[2];
		$bits     = '0100' . str_pad( decbin( strlen( $text ) ), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT );
		foreach ( str_split( $text ) as $char ) {
			$bits .= str_pad( decbin( ord( $char ) ), 8, '0', STR_PAD_LEFT );
		}
		$bits   .= str_repeat( '0', min( 4, 8 * $capacity - strlen( $bits ) ) );
		$bits   .= str_repeat( '0', ( 8 - strlen( $bits ) % 8 ) % 8 );
		$bytes   = array_map( 'bindec', str_split( $bits, 8 ) );
		$missing = $capacity - count( $bytes );
		for ( $pad = 0; $pad < $missing; $pad++ ) {
			$bytes[] = 0 === $pad % 2 ? 0xEC : 0x11;
		}
		return array_map( 'intval', $bytes );
	}

	/**
	 * Splits the data into blocks, adds error correction and interleaves.
	 *
	 * @param int   $version Version.
	 * @param int[] $data    Data codewords.
	 * @return int[]
	 */
	private static function interleave( int $version, array $data ): array {
		[ $short, $group1, $group2, $ecc ] = self::BLOCKS[ $version ];
		$blocks                            = array();
		$offset                            = 0;
		for ( $i = 0; $i < $group1 + $group2; $i++ ) {
			$length   = $short + ( $i < $group1 ? 0 : 1 );
			$blocks[] = array_slice( $data, $offset, $length );
			$offset  += $length;
		}
		$out = array();
		for ( $i = 0; $i <= $short; $i++ ) {
			foreach ( $blocks as $block ) {
				if ( isset( $block[ $i ] ) ) {
					$out[] = $block[ $i ];
				}
			}
		}
		$checks = array_map( static fn( array $block ): array => ReedSolomon::remainder( $block, $ecc ), $blocks );
		for ( $i = 0; $i < $ecc; $i++ ) {
			foreach ( $checks as $check ) {
				$out[] = $check[ $i ];
			}
		}
		return $out;
	}

	/**
	 * Draws finder, timing and alignment patterns, the dark module and reserves format and version areas.
	 *
	 * @return array<int, array<int, bool>>
	 */
	private function patterns(): array {
		$this->modules  = array_fill( 0, $this->size, array_fill( 0, $this->size, false ) );
		$this->reserved = $this->modules;
		foreach ( array( array( 0, 0 ), array( $this->size - 7, 0 ), array( 0, $this->size - 7 ) ) as [ $fx, $fy ] ) {
			for ( $dy = -1; $dy <= 7; $dy++ ) {
				for ( $dx = -1; $dx <= 7; $dx++ ) {
					$ring = max( abs( $dx - 3 ), abs( $dy - 3 ) );
					$this->set( $fx + $dx, $fy + $dy, 2 !== $ring && $ring <= 3 );
				}
			}
		}
		for ( $i = 8; $i < $this->size - 8; $i++ ) {
			$this->set( $i, 6, 0 === $i % 2 );
			$this->set( 6, $i, 0 === $i % 2 );
		}
		$centres = self::ALIGN[ $this->version ];
		$last    = count( $centres ) - 1;
		foreach ( $centres as $i => $cx ) {
			foreach ( $centres as $j => $cy ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $last === $j ) || ( $last === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$ring = max( abs( $dx ), abs( $dy ) );
						$this->set( $cx + $dx, $cy + $dy, 1 !== $ring );
					}
				}
			}
		}
		$this->set( 8, $this->size - 8, true );
		for ( $i = 0; $i < 9; $i++ ) {
			$this->reserve( 8, $i );
			$this->reserve( $i, 8 );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->reserve( $this->size - 1 - $i, 8 );
			$this->reserve( 8, $this->size - 1 - $i );
		}
		if ( $this->version >= 7 ) {
			$bits = self::version_bits( $this->version );
			for ( $i = 0; $i < 18; $i++ ) {
				$dark = 1 === ( $bits >> $i & 1 );
				$a    = intdiv( $i, 3 );
				$b    = $this->size - 11 + $i % 3;
				$this->set( $a, $b, $dark );
				$this->set( $b, $a, $dark );
			}
		}
		return $this->modules;
	}

	/**
	 * Sets a function module (ignores positions off the symbol).
	 *
	 * @param int  $x    Column.
	 * @param int  $y    Row.
	 * @param bool $dark Dark.
	 */
	private function set( int $x, int $y, bool $dark ): void {
		if ( $x < 0 || $y < 0 || $x >= $this->size || $y >= $this->size ) {
			return;
		}
		$this->modules[ $y ][ $x ]  = $dark;
		$this->reserved[ $y ][ $x ] = true;
	}

	/**
	 * Reserves a module without changing it.
	 *
	 * @param int $x Column.
	 * @param int $y Row.
	 */
	private function reserve( int $x, int $y ): void {
		$this->reserved[ $y ][ $x ] = true;
	}

	/**
	 * Places the codewords in the zigzag order, masked.
	 *
	 * @param int[] $codewords Codewords.
	 * @param int   $mask      Mask.
	 */
	private function place( array $codewords, int $mask ): void {
		$bit   = 0;
		$total = 8 * count( $codewords );
		$up    = true;
		for ( $right = $this->size - 1; $right > 0; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $step = 0; $step < $this->size; $step++ ) {
				$y = $up ? $this->size - 1 - $step : $step;
				for ( $dx = 0; $dx < 2; $dx++ ) {
					$x = $right - $dx;
					if ( $this->reserved[ $y ][ $x ] ) {
						continue;
					}
					$dark = false;
					if ( $bit < $total ) {
						$dark = 1 === ( $codewords[ $bit >> 3 ] >> ( 7 - ( $bit & 7 ) ) & 1 );
					}
					++$bit;
					$this->modules[ $y ][ $x ] = self::masked( $mask, $x, $y ) !== $dark;
				}
			}
			$up = ! $up;
		}
	}

	/**
	 * Whether the mask flips a module.
	 *
	 * @param int $mask Mask.
	 * @param int $x    Column.
	 * @param int $y    Row.
	 */
	private static function masked( int $mask, int $x, int $y ): bool {
		return match ( $mask ) {
			0 => 0 === ( ( $x + $y ) % 2 ),
			1 => 0 === ( $y % 2 ),
			2 => 0 === ( $x % 3 ),
			3 => 0 === ( ( $x + $y ) % 3 ),
			4 => 0 === ( ( intdiv( $y, 2 ) + intdiv( $x, 3 ) ) % 2 ),
			5 => 0 === ( ( $x * $y ) % 2 + ( $x * $y ) % 3 ),
			6 => 0 === ( ( $x * $y ) % 2 + ( $x * $y ) % 3 ) % 2,
			default => 0 === ( ( $x + $y ) % 2 + ( $x * $y ) % 3 ) % 2,
		};
	}

	/**
	 * Writes the format information (level M, the mask) in both copies.
	 *
	 * @param int $mask Mask.
	 */
	private function format( int $mask ): void {
		$data = $mask; // Level M is 00.
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		for ( $i = 0; $i < 15; $i++ ) {
			$dark = 1 === ( $bits >> $i & 1 );
			// First copy, around the top-left finder.
			if ( $i < 6 ) {
				$this->modules[ $i ][8] = $dark;
			} elseif ( $i < 8 ) {
				$this->modules[ $i + 1 ][8] = $dark;
			} elseif ( 8 === $i ) {
				$this->modules[8][7] = $dark;
			} else {
				$this->modules[8][ 14 - $i ] = $dark;
			}
			// Second copy, split between the other two finders.
			if ( $i < 8 ) {
				$this->modules[8][ $this->size - 1 - $i ] = $dark;
			} else {
				$this->modules[ $this->size - 15 + $i ][8] = $dark;
			}
		}
		$this->modules[ $this->size - 8 ][8] = true;
	}

	/**
	 * The 18-bit version information.
	 *
	 * @param int $version Version.
	 */
	private static function version_bits( int $version ): int {
		$rem = $version;
		for ( $i = 0; $i < 12; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
		}
		return ( $version << 12 ) | $rem;
	}

	/**
	 * The mask penalty score (rules 1 to 4).
	 */
	private function penalty(): int {
		$score = 0;
		$n     = $this->size;
		$dark  = 0;
		for ( $a = 0; $a < $n; $a++ ) {
			$row = '';
			$col = '';
			for ( $b = 0; $b < $n; $b++ ) {
				$row  .= $this->modules[ $a ][ $b ] ? '1' : '0';
				$col  .= $this->modules[ $b ][ $a ] ? '1' : '0';
				$dark += $this->modules[ $a ][ $b ] ? 1 : 0;
			}
			foreach ( array( $row, $col ) as $line ) {
				preg_match_all( '/0{5,}|1{5,}/', $line, $runs );
				foreach ( $runs[0] as $run ) {
					$score += strlen( $run ) - 2;
				}
				$score += 40 * preg_match_all( '/(?=10111010000|00001011101)/', $line );
			}
		}
		for ( $y = 0; $y < $n - 1; $y++ ) {
			for ( $x = 0; $x < $n - 1; $x++ ) {
				$c = $this->modules[ $y ][ $x ];
				if ( $c === $this->modules[ $y ][ $x + 1 ] && $c === $this->modules[ $y + 1 ][ $x ] && $c === $this->modules[ $y + 1 ][ $x + 1 ] ) {
					$score += 3;
				}
			}
		}
		$score += 10 * intdiv( abs( 20 * $dark - 10 * $n * $n ), $n * $n );
		return $score;
	}
}
