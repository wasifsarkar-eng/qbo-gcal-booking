<?php
/**
 * Secret encryption and token hashing.
 *
 * OAuth tokens and client secrets are encrypted at rest with libsodium using a key
 * from QGB_ENCRYPTION_KEY (recommended, define in wp-config.php) or derived from the
 * site's AUTH salts. Customer link tokens are never stored: only an HMAC hash is kept.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Crypto {
	private const PREFIX = 'qgbenc1:';

	/**
	 * 32-byte key.
	 *
	 * @return string
	 */
	private static function key(): string {
		$material = defined( 'QGB_ENCRYPTION_KEY' ) ? QGB_ENCRYPTION_KEY : ( ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' ) );
		return hash( 'sha256', 'qgb-enc|' . $material, true );
	}

	/**
	 * Encrypt a string.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a string. Returns '' when it cannot be decrypted (e.g. salts rotated).
	 *
	 * @param string $cipher Cipher text.
	 * @return string
	 */
	public static function decrypt( string $cipher ): string {
		if ( 0 !== strpos( $cipher, self::PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $cipher, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Generate an opaque URL-safe token.
	 *
	 * @param int $bytes Entropy bytes.
	 * @return string
	 */
	public static function token( int $bytes = 32 ): string {
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Keyed hash of a token for storage/lookup.
	 *
	 * @param string $token Token.
	 * @return string 64 hex chars.
	 */
	public static function hash_token( string $token ): string {
		return hash_hmac( 'sha256', $token, self::key() );
	}

	/**
	 * UUID v4.
	 *
	 * @return string
	 */
	public static function uuid(): string {
		return wp_generate_uuid4();
	}
}
