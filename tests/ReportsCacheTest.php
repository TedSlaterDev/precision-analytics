<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\AuthInterface;
use OrchardGrove\PrecisionAnalytics\Reporting\Cache;
use OrchardGrove\PrecisionAnalytics\Reporting\DataApiClient;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Reporting\SignatureRegistry;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * Cache behavior of Reports: negative caching of API errors (no per-pageview
 * retries), the pre-armed in-flight guard, stale-on-error, window
 * canonicalization, and cron refresh of registered windows. Runs the real
 * DataApiClient against a stubbed wp_remote_post.
 */
final class ReportsCacheTest extends TestCase {

	/** @var array<string,mixed> Fake option store shared by the stubs. */
	private array $store = [];

	private int $httpCalls = 0;

	/** Snapshot of whether a negative entry existed when the HTTP call fired. */
	private ?bool $armedAtCallTime = null;

	protected function setUp(): void {
		parent::setUp();
		$this->store           = [];
		$this->httpCalls       = 0;
		$this->armedAtCallTime = null;

		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->store[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( (string) $key ) );
		// DataApiClient's back-off state.
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->store[ '_t_' . $name ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->store[ '_t_' . $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );
	}

	private function reports( mixed $httpResult, string $watch_signature = '' ): Reports {
		Functions\when( 'wp_remote_post' )->alias(
			function () use ( $httpResult, $watch_signature ) {
				++$this->httpCalls;
				if ( '' !== $watch_signature && null === $this->armedAtCallTime ) {
					$entry                 = ( $this->store[ Cache::OPTION ] ?? [] )[ $watch_signature ] ?? null;
					$this->armedAtCallTime = is_array( $entry ) && time() < (int) ( $entry['retry_after'] ?? 0 );
				}
				return $httpResult;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static fn( $response ) => (int) ( $response['response']['code'] ?? 0 )
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static fn( $response ) => (string) ( $response['body'] ?? '' )
		);

		$auth = new class() implements AuthInterface {
			public function isConfigured(): bool {
				return true;
			}
			public function accessToken(): string|\WP_Error {
				return 'test-token';
			}
		};

		return new Reports( new Options(), new DataApiClient( $auth, '123456' ) );
	}

	private function okResponse(): array {
		return [
			'response' => [ 'code' => 200 ],
			'body'     => (string) json_encode(
				[
					'rows' => [
						[ 'dimensionValues' => [ [ 'value' => '/hello/' ] ], 'metricValues' => [ [ 'value' => '7' ] ] ],
					],
				]
			),
		];
	}

	// --- Negative caching ---------------------------------------------------

	public function testApiErrorIsNegativeCachedAndNotRetriedPerPageview(): void {
		$reports = $this->reports( new \WP_Error( 'http_request_failed', 'timeout' ) );

		$this->assertSame( [], $reports->popularPosts( '7d' ) );
		$this->assertSame( 1, $this->httpCalls );

		// The failure left a negative entry with a retry_after in the future.
		$entry = $this->store[ Cache::OPTION ]['pop:7d'];
		$this->assertSame( [], $entry['data'] );
		$this->assertSame( 0, $entry['fetched'] );
		$this->assertGreaterThan( time(), $entry['retry_after'] );

		// Further renders inside the backoff window make NO further API calls.
		$this->assertSame( [], $reports->popularPosts( '7d' ) );
		$this->assertSame( [], $reports->popularPosts( '7d' ) );
		$this->assertSame( 1, $this->httpCalls );
	}

	public function testSummaryErrorIsNegativeCachedAndNotRetriedPerPageview(): void {
		$reports = $this->reports( new \WP_Error( 'http_request_failed', 'timeout' ) );

		$zeros = [ 'totalUsers' => 0, 'sessions' => 0, 'screenPageViews' => 0 ];
		$this->assertSame( $zeros, $reports->summary() );
		$this->assertSame( 1, $this->httpCalls );

		$entry = $this->store[ Cache::OPTION ]['summary:28d'];
		$this->assertSame( 0, $entry['fetched'] );
		$this->assertGreaterThan( time(), $entry['retry_after'] );

		// Repeated dashboard renders don't retry the API inside the backoff.
		$this->assertSame( $zeros, $reports->summary() );
		$this->assertSame( 1, $this->httpCalls );
	}

	public function testSummaryRecoversAfterTheNegativeEntryExpires(): void {
		// An expired negative entry must count as a miss — otherwise one API
		// error would freeze the dashboard at zeros forever.
		$this->store[ Cache::OPTION ] = [
			'summary:28d' => [ 'data' => [], 'fetched' => 0, 'retry_after' => time() - 5 ],
		];

		$body    = [ 'rows' => [ [ 'metricValues' => [ [ 'value' => '9' ], [ 'value' => '8' ], [ 'value' => '7' ] ] ] ] ];
		$reports = $this->reports( [ 'response' => [ 'code' => 200 ], 'body' => (string) json_encode( $body ) ] );

		$this->assertSame(
			[ 'totalUsers' => 9, 'sessions' => 8, 'screenPageViews' => 7 ],
			$reports->summary()
		);
		$this->assertSame( 1, $this->httpCalls );
		$this->assertGreaterThan( 0, $this->store[ Cache::OPTION ]['summary:28d']['fetched'] );
	}

	public function testRetryWindowIsArmedBeforeTheLiveCallFires(): void {
		// The in-flight guard: by the time the (blocking, up to 20s) HTTP call
		// starts, the negative marker must already be in the cache so
		// concurrent requests serve empty instead of stacking API calls.
		$reports = $this->reports( $this->okResponse(), 'pop:7d' );
		Functions\when( 'get_post' )->justReturn( null );

		$reports->popularPosts( '7d' );

		$this->assertTrue( $this->armedAtCallTime, 'Negative marker must be armed before wp_remote_post fires.' );
		// And the successful fetch replaced the marker with good data.
		$this->assertGreaterThan( 0, $this->store[ Cache::OPTION ]['pop:7d']['fetched'] );
	}

	public function testRetryDelayFilterIsHonored(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value ) => 'precision_analytics/error_retry_delay' === $hook ? 7 : $value
		);

		$reports = $this->reports( new \WP_Error( 'http_request_failed', 'down' ) );
		$reports->popularPosts( '7d' );

		$retry_after = $this->store[ Cache::OPTION ]['pop:7d']['retry_after'];
		$this->assertEqualsWithDelta( time() + 7, $retry_after, 3 );
	}

