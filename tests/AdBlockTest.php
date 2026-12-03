<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlock;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockReport;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockStore;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Support\FrontScripts;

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
		$this->assertSame( [ 'probe' => AdBlock::AD_PROBE, 'probe2' => AdBlock::AD_PROBE_2, 'cookie' => 'member=1', 'bait' => AdBlock::DECOY_CLASSES ], AdBlock::config( new Options() ) );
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

	public function testTheBaitClassesAreFilterableAndOnlyEverPlainClassNames(): void {
		$this->assertSame( AdBlock::DECOY_CLASSES, AdBlock::decoyClasses() );
		$this->filters['precision_analytics/adblock_bait_classes'] = [ 'NewBait300', 'ad-box_2', 'x" onload="y', '<b>', 7, '', '9starts-with-a-digit', 'NewBait300' ];
		$this->assertSame( [ 'NewBait300', 'ad-box_2' ], AdBlock::decoyClasses(), 'Anything that isn\'t a plain class name is dropped, and repeats.' );
		$script = AdBlock::script( [ 'bait' => AdBlock::decoyClasses() ] );
		$this->assertStringContainsString( 'x.className="NewBait300 ad-box_2"', $script );
		$this->assertStringNotContainsString( AdBlock::DECOY_CLASSES[0], $script );
		$this->filters['precision_analytics/adblock_bait_classes'] = [];
		$this->assertSame( [], AdBlock::decoyClasses() );
		$this->assertStringNotContainsString( 'createElement', AdBlock::script( [ 'bait' => [] ] ), '[] leaves the bait check out.' );
		$this->filters['precision_analytics/adblock_bait_classes'] = 'NewBait300';
		$this->assertSame( AdBlock::DECOY_CLASSES, AdBlock::decoyClasses(), 'Not a list (a mistake): the default bait.' );
		$many = array_map( static fn( $i ) => 'bait' . $i, range( 1, 25 ) );
		$this->filters['precision_analytics/adblock_bait_classes'] = array_merge( [ 'bait1', 'bait1', 'bait1' ], $many );
		$this->assertSame( array_slice( $many, 0, 20 ), AdBlock::decoyClasses(), 'At most 20, repeats not counted among them.' );
	}

	public function testABeaconCarriesTheChecksVersionWhetherOrNotTheChecksFinished(): void {
		$this->assertSame( AdBlock::VERSION, $this->beacon( 'clean' )['body']['av'] );
		$left = $this->beacon( 'leftEarly' )['body'];
		$this->assertArrayNotHasKey( 'ab', $left );
		$this->assertSame( AdBlock::VERSION, $left['av'], 'So the endpoint can tell "left early" from a page without the checks.' );
		$this->assertSame( FrontScripts::VERSION, $left['sv'] );
		$this->assertTrue( AdBlock::isCurrent( AdBlock::VERSION ) );
		foreach ( [ null, AdBlock::VERSION + 1, (string) AdBlock::VERSION, 0 ] as $other ) {
			$this->assertFalse( AdBlock::isCurrent( $other ), var_export( $other, true ) );
		}
	}

	public function testWithoutTheBaitTheRequestsDecideAndALeaverSendsWhatHasSettled(): void {
		$beacon = $this->beacon( 'noBait' );
		$this->assertSame( AdBlock::REQUEST2 | AdBlock::GA_CHECKED, $beacon['body']['ab'] );
		$this->assertLessThan( AdBlock::DECOY_MS, $beacon['at'], 'Nothing to wait 1.2 s for.' );
		$this->assertSame( [], $this->harness()['noBait']['bait'] );
		$left = $this->beacon( 'noBaitLeft' );
		$this->assertSame( 300, $left['at'] );
		$this->assertSame( AdBlock::REQUEST2 | AdBlock::GA_CHECKED, $left['body']['ab'], 'The refused request counts; the pending one doesn\'t.' );
	}

	public function testWithoutTheMeasurementTheCounterScriptIsUnchanged(): void {
		$script = Counter::script( self::ENDPOINT, 7, 100 );
		$this->assertStringContainsString( 'var b={p:7,pv:1,r:r,n:Math.random().toString(36).slice(2),sv:' . FrontScripts::VERSION . '};s(b);', $script );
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
		foreach ( [ [ 'probe' => self::PROBE, 'probe2' => self::PROBE2, 'cookie' => 'member=1' ], [ 'probe' => '', 'probe2' => '', 'cookie' => '' ], [ 'probe' => self::PROBE, 'probe2' => self::PROBE2, 'cookie' => '', 'bait' => [] ] ] as $i => $config ) {
			$files[ $i ] = (string) tempnam( sys_get_temp_dir(), 'pa-adblock-' );
			file_put_contents( $files[ $i ], Counter::script( self::ENDPOINT, 501, 100, $config ) );
		}
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/adblock-harness.cjs' ) . ' ' . escapeshellarg( $files[0] ) . ' ' . escapeshellarg( $files[1] ) . ' ' . escapeshellarg( $files[2] ) . ' 2>&1' );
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
		$this->assertSame( AdBlock::GA_CHECKED, $this->beacon( 'gateway' )['body']['ab'], 'Google\'s tag through a gateway path: found by its id and checked there.' );
		$this->assertSame( AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, $this->beacon( 'gatewayRefused' )['body']['ab'], 'A blocker that stops the gateway path too.' );
		$this->assertSame( 0, $this->beacon( 'gatewayNoId' )['body']['ab'], 'A tag on a path without the id: nothing to know it by, so not checked.' );
		$this->assertSame( AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, $this->beacon( 'gtmGatewayRefused' )['body']['ab'], 'Tag Manager\'s container, by its id.' );
		$this->assertSame( AdBlock::GA_CHECKED, $this->beacon( 'srcOnly' )['body']['ab'], 'A tag without the id (an older cached page) is still found by its address.' );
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

	public function testAReaderWhoLeavesAfterTheBaitIsReadIsCheckedWithWhatHasSettled(): void {
		// A blocker's refused requests settle at once, an allowed one waits for the network: dropping a
		// reader who leaves while one is on its way would drop only readers who don't block.
		foreach ( [ 'leftAfterBait', 'pagehideAfterBait' ] as $scenario ) {
			$run = $this->harness()[ $scenario ];
			$this->assertSame( [ 1, 1 ], $run['sentAfterSteps'], $scenario . ': sent on leaving, once.' );
			$this->assertSame( 1500, $run['sent'][0]['at'], $scenario );
			$this->assertSame( AdBlock::GA_CHECKED, $run['sent'][0]['body']['ab'] ?? null, $scenario . ': checked; the request still on its way is not blocked.' );
		}

		$run = $this->harness()['leftAfterBaitBlocker'];
		$this->assertSame( 1100, $run['sent'][0]['at'] );
		$this->assertArrayNotHasKey( 'ab', $run['sent'][0]['body'], 'A blocker who leaves before the bait is read drops out too, like anyone.' );
	}

	public function testGoogleTagStillOnItsWayCountsAsCheckedAndNotBlocked(): void {
		$beacon = $this->beacon( 'gtagPending' );
		$this->assertSame( AdBlock::WAIT_MS, $beacon['at'], 'It holds the beacon to the deadline.' );
		$this->assertSame( AdBlock::GA_CHECKED, $beacon['body']['ab'], 'Slow readers who don\'t block stay in the "Block Google\'s tag" figure.' );

		$beacon = $this->beacon( 'gtagPendingLeft' );
		$this->assertSame( 1500, $beacon['at'] );
		$this->assertSame( AdBlock::GA_CHECKED, $beacon['body']['ab'] );
	}

	public function testWithGoogleTagWaitingForConsentTheChecksMakeNoRequestToGoogle(): void {
		$waits                           = [ 'enabled' => true, 'until_granted' => true, 'analytics_default' => 'denied' ];
		$this->stored[ Options::OPTION ] = [ 'counter' => [ 'enabled' => true, 'adblock' => true ], 'consent' => $waits ];
		$options                         = new Options();
		$this->assertTrue( AdBlock::waitsForConsent( $options ) );
		$this->assertSame( [ 'probe' => '', 'probe2' => '', 'cookie' => '', 'bait' => AdBlock::DECOY_CLASSES ], AdBlock::config( $options ), 'Nothing may reach Google before the visitor accepts.' );

		foreach ( [ [ 'until_granted' => false ], [ 'enabled' => false ], [ 'analytics_default' => 'granted' ] ] as $change ) {
			$this->stored[ Options::OPTION ] = [ 'counter' => [ 'enabled' => true, 'adblock' => true ], 'consent' => array_merge( $waits, $change ) ];
			$open                            = new Options();
			$this->assertFalse( AdBlock::waitsForConsent( $open ), (string) wp_json_encode( $change ) );
			$this->assertSame( [ AdBlock::AD_PROBE, AdBlock::AD_PROBE_2 ], [ AdBlock::config( $open )['probe'], AdBlock::config( $open )['probe2'] ], (string) wp_json_encode( $change ) );
		}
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
				return preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ? $m[1] : 'wp_pa_adblock'; // Every table exists.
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
			[ 'day' => '2026-11-06', 'device' => AdBlock::PHONE, 'flags' => AdBlock::UNCHECKED, 'samples' => 12 ], // Not checked: in no share.
		];
		$sum = AdBlockReport::summarize( $rows, $days );

		$this->assertSame( [ 'n' => 107, 'blocking' => 30, 'decoy' => 25, 'request' => 25, 'both' => 20, 'decoy_only' => 5, 'request_only' => 5, 'brave' => 15, 'ga_checked' => 80, 'ga_blocked' => 20, 'ga_ads_only' => 0, 'ga_tag_only' => 0, 'ga_stand_in' => 0, 'unchecked' =>12 ], $sum['all'] );
		$this->assertSame( [ 12, 12, 0 ], [ $sum['devices'][ AdBlock::PHONE ]['unchecked'], $sum['days']['2026-11-06']['unchecked'], $sum['days']['2026-11-05']['unchecked'] ] );
		$this->assertSame( [ 0, 0, 0, 0 ], [ $sum['cookie']['with']['unchecked'], $sum['cookie']['without']['unchecked'], $sum['browsers']['brave']['unchecked'], $sum['browsers']['other']['unchecked'] ], 'Whose cookie or browser isn\'t known.' );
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

		$this->assertSame( [ 'n' => 0, 'blocking' => 0, 'decoy' => 0, 'request' => 0, 'both' => 0, 'decoy_only' => 0, 'request_only' => 0, 'brave' => 0, 'ga_checked' => 0, 'ga_blocked' => 0, 'ga_ads_only' => 0, 'ga_tag_only' => 0, 'ga_stand_in' => 0, 'unchecked' =>0 ], AdBlockReport::summarize( [], $days )['days']['2026-11-06'] );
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
		Functions\when( 'wp_nonce_url' )->alias( static fn( $url, $action ) => $url . '&_wpnonce=' . $action );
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
		$this->assertStringContainsString( '100 of 100 sampled views checked (100.0%; the site view counter samples 1 in 100 views)', $html );
		$this->assertStringContainsString( 'admin-post.php?action=precision_analytics_adblock_csv&amp;from=' . gmdate( 'Y-m-d', time() - 29 * 86400 ) . '&amp;to=' . gmdate( 'Y-m-d' ) . '&amp;_wpnonce=precision_analytics_adblock_csv', $html, 'The CSV, for the same days.' );
		$this->assertSame( 5, substr_count( $html, '<svg class="pa-bars"' ), 'Four signals and the samples.' );
		$this->assertSame( 1, substr_count( $html, '<figure class="pa-trend">' ) );
		$this->assertLessThan( strpos( $html, '</strong> block ads' ), strpos( $html, '<figure class="pa-trend">' ), 'The chart leads, under the line of dates.' );
		$this->assertGreaterThan( strpos( $html, 'sampled views checked' ), strpos( $html, '<figure class="pa-trend">' ) );
		$this->assertStringContainsString( 'At 10.0% here, GA4 saw about 90 of every 100 post views: the real number is about 1.11 times GA4&#039;s.', $html );
		$this->assertStringContainsString( 'Reading these figures', $html );
		$gap = strpos( $html, '<h3>GA4 against the site\'s own count</h3>' );
		$this->assertNotFalse( $gap, 'The comparison with GA4 has its own section.' );
		$this->assertGreaterThan( strpos( $html, '</strong> block Google\'s tag' ), $gap, 'After the headline…' );
		$this->assertLessThan( strpos( $html, '<h3>By device</h3>' ), $gap, '…and before the details.' );
		$this->assertStringContainsString( 'Connect reporting (Settings → Reporting) to compare', $html, 'Reporting isn\'t connected here.' );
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
		$this->assertMatchesRegularExpression( '#<th scope="row">Brave</th><td class="num">20</td><td class="num" title="Likely [^"]+"><strong>20\.0%</strong></td><td class="num pa-hide-sm">0\.0%</td><td class="num pa-hide-sm">20\.0%</td><td class="num">20\.0%</td></tr>#', $html, 'Brave: 4 of 20 block, all by the request; no Brave column in this table; those 4 get Brave\'s stand-in for Google\'s tag.' );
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

	public function testViewsNotCheckedAreInNoShareAndTheReportSaysHowMany(): void {
		$today = gmdate( 'Y-m-d' );
		$rows  = [
			[ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::GA_CHECKED, 'samples' => '90' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::DECOY | AdBlock::GA_CHECKED ), 'samples' => '10' ],
			[ 'day' => $today, 'device' => '1', 'flags' => (string) AdBlock::UNCHECKED, 'samples' => '25' ],
		];
		$html = $this->render( [ 'enabled' => true, 'rate' => 100, 'adblock' => true ], $rows );
		$this->assertStringContainsString( '100 of 125 sampled views checked (80.0%;', $html );
		$this->assertStringContainsString( '<strong>10.0%</strong> block ads', $html, 'Of the views checked, not of every view.' );

		$html = $this->render( [ 'enabled' => true, 'adblock' => true ], [ [ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::UNCHECKED, 'samples' => '7' ] ] );
		$this->assertStringContainsString( 'No sampled views checked in this range yet.', $html );
		$this->assertStringContainsString( '7 sampled views were counted without the checks.', $html );
	}

	public function testTheHeadlineSplitsExtensionsFromRequestsRefusedOnly(): void {
		$today = gmdate( 'Y-m-d' );
		$rows  = [
			[ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::GA_CHECKED, 'samples' => '60' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::DECOY | AdBlock::REQUEST | AdBlock::GA_CHECKED ), 'samples' => '20' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::DECOY | AdBlock::GA_CHECKED ), 'samples' => '5' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::BRAVE | AdBlock::REQUEST2 | AdBlock::GA_CHECKED ), 'samples' => '15' ],
		];
		$html = $this->render( [ 'enabled' => true, 'rate' => 100, 'adblock' => true ], $rows );
		$this->assertMatchesRegularExpression( '#<strong>40\.0%</strong> block ads <span class="description">\(likely [^)]+\)</span>#', $html );
		$this->assertMatchesRegularExpression( '#<strong>25\.0%</strong> hide the bait: an ad-blocking extension <span class="description">\(likely [^)]+\)</span>#', $html );
		$this->assertMatchesRegularExpression( '#<strong>15\.0%</strong> only refuse ad requests: private windows, strict protection, DNS blockers, Brave <span class="description">\(likely [^)]+\)</span>#', $html, 'The two add up to the first.' );
		$this->assertStringContainsString( 'use “hide the bait” for the same dates', $html );
	}

	public function testACustomRangeIsAnyDatesKeptEndingTodayAtTheLatest(): void {
		$today = '2026-11-17';
		$this->assertSame( [ 'preset' => '30', 'from' => '2026-10-19', 'to' => $today ], AdBlockReport::range( [], $today ) );
		$this->assertSame( [ 'preset' => '7', 'from' => '2026-11-11', 'to' => $today ], AdBlockReport::range( [ 'range' => '7', 'from' => '2020-01-01' ], $today ), 'A preset ignores the dates.' );
		$this->assertSame( [ 'preset' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31' ], AdBlockReport::range( [ 'range' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31' ], $today ), 'A vendor\'s month.' );
		$this->assertSame( [ 'preset' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31' ], AdBlockReport::range( [ 'range' => 'custom', 'from' => '2026-10-31', 'to' => '2026-10-01' ], $today ), 'Backwards: swapped.' );
		$this->assertSame( [ 'preset' => 'custom', 'from' => '2026-11-01', 'to' => $today ], AdBlockReport::range( [ 'range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-12-31' ], $today ), 'Ends today at the latest.' );
		$this->assertSame( '2025-10-14', AdBlockReport::range( [ 'range' => 'custom', 'from' => '2001-01-01', 'to' => $today ], $today )['from'], 'From the oldest day kept (400).' );
		$this->assertSame( [ 'preset' => 'custom', 'from' => '2026-10-19', 'to' => $today ], AdBlockReport::range( [ 'range' => 'custom', 'from' => '2026-02-30', 'to' => 'x' ], $today ), 'Not dates: the last 30 days.' );
		$this->assertSame( [ 'preset' => 'custom', 'from' => $today, 'to' => $today ], AdBlockReport::range( [ 'range' => 'custom', 'from' => '2027-01-01', 'to' => '2027-02-01' ], $today ), 'All still to come: today.' );
		$this->assertSame( [ '2026-10-30', '2026-10-31', '2026-11-01' ], AdBlockReport::between( '2026-10-30', '2026-11-01' ) );
	}

	public function testTheCustomRangeIsAskedOfTheTableAndShown(): void {
		$_GET  = [ 'range' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31' ];
		$html  = $this->render( [ 'enabled' => true, 'adblock' => true ], [ [ 'day' => '2026-10-15', 'device' => '0', 'flags' => '1', 'samples' => '40' ] ] );
		$this->assertStringContainsString( "WHERE day BETWEEN '2026-10-01' AND '2026-10-31'", $GLOBALS['wpdb']->queries[0] );
		$this->assertStringContainsString( '<input type="date" name="from" value="2026-10-01" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="range" value="custom" />', $html );
		$this->assertStringNotContainsString( 'is-active', $html, 'No preset is the range.' );
		$this->assertSame( 31 * 6, substr_count( $html, '<rect ' ), 'A bar a day in each of the five charts below, and a hover column a day in the chart at the top.' );
		$_GET = [];
	}

	public function testTheCsvHasADayARowCountsThenSharesAndTheTotal(): void {
		$days = [ '2026-11-05', '2026-11-06' ];
		$rows = [
			[ 'day' => '2026-11-05', 'device' => 0, 'flags' => AdBlock::GA_CHECKED, 'samples' => 30 ],
			[ 'day' => '2026-11-05', 'device' => 0, 'flags' => AdBlock::DECOY | AdBlock::REQUEST | AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, 'samples' => 10 ],
			[ 'day' => '2026-11-05', 'device' => 1, 'flags' => AdBlock::UNCHECKED, 'samples' => 5 ],
			[ 'day' => '2026-11-05', 'device' => 1, 'flags' => AdBlock::REQUEST2 | AdBlock::BRAVE, 'samples' => 10 ],
		];
		$csv = AdBlockReport::csvRows( AdBlockReport::summarize( $rows, $days ) );
		$this->assertSame( [ 'date', 'views_sampled', 'views_checked', 'views_not_checked', 'block_ads', 'bait_hidden', 'request_refused_only', 'brave', 'google_tag_checked', 'google_tag_blocked', 'block_ads_percent', 'bait_hidden_percent', 'request_refused_only_percent', 'google_tag_blocked_percent', 'ads_blocked_google_tag_loaded', 'google_tag_blocked_ads_not', 'ads_blocked_percent_of_google_tag_loaded', 'google_tag_blocked_percent_of_ads_not', 'google_tag_blocked_brave_stand_in' ], $csv[0] );
		$this->assertSame( [ '2026-11-05', 55, 50, 5, 20, 10, 10, 10, 40, 10, '40', '20', '20', '25', 0, 0, '0', '0', 0 ], $csv[1] );
		$this->assertSame( [ '2026-11-06', 0, 0, 0, 0, 0, 0, 0, 0, 0, '', '', '', '', 0, 0, '', '', 0 ], $csv[2], 'A day with nothing: empty shares, not 0%.' );
		$this->assertSame( 'total', $csv[3][0] );
		$this->assertCount( 4, $csv );
	}

	public function testABaitThatStoppedBeingHiddenIsFlagged(): void {
		$tally = static fn( int $request, int $both ): array => [ 'request' => $request, 'both' => $both ];
		$this->assertNull( AdBlockReport::baitFading( $tally( 200, 160 ), $tally( 900, 720 ) ), 'Steady: 80% then, 80% now.' );
		$this->assertSame( [ 40.0, 80.0 ], AdBlockReport::baitFading( $tally( 200, 80 ), $tally( 900, 720 ) ), 'Halved.' );
		$this->assertNull( AdBlockReport::baitFading( $tally( 200, 110 ), $tally( 900, 720 ) ), 'Down by less than a third (55% against 80%).' );
		$this->assertNull( AdBlockReport::baitFading( $tally( 99, 0 ), $tally( 900, 720 ) ), 'Too few recent views to tell.' );
		$this->assertNull( AdBlockReport::baitFading( $tally( 200, 0 ), $tally( 99, 90 ) ), 'Too few earlier ones.' );

		// In the report: the last 7 days against the 30 before, other browsers than Brave only.
		$recent  = gmdate( 'Y-m-d', time() - 2 * 86400 );
		$earlier = gmdate( 'Y-m-d', time() - 20 * 86400 );
		$rows    = [
			[ 'day' => $earlier, 'device' => '0', 'flags' => (string) ( AdBlock::DECOY | AdBlock::REQUEST ), 'samples' => '400' ],
			[ 'day' => $earlier, 'device' => '0', 'flags' => (string) AdBlock::REQUEST, 'samples' => '100' ],
			[ 'day' => $recent, 'device' => '0', 'flags' => (string) ( AdBlock::DECOY | AdBlock::REQUEST ), 'samples' => '30' ],
			[ 'day' => $recent, 'device' => '0', 'flags' => (string) AdBlock::REQUEST, 'samples' => '120' ],
			[ 'day' => $recent, 'device' => '0', 'flags' => (string) ( AdBlock::BRAVE | AdBlock::REQUEST2 ), 'samples' => '500' ], // Brave never hides the bait: left out.
			[ 'day' => $recent, 'device' => '0', 'flags' => '0', 'samples' => '900' ],
		];
		$html = $this->render( [ 'enabled' => true, 'adblock' => true ], $rows );
		$this->assertStringContainsString( 'The bait may have stopped working: of the readers whose browser refused an ad request (Brave aside), 20.0% also hid the bait in the last 7 days, against 80.0% in the 30 days before.', $html );
		$this->assertStringContainsString( 'precision_analytics/adblock_bait_classes', $html );

		$rows[2]['samples'] = '90'; // 90 of 120 now: 75% against 80%, steady.
		$rows[3]['samples'] = '30';
		$this->assertStringNotContainsString( 'The bait may have stopped working', $this->render( [ 'enabled' => true, 'adblock' => true ], $rows ) );
	}

	/** The four kinds of checked view on pages with Google's tag, plus ones the 2 × 2 leaves out. */
	private static function gaRows( string $day ): array {
		$row = static fn( int $flags, int $n ): array => [ 'day' => $day, 'device' => '0', 'flags' => (string) $flags, 'samples' => (string) $n ];
		return [
			$row( AdBlock::GA_CHECKED, 50 ),                                                          // Neither: counted, ads not blocked.
			$row( AdBlock::BRAVE | AdBlock::GA_CHECKED, 7 ),                                          // Brave alone isn't blocking ads.
			$row( AdBlock::DECOY | AdBlock::REQUEST | AdBlock::GA_CHECKED, 20 ),                      // Ads only: GA4 counts a view with ads blocked.
			$row( AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, 5 ),                                     // The tag only: GA4 misses a view with ads.
			$row( AdBlock::DECOY | AdBlock::REQUEST2 | AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, 25 ), // Both.
			$row( AdBlock::DECOY, 10 ),                                                               // A page without Google's tag: left out.
			$row( 0, 4 ),                                                                             // Ditto.
			$row( AdBlock::UNCHECKED, 9 ),                                                            // Not checked: in nothing.
		];
	}

	public function testSummarizeSplitsGoogleTagViewsByWhetherAdsWereBlocked(): void {
		$sum = AdBlockReport::summarize( self::gaRows( '2026-11-05' ), [ '2026-11-05' ] );
		$all = $sum['all'];
		$this->assertSame( [ 107, 30, 20, 5 ], [ $all['ga_checked'], $all['ga_blocked'], $all['ga_ads_only'], $all['ga_tag_only'] ] );
		$this->assertSame( 62, AdBlockReport::adsOpen( $all ), 'Ads not blocked: 50 + 7 with the tag, 5 without.' );
		$this->assertSame( [ 20, 5 ], [ $sum['days']['2026-11-05']['ga_ads_only'], $sum['days']['2026-11-05']['ga_tag_only'] ], 'By day too.' );
		$this->assertSame( [ 20, 5 ], [ $sum['devices'][ AdBlock::DESKTOP ]['ga_ads_only'], $sum['devices'][ AdBlock::DESKTOP ]['ga_tag_only'] ] );
		$csv = AdBlockReport::csvRows( $sum );
		$this->assertSame( [ 20, 5, '25.97', '8.06', 0 ], array_slice( $csv[1], 14 ), 'In the CSV: 20 of the 77 the tag loaded for, 5 of the 62 with ads not blocked; no Brave stand-in (Brave alone isn\'t blocking ads).' );
	}

	public function testBraveWithAdsBlockedGetsAStandInForGoogleTag(): void {
		$day  = '2026-11-05';
		$row  = static fn( int $flags, int $n, int $device = AdBlock::DESKTOP ): array => [ 'day' => $day, 'device' => (string) $device, 'flags' => (string) $flags, 'samples' => (string) $n ];
		$rows = [
			$row( AdBlock::GA_CHECKED, 40 ),                                                                // Neither.
			$row( AdBlock::DECOY | AdBlock::REQUEST | AdBlock::GA_CHECKED, 10 ),                            // Another browser: GA4 can count it.
			$row( AdBlock::BRAVE | AdBlock::REQUEST2 | AdBlock::GA_CHECKED, 12, AdBlock::PHONE ),           // Standard Shields: the stand-in.
			$row( AdBlock::BRAVE | AdBlock::DECOY | AdBlock::GA_CHECKED, 3 ),                               // Shields with more lists: the stand-in too.
			$row( AdBlock::BRAVE | AdBlock::REQUEST2 | AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, 5 ),      // Aggressive: refused outright, counted once.
			$row( AdBlock::BRAVE | AdBlock::GA_CHECKED, 6 ),                                                // Shields down: the real tag.
			$row( AdBlock::BRAVE | AdBlock::REQUEST2, 4 ),                                                  // No Google's tag on the page.
			$row( AdBlock::GA_CHECKED | AdBlock::GA_BLOCKED, 2 ),                                           // The tag only.
		];
		$sum = AdBlockReport::summarize( $rows, [ $day ] );
		$all = $sum['all'];
		$this->assertSame( [ 78, 22, 10, 2, 15 ], [ $all['ga_checked'], $all['ga_blocked'], $all['ga_ads_only'], $all['ga_tag_only'], $all['ga_stand_in'] ], 'Blocked: 12 + 3 stand-ins, 5 refused, 2 others.' );
		$this->assertSame( 48, AdBlockReport::adsOpen( $all ), 'Ads not blocked: 40 + 6 + 2.' );
		$this->assertSame( [ 30, 26, 0, 0, 15 ], [ $sum['browsers']['brave']['n'], $sum['browsers']['brave']['ga_checked'], $sum['browsers']['brave']['ga_ads_only'], $sum['browsers']['brave']['ga_tag_only'], $sum['browsers']['brave']['ga_stand_in'] ] );
		$this->assertSame( 20, $sum['browsers']['brave']['ga_blocked'] );
		$this->assertSame( [ 2, 10, 0 ], [ $sum['browsers']['other']['ga_blocked'], $sum['browsers']['other']['ga_ads_only'], $sum['browsers']['other']['ga_stand_in'] ], 'Other browsers keep what the check saw.' );
		$this->assertSame( [ 12, 12 ], [ $sum['devices'][ AdBlock::PHONE ]['ga_stand_in'], $sum['devices'][ AdBlock::PHONE ]['ga_blocked'] ] );
		$this->assertSame( 15, $sum['days'][ $day ]['ga_stand_in'] );
		$csv = AdBlockReport::csvRows( $sum );
		$this->assertSame( [ 22, '28.21', 10, 2, '17.86', '4.17', 15 ], [ $csv[1][9], $csv[1][13], $csv[1][14], $csv[1][15], $csv[1][16], $csv[1][17], $csv[1][18] ], '22 of 78; 10 of the 56 the tag ran for; 2 of 48.' );

		$this->stubRender();
		$this->assertSame( '<p class="description">That includes Brave with Shields up: 68.2% of the views blocking Google&#039;s tag (15 views). Brave answers Google&#039;s tag with a stand-in that loads but never runs, so GA4 never gets those views, though the tag seems to load.</p>', AdBlockReport::standInNote( $all ) );
		$this->assertStringContainsString( '(1 view)', AdBlockReport::standInNote( [ 'ga_stand_in' => 1, 'ga_blocked' => 4 ] + $all ) );
		$this->assertSame( '', AdBlockReport::standInNote( [ 'ga_stand_in' => 0 ] + $all ), 'None: no note.' );
		$this->assertStringContainsString( 'At 28.2% here, GA4 saw about 72 of every 100 post views', AdBlockReport::gaShortfall( $all ), 'GA4\'s shortfall counts the stand-ins.' );
	}

	public function testTheReportShowsTheStandInNoteUnderTheTopFigures(): void {
		$today = gmdate( 'Y-m-d' );
		$rows  = [
			[ 'day' => $today, 'device' => '0', 'flags' => (string) AdBlock::GA_CHECKED, 'samples' => '30' ],
			[ 'day' => $today, 'device' => '0', 'flags' => (string) ( AdBlock::BRAVE | AdBlock::REQUEST2 | AdBlock::GA_CHECKED ), 'samples' => '10' ],
		];
		$html = $this->render( [ 'enabled' => true, 'rate' => 100, 'adblock' => true ], $rows );
		$this->assertMatchesRegularExpression( '#<strong>25\.0%</strong> block Google\'s tag <span class="description">\(views GA4 never sees\)</span></p>#', $html, '10 of 40.' );
		$note = strpos( $html, 'That includes Brave with Shields up: 100.0% of the views blocking Google&#039;s tag (10 views).' );
		$this->assertNotFalse( $note );
		$this->assertGreaterThan( strpos( $html, 'use Brave</p>' ), $note, 'Under the top figures…' );
		$this->assertLessThan( strpos( $html, '<h3>' ), $note, '…before the first section.' );
		$this->assertStringContainsString( '<strong>0.0%</strong> of the views GA4 can count had ads blocked', $html, 'The stand-ins aren\'t views GA4 can count.' );
		$this->assertStringNotContainsString( 'That includes Brave', $this->render( [ 'enabled' => true, 'rate' => 100, 'adblock' => true ], [ $rows[0] ] ), 'No stand-in: no note.' );
	}

	public function testWhatGa4CountsSetsTheTagAgainstAdBlocking(): void {
		$html = $this->render( [ 'enabled' => true, 'rate' => 100, 'adblock' => true ], self::gaRows( gmdate( 'Y-m-d' ) ) );
		$at   = strpos( $html, '<h3>What GA4 counts</h3>' );
		$this->assertNotFalse( $at );
		$this->assertGreaterThan( strpos( $html, '<h3>GA4 against the site\'s own count</h3>' ), $at, 'After the comparison with GA4…' );
		$this->assertLessThan( strpos( $html, '<h3>By device</h3>' ), $at, '…before the details.' );
		$this->assertMatchesRegularExpression( '#<strong>26\.0%</strong> of the views GA4 can count had ads blocked <span class="description">\(likely 17\.5–36\.7%\)</span>#', $html, '20 of 77.' );
		$this->assertMatchesRegularExpression( '#<strong>8\.1%</strong> of the views with ads not blocked had Google\'s tag blocked: GA4 can\'t count them <span class="description">\(likely [0-9.]+–[0-9.]+%\)</span>#', $html, '5 of 62.' );
		$this->assertStringContainsString( '<strong>124</strong> views GA4 can count for every 100 with ads not blocked', $html, '77 for 62.' );
		$this->assertStringContainsString( '<tr><th scope="row">Google\'s tag loads: GA4 can count</th><td class="num" title="57 views">53.3%</td><td class="num" title="20 views">18.7%</td></tr>', $html );
		$this->assertStringContainsString( '<tr><th scope="row">Google\'s tag blocked: GA4 can\'t</th><td class="num" title="5 views">4.7%</td><td class="num" title="25 views">23.4%</td></tr>', $html );
		$this->assertStringContainsString( 'no split by post or author', $html );
		$section = substr( $html, $at, strpos( $html, '<h3>By device</h3>' ) - $at );
		$this->assertStringNotContainsString( 'pa-few', $section, '107 views is enough.' );
	}

	public function testWhatGa4CountsWithoutGoogleTagWithFewViewsOrAShareWithNothingToDivide(): void {
		$this->stubRender();
		$t = static fn( int $checked, int $blocked, int $ads_only, int $tag_only ): array => [ 'ga_checked' => $checked, 'ga_blocked' => $blocked, 'ga_ads_only' => $ads_only, 'ga_tag_only' => $tag_only ];

		$none = AdBlockReport::gaCounts( $t( 0, 0, 0, 0 ) );
		$this->assertStringContainsString( 'No checked view in this range was on a page with Google\'s tag', $none );
		$this->assertStringNotContainsString( '<table', $none );

		$few = AdBlockReport::gaCounts( $t( 29, 0, 3, 0 ) );
		$this->assertStringContainsString( '<p class="pa-few">Too few views to go on yet', $few );
		$this->assertStringContainsString( '<strong>10.3%</strong> of the views GA4 can count', $few );
		$this->assertStringNotContainsString( 'pa-few', AdBlockReport::gaCounts( $t( 30, 0, 3, 0 ) ), 'From 30 on, no note.' );

		$all_blocked = AdBlockReport::gaCounts( $t( 40, 10, 30, 0 ) ); // Every view blocks ads: none with ads not blocked.
		$this->assertStringContainsString( '<strong>—</strong> of the views with ads not blocked', $all_blocked );
		$this->assertStringContainsString( '<strong>—</strong> views GA4 can count for every 100', $all_blocked );
		$this->assertStringContainsString( 'GA4 can\'t count them</p>', $all_blocked, 'No likely range for nothing.' );

		$tag_blocked = AdBlockReport::gaCounts( $t( 40, 40, 0, 15 ) ); // Google's tag blocked on every view.
		$this->assertStringContainsString( '<strong>—</strong> of the views GA4 can count had ads blocked</p>', $tag_blocked );
		$this->assertStringContainsString( '<strong>100.0%</strong> of the views with ads not blocked', $tag_blocked );
		$this->assertStringContainsString( '<strong>0</strong> views GA4 can count for every 100', $tag_blocked );
	}

	/** @return array<string,int> A day's tally: $n views checked, $bait hiding the bait, $only only refusing ad requests. */
	private static function tally( int $n, int $bait, int $only, int $ga_checked, int $ga_blocked ): array {
		return [ 'n' => $n, 'blocking' => $bait + $only, 'decoy' => $bait, 'request' => $only, 'both' => 0, 'decoy_only' => $bait, 'request_only' => $only, 'brave' => 0, 'ga_checked' => $ga_checked, 'ga_blocked' => $ga_blocked, 'ga_ads_only' => 0, 'ga_tag_only' => 0, 'ga_stand_in' => 0, 'unchecked' =>0 ];
	}

	public function testTheChartsScaleIsTheFirstRoundStepAboveTheHighestShare(): void {
		$this->assertSame( [ 40, 10 ], AdBlockReport::scale( 32.3 ) );
		$this->assertSame( [ 10, 10 ], AdBlockReport::scale( 0.0 ), 'Nothing blocked: still a 10% axis.' );
		$this->assertSame( [ 10, 10 ], AdBlockReport::scale( 9.9 ) );
		$this->assertSame( [ 50, 10 ], AdBlockReport::scale( 40.0 ), 'Above, not at: no line along the top.' );
		$this->assertSame( [ 60, 10 ], AdBlockReport::scale( 50.0 ) );
		$this->assertSame( [ 60, 20 ], AdBlockReport::scale( 50.1 ), 'Above 50%, steps of 20.' );
		$this->assertSame( [ 100, 20 ], AdBlockReport::scale( 99.5 ) );
		$this->assertSame( [ 100, 20 ], AdBlockReport::scale( 100.0 ), 'Never above 100%.' );
	}

	public function testEndLabelsMoveApartAndStayInTheChart(): void {
		$this->assertSame( [ 'c' => 40.0, 'a' => 110.0, 'b' => 128.0 ], AdBlockReport::spread( [ 'a' => 110.0, 'b' => 112.0, 'c' => 40.0 ], 18, 200 ), 'The lower of two close labels moves down; one far off stays.' );
		$this->assertSame( [ 'a' => 164.0, 'b' => 182.0, 'c' => 200.0 ], AdBlockReport::spread( [ 'a' => 195.0, 'b' => 199.0, 'c' => 200.0 ], 18, 200 ), 'At the bottom they move up instead.' );
		$this->assertSame( [ 'b' => 0.0, 'a' => 18.0 ], AdBlockReport::spread( [ 'b' => 0.0, 'a' => 0.0 ], 18, 200 ), 'Two at the very top.' );
		$this->assertSame( [ 'x' => 50.0 ], AdBlockReport::spread( [ 'x' => 50.0 ], 18, 200 ) );
	}

	public function testTheChartDrawsALineAShareWithAGapForADayWithFewViews(): void {
		$this->stubRender();
		$days = [
			'2026-11-01' => self::tally( 100, 20, 10, 100, 15 ), // 30% 20% 10% 15%
			'2026-11-02' => self::tally( 10, 5, 5, 10, 5 ),      // Too few.
			'2026-11-03' => self::tally( 50, 10, 5, 50, 10 ),    // 30% 20% 10% 20%
			'2026-11-04' => self::tally( 40, 4, 4, 40, 8 ),      // 20% 10% 10% 20%
			'2026-11-05' => self::tally( 60, 12, 6, 60, 6 ),     // 30% 20% 10% 10%, today.
		];
		$html = AdBlockReport::trend( $days, '2026-11-05' );

		// Up to 30%: a 0–40% axis, 200 px high (40% at 0, 0% at 200); five days 250 apart in a 1000-wide plot.
		$this->assertSame( 5, substr_count( $html, 'class="pa-trend__grid' ) );
		$this->assertStringContainsString( '<path class="pa-trend__grid pa-trend__base" d="M0 200H1000"', $html );
		$this->assertStringContainsString( '<span style="top:-8px">40%</span>', $html );
		$this->assertStringContainsString( '<span style="top:192px">0%</span>', $html );
		$this->assertStringContainsString( '<path class="pa-trend__line pa-trend__s1" d="M0 50M500 50L750 100L1000 50" vector-effect="non-scaling-stroke"/>', $html, 'Block ads, with a gap on the day of 10 views.' );
		$this->assertStringContainsString( '<path class="pa-trend__line pa-trend__s4" d="M0 125M500 100L750 100L1000 150"', $html, 'Google\'s tag.' );
		$this->assertStringContainsString( '<path class="pa-trend__dot pa-trend__s1" d="M0 50h0M1000 50h0"', $html, 'A dot for the lone first day and for the end.' );
		$this->assertStringContainsString( '<path class="pa-trend__ring" d="M0 50h0M1000 50h0"', $html );
		$this->assertSame( 4, substr_count( $html, '<li class="pa-trend__s' ) );

		// A hover column a day, with every share.
		$this->assertSame( 5, substr_count( $html, '<g class="pa-trend__day">' ) );
		$this->assertStringContainsString( '<rect x="0" y="0" width="125" height="200"/>', $html );
		$this->assertStringContainsString( '<rect x="375" y="0" width="250" height="200"/><path class="pa-trend__cross" d="M500 0V200"', $html );
		$this->assertStringContainsString( '<title>November 2, 2026' . "\n" . 'Block ads: 100.0%' . "\n" . 'Hide the bait: 50.0%' . "\n" . 'Only refuse ad requests: 50.0%' . "\n" . 'Block Google&#039;s tag: 50.0%' . "\n" . '10 views checked: too few to chart</title>', $html );
		$this->assertStringContainsString( '<title>November 5, 2026 (so far)' . "\n" . 'Block ads: 30.0%', $html );

		// End labels: the two at 10% are moved apart, each with a leader to its line.
		$this->assertStringContainsString( '<span class="pa-trend__s1" style="top:42px"><strong>30.0%</strong> Block ads</span>', $html );
		$this->assertStringContainsString( '<span class="pa-trend__s3" style="top:142px"><strong>10.0%</strong> Only refuse ad requests</span>', $html );
		$this->assertStringContainsString( '<span class="pa-trend__s4" style="top:160px"><strong>10.0%</strong> Block Google&#039;s tag</span>', $html );
		$this->assertStringContainsString( '<path class="pa-trend__s4" d="M0 150H4L12 168H16"/>', $html );

		$this->assertStringContainsString( '<span class="pa-trend__x0">Nov 1</span><span class="pa-trend__xm" style="left:50%">Nov 3</span><span class="pa-trend__x1">Nov 5</span>', $html );
		$this->assertStringContainsString( 'A gap is a day with fewer than 30 views checked: too few to go on.', $html );
		$this->assertStringNotContainsString( 'Today joins', $html, 'Today has 60.' );
		$this->assertStringContainsString( '<tr><th scope="row">November 2, 2026</th><td class="num">10</td><td class="num">100.0%</td><td class="num">50.0%</td><td class="num">50.0%</td><td class="num">50.0%</td></tr>', $html, 'The table has every day, too few or not.' );
		$this->assertSame( 5, substr_count( $html, '<tr><th scope="row">' ) );
	}

	public function testTheChartNeedsTwoDaysAndADayWithEnoughViewsAndWaitsForToday(): void {
		$this->stubRender();
		$this->assertSame( '', AdBlockReport::trend( [ '2026-11-05' => self::tally( 100, 20, 10, 100, 15 ) ], '2026-11-05' ), 'One day: the figures say it all.' );
		$thin = AdBlockReport::trend( [ '2026-11-04' => self::tally( 29, 1, 1, 29, 1 ), '2026-11-05' => self::tally( 0, 0, 0, 0, 0 ) ], '2026-11-06' );
		$this->assertStringContainsString( 'needs a day with 30 views checked or more', $thin );
		$this->assertStringNotContainsString( '<svg', $thin );

		$days = [ '2026-11-03' => self::tally( 100, 20, 10, 100, 15 ), '2026-11-04' => self::tally( 100, 20, 10, 100, 15 ), '2026-11-05' => self::tally( 29, 6, 0, 29, 0 ) ];
		$html = AdBlockReport::trend( $days, '2026-11-05' );
		$this->assertSame( 2, substr_count( $html, '<g class="pa-trend__day">' ), 'Today, with 29 views, waits.' );
		$this->assertStringContainsString( 'Today joins the chart once it has 30 views checked.', $html );
		$this->assertStringNotContainsString( 'A gap is', $html, 'Not a gap: the chart ends at yesterday.' );
		$this->assertStringContainsString( '<span class="pa-trend__x1">Nov 4</span>', $html );
		$this->assertStringContainsString( 'November 5, 2026 (so far)</th><td class="num">29</td>', $html, 'The table still has today.' );
		$this->assertStringContainsString( 'The shares day by day, November 3, 2026 – November 5, 2026.', $html );

		$html = AdBlockReport::trend( $days, '2026-11-06' );
		$this->assertSame( 3, substr_count( $html, '<g class="pa-trend__day">' ), 'The same day, over: a gap, not left out.' );
		$this->assertStringContainsString( 'A gap is a day with fewer than 30 views checked', $html );
		$this->assertStringNotContainsString( 'Today joins', $html );

		$days['2026-11-05'] = self::tally( 30, 6, 0, 30, 0 );
		$html               = AdBlockReport::trend( $days, '2026-11-05' );
		$this->assertSame( 3, substr_count( $html, '<g class="pa-trend__day">' ), 'From 30 views, today is on…' );
		$this->assertStringContainsString( '<path class="pa-trend__line pa-trend__s1" d="M0 50L500 50L1000 100"', $html, '…and in the lines…' );
		$this->assertStringContainsString( "\n" . '30 views checked</title>', $html, '…and its tooltip doesn\'t call it too few.' );
	}

	public function testALineWithoutDataIsLeftOutAndTheOthersKeepTheirColours(): void {
		$this->stubRender();
		$days = [ '2026-11-04' => self::tally( 100, 20, 10, 0, 0 ), '2026-11-05' => self::tally( 100, 20, 10, 0, 0 ) ];
		$html = AdBlockReport::trend( $days, '2026-11-06' );
		$this->assertSame( 3, substr_count( $html, '<path class="pa-trend__line ' ) );
		$this->assertStringNotContainsString( 'pa-trend__s4', $html, 'No page had Google\'s tag: no line, no legend entry.' );
		$this->assertStringContainsString( '<li class="pa-trend__s3"><span class="pa-trend__key"></span>Only refuse ad requests</li>', $html );
		$this->assertStringContainsString( '<th scope="col" class="num">Block Google&#039;s tag</th>', $html, 'The table keeps the column.' );
		$this->assertStringContainsString( 'Block Google&#039;s tag: —', $html, 'And the tooltip says there is nothing…' );
		$this->assertStringContainsString( '<td class="num">10.0%</td><td class="num">—</td></tr>', $html, '…as does the table.' );
		$this->assertStringContainsString( '<p class="description">Hover a day for its figures.</p>', $html, 'Two full days: no gap.' );
		$this->assertStringContainsString( '<path class="pa-trend__grid" d="M0 50H1000"', $html, 'The highest line, at 30%: three-quarters up a 0–40% axis.' );
	}

	public function testTheGoogleTagCaveatWorksTheShareThrough(): void {
		$this->stubRender();
		$t    = static fn( int $checked, int $blocked ): array => [ 'ga_checked' => $checked, 'ga_blocked' => $blocked ];
		$text = AdBlockReport::gaShortfall( $t( 1000, 179 ) );
		$this->assertStringContainsString( 'At 17.9% here, GA4 saw about 82 of every 100 post views: the real number is about 1.22 times GA4\'s.', $text );
		$this->assertStringContainsString( 'Counter health', $text );
		$this->assertStringContainsString( 'At 10.0% here, GA4 saw about 90 of every 100', AdBlockReport::gaShortfall( $t( 30, 3 ) ) );
		$this->assertStringNotContainsString( 'here, GA4 saw', AdBlockReport::gaShortfall( $t( 29, 3 ) ), 'Too few views: the rule alone.' );
		$this->assertStringNotContainsString( 'here, GA4 saw', AdBlockReport::gaShortfall( $t( 0, 0 ) ) );
		$this->assertStringNotContainsString( 'here, GA4 saw', AdBlockReport::gaShortfall( $t( 40, 40 ) ), 'All blocked: nothing to work through.' );
		$this->assertStringContainsString( 'run short by about that share', AdBlockReport::gaShortfall( $t( 0, 0 ) ) );
	}

	public function testTheCsvDownloadNeedsTheReportsCapabilityAndANonce(): void {
		$this->stubRender();
		$checked = [];
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			static function ( $message = '', $title = '', $args = [] ) {
				throw new RequestEnded( 'die', $message, (int) ( $args['response'] ?? 0 ) );
			}
		);
		Functions\when( 'check_admin_referer' )->alias(
			static function ( $action ) use ( &$checked ) {
				$checked[] = $action;
				throw new RequestEnded( 'nonce' );
			}
		);
		$report = new AdBlockReport( new Options() );
		try {
			$report->handleCsv();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( [ 'die', 403 ], [ $e->kind, $e->status ] );
		}
		$this->assertSame( [], $checked, 'Refused before anything else.' );

		Functions\when( 'current_user_can' )->justReturn( true );
		try {
			$report->handleCsv();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( 'nonce', $e->kind );
		}
		$this->assertSame( [ AdBlockReport::CSV ], $checked );
	}
}
