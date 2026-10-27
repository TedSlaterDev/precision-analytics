<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use OrchardGrove\PrecisionAnalytics\Clicks\Clicks;

/**
 * The beacon script's BEHAVIOUR, not just its text: the generated script runs
 * in Node against a fake browser (tests/js/beacon-harness.cjs) and we assert
 * what it actually sends. Skipped when Node isn't installed.
 */
final class ClicksBeaconScriptTest extends TestCase {

	private const ENDPOINT = 'https://www.thegatewaypundit.com/wp-json/precision-analytics/v1/c';

	/** @var array<string,mixed> */
	private static array $run = [];

	/** @return array<string,mixed> */
	private function harness(): array {
		if ( self::$run ) {
			return self::$run;
		}
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'pa-beacon-' );
		file_put_contents( $file, Clicks::script( self::ENDPOINT, 501, 10 ) );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/beacon-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return self::$run = $data;
	}

	public function testATrustedClickSendsOneBeacon(): void {
		$first = $this->harness()['first'];
		$this->assertCount( 1, $first );
		$this->assertSame( 'beacon', $first[0]['via'] );
		$this->assertSame( self::ENDPOINT, $first[0]['url'] );
		$this->assertSame( 'text/plain', $first[0]['type'], 'No CORS preflight.' );
		$this->assertSame( 501, $first[0]['body']['p'] );
		$this->assertSame( 'https://aff.example/a', $first[0]['body']['u'] );
		$this->assertIsString( $first[0]['body']['n'] );
		$this->assertGreaterThan( 4, strlen( $first[0]['body']['n'] ), 'Cache-busting nonce.' );
	}

	public function testEachLinkReportsOncePerPageView(): void {
		$this->assertSame( 1, $this->harness()['repeat'], 'Clicking the same link (or its image) again sends nothing.' );
	}

	public function testScriptedClicksAreIgnored(): void {
		$this->assertSame( 1, $this->harness()['untrusted'] );
	}

	public function testMiddleClickCountsRightClickDoesNot(): void {
		$run = $this->harness();
		$this->assertSame( 'https://aff.example/b', $run['middle']['body']['u'] );
		$this->assertSame( 2, $run['right'], 'auxclick with button 2 is a right-click.' );
	}

	public function testOnlyClicksInsideTrackedLinks(): void {
		$run = $this->harness();
		$this->assertSame( 2, $run['plain'] );
		$this->assertSame( 'https://aff.example/c', $run['child']['body']['u'], 'A click on an image inside the link counts.' );
	}

	public function testListensInTheCapturePhaseForClickAndAuxclick(): void {
		// Capture phase: a link's own handler calling stopPropagation() can't hide the click.
		$this->assertSame( [ 'auxclick' => [ true ], 'click' => [ true ] ], $this->harness()['capture'] );
	}

	public function testFallsBackToKeepaliveFetchWithoutCookies(): void {
		$fallback = $this->harness()['fallback'];
		$this->assertCount( 1, $fallback );
		$this->assertSame( 'fetch', $fallback[0]['via'] );
		$this->assertTrue( $fallback[0]['keepalive'] );
		$this->assertSame( 'omit', $fallback[0]['credentials'] );
		$this->assertSame( 'text/plain', $fallback[0]['contentType'] );
	}

	public function testViewsAreSampledOneInR(): void {
		$run = $this->harness();
		$this->assertCount( 1, $run['viewSampled'], 'random 0.05 × 10 < 1 → sampled.' );
		$this->assertSame( 501, $run['viewSampled'][0]['body']['p'] );
		$this->assertSame( 1, $run['viewSampled'][0]['body']['v'] );
		$this->assertSame( 10, $run['viewSampled'][0]['body']['r'], 'The page reports the rate it samples at.' );
		$this->assertSame( [], $run['viewSkipped'], 'random 0.15 × 10 ≥ 1 → not sampled.' );
	}

	public function testPrerenderedPagesCountOnlyOnceShown(): void {
		$run = $this->harness();
		$this->assertSame( 0, $run['prerenderBefore'] );
		$this->assertCount( 1, $run['prerenderAfter'] );
		$this->assertSame( 1, $run['prerenderAfter'][0]['body']['v'] );
	}
}
