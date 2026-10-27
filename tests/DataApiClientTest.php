<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\AuthInterface;
use OrchardGrove\PrecisionAnalytics\Reporting\DataApiClient;
use OrchardGrove\PrecisionAnalytics\Reporting\GoogleError;
use WP_Error;

/**
 * The client's back-off when Google struggles: server errors hold requests
 * off and escalate (Google blocks a property after ten an hour), timeouts
 * and "busy" pause briefly, a used-up quota for 15 minutes, a success
 * clears it, the site's own mistakes never trip it, and core reports and
 * Realtime are separate.
 */
final class DataApiClientTest extends TestCase {

	/** @var array<string,mixed> */
	private array $transients = [];

	/** @var array<string,int> */
	private array $ttls = [];

	/** @var array<int,mixed> Replies, in order: [status, body] or a WP_Error. */
	private array $replies = [];

	private int $http = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->transients = [];
		$this->ttls       = [];
		$this->replies    = [];
		$this->http       = 0;
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $ttl = 0 ) {
				$this->transients[ $name ] = $value;
				$this->ttls[ $name ]       = (int) $ttl;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				return true;
			}
		);
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				++$this->http;
				$reply = array_shift( $this->replies ) ?? [ 200, [ 'rows' => [] ] ];
				return $reply instanceof WP_Error ? $reply : [ 'code' => $reply[0], 'body' => json_encode( $reply[1] ) ];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
	}

	private function client(): DataApiClient {
		$auth = new class() implements AuthInterface {
			public function isConfigured(): bool {
				return true;
			}
			public function accessToken(): string|WP_Error {
				return 'token';
			}
		};
		return new DataApiClient( $auth, '123', [ 'email' => 'pa@p.iam.gserviceaccount.com', 'auth' => 'service_account' ] );
	}

	/** @return array{step:int,until:int}|null The one back-off record, if any. */
	private function state(): ?array {
		$states = array_filter( $this->transients, static fn( $k ) => str_starts_with( $k, 'precision_analytics_cb_' ), ARRAY_FILTER_USE_KEY );
		return $states ? array_values( $states )[0] : null;
	}

	private function expire(): void {
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( str_starts_with( $key, 'precision_analytics_cb_' ) ) {
				$this->transients[ $key ]['until'] = time() - 1;
			}
		}
	}

	private const SERVER_ERROR = [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'The service is currently unavailable.' ] ] ];

	public function testServerErrorsBackOffAndEscalate(): void {
		$this->replies = [ self::SERVER_ERROR, self::SERVER_ERROR, self::SERVER_ERROR ];
		$this->assertInstanceOf( WP_Error::class, $this->client()->runReport( [] ) );
		$this->assertSame( 0, $this->state()['step'] );
		$this->assertEqualsWithDelta( time() + 60, $this->state()['until'], 2 );

		$held = $this->client()->runReport( [] );
		$this->assertSame( 'precision_analytics_backoff', $held->get_error_code() );
		$this->assertSame( 1, $this->http, 'Held off: Google isn\'t asked.' );
		$this->assertArrayNotHasKey( 'status', $held->get_error_data(), 'Not a 400: authors\' fallback never mistakes it for one.' );

		$this->expire();
		$this->client()->runReport( [] );
		$this->assertSame( 2, $this->http );
		$this->assertSame( 1, $this->state()['step'], 'Errors that continue escalate…' );
		$this->assertEqualsWithDelta( time() + 120, $this->state()['until'], 2 );
		$this->expire();
		$this->client()->runReport( [] );
		$this->assertEqualsWithDelta( time() + 300, $this->state()['until'], 2, '…60 s, 2, 5…' );
		$this->assertContains( 300 + 900, $this->ttls, 'The step is remembered past the pause.' );
	}

	public function testASuccessClearsTheBackOff(): void {
		$this->replies = [ self::SERVER_ERROR, [ 200, [ 'rows' => [] ] ] ];
		$this->client()->runReport( [] );
		$this->expire();
		$this->assertSame( [], $this->client()->runReport( [] )['rows'] );
		$this->assertNull( $this->state() );
	}

	public function testTheSitesOwnMistakesNeverTripIt(): void {
		foreach ( [ 400, 401, 403, 404 ] as $code ) {
			$this->replies[] = [ $code, [ 'error' => [ 'code' => $code, 'message' => 'no' ] ] ];
		}
		foreach ( [ 1, 2, 3, 4 ] as $unused ) {
			$this->client()->runReport( [] );
		}
		$this->assertSame( 4, $this->http );
		$this->assertNull( $this->state() );
	}

	public function testRealtimeAndCoreBackOffSeparately(): void {
		$this->replies = [ self::SERVER_ERROR ];
		$this->client()->runRealtimeReport( [] );
		$this->assertSame( [], $this->client()->runReport( [] )['rows'], 'Core reports still go through.' );
		$this->assertSame( 2, $this->http );
	}

	public function testTimeoutsBusyAndQuotaPauseForDifferentTimes(): void {
		$this->replies = [ new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ];
		$this->client()->runReport( [] );
		$this->assertEqualsWithDelta( time() + 30, $this->state()['until'], 2 );
		$this->assertSame( -1, $this->state()['step'], 'A timeout doesn\'t escalate.' );

		$this->transients = [];
		$this->replies    = [ [ 429, [ 'error' => [ 'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted concurrent requests quota.' ] ] ] ];
		$busy             = $this->client()->runReport( [] );
		$this->assertSame( 'precision_analytics_busy', $busy->get_error_code() );
		$this->assertEqualsWithDelta( time() + 15, $this->state()['until'], 2 );

		$this->transients = [];
		$this->replies    = [ [ 429, [ 'error' => [ 'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted property tokens per hour.' ] ] ] ];
		$this->assertSame( 'precision_analytics_quota', $this->client()->runReport( [] )->get_error_code() );
		$this->assertEqualsWithDelta( time() + 900, $this->state()['until'], 2 );
	}

	public function testAShortPauseNeverCutsALongerOneShort(): void {
		$this->replies = [
			[ 429, [ 'error' => [ 'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted property tokens per hour.' ] ] ],
			new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ),
		];
		$this->client()->runReport( [] );
		$this->assertEqualsWithDelta( time() + 900, $this->state()['until'], 2 );
		// A request that was already on its way when the quota ran out times out.
		$this->client()->withoutBackoff()->runReport( [] );
		$this->assertEqualsWithDelta( time() + 900, $this->state()['until'], 2, 'Still 15 minutes, not 30 seconds.' );
	}

	public function testASuccessLeavesAPauseAnotherRequestJustSet(): void {
		$this->replies = [ self::SERVER_ERROR ];
		$this->client()->runReport( [] );
		$this->expire(); // The pause is over; the record stays for escalation.
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				++$this->http;
				// Meanwhile another request hit a used-up quota.
				foreach ( array_keys( $this->transients ) as $key ) {
					if ( str_starts_with( $key, 'precision_analytics_cb_' ) ) {
						$this->transients[ $key ] = [ 'step' => 0, 'until' => time() + 900 ];
					}
				}
				return [ 'code' => 200, 'body' => json_encode( [ 'rows' => [] ] ) ];
			}
		);
		$this->client()->runReport( [] );
		$this->assertEqualsWithDelta( time() + 900, $this->state()['until'] ?? 0, 2, 'This success doesn\'t lift the other request\'s 15-minute pause.' );
	}

	public function testTheReReadSeesWhatAnotherRequestStoredNotThisRequestsMemory(): void {
		// A persistent object cache: get_transient() answers from this request's memory once read;
		// only a forced wp_cache_get() goes back to the store, where other requests write.
		$memory = [];
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'get_transient' )->alias(
			function ( $name ) use ( &$memory ) {
				if ( ! array_key_exists( $name, $memory ) ) {
					$memory[ $name ] = $this->transients[ $name ] ?? false;
				}
				return $memory[ $name ];
			}
		);
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '', $force = false ) => 'transient' === $group && $force ? ( $this->transients[ $key ] ?? false ) : false );
		$this->replies = [ self::SERVER_ERROR ];
		$this->client()->runReport( [] );
		$this->expire();
		$memory = []; // A new request.
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				++$this->http;
				foreach ( array_keys( $this->transients ) as $key ) {
					if ( str_starts_with( $key, 'precision_analytics_cb_' ) ) {
						$this->transients[ $key ] = [ 'step' => 0, 'until' => time() + 900 ]; // Another request, meanwhile.
					}
				}
				return [ 'code' => 200, 'body' => json_encode( [ 'rows' => [] ] ) ];
			}
		);
		$this->client()->runReport( [] );
		$this->assertEqualsWithDelta( time() + 900, $this->state()['until'] ?? 0, 2, 'Its 15-minute pause survives this success.' );
	}

	public function testATimeoutDoesNotOverwriteAPauseAnotherRequestJustSet(): void {
		$memory = [];
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'get_transient' )->alias(
			function ( $name ) use ( &$memory ) {
				if ( ! array_key_exists( $name, $memory ) ) {
					$memory[ $name ] = $this->transients[ $name ] ?? false;
				}
				return $memory[ $name ];
			}
		);
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '', $force = false ) => 'transient' === $group && $force ? ( $this->transients[ $key ] ?? false ) : false );
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				++$this->http;
				// Meanwhile another request used up the quota (stored as this client's key).
				$this->transients[ 'precision_analytics_cb_' . md5( 'core|123|pa@p.iam.gserviceaccount.com|service_account' ) ] = [ 'step' => -1, 'until' => time() + 900 ];
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}
		);
		$this->client()->runReport( [] );
		$this->assertEqualsWithDelta( time() + 900, $this->state()['until'] ?? 0, 2, 'This timeout\'s 30 s doesn\'t replace the 15 minutes.' );
	}

	public function testTestConnectionIgnoresTheBackOff(): void {
		$this->replies = [ self::SERVER_ERROR ];
		$this->client()->runReport( [] );
		$this->assertSame( [], $this->client()->withoutBackoff()->runReport( [] )['rows'] );
		$this->assertSame( 2, $this->http );
		$this->assertNull( $this->state(), 'Google answered: the pause is lifted for everything else too.' );
	}

	public function testBusyAndQuotaAreToldApart(): void {
		$busy = GoogleError::api( 429, [ 'error' => [ 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted concurrent requests quota.' ] ], [] );
		$this->assertSame( 'precision_analytics_busy', $busy->get_error_code() );
		$this->assertStringContainsString( 'try again in a moment', $busy->get_error_message() );
		$quota = GoogleError::api( 429, [ 'error' => [ 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted property tokens per hour.' ] ], [] );
		$this->assertSame( 'precision_analytics_quota', $quota->get_error_code() );
		$this->assertStringNotContainsString( 'scheduled sync', $quota->get_error_message(), 'On-demand reports don\'t wait for a sync.' );
		$admin = GoogleError::api( 429, [ 'error' => [ 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Quota exceeded.' ] ], [ 'service' => 'analyticsadmin.googleapis.com' ] );
		$this->assertStringNotContainsString( 'this property', $admin->get_error_message() );
		$admin_busy = GoogleError::api( 429, [ 'error' => [ 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted concurrent requests quota.' ] ], [ 'service' => 'analyticsadmin.googleapis.com' ] );
		$this->assertSame( 'precision_analytics_busy', $admin_busy->get_error_code() );
		$this->assertStringNotContainsString( 'this property', $admin_busy->get_error_message(), '"Find my properties" isn\'t about one property.' );
	}
}
