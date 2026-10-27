<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\AdminApiClient;
use OrchardGrove\PrecisionAnalytics\Reporting\Cache;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\AuthInterface;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountAuth;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountKey;
use OrchardGrove\PrecisionAnalytics\Reporting\GoogleError;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;
use WP_Error;

/**
 * The guided service-account setup: key validation (with plain-English
 * reasons), sealing at rest, the write-only key on save, Google error
 * translation, and the Admin API calls behind "Find my properties".
 */
final class ServiceAccountSetupTest extends TestCase {

	private static string $pem = '';

	private string $salt = 'site-salt-1';

	/** @var array<int,array{0:string,1:string,2:string,3:string}> add_settings_error() calls during save(). */
	private array $messages = [];

	/** @var string[] What a save deleted ("transient:…" / "option:…"). */
	private array $deleted = [];

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_salt' )->alias( fn() => $this->salt );
		if ( '' === self::$pem ) {
			$pair = openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
			if ( false === $pair ) {
				$this->markTestSkipped( 'OpenSSL could not generate a test key.' );
			}
			openssl_pkey_export( $pair, $pem );
			self::$pem = $pem;
		}
	}

	private function keyJson( array $override = [] ): string {
		return (string) json_encode(
			$override + [
				'type'           => 'service_account',
				'project_id'     => 'ogm-analytics',
				'private_key_id' => '1a2b3c4d5e6f7a8b',
				'private_key'    => self::$pem,
				'client_email'   => 'precision-analytics@ogm-analytics.iam.gserviceaccount.com',
				'token_uri'      => 'https://oauth2.googleapis.com/token',
			]
		);
	}

	// --- ServiceAccountKey ----------------------------------------------------------

	public function testAValidKeyParsesToItsSummary(): void {
		$key = ServiceAccountKey::parse( $this->keyJson() );
		$this->assertIsArray( $key );
		$this->assertSame( 'precision-analytics@ogm-analytics.iam.gserviceaccount.com', $key['email'] );
		$this->assertSame( 'ogm-analytics', $key['project'] );
		$this->assertSame( '1a2b3c4d', $key['key_id'], 'Only the first 8 characters of the key id.' );
		$this->assertSame( self::$pem, json_decode( $key['json'], true )['private_key'] );
	}

	public function testTheUsualWrongFilesAreNamed(): void {
		$cases = [
			'not JSON'          => [ 'not json at all', 'precision_analytics_key_not_json' ],
			'OAuth client file' => [ '{"web":{"client_id":"x.apps.googleusercontent.com","client_secret":"y"}}', 'precision_analytics_key_oauth_client' ],
			'installed client'  => [ '{"installed":{"client_id":"x"}}', 'precision_analytics_key_oauth_client' ],
			'some other JSON'   => [ '{"hello":"world"}', 'precision_analytics_key_not_service_account' ],
			'cut-short key'     => [ $this->keyJson( [ 'private_key' => substr( self::$pem, 0, 300 ) ] ), 'precision_analytics_key_unreadable' ],
			'no private key'    => [ $this->keyJson( [ 'private_key' => '' ] ), 'precision_analytics_key_unreadable' ],
		];
		foreach ( $cases as $label => [ $raw, $code ] ) {
			$result = ServiceAccountKey::parse( $raw );
			$this->assertInstanceOf( WP_Error::class, $result, $label );
			$this->assertSame( $code, $result->get_error_code(), $label );
		}
	}

	public function testSummaryNeverIncludesTheSecret(): void {
		$summary = ServiceAccountKey::summary( json_decode( $this->keyJson(), true ) );
		$this->assertSame( [ 'email', 'project', 'key_id' ], array_keys( $summary ) );
		$this->assertStringNotContainsString( 'PRIVATE KEY', implode( ' ', $summary ) );
	}

	public function testSealedKeysOpenOnlyWithThisSitesSecurityKeys(): void {
		$json   = $this->keyJson();
		$sealed = ServiceAccountKey::seal( $json );
		$this->assertStringStartsWith( ServiceAccountKey::SEALED_PREFIX, $sealed );
		$this->assertStringNotContainsString( 'PRIVATE KEY', $sealed );
		$this->assertStringNotContainsString( 'precision-analytics@', $sealed, 'Nothing readable at rest.' );
		$this->assertSame( $json, ServiceAccountKey::open( $sealed ) );
		$this->assertNotSame( $sealed, ServiceAccountKey::seal( $json ), 'Fresh nonce each time.' );

		$this->salt = 'site-salt-CHANGED';
		$this->assertNull( ServiceAccountKey::open( $sealed ) );
		$this->assertTrue( ServiceAccountKey::isUnreadable( $sealed ) );
	}

	public function testKeysStoredBeforeSealingStillWork(): void {
		$json = $this->keyJson();
		$this->assertSame( $json, ServiceAccountKey::open( $json ), 'Plain JSON passes through.' );
		$this->assertNull( ServiceAccountKey::open( '' ) );
		$this->assertNull( ServiceAccountKey::open( ServiceAccountKey::SEALED_PREFIX . 'garbage!!' ) );
	}

	// --- ServiceAccountAuth -----------------------------------------------------------

	private function auth( string $stored, ?string $trial = null ): ServiceAccountAuth {
		Functions\when( 'get_option' )->justReturn( [ 'reporting' => [ 'service_account_json' => $stored ] ] );
		return new ServiceAccountAuth( new Options(), $trial );
	}

	public function testAuthReadsASealedKeyAndReportsItsSource(): void {
		$auth = $this->auth( ServiceAccountKey::seal( $this->keyJson() ) );
		$this->assertSame( 'option', $auth->source() );
		$this->assertTrue( $auth->isConfigured() );
		$this->assertSame( 'precision-analytics@ogm-analytics.iam.gserviceaccount.com', $auth->summary()['email'] );

		$this->assertSame( 'none', $this->auth( '' )->source() );
		$this->assertNull( $this->auth( '' )->summary() );

		$sealed     = ServiceAccountKey::seal( $this->keyJson() );
		$this->salt = 'rotated';
		$stale      = $this->auth( $sealed );
		$this->assertSame( 'unreadable', $stale->source() );
		$this->assertFalse( $stale->isConfigured() );
	}

	public function testATrialKeyIsUsedButItsTokenIsNeverCached(): void {
		Functions\when( 'get_transient' )->justReturn( 'cached-token-for-the-saved-key' );
		Functions\expect( 'set_transient' )->never();
		Functions\when( 'wp_remote_post' )->justReturn( [] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{"access_token":"trial-token","expires_in":3600}' );

		$auth = $this->auth( '', $this->keyJson( [ 'client_email' => 'trial@p.iam.gserviceaccount.com' ] ) );
		$this->assertSame( 'trial', $auth->source() );
		$this->assertSame( 'trial@p.iam.gserviceaccount.com', $auth->summary()['email'] );
		$this->assertSame( 'trial-token', $auth->accessToken(), 'Not the saved key\'s cached token.' );
	}

	// --- Saving the key -----------------------------------------------------------------

	/** @param array<string,mixed> $stored */
	private function save( array $stored, array $reporting ): array {
		Functions\when( 'get_option' )->justReturn( $stored );
		Functions\when( 'sanitize_textarea_field' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		$this->deleted = [];
		Functions\when( 'delete_transient' )->alias( function ( $name ) { $this->deleted[] = 'transient:' . $name; return true; } );
		Functions\when( 'delete_option' )->alias( function ( $name ) { $this->deleted[] = 'option:' . $name; return true; } );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		// Record every message (see reference: Brain Monkey + function_exists()-guarded functions).
		$this->messages = [];
		Functions\when( 'add_settings_error' )->alias( function ( ...$args ) { $this->messages[] = $args; } );
		return ( new SettingsPage( new Options() ) )->sanitize( [ 'reporting' => $reporting + [ 'sync_interval' => 900 ] ] );
	}

	public function testANewKeyIsStoredSealed(): void {
		$out = $this->save( [], [ 'service_account_json' => $this->keyJson() ] );
		$this->assertStringStartsWith( ServiceAccountKey::SEALED_PREFIX, $out['reporting']['service_account_json'] );
		$this->assertSame( $this->keyJson(), ServiceAccountKey::open( $out['reporting']['service_account_json'] ) );
		$this->assertContains( 'transient:precision_analytics_token', $this->deleted, 'A new key: the old account\'s token is forgotten.' );
		$this->assertContains( 'option:' . Cache::OPTION, $this->deleted, 'A new key: reports from the old one are dropped.' );
	}

	public function testABlankKeyFieldKeepsTheSavedKeyQuietly(): void {
		$sealed = ServiceAccountKey::seal( $this->keyJson() );
		$out    = $this->save( [ 'reporting' => [ 'service_account_json' => $sealed ] ], [ 'service_account_json' => '', 'property_id' => '123' ] );
		$this->assertSame( $sealed, $out['reporting']['service_account_json'] );
		$this->assertSame( '123', $out['reporting']['property_id'] );
		$this->assertSame( [], $this->messages, 'An ordinary save says nothing about the key.' );
		$this->assertNotContains( 'transient:precision_analytics_token', $this->deleted, 'Same key: the token stays.' );
		$this->assertContains( 'option:' . Cache::OPTION, $this->deleted, 'A new property: cached reports are dropped.' );

		$this->save( [ 'reporting' => [ 'service_account_json' => $sealed, 'property_id' => '123' ] ], [ 'service_account_json' => '', 'property_id' => '123' ] );
		$this->assertSame( [], $this->deleted, 'Nothing changed: nothing is forgotten.' );
	}

	public function testAWrongFileKeepsTheSavedKeyAndSaysWhy(): void {
		$sealed = ServiceAccountKey::seal( $this->keyJson() );
		$out    = $this->save( [ 'reporting' => [ 'service_account_json' => $sealed ] ], [ 'service_account_json' => '{"web":{"client_id":"x"}}' ] );
		$this->assertSame( $sealed, $out['reporting']['service_account_json'] );
		$this->assertCount( 1, $this->messages );
		[ $option, $code, $text, $type ] = $this->messages[0];
		$this->assertSame( [ Options::OPTION, 'pa_key_invalid', 'error' ], [ $option, $code, $type ] );
		$this->assertStringContainsString( 'OAuth client', $text );
	}

	public function testASavedKeyIsConfirmedByEmail(): void {
		$this->save( [], [ 'service_account_json' => $this->keyJson() ] );
		$this->assertCount( 1, $this->messages );
		[ , $code, $text, $type ] = $this->messages[0];
		$this->assertSame( [ 'pa_key_saved', 'success' ], [ $code, $type ] );
		$this->assertStringContainsString( 'precision-analytics@ogm-analytics.iam.gserviceaccount.com', $text );
	}

	public function testAnAlreadySealedKeyPassesThroughSanitize(): void {
		// update_option() runs sanitize on every write (e.g. the upgrade sealing a legacy key).
		$sealed = ServiceAccountKey::seal( $this->keyJson() );
		$out    = $this->save( [ 'reporting' => [ 'service_account_json' => $this->keyJson() ] ], [ 'service_account_json' => $sealed ] );
		$this->assertSame( $sealed, $out['reporting']['service_account_json'] );
		$this->assertSame( [], $this->messages, 'No "key wasn\'t saved" error for our own sealed value.' );
		$this->salt = 'other-site';
		$out        = $this->save( [], [ 'service_account_json' => $sealed ] );
		$this->assertArrayNotHasKey( 'service_account_json', $out['reporting'] ?? [], 'A sealed value this site can\'t open is not accepted.' );
	}

	public function testUpgradeSealsALegacyPlainKey(): void {
		$written = null;
		Functions\when( 'get_option' )->justReturn( [ 'reporting' => [ 'service_account_json' => $this->keyJson(), 'property_id' => '9' ] ] );
		Functions\when( 'update_option' )->alias( function ( $name, $value ) use ( &$written ) { $written = $value; return true; } );
		$this->assertTrue( ServiceAccountKey::sealLegacy() );
		$this->assertStringStartsWith( ServiceAccountKey::SEALED_PREFIX, $written['reporting']['service_account_json'] );
		$this->assertSame( $this->keyJson(), ServiceAccountKey::open( $written['reporting']['service_account_json'] ) );
		$this->assertSame( '9', $written['reporting']['property_id'], 'Everything else untouched.' );

		$written = null;
		Functions\when( 'get_option' )->justReturn( [ 'reporting' => [ 'service_account_json' => ServiceAccountKey::seal( $this->keyJson() ) ] ] );
		$this->assertFalse( ServiceAccountKey::sealLegacy(), 'Already sealed: nothing to do.' );
		$this->assertNull( $written );

		$stored  = [];
		$options = [ Options::OPTION => [ 'reporting' => [ 'service_account_json' => '{"not":"a key"}' ] ] ];
		Functions\when( 'get_option' )->alias( static function ( $name ) use ( &$options ) { return $options[ $name ] ?? false; } );
		Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$options, &$stored ) { $options[ $name ] = $value; $stored[] = $name; return true; } );
		$this->assertFalse( ServiceAccountKey::sealLegacy(), 'Not a usable key: left alone.' );
		$this->assertSame( [ ServiceAccountKey::UNSEALABLE_OPTION ], $stored, '…and remembered as unusable, never written over.' );
		$this->assertFalse( ServiceAccountKey::sealLegacy() );
		$this->assertCount( 1, $stored, 'Not parsed (or written) again on the next request.' );
	}

	public function testRemoveClearsTheKey(): void {
		$sealed = ServiceAccountKey::seal( $this->keyJson() );
		$out    = $this->save( [ 'reporting' => [ 'service_account_json' => $sealed ] ], [ 'service_account_remove' => '1', 'service_account_json' => '' ] );
		$this->assertSame( '', $out['reporting']['service_account_json'] );
		$this->assertArrayNotHasKey( 'service_account_remove', $out['reporting'], 'The checkbox itself is not stored.' );
		$this->assertSame( [ 'pa_key_removed' ], array_column( $this->messages, 1 ) );
	}

	// --- GoogleError ----------------------------------------------------------------------

	private const CONTEXT = [ 'project' => 'ogm-analytics', 'email' => 'pa@ogm-analytics.iam.gserviceaccount.com', 'property' => '123456789', 'service' => 'analyticsdata.googleapis.com' ];

	public function testDisabledApiPointsAtTheSwitch(): void {
		$body = [
			'error' => [
				'code'    => 403,
				'message' => 'Google Analytics Admin API has not been used in project 987 before or it is disabled.',
				'status'  => 'PERMISSION_DENIED',
				'details' => [ [ 'reason' => 'SERVICE_DISABLED', 'metadata' => [ 'service' => 'analyticsadmin.googleapis.com' ] ] ],
			],
		];
		$error = GoogleError::api( 403, $body, self::CONTEXT );
		$this->assertSame( 'precision_analytics_api_disabled', $error->get_error_code() );
		$this->assertStringContainsString( 'Google Analytics Admin API', $error->get_error_message(), 'Names the API from the error details.' );
		$this->assertStringContainsString( 'ogm-analytics', $error->get_error_message() );
		$this->assertSame( 'https://console.cloud.google.com/apis/library/analyticsadmin.googleapis.com?project=ogm-analytics', $error->get_error_data()['link'] );
	}

	public function testMissingAccessNamesTheEmailAndProperty(): void {
		$body  = [ 'error' => [ 'code' => 403, 'message' => 'User does not have sufficient permissions for this property.', 'status' => 'PERMISSION_DENIED' ] ];
		$error = GoogleError::api( 403, $body, self::CONTEXT );
		$this->assertSame( 'precision_analytics_no_access', $error->get_error_code() );
		$this->assertStringContainsString( 'pa@ogm-analytics.iam.gserviceaccount.com', $error->get_error_message() );
		$this->assertStringContainsString( '123456789', $error->get_error_message() );
		$this->assertStringContainsString( 'Viewer', $error->get_error_message() );
		$this->assertStringContainsString( 'analytics.google.com', $error->get_error_data()['link'] );
	}

	public function testOtherApiErrors(): void {
		$this->assertSame( 'precision_analytics_bad_property', GoogleError::api( 404, [ 'error' => [ 'status' => 'NOT_FOUND' ] ], self::CONTEXT )->get_error_code() );
		$this->assertSame( 'precision_analytics_bad_property', GoogleError::api( 400, [ 'error' => [ 'status' => 'INVALID_ARGUMENT', 'message' => 'Invalid property ID: G-ABC' ] ], self::CONTEXT )->get_error_code() );
		$this->assertSame( 'precision_analytics_quota', GoogleError::api( 429, [ 'error' => [ 'status' => 'RESOURCE_EXHAUSTED' ] ], self::CONTEXT )->get_error_code() );
		$this->assertSame( 'precision_analytics_unauthenticated', GoogleError::api( 401, [], self::CONTEXT )->get_error_code() );
		$other = GoogleError::api( 500, [ 'error' => [ 'message' => 'Backend error' ] ], self::CONTEXT );
		$this->assertSame( 'precision_analytics_api', $other->get_error_code() );
		$this->assertStringContainsString( 'Backend error', $other->get_error_message() );
	}

	public function testTokenErrorsBecomeFixes(): void {
		$clock = GoogleError::token( 400, [ 'error' => 'invalid_grant', 'error_description' => 'Invalid JWT: Token must be a short-lived token (60 minutes) and in a reasonable timeframe. Check your iat and exp values in the JWT claim.' ], self::CONTEXT );
		$this->assertSame( 'precision_analytics_clock', $clock->get_error_code(), 'Clock skew is named, not mistaken for a dead key.' );

		$revoked = GoogleError::token( 400, [ 'error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.' ], self::CONTEXT );
		$this->assertSame( 'precision_analytics_key_rejected', $revoked->get_error_code() );
		$this->assertStringContainsString( 'pa@ogm-analytics.iam.gserviceaccount.com', $revoked->get_error_message() );
		$this->assertStringContainsString( 'serviceaccounts?project=ogm-analytics', $revoked->get_error_data()['link'] );

		$this->assertSame( 'precision_analytics_token', GoogleError::token( 500, null, self::CONTEXT )->get_error_code() );
	}

	// --- AdminApiClient ---------------------------------------------------------------------

	/** @param array<string,array{0:int,1:array}> $routes path fragment => [code, body] */
	private function admin( array $routes, array &$calls = [] ): AdminApiClient {
		$auth = new class() implements AuthInterface {
			public function isConfigured(): bool {
				return true;
			}
			public function accessToken(): string|WP_Error {
				return 'token';
			}
		};
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_remote_get' )->alias(
			function ( $url ) use ( $routes, &$calls ) {
				$calls[] = $url;
				foreach ( $routes as $fragment => $reply ) {
					if ( str_contains( $url, $fragment ) ) {
						return [ 'code' => $reply[0], 'body' => json_encode( $reply[1] ) ];
					}
				}
				return [ 'code' => 404, 'body' => '{}' ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		return new AdminApiClient( $auth, [ 'project' => 'ogm-analytics', 'email' => 'pa@x' ] );
	}

	public function testPropertiesAcrossAccountsAndPages(): void {
		$calls  = [];
		$client = $this->admin(
			[
				'pageToken=p2'     => [ 200, [ 'accountSummaries' => [ [ 'displayName' => 'WND', 'propertySummaries' => [ [ 'property' => 'properties/377482474', 'displayName' => 'WND.com' ] ] ] ] ] ],
				'accountSummaries' => [ 200, [ 'accountSummaries' => [
					[ 'displayName' => 'TGP', 'propertySummaries' => [ [ 'property' => 'properties/111', 'displayName' => 'TGP Live' ], [ 'property' => 'properties/222', 'displayName' => 'TGP Staging' ] ] ],
					[ 'displayName' => 'Empty account' ],
				], 'nextPageToken' => 'p2' ] ],
			],
			$calls
		);
		$props = $client->properties();
		$this->assertSame( [ '111', '222', '377482474' ], array_column( $props, 'id' ) );
		$this->assertSame( [ 'id' => '111', 'name' => 'TGP Live', 'account' => 'TGP' ], $props[0] );
		$this->assertCount( 2, $calls, 'Followed nextPageToken once.' );
	}

	public function testFindsThePropertyThatOwnsTheMeasurementId(): void {
		$calls  = [];
		$client = $this->admin(
			[
				'properties/111/dataStreams' => [ 200, [ 'dataStreams' => [ [ 'type' => 'IOS_APP_DATA_STREAM' ], [ 'webStreamData' => [ 'measurementId' => 'G-LIVE111' ] ] ] ] ],
				'properties/222/dataStreams' => [ 200, [ 'dataStreams' => [ [ 'webStreamData' => [ 'measurementId' => 'G-STAGING22' ] ] ] ] ],
			],
			$calls
		);
		$props = [ [ 'id' => '111', 'name' => 'a', 'account' => 'x' ], [ 'id' => '222', 'name' => 'b', 'account' => 'x' ] ];
		$this->assertSame( '222', $client->findByMeasurementId( $props, 'g-staging22' ), 'Case-insensitive.' );
		$this->assertNull( $client->findByMeasurementId( $props, 'G-NOPE' ) );
		$this->assertNull( $client->findByMeasurementId( $props, '' ) );
		$calls = [];
		$client->findByMeasurementId( $props, 'G-LIVE111' );
		$this->assertCount( 1, $calls, 'Stops at the first match.' );
	}

	public function testAdminApiErrorsAreTranslated(): void {
		$client = $this->admin( [ 'accountSummaries' => [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Google Analytics Admin API has not been used in project 1 before or it is disabled.', 'details' => [ [ 'reason' => 'SERVICE_DISABLED' ] ] ] ] ] ] );
		$result = $client->properties();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'precision_analytics_api_disabled', $result->get_error_code() );
		$this->assertStringContainsString( 'analyticsadmin.googleapis.com', $result->get_error_data()['link'], 'The Admin API, not the Data API.' );
	}

	public function testNumericIdOnlyAcceptsPropertyResources(): void {
		$this->assertSame( '123', AdminApiClient::numericId( 'properties/123' ) );
		$this->assertSame( '', AdminApiClient::numericId( 'accounts/123' ) );
		$this->assertSame( '', AdminApiClient::numericId( 'properties/12x' ) );
	}
}
