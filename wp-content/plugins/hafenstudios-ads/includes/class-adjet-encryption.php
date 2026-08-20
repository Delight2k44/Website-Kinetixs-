<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verschlüsselung sensibler Werte (BYOK-API-Key) mit libsodium.
 *
 * Schlüsselableitung: bevorzugt aus der wp-config.php-Konstante ADJET_SECRET_KEY.
 * Fehlt sie, wird einmalig ein zufälliger Schlüssel in den Optionen abgelegt
 * (autoload=no) – funktioniert, ist aber schwächer, weil Schlüssel und
 * Ciphertext dann in derselben DB liegen. Muster übernommen aus MemberJet.
 */
class Adjet_Encryption {

	/**
	 * Options-Name für das Fallback-Geheimnis.
	 */
	const KEY_OPTION = 'adjet_enc_key';

	/**
	 * Wert verschlüsseln. Rückgabe: base64( nonce . ciphertext ) oder '' bei Fehler.
	 *
	 * @param string $plaintext Klartext.
	 * @return string
	 */
	public static function encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;
		if ( '' === $plaintext ) {
			return '';
		}
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return '';
		}
		try {
			$key    = self::key();
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $key );
			sodium_memzero( $key );
			return base64_encode( $nonce . $cipher );
		} catch ( Exception $e ) {
			return '';
		} catch ( Error $e ) {
			return '';
		}
	}

	/**
	 * Wert entschlüsseln. Rückgabe: Klartext oder '' bei Fehler.
	 *
	 * @param string $encoded Base64( nonce . ciphertext ).
	 * @return string
	 */
	public static function decrypt( $encoded ) {
		$encoded = (string) $encoded;
		if ( '' === $encoded ) {
			return '';
		}
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		$raw = base64_decode( $encoded, true );
		if ( false === $raw || strlen( $raw ) < ( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) ) {
			return '';
		}
		try {
			$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$key    = self::key();
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
			sodium_memzero( $key );
			return ( false === $plain ) ? '' : $plain;
		} catch ( Exception $e ) {
			return '';
		} catch ( Error $e ) {
			return '';
		}
	}

	/**
	 * True, wenn der Verschlüsselungsschlüssel aus wp-config.php stammt (empfohlen).
	 *
	 * @return bool
	 */
	public static function has_config_key() {
		return defined( 'ADJET_SECRET_KEY' ) && '' !== (string) constant( 'ADJET_SECRET_KEY' );
	}

	/**
	 * 32-Byte-Schlüssel ableiten (an die WP-Salts gebunden).
	 *
	 * @return string
	 */
	private static function key() {
		$secret = self::has_config_key() ? (string) constant( 'ADJET_SECRET_KEY' ) : self::stored_secret();
		return sodium_crypto_generichash( $secret . wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Fallback-Geheimnis aus den Optionen (einmalig erzeugt).
	 *
	 * @return string
	 */
	private static function stored_secret() {
		$secret = get_option( self::KEY_OPTION );
		if ( ! is_string( $secret ) || '' === $secret ) {
			$secret = base64_encode( random_bytes( 32 ) );
			add_option( self::KEY_OPTION, $secret, '', 'no' );
		}
		return $secret;
	}
}
