<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting\Auth;

use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A Google service-account JSON key: validated on the way in, summarised
 * for display without its secret, and sealed at rest.
 *
 * Validation names the usual mistakes in plain words — an OAuth client file
 * instead of a key, a key cut short by copy-and-paste — so the settings screen
 * can say what to do instead of "invalid JSON".
 *
 * Sealing encrypts the stored key with libsodium under a key derived from this
 * site's own security keys (wp_salt), so a database dump or backup on its own
 * doesn't expose the credential — provided those keys are real salts in
 * wp-config.php; when they're missing there, WordPress keeps generated ones
 * in the database and the settings screen says so (saltsInConfig()). If those
 * security keys change, the stored
 * key can no longer be opened and the settings screen asks for the file
 * again. Keys defined in wp-config.php are never stored and never sealed.
 */
final class ServiceAccountKey {

	public const SEALED_PREFIX = 'pa-sealed:v1:';

	/** md5 of a stored plain value sealLegacy() couldn't parse (so it isn't retried every request). */
	public const UNSEALABLE_OPTION = 'precision_analytics_unsealable';

	/**
	 * Validate a key file's contents.
	 *
	 * @return array{json:string,email:string,project:string,key_id:string}|WP_Error
	 */
	public static function parse( string $raw ): array|WP_Error {
		$data = json_decode( trim( $raw ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'precision_analytics_key_not_json', __( 'That isn\'t a JSON key file. In Google Cloud, open the service account → Keys → Add key → Create new key → JSON, and use the file that downloads.', 'precision-analytics' ) );
		}
		if ( isset( $data['installed'] ) || isset( $data['web'] ) ) {
			return new WP_Error( 'precision_analytics_key_oauth_client', __( 'That file is an OAuth client, not a service-account key. Use the JSON key from the service account\'s Keys tab instead.', 'precision-analytics' ) );
		}
		if ( 'service_account' !== ( $data['type'] ?? '' ) || ! is_string( $data['client_email'] ?? null ) || '' === $data['client_email'] ) {
			return new WP_Error( 'precision_analytics_key_not_service_account', __( 'That JSON file isn\'t a service-account key (it has no "type": "service_account" and client_email). Download a JSON key from the service account\'s Keys tab.', 'precision-analytics' ) );
		}
		// Google service accounts are always …@….gserviceaccount.com; anything
		// else (markup included) means a hand-edited or forged file.
		if ( ! self::isServiceAccountEmail( $data['client_email'] ) ) {
			return new WP_Error( 'precision_analytics_key_bad_email', __( 'That key\'s client_email isn\'t a Google service-account address (…@….gserviceaccount.com). Download a fresh JSON key from the service account\'s Keys tab and use it as it is.', 'precision-analytics' ) );
		}
		$private_key = is_string( $data['private_key'] ?? null ) ? $data['private_key'] : '';
		if ( '' === $private_key || ! function_exists( 'openssl_pkey_get_private' ) || false === openssl_pkey_get_private( $private_key ) ) {
			return new WP_Error( 'precision_analytics_key_unreadable', __( 'The key\'s private key can\'t be read — the file may have been edited or cut short. Download a fresh JSON key and use that file as it is.', 'precision-analytics' ) );
		}

		$summary = self::summary( $data );
		return [ 'json' => (string) wp_json_encode( $data ) ] + $summary;
	}

	public static function isServiceAccountEmail( string $email ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.gserviceaccount\.com$/', $email );
	}

	/**
	 * Whether this site's sealing secret lives only in wp-config.php. When
	 * AUTH_KEY / AUTH_SALT are missing or still the sample phrase, WordPress
	 * generates them and keeps them in the database — next to the sealed key,
	 * so a database copy alone could open it.
	 */
	public static function saltsInConfig(): bool {
		foreach ( [ 'AUTH_KEY', 'AUTH_SALT' ] as $name ) {
			$value = defined( $name ) ? (string) constant( $name ) : '';
			if ( '' === $value || 'put your unique phrase here' === $value ) {
				return false;
			}
		}
		return AUTH_KEY !== AUTH_SALT;
	}

	/**
	 * What the settings screen may show about a key — never the secret.
	 *
	 * @param array<string,mixed> $data Decoded key.
	 * @return array{email:string,project:string,key_id:string}
	 */
	public static function summary( array $data ): array {
		return [
			'email'   => is_string( $data['client_email'] ?? null ) ? $data['client_email'] : '',
			'project' => is_string( $data['project_id'] ?? null ) ? $data['project_id'] : '',
			'key_id'  => is_string( $data['private_key_id'] ?? null ) ? substr( $data['private_key_id'], 0, 8 ) : '',
		];
	}

	/** Encrypt key JSON for storage; returns it unchanged if libsodium is unavailable. */
	public static function seal( string $json ): string {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $json;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext → storable text, not obfuscation.
		return self::SEALED_PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $json, $nonce, self::secret() ) );
	}

	/**
	 * The key JSON from a stored value: sealed values are decrypted, plain
	 * JSON (stored before sealing existed) passes through. Null when it can't
	 * be opened — i.e. this site's security keys changed since it was saved.
	 */
	public static function open( string $stored ): ?string {
		$stored = trim( $stored );
		if ( '' === $stored ) {
			return null;
		}
		if ( ! str_starts_with( $stored, self::SEALED_PREFIX ) ) {
			return $stored;
		}
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see seal().
		$raw = base64_decode( substr( $stored, strlen( self::SEALED_PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::secret() );
		return false === $plain ? null : $plain;
	}

	/**
	 * Seal a key that an earlier version stored as plain JSON (run on
	 * upgrade). True if it was sealed; anything else is left as it is.
	 */
	public static function sealLegacy(): bool {
		$all = get_option( Options::OPTION );
		$raw = is_array( $all ) && is_string( $all['reporting']['service_account_json'] ?? null ) ? trim( $all['reporting']['service_account_json'] ) : '';
		if ( '' === $raw || str_starts_with( $raw, self::SEALED_PREFIX ) ) {
			return false;
		}
		// A value that couldn't be parsed before isn't parsed again on every request.
		$fingerprint = md5( $raw );
		if ( get_option( self::UNSEALABLE_OPTION ) === $fingerprint ) {
			return false;
		}
		$key = self::parse( $raw );
		if ( is_wp_error( $key ) ) {
			update_option( self::UNSEALABLE_OPTION, $fingerprint, false );
			return false;
		}
		$sealed = self::seal( $key['json'] );
		if ( $sealed === $key['json'] ) {
			return false; // No libsodium: nothing to gain.
		}
		$all['reporting']['service_account_json'] = $sealed;
		return (bool) update_option( Options::OPTION, $all );
	}

	/** Whether a stored value is sealed but can't be opened on this site any more. */
	public static function isUnreadable( string $stored ): bool {
		return '' !== trim( $stored ) && null === self::open( $stored );
	}

	private static function secret(): string {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|precision-analytics|service-account', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
