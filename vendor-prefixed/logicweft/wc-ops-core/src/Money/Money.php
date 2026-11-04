<?php
/**
 * Exact money arithmetic.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Money;

use InvalidArgumentException;
use OverflowException;

/**
 * An amount in integer ten-thousandths of the store currency (moved from Plattivo, its ADR-023): the scale of
 * DECIMAL(12,4), no floats and no bcmath. Parses plain decimal strings; formats rounding half away from
 * zero; arithmetic throws on overflow instead of turning into a float. Display formatting stays with
 * WooCommerce (wc_price).
 */
final class Money {

	/**
	 * Decimal places held.
	 */
	public const SCALE = 4;

	/**
	 * Units per currency unit (10^SCALE).
	 */
	private const FACTOR = 10000;

	/**
	 * Creates the amount.
	 *
	 * @param int $units Ten-thousandths.
	 */
	private function __construct( private readonly int $units ) {
	}

	/**
	 * Zero.
	 */
	public static function zero(): self {
		return new self( 0 );
	}

	/**
	 * From ten-thousandths.
	 *
	 * @param int $units Ten-thousandths.
	 */
	public static function from_units( int $units ): self {
		return new self( $units );
	}

	/**
	 * Parses a plain decimal string such as "12", "12.5" or "-0.0001".
	 *
	 * Digits beyond the fourth decimal place must be zeros.
	 *
	 * @param string $decimal Decimal string ('.' separator, no grouping).
	 * @throws InvalidArgumentException When the string is not a plain decimal or needs more precision.
	 * @throws OverflowException        When the amount does not fit.
	 */
	public static function of( string $decimal ): self {
		if ( 1 !== preg_match( '/^(-)?(\d+)(?:\.(\d+))?$/', $decimal, $m ) ) {
			throw new InvalidArgumentException( 'Not a plain decimal amount.' );
		}
		$fraction = $m[3] ?? '';
		if ( strlen( $fraction ) > self::SCALE ) {
			if ( '' !== trim( substr( $fraction, self::SCALE ), '0' ) ) {
				throw new InvalidArgumentException( 'More than four decimal places.' );
			}
			$fraction = substr( $fraction, 0, self::SCALE );
		}
		$whole = ltrim( $m[2], '0' );
		if ( strlen( $whole ) > 14 ) {
			throw new OverflowException( 'Amount too large.' );
		}

		$units = (int) $whole * self::FACTOR + (int) str_pad( $fraction, self::SCALE, '0' );
		return new self( '-' === $m[1] ? -$units : $units );
	}

	/**
	 * Ten-thousandths.
	 */
	public function units(): int {
		return $this->units;
	}

	/**
	 * Sum.
	 *
	 * @param Money $other Addend.
	 * @throws OverflowException When the result does not fit.
	 */
	public function plus( self $other ): self {
		return new self( self::checked( $this->units + $other->units ) );
	}

	/**
	 * Difference.
	 *
	 * @param Money $other Subtrahend.
	 * @throws OverflowException When the result does not fit.
	 */
	public function minus( self $other ): self {
		return new self( self::checked( $this->units - $other->units ) );
	}

	/**
	 * Product with a whole quantity.
	 *
	 * @param int $quantity Quantity.
	 * @throws OverflowException When the result does not fit.
	 */
	public function times( int $quantity ): self {
		return new self( self::checked( $this->units * $quantity ) );
	}

	/**
	 * A percentage of this amount, rounded half away from zero to 4 dp (Plattivo ADR-023 §4).
	 *
	 * @param Money $percent Percentage as an amount, e.g. "12.5" for 12.5 %.
	 * @throws OverflowException When the result does not fit.
	 */
	public function percent( self $percent ): self {
		$product = self::checked( $this->units * $percent->units );
		// units × (percent units / 10^4) / 100 → divide by 10^6.
		$divisor  = 1000000;
		$absolute = abs( $product );
		$rounded  = intdiv( $absolute + intdiv( $divisor, 2 ), $divisor );
		return new self( $product < 0 ? -$rounded : $rounded );
	}

	/**
	 * This amount × $numerator / $denominator, rounded half away from zero to 4 dp: a line total for
	 * part of its quantity.
	 *
	 * @param int $numerator   Numerator (≥ 0).
	 * @param int $denominator Denominator (> 0).
	 * @throws OverflowException When the result does not fit.
	 */
	public function scale( int $numerator, int $denominator ): self {
		if ( $denominator <= 0 || $numerator < 0 ) {
			throw new OverflowException( 'Money scale needs a positive denominator.' );
		}
		$product  = self::checked( $this->units * $numerator );
		$absolute = abs( $product );
		$rounded  = intdiv( 2 * $absolute + $denominator, 2 * $denominator );
		return new self( $product < 0 ? -$rounded : $rounded );
	}

	/**
	 * The amount rounded to $places decimals (0–4), half away from zero.
	 *
	 * @param int $places Decimal places.
	 */
	public function round_to( int $places ): self {
		return self::of( $this->to_decimal( max( 0, min( self::SCALE, $places ) ) ) );
	}

	/**
	 * The larger of two amounts.
	 *
	 * @param Money $other Amount.
	 */
	public function max( self $other ): self {
		return $this->units >= $other->units ? $this : $other;
	}

	/**
	 * Negated amount.
	 */
	public function negate(): self {
		return new self( -$this->units );
	}

	/**
	 * Whether the amount is zero.
	 */
	public function is_zero(): bool {
		return 0 === $this->units;
	}

	/**
	 * Whether the amount is below zero.
	 */
	public function is_negative(): bool {
		return $this->units < 0;
	}

	/**
	 * -1, 0 or 1.
	 *
	 * @param Money $other Amount to compare with.
	 */
	public function compare( self $other ): int {
		return $this->units <=> $other->units;
	}

	/**
	 * Whether both amounts are equal.
	 *
	 * @param Money $other Amount to compare with.
	 */
	public function equals( self $other ): bool {
		return $this->units === $other->units;
	}

	/**
	 * Decimal string with $places decimals (0–4), rounding half away from zero.
	 *
	 * @param int $places Decimal places.
	 * @throws InvalidArgumentException When $places is outside 0–4.
	 */
	public function to_decimal( int $places = self::SCALE ): string {
		if ( $places < 0 || $places > self::SCALE ) {
			throw new InvalidArgumentException( 'Decimal places must be 0 to 4.' );
		}
		$step     = 10 ** ( self::SCALE - $places );
		$absolute = abs( $this->units );
		$rounded  = intdiv( $absolute + intdiv( $step, 2 ), $step ) * $step;

		$whole  = intdiv( $rounded, self::FACTOR );
		$string = (string) $whole;
		if ( $places > 0 ) {
			$fraction = str_pad( (string) ( $rounded % self::FACTOR ), self::SCALE, '0', STR_PAD_LEFT );
			$string  .= '.' . substr( $fraction, 0, $places );
		}
		return ( $this->units < 0 && 0 !== $rounded ? '-' : '' ) . $string;
	}

	/**
	 * Guards integer overflow (PHP turns it into a float).
	 *
	 * @param int|float $value Result of integer arithmetic.
	 * @throws OverflowException When $value overflowed.
	 */
	private static function checked( int|float $value ): int {
		if ( ! is_int( $value ) ) {
			throw new OverflowException( 'Money arithmetic overflow.' );
		}
		return $value;
	}
}
