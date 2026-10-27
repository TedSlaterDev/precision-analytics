<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;

/**
 * The Live refresh script (Live tab and dashboard widget), run in node
 * against a fake browser by tests/js/live-harness.cjs: one request at a
 * time, a visible failure instead of frozen figures, a stop on expiry or
 * when reporting is turned off, and nothing while the widget is hidden.
 */
final class ReportsLiveScriptTest extends TestCase {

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
		$script = '';
		Functions\when( 'admin_url' )->justReturn( 'https://e.test/wp-admin/admin-ajax.php' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );
		Functions\when( 'wp_timezone_string' )->justReturn( 'America/Chicago' );
		Functions\when( 'wp_print_inline_script_tag' )->alias( static function ( $js ) use ( &$script ) {
			$script = $js;
		} );
		ReportsPage::liveScript( 'pa-live-widget', true, true );
		$file = tempnam( sys_get_temp_dir(), 'pa-live-' );
		file_put_contents( $file, $script );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/live-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return self::$run = $data;
	}

	public function testNeverTwoRequestsAtOnce(): void {
		$busy = $this->harness()['busy'];
		$this->assertSame( 1, $busy['requests'], 'A slow refresh isn\'t joined by the next minute\'s.' );
		$this->assertStringContainsString( 'action=precision_analytics_live', $busy['compact'] );
		$this->assertStringContainsString( 'compact=1', $busy['compact'] );
		$this->assertStringContainsString( '_ajax_nonce=n0nce', $busy['compact'] );
	}

	public function testAnExpiredPageStopsAndSaysSo(): void {
		$expired = $this->harness()['expired'];
		$this->assertSame( 1, $expired['requests'], 'No more polling after -1 / 403.' );
		$this->assertTrue( $expired['stopped'] );
		$this->assertStringContainsString( 'This page has expired', $expired['status'] );
		$this->assertStringContainsString( 'Reload to resume', $expired['status'] );
	}

	public function testAFailedRefreshKeepsTheFiguresAndSaysSoUntilOneWorks(): void {
		$recover = $this->harness()['recover'];
		$this->assertSame( 0, $recover['early'], 'The server-rendered panel isn\'t refetched straight away.' );
		$this->assertStringContainsString( 'Couldn’t refresh at', $recover['failed']['status'] );
		$this->assertStringContainsString( 'server copy', $recover['failed']['html'], 'The last figures stay.' );
		$this->assertSame( 2, $recover['requests'] );
		$this->assertSame( '', $recover['after']['status'], 'The warning goes with the next success.' );
		$this->assertSame( '<p>fresh</p>', $recover['after']['html'] );
	}

	public function testTheWidgetsFirstFailureReplacesLoading(): void {
		$first = $this->harness()['firstFail'];
		$this->assertSame( '', $first['html'], '"Loading…" doesn\'t linger.' );
		$this->assertStringContainsString( 'Couldn’t load the live figures at', $first['status'], 'No "last figures" to show yet.' );
		$this->assertStringContainsString( '@America/Chicago', $first['status'], 'The time is on the site\'s clock.' );
		$this->assertSame( 'status', $first['role'], 'Only the status line is announced.' );
	}

	public function testAnExpiredFirstLoadClearsLoading(): void {
		$expired = $this->harness()['firstExpired'];
		$this->assertSame( '', $expired['html'], '"Loading…" doesn\'t sit under "expired" for good.' );
		$this->assertStringContainsString( 'This page has expired', $expired['status'] );
	}

	public function testNoFiguresMeansNoLastFigures(): void {
		$none = $this->harness()['noFigures'];
		$this->assertStringContainsString( 'Couldn’t load the live figures at', $none['status'] );
		$this->assertStringContainsString( 'Couldn’t load this from Google', $none['html'], 'The error stays.' );
	}

	public function testTheStatusLineExistsBeforeItSpeaks(): void {
		$made = $this->harness()['made'];
		$this->assertTrue( $made['createdEmpty'], 'Created empty (a live region filled as it appears often isn\'t announced)…' );
		$this->assertSame( 'status', $made['role'] );
		$this->assertStringContainsString( 'Couldn’t load the live figures', $made['status'], '…then filled.' );
	}

	public function testTurningReportingOffStopsPolling(): void {
		$stop = $this->harness()['stop'];
		$this->assertSame( 1, $stop['requests'] );
		$this->assertTrue( $stop['stopped'] );
		$this->assertSame( '<p>off</p>', $stop['html'] );
	}

	public function testAHiddenWidgetAsksNothingUntilShown(): void {
		$hidden = $this->harness()['hidden'];
		$this->assertSame( 0, $hidden['whileHidden'] );
		$this->assertSame( 1, $hidden['afterShow'], 'Opening the widget loads it.' );
	}

	public function testFiguresThatStoppedUpdatingAreLabelled(): void {
		$old = $this->harness()['old'];
		$this->assertSame( 'These figures are from 3:04 pm.', $old['status'], 'The server\'s own label for the time.' );
		$this->assertSame( 0, $old['requests'] );
	}

	public function testAnOldCopyKeepsItsLabelThroughSuccessfulRefreshes(): void {
		$stays = $this->harness()['oldStays'];
		$this->assertSame( 1, $stays['requests'] );
		$this->assertSame( 'These figures are from 3:04 pm.', $stays['status'], 'Set from the new panel, not cleared and re-said every minute.' );
	}

	public function testAFastBrowserClockDoesNotMakeFreshFiguresLookOld(): void {
		$this->assertSame( '', $this->harness()['skewed']['status'] );
	}
}