	public function testExpiredNegativeEntryAllowsARetry(): void {
		$this->store[ Cache::OPTION ] = [
			'pop:7d' => [ 'data' => [], 'fetched' => 0, 'retry_after' => time() - 5 ],
		];

		Functions\when( 'get_post' )->justReturn( null ); // Hydration is out of scope here.
		$reports = $this->reports( $this->okResponse() );
		$reports->popularPosts( '7d', 5 );

		$this->assertSame( 1, $this->httpCalls );
		// The retry succeeded and replaced the negative entry with good data.
		$this->assertGreaterThan( 0, $this->store[ Cache::OPTION ]['pop:7d']['fetched'] );
	}

	public function testStaleOnErrorServesLastGoodDataAndNeverClobbersIt(): void {
		$good                         = [ [ 'key' => '42', 'views' => 9 ] ];
		$this->store[ Cache::OPTION ] = [
			'pop:7d' => [ 'data' => $good, 'fetched' => time() - 999999 ],
		];

		$reports = $this->reports( new \WP_Error( 'http_request_failed', 'down' ) );
		$ranked  = $reports->refreshPopularPosts( '7d' );

		$this->assertSame( $good, $ranked );
		// The good entry survived — no negative overwrite.
		$this->assertSame( $good, $this->store[ Cache::OPTION ]['pop:7d']['data'] );
		$this->assertGreaterThan( 0, $this->store[ Cache::OPTION ]['pop:7d']['fetched'] );
	}

	public function testPutNegativeNeverClobbersGoodData(): void {
		$good                         = [ [ 'key' => '42', 'views' => 9 ] ];
		$this->store[ Cache::OPTION ] = [
			'pop:7d' => [ 'data' => $good, 'fetched' => 123 ],
		];

		Cache::putNegative( 'pop:7d', time() + 60 );

		$this->assertSame( $good, $this->store[ Cache::OPTION ]['pop:7d']['data'] );
		$this->assertSame( 123, $this->store[ Cache::OPTION ]['pop:7d']['fetched'] );
	}

	// --- Window canonicalization + registry ----------------------------------

	public function testCanonicalWindow(): void {
		$this->assertSame( '48h', Reports::canonicalWindow( '48H ' ) );
		$this->assertSame( '7d', Reports::canonicalWindow( 'garbage' ) );
		$this->assertSame( '7d', Reports::canonicalWindow( '' ) );
		$this->assertSame( '1h', Reports::canonicalWindow( '0h' ) );
		$this->assertSame( '30d', Reports::canonicalWindow( '30D' ) );
		$this->assertSame( '720h', Reports::canonicalWindow( '1000000h' ), 'Hour windows stop at 30 days (each hour is a filter value).' );
		$this->assertSame( '730d', Reports::canonicalWindow( '99999d' ) );
		$this->assertSame( '7d', Reports::canonicalWindow( '99999999999999999999h' ), 'Too long to be a number: the default.' );
		$start = microtime( true );
		$this->assertCount( Reports::MAX_HOURS, Reports::lastHours( 1000000 ) );
		$this->assertLessThan( 1.0, microtime( true ) - $start, 'However big the window asked for.' );
	}

