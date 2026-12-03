<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Clicks\Endpoint;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlock;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Support\FrontScripts;
use OrchardGrove\PrecisionAnalytics\Clicks\Links;
use OrchardGrove\PrecisionAnalytics\Clicks\Scope;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_Post;
use WP_REST_Request;

/**
 * Endpoint::handle() end to end — routing, the site check, dedupe and every
 * cap, view weighting, the X-PA-Click header and the writes themselves —
 * through BOTH throttle backends: a persistent object cache (Redis on TGP,
 * with real add-fails-if-present semantics) and transients. A counting
 * $wpdb proves that rejected requests write nothing.
 */
final class ClicksEndpointHandleTest extends TestCase {

	private const UA   = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0 Safari/537.36';
	private const LINK = 'https://aff.example/o/';

	/** @var array<string,mixed> Fake object cache / transients. */
	private array $cache = [];

	/** @var array<string,int> When each entry expires (unix time; absent = never). */
	private array $expires = [];

	/** @var array<string,int[]> Every TTL passed to set_transient(), by name. */
	private array $ttls = [];

	/** @var array<string,mixed> Filter overrides by hook name. */
	private array $filters = [];

	private object $db;

	/** @return array<string,array{bool}> */
	public static function backends(): array {
		return [
			'persistent object cache' => [ true ],
			'transients'              => [ false ],
		];
	}

