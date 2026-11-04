<?php
/**
 * Email and phone addresses: normalised, hashed and hinted.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * The send log and opt-out list never hold a full address (ADR-002 §5, §7): a salted SHA-256 of the
 * normalised address to match on, and a hint for people reading the log.
 */
final class Address {

	public const EMAIL = 'email';
	public const PHONE = 'phone';

	/**
	 * A lowercase email, or null when it is not one.
	 *
	 * @param string $email Email as entered.
	 */
	public static function email( string $email ): ?string {
		$email = strtolower( trim( $email ) );
		return false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ? null : $email;
	}

	/**
	 * An E.164 phone ("+919876543210"), or null when it is not one. Spaces, dashes, dots and brackets are
	 * dropped; a leading "00" becomes "+". Numbers without a country code are not guessed.
	 *
	 * @param string $phone Phone as entered.
	 */
	public static function phone( string $phone ): ?string {
		$phone = (string) preg_replace( '/[\s().-]+/', '', $phone );
		if ( str_starts_with( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		}
		return 1 === preg_match( '/^\+[1-9][0-9]{6,14}$/', $phone ) ? $phone : null;
	}

	/**
	 * Salted hash of a normalised address.
	 *
	 * @param string $normalised Output of email() or phone().
	 * @param string $salt       The plugin's site salt.
	 */
	public static function hash( string $normalised, string $salt ): string {
		return hash( 'sha256', $salt . '|' . $normalised );
	}

	/**
	 * A hint for the log: "a…@example.com", "…3210".
	 *
	 * @param string $normalised Output of email() or phone().
	 */
	public static function hint( string $normalised ): string {
		$at = strpos( $normalised, '@' );
		if ( false !== $at ) {
			return substr( $normalised, 0, 1 ) . '…' . substr( $normalised, $at );
		}
		return '…' . substr( $normalised, -4 );
	}

	/**
	 * Normalises an address of either kind ("@" decides), or null.
	 *
	 * @param string $address Email or phone.
	 */
	public static function any( string $address ): ?string {
		return str_contains( $address, '@' ) ? self::email( $address ) : self::phone( $address );
	}
}