	public function testEveryWindowReadIsRegisteredForTheCron(): void {
		$this->store[ Cache::OPTION ] = [
			'pop:48h' => [ 'data' => [], 'fetched' => time() ],
			'pop:12h' => [ 'data' => [], 'fetched' => time() ],
			'pop:7d'  => [ 'data' => [], 'fetched' => time() ],
		];

		$reports = $this->reports( $this->okResponse() );

		$reports->popularPosts( '48H' );          // Registered, normalized.
		$reports->popularPosts( '12h' );          // Defaults too: the cron refreshes only what is read.
		$reports->popularPosts( '7d', 5, 'post' ); // post_type is a read-time filter.
		$reports->popularPosts( 'junk' );         // Canonicalizes to 7d: no second entry.

		$this->assertSame( [ '48h', '12h', '7d' ], SignatureRegistry::all() );
		$this->assertSame( 0, $this->httpCalls ); // All served from cache.
	}

	public function testSummaryRecordsThatItWasRead(): void {
		$this->store[ Cache::OPTION ] = [ 'summary:28d' => [ 'data' => [], 'fetched' => time() ] ];
		$this->reports( $this->okResponse() )->summary();
		$this->assertGreaterThan( time() - 5, (int) $this->store[ Reports::SUMMARY_READ_OPTION ] );
		$this->assertSame( 0, $this->httpCalls );
	}
	public function testPostTypeVariantsShareOneCacheEntryAndOneFetch(): void {
		Functions\when( 'get_post' )->justReturn( null );
		$reports = $this->reports( $this->okResponse() );

		$reports->popularPosts( '7d' );
		$reports->popularPosts( '7d', 5, 'post' );
		$reports->popularPosts( '7d', 5, 'page' );

		// One window → one signature → one API call, however it's filtered.
		$this->assertSame( 1, $this->httpCalls );
		$this->assertArrayHasKey( 'pop:7d', $this->store[ Cache::OPTION ] );
		$this->assertCount( 1, $this->store[ Cache::OPTION ] );
	}

	// --- syncAll --------------------------------------------------------------

	/** Configure reporting so syncAll proceeds. */
	private function configure(): void {
		$this->store['precision_analytics'] = [
			'reporting' => [
				'enabled'              => true,
				'property_id'          => '123456',
				'service_account_json' => '{"client_email":"x","private_key":"y"}',
			],
		];
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
	}

	public function testSyncAllRefreshesOnlyWhatIsRead(): void {
		$this->configure();
		$this->store[ SignatureRegistry::OPTION ]   = [ '48h' => [ 'window' => '48h', 'served' => time() ] ];
		$this->store[ Reports::SUMMARY_READ_OPTION ] = time();
		$this->store[ Cache::OPTION ]                = [ 'pop:7d' => [ 'data' => [], 'fetched' => time() - 999 ] ]; // Nothing reads it now.

		$reports = $this->reports( $this->okResponse() );
		$reports->syncAll();

		// The summary (read this week) + the one window read = 2 API calls.
		$this->assertSame( 2, $this->httpCalls );
		$this->assertArrayHasKey( 'pop:48h', $this->store[ Cache::OPTION ] );
		$this->assertArrayNotHasKey( 'pop:7d', $this->store[ Cache::OPTION ], 'A copy nobody reads is dropped.' );
	}

	public function testSyncAllSkipsASummaryNobodyReadThisWeek(): void {
		$this->configure();
		$this->store[ SignatureRegistry::OPTION ]   = [ '48h' => [ 'window' => '48h', 'served' => time() ] ];
		$this->store[ Reports::SUMMARY_READ_OPTION ] = time() - 8 * 86400; // Read 8 days ago.

		$this->reports( $this->okResponse() )->syncAll();

		$this->assertSame( 1, $this->httpCalls, 'Only the window that was read; it proves access too.' );
		$this->assertArrayNotHasKey( 'summary:28d', $this->store[ Cache::OPTION ] );
	}

	public function testSyncAllWithNothingReadStillProvesAccess(): void {
		$this->configure();
		$this->store[ SignatureRegistry::OPTION ] = [
			'48h' => [ 'window' => '48h', 'served' => time() - 999999 ], // > 1 week stale.
		];

		$reports = $this->reports( $this->okResponse() );
		$reports->syncAll();

		// The stale window was pruned, not fetched; one minimal request keeps "Connected" honest.
		$this->assertSame( 1, $this->httpCalls );
		$this->assertArrayNotHasKey( '48h', $this->store[ SignatureRegistry::OPTION ] );
		$this->assertArrayNotHasKey( 'pop:48h', $this->store[ Cache::OPTION ] ?? [] );
		$this->assertSame( $reports->accessFingerprint(), $this->store[ Reports::VERIFIED_OPTION ] ?? null );
	}

