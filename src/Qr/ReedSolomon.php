<?php
/**
 * Reed-Solomon error correction for QR codes.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Qr;

/**
 * Error correction codewords over GF(256) with the QR polynomial 0x11D.
 */
final class ReedSolomon {

	/**
	 * Multiplies two field elements.
	 *
	 * @param int $a Element.
	 * @param int $b Element.
	 */
	public static function multiply( int $a, int $b ): int {
		$product = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$product = ( $product << 1 ) ^ ( ( $product >> 7 ) * 0x11D );
			if ( 1 === ( $b >> $i & 1 ) ) {
				$product ^= $a;
			}
		}
		return $product & 0xFF;
	}

	/**
	 * The generator polynomial's coefficients (leading 1 left out) for a degree.
	 *
	 * @param int $degree Error correction codewords.
	 * @return int[]
	 */
	public static function generator( int $degree ): array {
		$poly                = array_fill( 0, $degree, 0 );
		$poly[ $degree - 1 ] = 1;
		$root                = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$poly[ $j ] = self::multiply( $poly[ $j ], $root ) ^ ( $poly[ $j + 1 ] ?? 0 );
			}
			$root = self::multiply( $root, 2 );
		}
		return $poly;
	}

	/**
	 * The error correction codewords for a block.
	 *
	 * @param int[] $data   Data codewords.
	 * @param int   $degree Error correction codewords.
	 * @return int[]
	 */
	public static function remainder( array $data, int $degree ): array {
		$generator = self::generator( $degree );
		$result    = array_fill( 0, $degree, 0 );
		foreach ( $data as $byte ) {
			$factor   = $byte ^ array_shift( $result );
			$result[] = 0;
			foreach ( $generator as $i => $coefficient ) {
				$result[ $i ] ^= self::multiply( $coefficient, $factor );
			}
		}
		return $result;
	}
}
