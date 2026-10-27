<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting\Auth;

use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Support\ServiceAccountToken;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Service-account auth. Reads the JSON key from the
 * PA_GA4_SERVICE_ACCOUNT_JSON constant (preferred, keeps it out of the DB) or
 * the stored option, mints a token, and caches it as a transient until expiry.
 */
final class ServiceAccountAuth implements AuthInterface {

	private const SCOPE           = 'https://www.googleapis.com/auth/analytics.readonly';
	private const TOKEN_TRANSIENT = 'precision_analytics_token';

	/** This request's token, so several API calls share one sign-in. */
	private ?string $token = null;

	private int $token_until = 0;

	/**
	 * @param string|null $key_json A key to use instead of the configured one
	 *                              (the settings screen trying a just-picked
	 *                              file before it is saved). Its token is
	 *                              never cached.
	 */
	public function __construct( private Options $options, private ?string $key_json = null ) {}

	public function isConfigured(): bool {
		return null !== $this->keyArray();
	}

	public function accessToken(): string|WP_Error {
		// Reused for the rest of this request (a trial key's token too — it is
		// just never written to the shared cache).
		if ( null !== $this->token && time() < $this->token_until ) {
			return $this->token;
		}

		$key = $this->keyArray();
		if ( null === $key ) {
			return new WP_Error( 'precision_analytics_no_key', __( 'No GA4 service account is configured.', 'precision-analytics' ) );
		}

		// The shared cache entry names the key it belongs to, so a different
		// key (replaced, or now from wp-config.php) never gets the old account's token.
		$identity = md5( (string) ( $key['client_email'] ?? '' ) . '|' . (string) ( $key['private_key_id'] ?? '' ) );
		$trial    = null !== $this->key_json;
		if ( ! $trial ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_array( $cached ) && ( $cached['id'] ?? '' ) === $identity && is_string( $cached['token'] ?? null ) && '' !== $cached['token'] ) {
				return $this->remember( $cached['token'], 60 );
			}
		}

		$result = ServiceAccountToken::fetch( $key, self::SCOPE );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$ttl = max( 60, $result['expires_in'] - 60 );
		if ( ! $trial ) {
			set_transient( self::TOKEN_TRANSIENT, [ 'id' => $identity, 'token' => $result['access_token'] ], $ttl );
		}
		return $this->remember( $result['access_token'], $ttl );
	}

	private function remember( string $token, int $ttl ): string {
		$this->token       = $token;
		$this->token_until = time() + $ttl;
		return $token;
	}

	/** Forget the cached token (call when the key changes). */
	public static function forgetToken(): void {
		delete_transient( self::TOKEN_TRANSIENT );
	}

	/**
	 * Where the key comes from: 'constant' (wp-config.php), 'option' (saved
	 * on the settings screen), 'unreadable' (saved, but this site's security
	 * keys changed so it can't be decrypted), or 'none'.
	 */
	public function source(): string {
		if ( null !== $this->key_json ) {
			return 'trial';
		}
		if ( self::fromConstant() ) {
			return 'constant';
		}
		$stored = $this->options->str( 'reporting.service_account_json' );
		if ( '' === trim( $stored ) ) {
			return 'none';
		}
		return ServiceAccountKey::isUnreadable( $stored ) ? 'unreadable' : 'option';
	}

	/**
	 * The key's email / project / key id for display (never the secret), or
	 * null without a usable key.
	 *
	 * @return array{email:string,project:string,key_id:string}|null
	 */
	public function summary(): ?array {
		$key = $this->keyArray();
		return null === $key ? null : ServiceAccountKey::summary( $key );
	}

	private static function fromConstant(): bool {
		return defined( 'PA_GA4_SERVICE_ACCOUNT_JSON' ) && is_string( PA_GA4_SERVICE_ACCOUNT_JSON ) && '' !== trim( PA_GA4_SERVICE_ACCOUNT_JSON );
	}

	/** @return array<string,mixed>|null */
	private function keyArray(): ?array {
		if ( null !== $this->key_json ) {
			$json = $this->key_json;
		} elseif ( self::fromConstant() ) {
			$json = (string) PA_GA4_SERVICE_ACCOUNT_JSON;
		} else {
			$json = (string) ServiceAccountKey::open( $this->options->str( 'reporting.service_account_json' ) );
		}

		$json = trim( $json );
		if ( '' === $json ) {
			return null;
		}

		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['client_email'] ) || empty( $data['private_key'] ) ) {
			return null;
		}
		return $data;
	}
}
