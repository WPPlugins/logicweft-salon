<?php
/**
 * Phone numbers as client keys.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

/**
 * Normalises a phone number to the stored key (ADR-011): an optional leading "+" and digits only.
 */
final class Phone {

	/**
	 * Fewest digits a stored phone may have.
	 */
	public const MIN_DIGITS = 6;

	/**
	 * Most digits (E.164 allows 15).
	 */
	public const MAX_DIGITS = 15;

	/**
	 * The stored form of a phone, or "" when it is not a phone number.
	 *
	 * @param string $raw Phone as typed, e.g. "+91 98480-12345" or "0044 20 7946 0000".
	 */
	public static function normalize( string $raw ): string {
		$raw    = trim( $raw );
		$plus   = str_starts_with( $raw, '+' );
		$digits = (string) preg_replace( '/\D+/', '', $raw );
		if ( ! $plus && str_starts_with( $digits, '00' ) ) {
			$plus   = true;
			$digits = substr( $digits, 2 );
		}
		$length = strlen( $digits );
		if ( $length < self::MIN_DIGITS || $length > self::MAX_DIGITS ) {
			return '';
		}
		return ( $plus ? '+' : '' ) . $digits;
	}

	/**
	 * Digits only, for partial search ("4801" finds "+919848012345").
	 *
	 * @param string $raw Partial phone.
	 */
	public static function digits( string $raw ): string {
		return (string) preg_replace( '/\D+/', '', $raw );
	}
}