	public function testSyncAllDedupesRegistryEntriesThatCanonicalizeToOneWindow(): void {
		$this->configure();
		$this->store[ SignatureRegistry::OPTION ]   = [
			'junk' => [ 'window' => 'junk', 'served' => time() ], // → 7d.
			'7d'   => [ 'window' => '7d', 'served' => time() ],
			'12h'  => [ 'window' => '12h', 'served' => time() ],
		];
		$this->store[ Reports::SUMMARY_READ_OPTION ] = time();

		$reports = $this->reports( $this->okResponse() );
		$reports->syncAll();

		// No duplicate fetches: summary + 7d + 12h.
		$this->assertSame( 3, $this->httpCalls );
	}

	public function testHourWindowsFollowThePropertysClockOnceGoogleHasNamedIt(): void {
		$this->configure();
		$tz       = new \DateTimeZone( 'Asia/Tokyo' );
		$reports  = $this->reports( $this->okResponse() );
		$requests = [];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$requests ) {
				$requests[] = json_decode( $args['body'], true );
				return [ 'response' => [ 'code' => 200 ], 'body' => (string) json_encode( [ 'rows' => [], 'metadata' => [ 'timeZone' => 'Asia/Tokyo' ] ] ) ];
			}
		);
		$reports->refreshPopularPosts( '12h' );
		$first = static fn( $r ) => $r['dimensionFilter']['andGroup']['expressions'][0]['filter']['inListFilter']['values'][0];
		$this->assertCount( 2, $requests, 'Asked on the site\'s clock, told the property keeps another: asked again on its clock.' );
		$this->assertSame( gmdate( 'YmdH' ), $first( $requests[0] ) );
		$this->assertSame( ( new \DateTimeImmutable( 'now', $tz ) )->format( 'YmdH' ), $first( $requests[1] ), 'GA4 labels hours in the property\'s zone.' );
		$this->assertSame( 'Asia/Tokyo', $this->store[ Reports::TIME_ZONE_OPTION ] ?? null, 'Remembered from the reply…' );
		$reports->refreshPopularPosts( '24h' );
		$this->assertCount( 3, $requests, '…so the next window is right first time.' );
		$this->assertTrue( $reports->isVerified(), 'A synced window proves access too.' );

		Reports::noteTimeZone( [ 'metadata' => [ 'timeZone' => 'Not/AZone' ] ] );
		$this->assertSame( 'Asia/Tokyo', $this->store[ Reports::TIME_ZONE_OPTION ], 'A name PHP doesn\'t know is ignored.' );
	}

	public function testAWindowsOwnFailureDoesNotWithdrawTheProof(): void {
		$this->configure();
		$reports                               = $this->reports( [ 'response' => [ 'code' => 400 ], 'body' => (string) json_encode( [ 'error' => [ 'code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Field customEvent:post_id is not a valid dimension.' ] ] ) ] );
		$this->store[ Reports::VERIFIED_OPTION ] = $reports->accessFingerprint();
		$reports->refreshPopularPosts( '7d' );
		$this->assertTrue( $reports->isVerified(), 'An unregistered custom dimension is not a lost key.' );
	}

	public function testHourWindowsAskOnlyForTheirHours(): void {
		$this->configure();
		$reports  = $this->reports( $this->okResponse() );
		$requests = [];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$requests ) {
				$requests[] = json_decode( $args['body'], true );
				return $this->okResponse();
			}
		);
		$reports->refreshPopularPosts( '12h' );
		$request = end( $requests );
		$this->assertSame( [ 'customEvent:post_id' ], array_column( $request['dimensions'], 'name' ), 'One row per post, no hour cells.' );
		[ $hours, $host ] = $request['dimensionFilter']['andGroup']['expressions'];
		$this->assertSame( 'dateHour', $hours['filter']['fieldName'] );
		$this->assertCount( 12, $hours['filter']['inListFilter']['values'] );
		$this->assertSame( gmdate( 'YmdH' ), $hours['filter']['inListFilter']['values'][0], 'Ending this hour, on the site\'s clock.' );
		$this->assertSame( [ 'fieldName' => 'hostName', 'inListFilter' => [ 'values' => [ 'example.test', 'www.example.test', 'example-test.translate.goog', 'www-example-test.translate.goog' ] ] ], $host['filter'], 'The synced reports count only this site\'s hosts (the default).' );
		$this->assertSame( Reports::MAX_RANKED, $request['limit'] );
	}
}