<?php
/**
 * Authenticated encryption for short-lived secrets kept in transients.
 *
 * A freshly minted Application Password has to survive one round trip:
 * the admin-post redirect to the Credentials screen (flash) and the
 * one-time download link (pack token). Transients land in wp_options or a
 * persistent object cache, which end up in database backups, replicas and
 * cache dumps. Sealing the value means those copies hold ciphertext only
 * (SEC-11, UX-19).
 *
 * The key is derived from the site's AUTH salt plus a per-use context, so
 * a database dump alone cannot decrypt anything. Pack tokens add the
 * download token itself to the context; only its hash is stored, so the
 * stored pack is unreadable even with the salts unless the URL is known.
 *
 * Uses libsodium's XSalsa20-Poly1305 secretbox. WordPress has bundled
 * sodium_compat since 5.2, so it is available on every supported install;
 * when it is not, seal() returns '' and callers store nothing secret.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Secret_Box {

	/** Prefix that versions the sealed format. */
	const PREFIX = 'ascsb1:';

	/**
	 * Whether sealing is possible on this install.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) && function_exists( 'wp_salt' );
	}

	/**
	 * Encrypt a JSON-able value.
	 *
	 * @param mixed  $value   Value to protect.
	 * @param string $context Binds the ciphertext to one use; open() must pass the same.
	 * @return string Sealed string, or '' when sealing is unavailable or failed.
	 */
	public static function seal( $value, $context ) {
		if ( ! self::available() ) {
			return '';
		}
		$plain = wp_json_encode( $value );
		if ( ! is_string( $plain ) ) {
			return '';
		}
		try {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key( $context ) );
		} catch ( Exception $e ) {
			return '';
		}
		return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext transport, not obfuscation.
	}

	/**
	 * Decrypt a value sealed with the same context.
	 *
	 * @param string $sealed  Output of seal().
	 * @param string $context Same context passed to seal().
	 * @return mixed|null The value, or null when missing, tampered or the context differs.
	 */
	public static function open( $sealed, $context ) {
		if ( ! is_string( $sealed ) || 0 !== strpos( $sealed, self::PREFIX ) || ! self::available() ) {
			return null;
		}
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext transport, not obfuscation.
		if ( ! is_string( $raw ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key( $context )
			);
		} catch ( Exception $e ) {
			return null;
		}
		if ( ! is_string( $plain ) ) {
			return null;
		}
		$value = json_decode( $plain, true );
		return JSON_ERROR_NONE === json_last_error() ? $value : null;
	}

	/**
	 * 32-byte key for one context.
	 *
	 * @param string $context Use context.
	 * @return string Binary key.
	 */
	private static function key( $context ) {
		return hash_hmac( 'sha256', 'ai-site-connector-secret-box|' . (string) $context, wp_salt( 'auth' ), true );
	}
}
