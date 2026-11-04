<?php
/**
 * Encryption at rest for health fields.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

/**
 * Encrypts allergy text with libsodium's secretbox under a key derived from the site's salts (ADR-011). Stored
 * values start with VERSION; anything else is read back as plain text.
 */
final class AllergyCipher {

	public const VERSION = 'lws1:';

	/**
	 * Creates the cipher.
	 *
	 * @param string $secret Key material, e.g. wp_salt( 'auth' ).
	 */
	public function __construct( private readonly string $secret ) {
	}

	/**
	 * The cipher for this site.
	 */
	public static function for_site(): self {
		return new self( wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) );
	}

	/**
	 * Key from the secret.
	 */
	private function key(): string {
		return sodium_crypto_generichash( 'logicweft-salon-allergies|' . $this->secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * The stored form of a plain text ("" stays "").
	 *
	 * @param string $plain Plain text.
	 */
	public function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::VERSION . sodium_bin2base64( $nonce . sodium_crypto_secretbox( $plain, $nonce, $this->key() ), SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/**
	 * The plain text of a stored value; "" when it cannot be decrypted (salts changed).
	 *
	 * @param string $stored Stored value.
	 */
	public function decrypt( string $stored ): string {
		if ( ! str_starts_with( $stored, self::VERSION ) ) {
			return $stored;
		}
		try {
			$raw = sodium_base642bin( substr( $stored, strlen( self::VERSION ) ), SODIUM_BASE64_VARIANT_ORIGINAL );
		} catch ( \SodiumException ) {
			return '';
		}
		if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			$this->key()
		);
		return false === $plain ? '' : $plain;
	}
}
