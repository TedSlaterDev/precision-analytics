<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlock;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockReport;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockStore;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * Ad-block measurement: the flag set and device rules, the checks the
 * counter's script runs (in Node against a fake browser with a fake clock,
 * tests/js/adblock-harness.cjs; skipped without Node), the tally's SQL,
 * and the report's sums and page.
 */
final class AdBlockTest extends TestCase {

	private const ENDPOINT = 'https://www.example.test/wp-json/precision-analytics/v1/c';
	private const PROBE    = 'https://ads.example.test/pagead/show_ads.js';
	private const PROBE2   = 'https://ads2.example.test/sodar/sodar2.js';

	/** @var array<string,mixed> */
	private static array $run = [];

	/** @var array<string,mixed> */
	private array $filters = [];

	/** @var array<string,mixed> */
	private array $stored = [];

	protected function setUp(): void {
		parent::setUp();
		$this->filters = [];
		$this->stored  = [];
		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => array_key_exists( $hook, $this->filters ) ? $this->filters[ $hook ] : $value );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->stored[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias( function ( $name, $value ) {
			$this->stored[ $name ] = $value;
			return true;
		} );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $_GET['range'] );
		parent::tearDown();
	}

	// --- Flags and devices ---------------------------------------------------

	public function testOnlyWholeFlagSetsWithGoogleBlockedWhereCheckedAreValid(): void {
		foreach ( [ 0, 1, 2, 3, 8, 24, 63, 32 + 8 + 1, 64, 64 + 4 + 8, 127 ] as $ok ) {
			$this->assertTrue( AdBlock::isValid( $ok ), (string) $ok );
		}
		foreach ( [ -1, 128, 255, 16, 16 + 1, 64 + 16, 8.0, '8', null, true, [ 8 ] ] as $bad ) {
			$this->assertFalse( AdBlock::isValid( $bad ), var_export( $bad, true ) );
		}
	}

	public function testDevicesComeFromTheUserAgent(): void {
		$cases = [
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15' => AdBlock::DESKTOP,
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0 Safari/537.36'              => AdBlock::DESKTOP,
			'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0'                                                     => AdBlock::DESKTOP,
			'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1' => AdBlock::PHONE,
			'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0 Mobile Safari/537.36'         => AdBlock::PHONE,
			'Mozilla/5.0 (Android 15; Mobile; rv:140.0) Gecko/140.0 Firefox/140.0'                                                       => AdBlock::PHONE,
			'Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1' => AdBlock::TABLET,
			'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0 Safari/537.36'                => AdBlock::TABLET,
			'Mozilla/5.0 (Linux; Android 11; KFTRWI) AppleWebKit/537.36 (KHTML, like Gecko) Silk/120.0 like Chrome/120.0 Safari/537.36' => AdBlock::TABLET,
			''                                                                                                                           => AdBlock::DESKTOP,
		];
		foreach ( $cases as $ua => $device ) {
			$this->assertSame( $device, AdBlock::device( (string) $ua ), (string) $ua );
		}
	}

	public function testTheProbeIsFilterableAndOnlyEverAnHttpUrl(): void {
		$this->assertSame( AdBlock::AD_PROBE, AdBlock::probeUrl() );
		foreach ( [ '' => '', 'javascript:alert(1)' => '', 'https://x.test/a b' => '', 'https://x.test/"><script>' => '', '//x.test/a.js' => '', ' https://x.test/a.js ' => 'https://x.test/a.js' ] as $in => $out ) {
			$this->filters['precision_analytics/adblock_probe_url'] = $in;
			$this->assertSame( $out, AdBlock::probeUrl(), $in );
		}
	}

	public function testTheSecondProbeIsFilterableAndOnlyEverAnHttpUrl(): void {
		$this->assertSame( AdBlock::AD_PROBE_2, AdBlock::probe2Url() );
		$this->assertNotSame( parse_url( AdBlock::AD_PROBE, PHP_URL_HOST ), parse_url( AdBlock::AD_PROBE_2, PHP_URL_HOST ), 'Another ad host.' );
		foreach ( [ '' => '', 'javascript:alert(1)' => '', 'https://x.test/"><script>' => '', ' https://x.test/b.js ' => 'https://x.test/b.js' ] as $in => $out ) {
			$this->filters['precision_analytics/adblock_probe2_url'] = $in;
			$this->assertSame( $out, AdBlock::probe2Url(), $in );
		}
	}

	public function testConfigIsNullWithTheMeasurementOff(): void {
		$this->stored[ Options::OPTION ] = [ 'counter' => [ 'enabled' => true ] ];
		$this->assertNull( AdBlock::config( new Options() ) );
		$this->stored[ Options::OPTION ] = [ 'counter' => [ 'enabled' => true, 'adblock' => true, 'adblock_cookie' => '  member=1 ' ] ];
		$this->assertSame( [ 'probe' => AdBlock::AD_PROBE, 'probe2' => AdBlock::AD_PROBE_2, 'cookie' => 'member=1' ], AdBlock::config( new Options() ) );
	}

	public function testTheScriptNeverSpellsTheTextAnAntiAdblockRuleAbortsOn(): void {
		$probe  = 'https://x.test/pagead/js/AdsByGoogle.js';
		$script = Counter::script( self::ENDPOINT, 7, 100, [ 'probe' => $probe, 'probe2' => $probe . '?2', 'cookie' => 'adsbygoogle_seen=1' ] );
		$this->assertStringNotContainsStringIgnoringCase( 'adsbygoogle', $script );
		$this->assertStringNotContainsString( 'getOwnPropertyDescriptor', $script );
		$this->assertStringNotContainsString( 'userAgent', $script );
		// …yet the literals still mean what they say.
		$this->assertMatchesRegularExpression( '/,P=("[^"]*"),P2=("[^"]*"),C=("[^"]*");/', $script );
		preg_match( '/,P=("[^"]*"),P2=("[^"]*"),C=("[^"]*");/', $script, $m );
		$this->assertSame( [ $probe, $probe . '?2', 'adsbygoogle_seen=1' ], [ json_decode( $m[1] ), json_decode( $m[2] ), json_decode( $m[3] ) ] );
		foreach ( AdBlock::DECOY_CLASSES as $class ) {
			$this->assertStringContainsString( $class, $script );
		}
	}

	public function testWithoutTheMeasurementTheCounterScriptIsUnchanged(): void {
		$script = Counter::script( self::ENDPOINT, 7, 100 );
		$this->assertStringContainsString( 'var b={p:7,pv:1,r:r,n:Math.random().toString(36).slice(2)};s(b);', $script );
		foreach ( [ 'ab', 'brave', 'googletagmanager', 'createElement', 'visibilitychange' ] as $absent ) {
			$this->assertStringNotContainsString( $absent, $script );
		}
	}

	// --- The checks, in a fake browser ---------------------------------------

	private function harness(): array {
		if ( self::$run ) {
			return self::$run;
		}
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$files = [];
		foreach ( [ [ 'probe' => self::PROBE, 'probe2' => self::PROBE2, 'cookie' => 'member=1' ], [ 'probe' => '', 'probe2' => '', 'cookie' => '' ] ] as $i => $config ) {
			$files[ $i ] = (string) tempnam( sys_get_temp_dir(), 'pa-adblock-' );
			file_put_contents( $files[ $i ], Counter::script( self::ENDPOINT, 501, 100, $config ) );
		}
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/adblock-harness.cjs' ) . ' ' . escapeshellarg( $files[0] ) . ' ' . escapeshellarg( $files[1] ) . ' 2>&1' );
		array_map( 'unlink', $files );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		$this->assertArrayNotHasKey( 'error', $data, (string) ( $data['error'] ?? '' ) );
		return self::$run = $data;
	}

	/** The one beacon a scenario sent. */
	private function beacon( string $scenario ): array {
		$sent = $this->harness()[ $scenario ]['sent'];
		$this->assertCount( 1, $sent, $scenario . ': exactly one beacon.' );
		return $sent[0];
	}

	public function testAReaderWithoutABlockerSendsGoogleTagCheckedOnceTheBaitIsRead(): void {
		$run    = $this->harness()['clean'];
		$beacon = $this->beacon( 'clean' );
		$this->assertSame( [ 'beacon', self::ENDPOINT ], [ $beacon['via'], $beacon['url'] ] );
		$this->assertSame( [ 501, 1, 100, AdBlock::GA_CHECKED ], [ $beacon['body']['p'], $beacon['body']['pv'], $beacon['body']['r'], $beacon['body']['ab'] ] );
		$this->assertSame( AdBlock::DECOY_MS, $beacon['at'], 'Sent as soon as the last check (the bait) is in, not at the deadline.' );
		$this->assertSame( 0, $run['listenersLeft'], 'The leave-early listeners go once it is sent.' );

		$this->assertCount( 1, $run['bait'] );
		$this->assertSame( implode( ' ', AdBlock::DECOY_CLASSES ), $run['bait'][0]['className'] );
		$this->assertStringStartsWith( 'display:block;', $run['bait'][0]['style'] );
		$this->assertTrue( $run['bait'][0]['taken'], 'The bait is removed again.' );

		foreach ( [ self::PROBE, self::PROBE2 ] as $url ) {
			$probes = array_values( array_filter( $run['fetches'], static fn( $f ) => $url === $f['url'] ) );
			$this->assertCount( 1, $probes, $url );
			$this->assertSame( [ 0, 'HEAD', 'no-cors', 'omit' ], [ $probes[0]['at'], $probes[0]['method'], $probes[0]['mode'], $probes[0]['credentials'] ], $url );
		}
		$this->assertCount( 3, $run['fetches'], 'The two probes and Google\'s tag, nothing else (the beacon went by sendBeacon).' );
	}

	public function testEachSignalSetsItsFlag(): void {
		$this->assertSame( AdBlock::DECOY | AdBlock::GA_CHECKED, $this->beacon( 'decoyHidden' )['body']['ab'] );
		$this->assertSame( AdBlock::DECOY | AdBlock::GA_CHECKED, $this->beacon( 'decoyRemoved' )['body']['ab'], 'A blocker that removes the bait.' );
		$this->assertSame( AdBlock::REQUEST | AdBlock::GA_CHECKED, $this->beacon( 'probeRefused' )['body']['ab'] );
		$this->assertSame( AdBlock::REQUEST2 | AdBlock::GA_CHECKED, $this->beacon( 'probe2Refused' )['body']['ab'] );
		$this->assertSame( AdBlock::BRAVE | AdBlock::REQUEST2 | AdBlock::GA_CHECKED, $this->beacon( 'braveShields' )['body']['ab'], 'Brave\'s standard Shields: caught by the second request alone.' );
		$this->assertSame( AdBlock::BRAVE | AdBlock::GA_CHECKED, $this->beacon( 'brave' )['body']['ab'] );
		$this->assertSame( AdBlock::GA_CHECKED, $this->beacon( 'notBrave' )['body']['ab'] );
		$this->assertSame( AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, $this->beacon( 'gtagRefused' )['body']['ab'] );
		$this->assertSame( 0, $this->beacon( 'noGtag' )['body']['ab'], 'No Google tag on the page: not checked.' );
		$this->assertSame( AdBlock::ALL, $this->beacon( 'everything' )['body']['ab'] );
	}

	public function testTheCookieMatchesTheStartOfACookieOnly(): void {
		$this->assertSame( AdBlock::COOKIE | AdBlock::GA_CHECKED, $this->beacon( 'cookie' )['body']['ab'] );
		$this->assertSame( AdBlock::COOKIE | AdBlock::GA_CHECKED, $this->beacon( 'cookieFirst' )['body']['ab'], 'The first cookie too.' );
		$this->assertSame( AdBlock::GA_CHECKED, $this->beacon( 'cookieOther' )['body']['ab'], 'notmember=1 is not member=1.' );
	}

	public function testACookieSetDuringTheViewCountsIfItIsThereWhenTheBeaconGoes(): void {
		$beacon = $this->beacon( 'cookieSetDuring' );
		$this->assertSame( AdBlock::DECOY_MS, $beacon['at'], 'Sent when the bait is read, as usual.' );
		$this->assertSame( AdBlock::COOKIE | AdBlock::GA_CHECKED, $beacon['body']['ab'], 'Set at 1 s, after the checks started.' );

		$beacon = $this->beacon( 'cookieSetLate' );
		$this->assertSame( AdBlock::WAIT_MS, $beacon['at'], 'A pending probe holds it to the deadline.' );
		$this->assertSame( AdBlock::COOKIE | AdBlock::GA_CHECKED, $beacon['body']['ab'], 'Set at 2.4 s, just before it went.' );

		$beacon = $this->beacon( 'cookieSetAfterSent' );
		$this->assertSame( AdBlock::GA_CHECKED, $beacon['body']['ab'], 'Set after the beacon went: that view does not have it.' );

		$this->assertSame( AdBlock::COOKIE | AdBlock::GA_CHECKED, $this->beacon( 'cookieCleared' )['body']['ab'], 'Had it as the checks started, though it went before the beacon.' );
	}

	public function testAProbeStillPendingAtTheDeadlineIsNotBlocked(): void {
		$beacon = $this->beacon( 'probePending' );
		$this->assertSame( AdBlock::WAIT_MS, $beacon['at'] );
		$this->assertSame( AdBlock::GA_CHECKED, $beacon['body']['ab'] );
	}

	public function testAReaderWhoLeavesEarlyIsCountedAtOnceWithoutChecksAndOnlyOnce(): void {
		$run = $this->harness()['leftEarly'];
		$this->assertSame( [ 1, 1 ], $run['sentAfterSteps'], 'Sent on leaving; nothing more at the deadline.' );
		$this->assertSame( 500, $run['sent'][0]['at'] );
		$this->assertArrayNotHasKey( 'ab', $run['sent'][0]['body'] );
		$this->assertSame( 501, $run['sent'][0]['body']['p'] );

		$run = $this->harness()['pagehide'];
		$this->assertSame( [ 1, 1 ], $run['sentAfterSteps'] );
		$this->assertSame( 300, $run['sent'][0]['at'] );
		$this->assertArrayNotHasKey( 'ab', $run['sent'][0]['body'] );

		$run = $this->harness()['hiddenAfter'];
		$this->assertSame( [ 1, 1 ], $run['sentAfterSteps'], 'Leaving after it was sent sends nothing more.' );
		$this->assertArrayHasKey( 'ab', $run['sent'][0]['body'] );
	}

	public function testACheckThatThrowsLeavesTheOthersAndTheCount(): void {
		$beacon = $this->beacon( 'throws' );
		$this->assertSame( AdBlock::GA_CHECKED, $beacon['body']['ab'] );
		$this->assertLessThanOrEqual( AdBlock::WAIT_MS, $beacon['at'] );
	}

	public function testAViewNotSampledRunsNoChecks(): void {
		$run = $this->harness()['sampledOut'];
		$this->assertSame( [], $run['sent'] );
		$this->assertSame( [], $run['fetches'] );
		$this->assertSame( [], $run['bait'] );
	}

	public function testAPrerenderedPageChecksOnlyOnceShown(): void {
		$run = $this->harness()['prerender'];
		$this->assertSame( [ 0, 0, 1 ], $run['sentAfterSteps'] );
		$this->assertSame( AdBlock::GA_CHECKED, $run['sent'][0]['body']['ab'] );
		$this->assertSame( 3000 + AdBlock::DECOY_MS, $run['sent'][0]['at'] );
	}

	public function testWithNoProbeOrCookieThoseChecksAreLeftOut(): void {
		$run    = $this->harness()['bare'];
		$beacon = $this->beacon( 'bare' );
		$this->assertSame( AdBlock::GA_CHECKED, $beacon['body']['ab'], 'The cookie is there, but no cookie is configured.' );
		$this->assertCount( 1, $run['fetches'], 'Only Google\'s tag: neither probe.' );
	}

	// --- The tally ----------------------------------------------------------

	private function db(): object {
		$db = new class() {
			public string $prefix = 'wp_';
			/** @var string[] */
			public array $queries = [];
			/** @var int[] */
			public array $deletes = [];
			public mixed $results = [];

			public function prepare( string $sql, ...$args ): string {
				$args = is_array( $args[0] ?? null ) ? $args[0] : $args;
				return vsprintf( str_replace( [ '%s', '%d' ], [ "'%s'", '%d' ], $sql ), $args );
			}

			public function query( string $sql ): int|false {
				$this->queries[] = $sql;
				return str_starts_with( $sql, 'DELETE' ) ? (int) ( array_shift( $this->deletes ) ?? 0 ) : 1;
			}

			public function get_results( string $sql ): mixed {
				$this->queries[] = $sql;
				return $this->results;
			}

			public function get_var( string $sql ): ?string {
				return 'wp_pa_adblock';
			}

			public function esc_like( string $s ): string {
				return $s;
			}
		};
		$GLOBALS['wpdb'] = $db;
		return $db;
	}

	public function testEachViewAddsOneToItsDayDeviceAndFlags(): void {
		$db = $this->db();
		$this->assertTrue( AdBlockStore::record( '2026-11-06', AdBlock::PHONE, 9 ) );
		$this->assertSame( [ "INSERT INTO wp_pa_adblock (day, device, flags, samples) VALUES ('2026-11-06', 1, 9, 1) ON DUPLICATE KEY UPDATE samples = samples + 1" ], $db->queries );
	}

	public function testRowsAreReadAsInts(): void {
		$db          = $this->db();
		$db->results = [ [ 'day' => '2026-11-05', 'device' => '2', 'flags' => '24', 'samples' => '7' ] ];
		$this->assertSame( [ [ 'day' => '2026-11-05', 'device' => 2, 'flags' => 24, 'samples' => 7 ] ], AdBlockStore::rows( '2026-11-01', '2026-11-06' ) );
		$this->assertStringContainsString( "WHERE day BETWEEN '2026-11-01' AND '2026-11-06' ORDER BY day", $db->queries[0] );
		$db->results = null;
		$this->assertNull( AdBlockStore::rows( '2026-11-01', '2026-11-06' ) );
	}

	public function testOldDaysArePrunedOnceADayInBatches(): void {
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, (int) $ts ) );
		$db  = $this->db();
		$now = (int) strtotime( '2026-11-06 12:00:00 UTC' );

		AdBlockStore::maybePrune( $now );
		$this->assertSame( [], $db->queries, 'Never installed: nothing to prune.' );

		$this->stored[ AdBlockStore::DB_VERSION_OPTION ] = '1';
		$db->deletes = [ 10000, 10000, 12 ];
		AdBlockStore::maybePrune( $now );
		$this->assertCount( 3, $db->queries, 'Until a batch comes up short.' );
		$this->assertSame( "DELETE FROM wp_pa_adblock WHERE day < '2025-10-02' LIMIT 10000", $db->queries[0], '400 days kept.' );
		$this->assertSame( $now, $this->stored[ AdBlockStore::PRUNED_OPTION ] );

		AdBlockStore::maybePrune( $now + 86399 );
		$this->assertCount( 3, $db->queries, 'Once a day.' );
		AdBlockStore::maybePrune( $now + 86400 );
		$this->assertCount( 4, $db->queries );
	}

	// --- The report ---------------------------------------------------------

	public function testSummarizeSumsByDeviceCookieAndDay(): void {
		$days = [ '2026-11-05', '2026-11-06' ];
		$rows = [
			[ 'day' => '2026-11-05', 'device' => AdBlock::DESKTOP, 'flags' => AdBlock::GA_CHECKED, 'samples' => 60 ],
			[ 'day' => '2026-11-05', 'device' => AdBlock::DESKTOP, 'flags' => AdBlock::DECOY | AdBlock::REQUEST | AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, 'samples' => 20 ],
			[ 'day' => '2026-11-06', 'device' => AdBlock::PHONE, 'flags' => AdBlock::REQUEST | AdBlock::BRAVE, 'samples' => 5 ],
			[ 'day' => '2026-11-06', 'device' => AdBlock::PHONE, 'flags' => AdBlock::BRAVE | AdBlock::COOKIE, 'samples' => 10 ],
			[ 'day' => '2026-11-06', 'device' => AdBlock::TABLET, 'flags' => AdBlock::DECOY | AdBlock::COOKIE, 'samples' => 5 ],
			[ 'day' => '2026-11-06', 'device' => 9, 'flags' => 0, 'samples' => 3 ], // An unknown device: in All only.
			[ 'day' => '2026-10-01', 'device' => AdBlock::DESKTOP, 'flags' => 0, 'samples' => 4 ], // Outside the days: in the totals, not the bars.
			[ 'day' => '2026-11-06', 'device' => AdBlock::DESKTOP, 'flags' => AdBlock::GA_BLOCKED, 'samples' => 99 ], // Invalid: skipped.
			[ 'day' => '2026-11-06', 'device' => AdBlock::DESKTOP, 'flags' => 0, 'samples' => 0 ],
		];
		$sum = AdBlockReport::summarize( $rows, $days );

		$this->assertSame( [ 'n' => 107, 'blocking' => 30, 'decoy' => 25, 'request' => 25, 'both' => 20, 'decoy_only' => 5, 'request_only' => 5, 'brave' => 15, 'ga_checked' => 80, 'ga_blocked' => 20 ], $sum['all'] );
		$this->assertSame( $sum['all']['blocking'], $sum['all']['both'] + $sum['all']['decoy_only'] + $sum['all']['request_only'], 'The three ways of being caught add up to blocking.' );
		$this->assertSame( [ 0, 5, 0 ], [ $sum['devices'][ AdBlock::PHONE ]['both'], $sum['devices'][ AdBlock::PHONE ]['request_only'], $sum['devices'][ AdBlock::PHONE ]['decoy_only'] ] );
		$this->assertSame( [ 15, 5, 5, 0 ], [ $sum['browsers']['brave']['n'], $sum['browsers']['brave']['blocking'], $sum['browsers']['brave']['request_only'], $sum['browsers']['brave']['decoy_only'] ], 'Brave readers, by whether they block.' );
		$this->assertSame( [ 92, 25, 20, 5, 0 ], [ $sum['browsers']['other']['n'], $sum['browsers']['other']['blocking'], $sum['browsers']['other']['both'], $sum['browsers']['other']['decoy_only'], $sum['browsers']['other']['request_only'] ] );
		$this->assertSame( 84, $sum['devices'][ AdBlock::DESKTOP ]['n'] );
		$this->assertSame( 20, $sum['devices'][ AdBlock::DESKTOP ]['blocking'] );
		$this->assertSame( [ 15, 5, 15 ], [ $sum['devices'][ AdBlock::PHONE ]['n'], $sum['devices'][ AdBlock::PHONE ]['blocking'], $sum['devices'][ AdBlock::PHONE ]['brave'] ], 'Brave alone isn\'t blocking.' );
		$this->assertSame( [ 5, 5 ], [ $sum['devices'][ AdBlock::TABLET ]['n'], $sum['devices'][ AdBlock::TABLET ]['blocking'] ] );
		$this->assertSame( [ 15, 5 ], [ $sum['cookie']['with']['n'], $sum['cookie']['with']['blocking'] ] );
		$this->assertSame( 92, $sum['cookie']['without']['n'] );
		$this->assertSame( $days, array_keys( $sum['days'] ), 'Every day, oldest first.' );
		$this->assertSame( [ 80, 20 ], [ $sum['days']['2026-11-05']['n'], $sum['days']['2026-11-05']['blocking'] ] );
		$this->assertSame( [ 23, 10 ], [ $sum['days']['2026-11-06']['n'], $sum['days']['2026-11-06']['blocking'] ] );

		$this->assertSame( [ 'n' => 0, 'blocking' => 0, 'decoy' => 0, 'request' => 0, 'both' => 0, 'decoy_only' => 0, 'request_only' => 0, 'brave' => 0, 'ga_checked' => 0, 'ga_blocked' => 0 ], AdBlockReport::summarize( [], $days )['days']['2026-11-06'] );
	}

	public function testSharesAndLikelyRanges(): void {
		$this->assertSame( 25.0, AdBlockReport::share( 1, 4 ) );
		$this->assertNull( AdBlockReport::share( 0, 0 ) );
		$this->assertNull( AdBlockReport::interval( 0, 0 ) );

		// Wilson score intervals (95%), the published values.
		$near = function ( array $want, ?array $got, string $what ): void {
			$this->assertNotNull( $got, $what );
			$this->assertEqualsWithDelta( $want[0], $got[0], 0.01, $what . ' (low)' );
			$this->assertEqualsWithDelta( $want[1], $got[1], 0.01, $what . ' (high)' );
		};
		$near( [ 0.0, 48.99 ], AdBlockReport::interval( 0, 4 ), 'None of 4: up to 49%, not "± 0".' );
		$near( [ 51.01, 100.0 ], AdBlockReport::interval( 4, 4 ), 'All of 4.' );
		$near( [ 12.06, 64.58 ], AdBlockReport::interval( 3, 9 ), '3 of 9: lopsided, not 33.3 ± 30.8.' );
		$near( [ 5.52, 17.44 ], AdBlockReport::interval( 10, 100 ), '10 of 100.' );
		$near( [ 7.43, 13.33 ], AdBlockReport::interval( 40, 400 ), '40 of 400.' );
		$near( [ 0.0, 48.99 ], AdBlockReport::interval( -3, 4 ), 'A part below 0 counts as none.' );
		$near( [ 51.01, 100.0 ], AdBlockReport::interval( 9, 4 ), 'A part above the whole counts as all.' );

		// Always within 0–100 and around the share; narrower with more samples.
		foreach ( [ 1, 2, 5, 30, 180, 5000 ] as $n ) {
			foreach ( array_unique( [ 0, 1, intdiv( $n, 3 ), $n - 1, $n ] ) as $k ) {
				[ $low, $high ] = AdBlockReport::interval( $k, $n );
				$share          = $k / $n * 100;
				$this->assertTrue( $low >= 0.0 && $high <= 100.0 && $low <= $share + 1e-9 && $share <= $high + 1e-9, "$k of $n" );
			}
		}
		$width = static fn( array $r ): float => $r[1] - $r[0];
		$this->assertGreaterThan( $width( AdBlockReport::interval( 270, 1000 ) ), $width( AdBlockReport::interval( 49, 180 ) ) );
	}

	public function testRangeLabels(): void {
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		$this->assertSame( '5.5–17.4%', AdBlockReport::rangeLabel( AdBlockReport::interval( 10, 100 ) ) );
		$this->assertSame( '0.0–49.0%', AdBlockReport::rangeLabel( AdBlockReport::interval( 0, 4 ) ) );
		$this->assertSame( '', AdBlockReport::rangeLabel( null ) );
	}

	public function testDayLabelsAreTheSiteDateFormatWithoutAnyTime(): void {
		$zone = new \DateTimeZone( 'America/Chicago' );
		Functions\when( 'wp_timezone' )->justReturn( $zone );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts ) => ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $zone )->format( (string) $format ) );
		$cases = [
			'M. j, Y g:i a'         => 'Nov. 6, 2026',
			'F j, Y'                => 'November 6, 2026',
			'Y-m-d'                 => '2026-11-06',
			'd.m.Y H:i'             => '06.11.2026',
			'l, F j, Y \\a\\t g:i A' => 'Friday, November 6, 2026',
			'g:i a'                 => 'November 6, 2026',
			''                      => 'November 6, 2026',
		];
		foreach ( $cases as $format => $want ) {
			$this->stored['date_format'] = $format;
			$this->assertSame( $want, AdBlockReport::dayLabel( '2026-11-06' ), $format );
		}
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'Pacific/Kiritimati' ) ); // UTC+14: noon UTC there is already tomorrow.
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts ) => ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( new \DateTimeZone( 'Pacific/Kiritimati' ) )->format( (string) $format ) );
		$this->stored['date_format'] = 'Y-m-d';
		$this->assertSame( '2026-11-06', AdBlockReport::dayLabel( '2026-11-06' ), 'The day itself, in the site\'s zone.' );
	}

	public function testDaysEndToday(): void {
		$this->assertSame( [ '2026-02-27', '2026-02-28', '2026-03-01' ], AdBlockReport::days( 3, new \DateTimeImmutable( '2026-03-01' ) ) );
		$this->assertCount( 90, AdBlockReport::days( 90, new \DateTimeImmutable( '2026-11-06' ) ) );
	}

	private function stubRender(): void {
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_url' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://e.test/wp-admin/' . $p );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . implode( '&', array_map( static fn( $k, $v ) => $k . '=' . $v, array_keys( $args ), $args ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $s ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	private function render( array $counter, array $rows ): string {
		$this->stubRender();
		$this->stored[ Options::OPTION ] = [ 'counter' => $counter ];
		$db                              = $this->db();
		$db->results                     = $rows;
		ob_start();
		( new AdBlockReport( new Options() ) )->render();
		return (string) ob_get_clean();
	}

	public function testAFewViewsShowAWideRangeAndSaySo(): void {
		$today = gmdate( 'Y-m-d' );
		$html  = $this->render( [ 'enabled' => true, 'rate' => 3, 'adblock' => true ], [ [ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::GA_CHECKED, 'samples' => '4' ] ] );
		$this->assertStringContainsString( '<strong>0.0%</strong> block ads <span class="description">(likely 0.0–49.0%)</span>', $html, 'None of 4 is not "± 0".' );
		$this->assertStringContainsString( '<p class="pa-few">Too few views to go on yet: with fewer than 30 checked', $html );

		$html = $this->render( [ 'enabled' => true, 'rate' => 1, 'adblock' => true ], [ [ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::GA_CHECKED, 'samples' => '30' ] ] );
		$this->assertStringNotContainsString( 'Too few views', $html, 'From 30 on, no note.' );
		$this->assertStringContainsString( '(likely 0.0–11.4%)', $html );
	}

	public function testTheReportShowsSharesByDeviceAndTheCookieSegment(): void {
		$today = gmdate( 'Y-m-d' );
		$rows  = [
			[ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::GA_CHECKED, 'samples' => '90' ],
			[ 'day' => $today, 'device' => '1', 'flags' => (string) ( AdBlock::DECOY | AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED | AdBlock::COOKIE ), 'samples' => '10' ],
		];
		$html = $this->render( [ 'enabled' => true, 'rate' => 100, 'adblock' => true, 'adblock_cookie' => 'member=1' ], $rows );

		$this->assertStringContainsString( '<strong>10.0%</strong> block ads', $html );
		$this->assertStringContainsString( '(likely 5.5–17.4%)', $html, 'The Wilson range for 10 of 100.' );
		$this->assertStringNotContainsString( '±', $html );
		$this->assertStringNotContainsString( 'Too few views', $html, '100 views is enough.' );
		$this->assertStringContainsString( '<strong>10.0%</strong> block Google\'s tag', $html );
		$this->assertStringContainsString( '<strong>0.0%</strong> use Brave', $html );
		$this->assertStringContainsString( '<th scope="row">Phone</th><td class="num">10</td><td class="num" title="Likely 72.2–100.0%"><strong>100.0%</strong></td>', $html );
		$this->assertStringContainsString( '<th scope="row">Desktop</th><td class="num">90</td><td class="num" title="Likely 0.0–4.1%"><strong>0.0%</strong></td>', $html );
		$this->assertStringContainsString( '<th scope="row">Tablet</th><td class="num">0</td><td class="num"><strong>—</strong></td>', $html );
		$this->assertStringContainsString( 'With “member=1”', $html );
		$this->assertStringContainsString( '100 sampled views checked (the site view counter samples 1 in 100 views)', $html );
		$this->assertSame( 5, substr_count( $html, '<svg class="pa-bars"' ), 'Four signals and the samples.' );
		$this->assertStringContainsString( 'Reading these figures', $html );
		$this->assertStringNotContainsString( 'notice-info', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'tab=adblock&amp;range=7', $html );
	}

	public function testTheReportSplitsBraveAndWhichCheckCaughtReaders(): void {
		$today = gmdate( 'Y-m-d' );
		$rows  = [
			[ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::GA_CHECKED, 'samples' => '50' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::DECOY | AdBlock::REQUEST | AdBlock::GA_CHECKED ), 'samples' => '10' ],
			[ 'day' => $today, 'device' => '1', 'flags' => (string) ( AdBlock::DECOY | AdBlock::GA_CHECKED ), 'samples' => '15' ],
			[ 'day' => $today, 'device' => '1', 'flags' => (string) ( AdBlock::REQUEST | AdBlock::GA_CHECKED ), 'samples' => '5' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::BRAVE | AdBlock::GA_CHECKED ), 'samples' => '16' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::BRAVE | AdBlock::REQUEST | AdBlock::GA_CHECKED ), 'samples' => '4' ],
		];
		$html = $this->render( [ 'enabled' => true, 'rate' => 100, 'adblock' => true ], $rows );

		$this->assertStringContainsString( '<h3>Brave and other browsers</h3>', $html );
		$this->assertStringContainsString( '<th scope="row">Brave</th><td class="num">20</td><td class="num" title="Likely ', $html );
		$this->assertMatchesRegularExpression( '#<th scope="row">Brave</th><td class="num">20</td><td class="num" title="Likely [^"]+"><strong>20\.0%</strong></td><td class="num pa-hide-sm">0\.0%</td><td class="num pa-hide-sm">20\.0%</td><td class="num">0\.0%</td></tr>#', $html, 'Brave: 4 of 20 block, all by the request; no Brave column in this table.' );
		$this->assertMatchesRegularExpression( '#<th scope="row">Other browsers</th><td class="num">80</td><td class="num" title="Likely [^"]+"><strong>37\.5%</strong></td>#', $html, '30 of 80.' );

		$this->assertStringContainsString( '<h3>Which check caught them</h3>', $html );
		$this->assertStringContainsString( '<table class="pa-table pa-mix">', $html );
		$this->assertStringContainsString( '<th scope="col" class="num">Both</th><th scope="col" class="num">Bait only</th><th scope="col" class="num">Request only</th><th scope="col" class="num">Neither</th>', $html );
		// All: 100 views; both 10, bait only 15, request only 9, neither 66.
		$this->assertStringContainsString( '<th scope="row">All</th><td class="num pa-hide-sm">100</td><td class="num" title="10 views">10.0%</td><td class="num" title="15 views">15.0%</td><td class="num" title="9 views">9.0%</td><td class="num" title="66 views">66.0%</td></tr>', $html );
		$this->assertStringContainsString( '<th scope="row">Phone</th><td class="num pa-hide-sm">20</td><td class="num" title="0 views">0.0%</td><td class="num" title="15 views">75.0%</td><td class="num" title="5 views">25.0%</td><td class="num" title="0 views">0.0%</td></tr>', $html );
		$this->assertStringContainsString( '<th scope="row">Tablet</th><td class="num pa-hide-sm">0</td><td class="num">—</td><td class="num">—</td><td class="num">—</td><td class="num">—</td></tr>', $html );
		$this->assertStringContainsString( '<th scope="row">Brave</th><td class="num pa-hide-sm">20</td><td class="num" title="0 views">0.0%</td><td class="num" title="0 views">0.0%</td><td class="num" title="4 views">20.0%</td><td class="num" title="16 views">80.0%</td></tr>', $html );
		$this->assertStringContainsString( '<th scope="row">Other browsers</th><td class="num pa-hide-sm">80</td><td class="num" title="10 views">12.5%</td><td class="num" title="15 views">18.8%</td><td class="num" title="5 views">6.3%</td><td class="num" title="50 views">62.5%</td></tr>', $html );
	}

	public function testTheReportSaysWhenTheMeasurementIsOffOrHasNothingYet(): void {
		$html = $this->render( [ 'enabled' => true, 'adblock' => false ], [] );
		$this->assertStringContainsString( 'Ad-blocking measurement is off.', $html );
		$this->assertStringContainsString( 'Nothing measured in this range.', $html );
		$this->assertStringContainsString( 'page=precision-analytics&amp;tab=reporting', $html );

		$html = $this->render( [ 'enabled' => false, 'adblock' => true ], [] );
		$this->assertStringContainsString( 'needs the site view counter, which is off', $html );

		$html = $this->render( [ 'enabled' => true, 'adblock' => true ], [] );
		$this->assertStringNotContainsString( 'notice-info', $html );
		$this->assertStringContainsString( 'Purge the page cache if you just turned this on', $html );
		$this->assertStringNotContainsString( 'Readers with the cookie', $html, 'No cookie configured.' );
	}

	public function testTheReportWarnsWhenNearlyEveryAdRequestIsRefused(): void {
		$rows = [ [ 'day' => gmdate( 'Y-m-d' ), 'device' => '0', 'flags' => (string) AdBlock::REQUEST, 'samples' => '60' ] ];
		$html = $this->render( [ 'enabled' => true, 'adblock' => true ], $rows );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Content-Security-Policy', $html );
	}

	public function testAnUnknownRangeFallsBackToThirtyDays(): void {
		$_GET['range'] = '365';
		$html          = $this->render( [ 'enabled' => true, 'adblock' => true ], [] );
		$this->assertStringContainsString( 'range=30" class="is-active" aria-current="true"', $html );
		$this->assertStringContainsString( "WHERE day BETWEEN '" . gmdate( 'Y-m-d', time() - 29 * 86400 ) . "' AND '" . gmdate( 'Y-m-d' ) . "'", $GLOBALS['wpdb']->queries[0] );
	}
}