	protected function setUp(): void {
		parent::setUp();
		$this->cache   = [];
		$this->expires = [];
		$this->ttls    = [];
		$this->filters = [ 'precision_analytics/clicks_debug' => true ];

		$this->db = new class() {
			public string $prefix = 'wp_';
			/** @var string[] */
			public array $writes = [];

			public function prepare( string $sql, ...$args ): string {
				$args = is_array( $args[0] ?? null ) ? $args[0] : $args;
				return vsprintf( str_replace( [ '%s', '%d' ], [ "'%s'", '%d' ], $sql ), $args );
			}

			public function query( string $sql ): int {
				$this->writes[] = $sql;
				return 1;
			}

			public function get_var( string $sql ): ?string {
				return null;
			}

			/** @return string[] */
			public function inserts( string $table ): array {
				return array_values( array_filter( $this->writes, static fn( $w ) => str_starts_with( $w, 'INSERT INTO wp_' . $table . ' ' ) ) );
			}
		};
		$GLOBALS['wpdb'] = $this->db;

		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => array_key_exists( $hook, $this->filters ) ? $this->filters[ $hook ] : $value );
		Functions\when( 'home_url' )->justReturn( 'https://www.thegatewaypundit.com/' );
		Functions\when( 'site_url' )->justReturn( 'https://www.thegatewaypundit.com/' );
		Functions\when( 'wp_date' )->justReturn( '2026-10-16' );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) $s ) ) );
		Functions\when( 'get_user_by' )->alias( static fn( $field, $value ) => 'promotedpost' === $value ? (object) [ 'ID' => 90 ] : false );
		Functions\when( 'has_category' )->justReturn( false );
		Functions\when( 'has_tag' )->justReturn( false );
		Functions\when( 'get_post' )->alias(
			fn( $id ) => match ( (int) $id ) {
				501     => $this->post(),
				502     => new WP_Post( [ 'ID' => 502, 'post_status' => 'draft' ] ),
				503     => new WP_Post( [ 'ID' => 503, 'post_type' => 'page' ] ),
				504     => new WP_Post( [ 'ID' => 504, 'post_author' => 7 ] ), // Not in the click scope.
				default => null,
			}
		);

		// Object cache with real semantics: add() fails if the key exists.
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '' ) => $this->live( "$group:$key" ) );
		Functions\when( 'wp_cache_set' )->alias( function ( $key, $value, $group = '' ) {
			$this->cache[ "$group:$key" ] = $value;
			return true;
		} );
		Functions\when( 'wp_cache_add' )->alias( function ( $key, $value, $group = '', $expire = 0 ) {
			if ( false !== $this->live( "$group:$key" ) ) {
				return false;
			}
			$this->cache[ "$group:$key" ] = $value;
			if ( $expire > 0 ) {
				$this->expires[ "$group:$key" ] = time() + $expire;
			}
			return true;
		} );
		Functions\when( 'wp_cache_incr' )->alias( function ( $key, $by = 1, $group = '' ) {
			if ( false === $this->live( "$group:$key" ) ) {
				return false;
			}
			$this->cache[ "$group:$key" ] = (int) $this->cache[ "$group:$key" ] + $by; // Keeps its TTL, like INCRBY.
			return $this->cache[ "$group:$key" ];
		} );
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->live( "transient:$name" ) );
		// Core: every set_transient() restarts the expiry (update_option of the timeout).
		Functions\when( 'set_transient' )->alias( function ( $name, $value, $ttl = 0 ) {
			$this->cache[ "transient:$name" ] = $value;
			$this->ttls[ $name ][]             = $ttl;
			if ( $ttl > 0 ) {
				$this->expires[ "transient:$name" ] = time() + $ttl;
			}
			return true;
		} );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
		parent::tearDown();
	}

	/** An entry's value, or false once it has expired (and it is dropped). */
	private function live( string $key ): mixed {
		if ( isset( $this->expires[ $key ] ) && $this->expires[ $key ] <= time() ) {
			unset( $this->cache[ $key ], $this->expires[ $key ] );
		}
		return $this->cache[ $key ] ?? false;
	}

	/**
	 * Move the clock forward: every expiry — and every window end the code
	 * stored in a value — comes $seconds closer.
	 */
	private function travel( int $seconds ): void {
		foreach ( $this->expires as $key => $at ) {
			$this->expires[ $key ] = $at - $seconds;
		}
		foreach ( $this->cache as $key => $value ) {
			if ( is_array( $value ) && isset( $value['until'] ) ) {
				$this->cache[ $key ]['until'] = $value['until'] - $seconds;
			}
		}
	}

	private function post(): WP_Post {
		$links = '';
		for ( $i = 1; $i <= 40; $i++ ) {
			$links .= '<a href="' . self::LINK . $i . '">offer ' . $i . '</a> ';
		}
		return new WP_Post( [ 'ID' => 501, 'post_author' => 90, 'post_status' => 'publish', 'post_content' => $links ] );
	}

	/** @param array<string,mixed> $more Other option groups (e.g. the counter). */
	private function endpoint( bool $persistent, array $clicks = [], array $more = [] ): Endpoint {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( $persistent );
		Functions\when( 'get_option' )->justReturn( [ 'clicks' => $clicks + [ 'enabled' => true, 'authors' => 'promotedpost', 'view_sample' => 10 ] ] + $more );
		$options = new Options();
		return new Endpoint( $options, new Scope( $options ), new Links( $options ) );
	}

	/** Send one beacon; returns the X-PA-Click value. */
	private function send( Endpoint $e, array $payload, string $ua = self::UA, array $headers = [ 'sec-fetch-site' => 'same-origin' ] ): string {
		$request = new WP_REST_Request();
		$request->set_body( (string) json_encode( $payload + [ 'n' => 'x' ] ) );
		$request->set_header( 'user-agent', $ua );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$response = $e->handle( $request );
		$this->assertSame( 200, $response->status, 'Always 200.' );
		$this->assertSame( '0', $response->get_headers()['X-Accel-Expires'] );
		return $response->get_headers()['X-PA-Click'];
	}

	private function click( Endpoint $e, int $link, string $ua = self::UA ): string {
		return $this->send( $e, [ 'p' => 501, 'u' => self::LINK . $link ], $ua );
	}

	#[DataProvider( 'backends' )]
	public function testClickIsCountedOnceAndMarksTheViewDay( bool $persistent ): void {
		$e = $this->endpoint( $persistent );
		$this->assertSame( 'counted', $this->click( $e, 1 ) );
		$this->assertSame( 'duplicate', $this->click( $e, 1 ), 'Same visitor, same link, within 30 minutes.' );
		$this->assertCount( 1, $this->db->inserts( 'pa_clicks' ) );
		$this->assertStringContainsString( "'https://aff.example/o/1', 'aff.example', 1", $this->db->inserts( 'pa_clicks' )[0] );
		$views = $this->db->inserts( 'pa_views' );
		$this->assertCount( 1, $views, 'Views are on: the click marks the day for CTR.' );
		$this->assertStringContainsString( "VALUES ('2026-10-16', 501, 0, 0)", $views[0] );
	}

	#[DataProvider( 'backends' )]
	public function testNoViewDayMarkerWhileViewsAreOff( bool $persistent ): void {
		$e = $this->endpoint( $persistent, [ 'view_sample' => 0 ] );
		$this->assertSame( 'counted', $this->click( $e, 1 ) );
		$this->assertCount( 0, $this->db->inserts( 'pa_views' ) );
	}

	#[DataProvider( 'backends' )]
	public function testOneVisitorIsCappedPerHour( bool $persistent ): void {
		$e     = $this->endpoint( $persistent );
		$tally = [];
		for ( $i = 1; $i <= 31; $i++ ) {
			$reason           = $this->click( $e, $i );
			$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 30, 'rate-limited' => 1 ], $tally );
		$this->assertCount( 30, $this->db->inserts( 'pa_clicks' ) );
	}

	#[DataProvider( 'backends' )]
	public function testRotatingTheUserAgentCannotRepeatALink( bool $persistent ): void {
		$e     = $this->endpoint( $persistent );
		$tally = [];
		for ( $i = 1; $i <= 20; $i++ ) {
			$reason           = $this->click( $e, 7, self::UA . ' rot/' . $i );
			$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 10, 'rate-limited' => 10 ], $tally, 'At most 10 per link per network per 30 minutes, whatever the browser claims.' );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
		$this->assertSame( 'counted', $this->click( $e, 7, self::UA . ' rot/x' ), 'Another network is unaffected.' );
	}

	#[DataProvider( 'backends' )]
	public function testRotatingTheUserAgentIsCappedPerNetworkPerHour( bool $persistent ): void {
		$this->filters['precision_analytics/clicks_limits'] = [ 'net_clicks' => 5 ];
		$e     = $this->endpoint( $persistent );
		$tally = [];
		for ( $i = 1; $i <= 12; $i++ ) {
			$reason           = $this->click( $e, $i, self::UA . ' rot/' . $i );
			$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 5, 'rate-limited' => 7 ], $tally );

		// Once over the cap, a rejected request creates no new cache entries.
		$before = count( $this->cache );
		$this->click( $e, 30, self::UA . ' rot/new' );
		$this->assertSame( $before, count( $this->cache ), 'Rejected before any per-visitor key is written.' );
	}

	#[DataProvider( 'backends' )]
	public function testIpv6AddressesInOneSlash64ShareTheCap( bool $persistent ): void {
		$e     = $this->endpoint( $persistent );
		$tally = [];
		for ( $i = 1; $i <= 12; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '2001:db8:aa:bb::' . dechex( $i );
			$reason                 = $this->click( $e, 9 );
			$tally[ $reason ]       = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 10, 'rate-limited' => 2 ], $tally );
	}

	#[DataProvider( 'backends' )]
	public function testCapWindowsEndOnTimeUnderSteadyTraffic( bool $persistent ): void {
		$this->filters['precision_analytics/clicks_limits'] = [ 'net_views' => 3 ];
		$e    = $this->endpoint( $persistent );
		$view = fn( string $who ) => $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ], self::UA . ' ' . $who );

		$this->assertSame( 'viewed', $view( 'a' ) ); // The hour starts now.
		$this->travel( 1800 );
		$this->assertSame( 'viewed', $view( 'b' ) );
		$this->travel( 1500 );
		$this->assertSame( 'viewed', $view( 'c' ) );
		$this->assertSame( 'rate-limited', $view( 'd' ) );
		$this->travel( 400 ); // 3,700 s after the first beacon.
		$this->assertSame( 'viewed', $view( 'e' ), 'The window closes an hour after it opened, however busy it stayed.' );

		if ( ! $persistent ) {
			$ttls = array_values( array_filter( $this->ttls, static fn( $list ) => count( $list ) >= 3 ) )[0] ?? [];
			$this->assertSame( 3600, $ttls[0] );
			$this->assertLessThanOrEqual( 1800, $ttls[1], 'Re-written with the time left, not a fresh hour.' );
			$this->assertLessThanOrEqual( 300, $ttls[2] );
		}
	}

	#[DataProvider( 'backends' )]
	public function testBehindCloudflareEachVisitorIsItsOwnNetwork( bool $persistent ): void {
		$e     = $this->endpoint( $persistent );
		$tally = [];
		for ( $i = 1; $i <= 24; $i++ ) {
			$_SERVER['REMOTE_ADDR']           = 0 === $i % 2 ? '172.64.10.1' : '2606:4700::6810:1'; // Two Cloudflare edges.
			$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.' . $i;
			$reason                           = $this->click( $e, 7 );
			$tally[ $reason ]                 = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 24 ], $tally, 'Not capped as if every reader were the edge.' );

		$_SERVER['REMOTE_ADDR'] = '172.64.10.1' === $_SERVER['REMOTE_ADDR'] ? '2606:4700::6810:1' : '172.64.10.1';
		$this->assertSame( 'duplicate', $this->click( $e, 7 ), 'The visitor header is the identity, whichever edge it came through.' );
	}

	#[DataProvider( 'backends' )]
	public function testTheCloudflareHeaderIsIgnoredFromOtherAddresses( bool $persistent ): void {
		$e     = $this->endpoint( $persistent );
		$tally = [];
		for ( $i = 1; $i <= 12; $i++ ) {
			$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.' . $i; // Forged, straight to the origin from 203.0.113.9.
			$reason                           = $this->click( $e, 7, self::UA . ' rot/' . $i );
			$tally[ $reason ]                 = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 10, 'rate-limited' => 2 ], $tally );
	}

	#[DataProvider( 'backends' )]
	public function testCloudflareWorkerRequestsAreCappedAsOneNetwork( bool $persistent ): void {
		// A Worker's request arrives from a Cloudflare address as its own client
		// (nginx restores CF-Connecting-IP into REMOTE_ADDR too).
		$_SERVER['REMOTE_ADDR']           = '2a06:98c0:3600::103';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '2a06:98c0:3600::103';
		$this->filters['precision_analytics/clicks_limits'] = [ 'net_clicks' => 5 ];
		$e     = $this->endpoint( $persistent );
		$tally = [];
		for ( $i = 1; $i <= 12; $i++ ) {
			$reason           = $this->click( $e, $i, self::UA . ' worker/' . $i );
			$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 5, 'rate-limited' => 7 ], $tally, 'A new User-Agent per request doesn\'t reset the network cap.' );
	}

	/** @return array<string,array{0:bool,1:string}> */
	public static function sharedAddresses(): array {
		return [
			'private, object cache'      => [ true, '10.0.0.5' ],
			'private, transients'        => [ false, '10.0.0.5' ],
			'loopback'                   => [ false, '127.0.0.1' ],
			'Cloudflare edge, no header' => [ true, '172.64.10.1' ],
		];
	}

	#[DataProvider( 'sharedAddresses' )]
	public function testAProxyAddressFallsBackToPerVisitorCaps( bool $persistent, string $address ): void {
		$_SERVER['REMOTE_ADDR'] = $address;
		$e                      = $this->endpoint( $persistent );
		$tally                  = [];
		for ( $i = 1; $i <= 15; $i++ ) {
			$reason           = $this->click( $e, 7, self::UA . ' reader/' . $i );
			$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted' => 15 ], $tally, 'Readers behind one proxy address aren\'t capped as one network.' );
		$this->assertSame( 'duplicate', $this->click( $e, 7, self::UA . ' reader/1' ), 'Each visitor still counts once.' );

		$this->filters['precision_analytics/clicks_limits'] = [ 'net_views' => 2 ];
		$this->assertSame( 'viewed', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ] ) );
		$this->assertSame( 'viewed', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ] ) );
		$this->assertSame( 'rate-limited', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ] ), 'Views are capped per visitor instead.' );
		$this->assertSame( 'viewed', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ], self::UA . ' other' ) );
	}

	public function testTheProbeSaysWhetherVisitorsCanBeToldApart(): void {
		$probe = function (): array {
			$request = new WP_REST_Request();
			$request->set_body( '{"probe":1}' );
			return $this->endpoint( true )->handle( $request )->get_headers();
		};
		$this->assertSame( [ 'probe', 'direct' ], [ $probe()['X-PA-Click'], $probe()['X-PA-Client'] ] );
		$_SERVER['REMOTE_ADDR'] = '192.168.1.20';
		$this->assertSame( 'shared', $probe()['X-PA-Client'] );
		$_SERVER['REMOTE_ADDR']           = '172.64.10.1';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.4';
		$this->assertSame( 'direct', $probe()['X-PA-Client'] );
		$this->filters['precision_analytics/client_ip'] = '10.1.2.3';
		$this->assertSame( 'shared', $probe()['X-PA-Client'], 'The filter decides.' );
	}

	#[DataProvider( 'backends' )]
	public function testViewsAreWeightedByTheLowerRateAndCappedPerNetwork( bool $persistent ): void {
		$this->filters['precision_analytics/clicks_limits'] = [ 'net_views' => 3 ];
		$e = $this->endpoint( $persistent );
		$this->assertSame( 'viewed', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ] ) );
		$this->assertSame( 'viewed', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 1 ], self::UA . ' a' ) );
		$this->assertSame( 'viewed', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 1000 ], self::UA . ' b' ) );
		$this->assertSame( 'rate-limited', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ], self::UA . ' c' ) );

		$inserts = $this->db->inserts( 'pa_views' );
		$this->assertCount( 3, $inserts );
		$this->assertStringContainsString( "VALUES ('2026-10-16', 501, 10, 1) ON DUPLICATE KEY UPDATE views = views + 10,", $inserts[0] );
		$this->assertStringContainsString( 'VALUES (\'2026-10-16\', 501, 1, 1) ON DUPLICATE KEY UPDATE views = views + 1,', $inserts[1], 'A page cached at 1-in-1 counts 1.' );
		$this->assertStringContainsString( 'views = views + 10,', $inserts[2], 'A claimed rate above the setting gets the setting.' );
	}

	#[DataProvider( 'backends' )]
	public function testCounterBeaconsCountAnyPublishedPostInItsHour( bool $persistent ): void {
		$this->filters['precision_analytics/clicks_limits'] = [ 'net_counts' => 4 ];
		$e    = $this->endpoint( $persistent, [ 'enabled' => false ], [ 'counter' => [ 'enabled' => true, 'rate' => 100 ] ] );
		$hour = intdiv( time(), 3600 ) * 3600;
		$this->assertSame( 'counted-view', $this->send( $e, [ 'p' => 504, 'pv' => 1, 'r' => 100 ] ), 'Any post — click scope and click tracking don\'t matter.' );
		$this->assertSame( 'counted-view', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 1 ], self::UA . ' a' ) );
		$this->assertSame( 'counted-view', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 1000 ], self::UA . ' b' ) );
		$this->assertSame( 'counted-view', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 100 ], self::UA . ' c' ) );
		$this->assertSame( 'rate-limited', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 100 ], self::UA . ' d' ), 'Capped per network, whatever the browser.' );

		$inserts = $this->db->inserts( 'pa_pageviews' );
		$this->assertCount( 4, $inserts );
		$this->assertStringContainsString( "VALUES (504, {$hour}, 100, 1, 1) ON DUPLICATE KEY UPDATE views = views + 100, samples = samples + 1, nets = nets + 1", $inserts[0], 'The first from this network for the post this hour: a new network.' );
		$this->assertStringContainsString( "VALUES (501, {$hour}, 1, 1, 1)", $inserts[1], 'A page cached at 1-in-1 counts 1.' );
		$this->assertStringContainsString( "VALUES (501, {$hour}, 100, 1, 0)", $inserts[2], 'A claimed rate above the setting gets the setting; the same network again is no new network.' );
		$this->assertSame( [], $this->db->inserts( 'pa_views' ), 'Never a click-tracking view.' );
	}

	#[DataProvider( 'backends' )]
	public function testOneNetworkCanAddOnlyAFewCounterBeaconsToOnePost( bool $persistent ): void {
		$e     = $this->endpoint( $persistent, [], [ 'counter' => [ 'enabled' => true, 'rate' => 77 ] ] );
		$tally = [];
		for ( $i = 1; $i <= 14; $i++ ) {
			$reason           = $this->send( $e, [ 'p' => 504, 'pv' => 1, 'r' => 77 ], self::UA . ' rot/' . $i );
			$tally[ $reason ] = ( $tally[ $reason ] ?? 0 ) + 1;
		}
		$this->assertSame( [ 'counted-view' => 3, 'rate-limited' => 11 ], $tally, 'At most 3 × 77 views per post per network per hour, whatever the browser claims.' );
		$this->assertSame( 'counted-view', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 77 ] ), 'Other posts are unaffected.' );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
		$this->assertSame( 'counted-view', $this->send( $e, [ 'p' => 504, 'pv' => 1, 'r' => 77 ] ), 'So are other networks.' );
		$this->assertCount( 5, $this->db->inserts( 'pa_pageviews' ) );
	}

	#[DataProvider( 'backends' )]
	public function testDistinctNetworksAreCountedByAddressBlock( bool $persistent ): void {
		$e    = $this->endpoint( $persistent, [], [ 'counter' => [ 'enabled' => true, 'rate' => 77 ] ] );
		$nets = function ( string $ip, string $ua = self::UA ) use ( $e ): string {
			$_SERVER['REMOTE_ADDR'] = $ip;
			$this->send( $e, [ 'p' => 504, 'pv' => 1, 'r' => 77 ], $ua );
			$last = array_slice( $this->db->inserts( 'pa_pageviews' ), -1 )[0] ?? '';
			return preg_match( '/, (\d)\) ON DUPLICATE/', $last, $m ) ? $m[1] : '?';
		};
		$this->assertSame( '1', $nets( '203.0.113.9' ) );
		$this->assertSame( '0', $nets( '203.0.113.77' ), 'Another address in the same /24: the same network.' );
		$this->assertSame( '1', $nets( '203.0.114.9' ) );
		$this->assertSame( '1', $nets( '2001:db8:aa:1::5' ) );
		$this->assertSame( '0', $nets( '2001:db8:aa:ffff::5' ), 'Another /64 in the same /48 (a rented block): the same network.' );
		$this->assertSame( '1', $nets( '10.0.0.5', self::UA . ' x' ), 'A server that can\'t tell visitors apart counts each as a network rather than crediting none.' );
		$this->assertSame( '1', $nets( '10.0.0.6', self::UA . ' y' ) );
		$this->assertSame( '203.0.113.0/24', Endpoint::block( '203.0.113.200' ) );
	}

	#[DataProvider( 'backends' )]
	public function testCountedViewsTallyTheirAdBlockChecksByDayAndDevice( bool $persistent ): void {
		$e     = $this->endpoint( $persistent, [], [ 'counter' => [ 'enabled' => true, 'rate' => 100, 'adblock' => true ] ] );
		$ip    = 10;
		$send  = function ( array $extra, string $ua = self::UA ) use ( $e, &$ip ): string {
			$_SERVER['REMOTE_ADDR'] = '198.51.' . ( $ip++ ) . '.1'; // A new network each time: no caps in the way.
			return $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 100 ] + $extra, $ua );
		};
		$phone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
		$av = AdBlock::VERSION;
		$this->assertSame( 'counted-view', $send( [ 'ab' => 9, 'av' => $av ], $phone ) );
		$this->assertSame( 'counted-view', $send( [ 'ab' => 0, 'av' => $av ] ) );
		$this->assertSame( 'counted-view', $send( [ 'ab' => 4 | 8 | 64, 'av' => $av ] ), 'The second ad request refused (Brave\'s Shields).' );
		foreach ( [ 16, 128, -1, '9', 9.5, null, [ 1 ] ] as $bad ) {
			$this->assertSame( 'counted-view', $send( [ 'ab' => $bad, 'av' => $av ] ), 'An invalid set still counts the view: ' . var_export( $bad, true ) );
		}
		$this->assertSame( 'counted-view', $send( [ 'av' => $av ] ), 'Left early: no checks.' );
		$this->assertSame( 'counted-view', $send( [] ), 'A page cached before the measurement was on.' );
		$this->assertSame( 'counted-view', $send( [ 'ab' => 9 ] ), 'A page cached before this version of the checks.' );
		$this->assertSame( 'counted-view', $send( [ 'ab' => 9, 'av' => $av + 1 ] ), 'Another version.' );

		$tally = $this->db->inserts( 'pa_adblock' );
		$this->assertCount( 14, $tally, 'Every counted view: the report says how many weren\'t checked.' );
		$this->assertStringContainsString( "VALUES ('2026-10-16', 1, 9, 1) ON DUPLICATE KEY UPDATE samples = samples + 1", $tally[0] );
		$this->assertStringContainsString( "VALUES ('2026-10-16', 0, 0, 1)", $tally[1] );
		$this->assertStringContainsString( "VALUES ('2026-10-16', 0, 76, 1)", $tally[2] );
		foreach ( array_slice( $tally, 3 ) as $i => $insert ) {
			$this->assertStringContainsString( "VALUES ('2026-10-16', 0, 128, 1)", $insert, 'Not checked: #' . ( $i + 4 ) );
		}
		$this->assertCount( 14, $this->db->inserts( 'pa_pageviews' ) );
	}

	#[DataProvider( 'backends' )]
	public function testWhileThePurgeNoticeShowsCountedViewsAreToldApartByTheScriptsTheirPageRuns( bool $persistent ): void {
		$this->endpoint( $persistent );
		$since    = time() - 600;
		$settings = [ 'clicks' => [ 'enabled' => true, 'authors' => 'promotedpost', 'view_sample' => 10 ], 'counter' => [ 'enabled' => true, 'rate' => 100 ] ];
		Functions\when( 'get_option' )->alias( static function ( $name, $default = false ) use ( &$since, $settings ) {
			return FrontScripts::OPTION === $name ? [ 'v' => FrontScripts::VERSION, 'since' => $since ] : $settings;
		} );
		$options = new Options();
		$e       = new Endpoint( $options, new Scope( $options ), new Links( $options ) );
		$ip      = 10;
		$send    = function ( array $extra ) use ( $e, &$ip ): string {
			$_SERVER['REMOTE_ADDR'] = '198.51.' . ( $ip++ ) . '.1';
			return $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 100 ] + $extra );
		};
		foreach ( [ [ 'sv' => FrontScripts::VERSION ], [ 'sv' => FrontScripts::VERSION ], [], [ 'sv' => FrontScripts::VERSION - 1 ], [ 'sv' => (string) FrontScripts::VERSION ] ] as $extra ) {
			$this->assertSame( 'counted-view', $send( $extra ) );
		}
		$hour = CounterStore::hourOf( time() );
		$this->assertSame( [ 'current' => 2, 'older' => 3 ], Endpoint::scriptsMix( $hour ), 'A page cached before the update sends no sv, or another.' );
		$this->assertSame( [ 'current' => 0, 'older' => 0 ], Endpoint::scriptsMix( $hour - 3600 ) );

		$since = 0; // Dismissed (or cleared): nothing more is counted.
		$this->assertSame( 'counted-view', $send( [] ) );
		$this->assertSame( [ 'current' => 2, 'older' => 3 ], Endpoint::scriptsMix( $hour ) );
	}

	#[DataProvider( 'backends' )]
	public function testAdBlockChecksAreTalliedOnlyWhenOnAndOnlyForCountedViews( bool $persistent ): void {
		$e = $this->endpoint( $persistent, [], [ 'counter' => [ 'enabled' => true, 'rate' => 100 ] ] );
		$this->assertSame( 'counted-view', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 100, 'ab' => 9 ] ) );
		$this->assertSame( [], $this->db->inserts( 'pa_adblock' ), 'The measurement is off: a stale cached page\'s checks are ignored.' );

		$e = $this->endpoint( $persistent, [], [ 'counter' => [ 'enabled' => true, 'rate' => 100, 'adblock' => true ] ] );
		$this->assertSame( 'not-counted', $this->send( $e, [ 'p' => 502, 'pv' => 1, 'r' => 100, 'ab' => 9 ] ), 'A draft.' );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->send( $e, [ 'p' => 504, 'pv' => 1, 'r' => 100, 'ab' => 1 ], self::UA . ' ' . $i );
		}
		$this->assertCount( 4, $this->db->inserts( 'pa_pageviews' ), 'The first, then three of the six (the cap per post per network).' );
		$this->assertCount( 3, $this->db->inserts( 'pa_adblock' ), 'Only the views the counter took.' );
	}

	#[DataProvider( 'backends' )]
	public function testCounterBeaconsAreCheckedBeforeAnyWork( bool $persistent ): void {
		$on = [ 'counter' => [ 'enabled' => true ] ];
		$e  = $this->endpoint( $persistent, [], $on );
		$this->assertSame( 'not-counted', $this->send( $e, [ 'p' => 502, 'pv' => 1, 'r' => 100 ] ), 'A draft.' );
		$this->assertSame( 'not-counted', $this->send( $e, [ 'p' => 503, 'pv' => 1, 'r' => 100 ] ), 'Not a counted post type.' );
		$this->assertSame( 'no-post', $this->send( $e, [ 'p' => 999, 'pv' => 1, 'r' => 100 ] ) );
		$this->assertSame( 'bot', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 100 ], 'Mozilla/5.0 (compatible; Googlebot/2.1)' ) );
		foreach ( [ 0, 1001, '100', null ] as $rate ) {
			$this->assertSame( 'invalid', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => $rate ] ), 'r = ' . var_export( $rate, true ) );
		}
		$this->assertSame( 'cross-origin', $this->send( $e, [ 'p' => 501, 'pv' => 1, 'r' => 100 ], self::UA, [ 'sec-fetch-site' => 'cross-site' ] ) );
		$this->assertSame( 'disabled', $this->send( $this->endpoint( $persistent ), [ 'p' => 501, 'pv' => 1, 'r' => 100 ] ), 'Counter off.' );
		$this->assertSame( [], $this->db->writes );
		$this->assertSame( [], array_filter( array_keys( $this->cache ), static fn( $k ) => str_contains( $k, 'pa_nt_' ) ) );
	}

	#[DataProvider( 'backends' )]
	public function testCrossSiteBeaconsAreRefusedBeforeAnyWork( bool $persistent ): void {
		$e = $this->endpoint( $persistent );
		$this->assertSame( 'cross-origin', $this->send( $e, [ 'p' => 501, 'u' => self::LINK . '1' ], self::UA, [ 'sec-fetch-site' => 'cross-site' ] ) );
		$this->assertSame( 'cross-origin', $this->send( $e, [ 'p' => 501, 'v' => 1, 'r' => 10 ], self::UA, [ 'origin' => 'https://evil.example' ] ) );
		$this->assertSame( [], $this->db->writes );
		$this->assertSame( [], $this->cache );
		$this->assertSame( 'counted', $this->send( $e, [ 'p' => 501, 'u' => self::LINK . '1' ], self::UA, [ 'origin' => 'null' ] ), 'Origin null (no-referrer pages) is allowed.' );
	}

	#[DataProvider( 'backends' )]
	public function testRejectedBeaconsNeverWrite( bool $persistent ): void {
		$e = $this->endpoint( $persistent );
		$this->assertSame( 'untracked-link', $this->send( $e, [ 'p' => 501, 'u' => 'https://evil.example/' ] ) );
		$this->assertSame( 'bot', $this->send( $e, [ 'p' => 501, 'u' => self::LINK . '1' ], 'Googlebot/2.1' ) );
		$this->assertSame( 'no-post', $this->send( $e, [ 'p' => 999, 'u' => self::LINK . '1' ] ) );
		$this->assertSame( 'invalid', $this->send( $e, [ 'p' => 501, 'v' => 1 ] ), 'View without a rate.' );
		$this->assertSame( [], $this->db->writes );
		$throttle = array_filter( array_keys( $this->cache ), static fn( $k ) => str_contains( $k, 'pa_' ) );
		$this->assertSame( [], $throttle, 'Validation happens before any throttle state is written.' );
		$this->assertSame( [ 'precision_analytics:authors_' . md5( 'promotedpost' ) ], array_keys( $this->cache ), 'Only the author lookup is cached.' );
	}

	#[DataProvider( 'backends' )]
	public function testOutcomesAreHiddenUnlessDebugging( bool $persistent ): void {
		$this->filters['precision_analytics/clicks_debug'] = false;
		$e = $this->endpoint( $persistent );
		$this->assertSame( 'ok', $this->click( $e, 1 ) );
		$this->assertSame( 'ok', $this->click( $e, 1 ), 'A duplicate looks the same.' );
		$this->assertSame( 'probe', $this->send( $e, [ 'probe' => 1 ] ) );
		$this->assertCount( 1, $this->db->inserts( 'pa_clicks' ) );
	}

	public function testItsHeadersAreReadableAcrossOrigins(): void {
		$this->assertSame( [ 'X-WP-Total', 'X-PA-Click', 'X-PA-Client' ], Endpoint::exposeHeaders( [ 'X-WP-Total', 'X-PA-Click' ] ), 'The Settings check reads them even when the admin and the REST URL differ in origin.' );
		Functions\when( 'add_action' )->justReturn( true );
		$added = [];
		Functions\when( 'add_filter' )->alias( static function ( $hook, $callback ) use ( &$added ) {
			$added[ $hook ] = $callback;
			return true;
		} );
		$this->endpoint( false )->register();
		$this->assertSame( [ Endpoint::class, 'exposeHeaders' ], $added['rest_exposed_cors_headers'] ?? null );
	}
}
