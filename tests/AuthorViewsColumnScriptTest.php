<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\AuthorViews;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * The Views (7d) column script, run in node against a fake Posts screen by
 * tests/js/column-harness.cjs: it asks only about cells on screen, fetches a
 * hidden column's cells when Screen Options turns it on, marks figures that
 * are old, and refills a Quick-Edited row without asking again. And the
 * "Your posts" widget (tests/js/widget-harness.cjs) asks nothing while hidden.
 */
final class AuthorViewsColumnScriptTest extends TestCase {

	/** @var array<string,array<string,mixed>> Harness output by scenario. */
	private static array $runs = [];

	/** @return array<string,mixed> */
	private function harness( string $scenario = 'basic' ): array {
		if ( isset( self::$runs[ $scenario ] ) ) {
			return self::$runs[ $scenario ];
		}
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$script = '';
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'admin_url' )->justReturn( 'https://e.test/wp-admin/admin-ajax.php' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );
		Functions\when( 'wp_print_inline_script_tag' )->alias( static function ( $js ) use ( &$script ) {
			$script = $js;
		} );
		$options = new Options();
		$reports = new Reports( $options );
		( new AuthorViews( $options, $reports, new Explorer( $options, $reports ) ) )->columnScript();
		$file = tempnam( sys_get_temp_dir(), 'pa-column-' );
		file_put_contents( $file, $script );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/column-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $scenario ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return self::$runs[ $scenario ] = $data;
	}

	public function testAsksOnlyAboutCellsOnScreen(): void {
		$run = $this->harness();
		$this->assertSame( [ '5,6' ], $run['first'], 'A hidden column\'s cells aren\'t asked about.' );
		$this->assertSame( '1,234', $run['shown'][0]['text'] );
		$this->assertSame( '…', $run['shown'][2]['text'] );
	}

	public function testOldFiguresAreMarked(): void {
		$shown = $this->harness()['shown'];
		$this->assertTrue( $shown[0]['stale'] );
		$this->assertSame( 'Figures from 3:00 pm', $shown[0]['title'] );
	}

	public function testTurningTheColumnOnFetchesItsCells(): void {
		$after = $this->harness()['afterToggle'];
		$this->assertSame( [ '5,6', '7' ], $after['requests'] );
		$this->assertSame( '—', $after['cell7']['text'] );
		$this->assertSame( 'Couldn\'t load views right now.', $after['cell7']['title'] );
	}

	public function testQuickEditRefillsWithoutAskingAgain(): void {
		$quick = $this->harness()['quickEdit'];
		$this->assertSame( '1,234', $quick['cell5']['text'] );
		$this->assertTrue( $quick['cell5']['stale'], 'Its old-figures mark comes back too.' );
		$this->assertSame( 2, $quick['requests'] );
	}

	public function testFillingCellsDoesNotRetriggerItself(): void {
		foreach ( [ 'basic', 'publish', 'pending', 'chunks', 'fresh' ] as $scenario ) {
			$run = $this->harness( $scenario );
			$this->assertFalse( $run['looped'], "{$scenario}: a cell's own new text must not set off the Quick Edit observer again (that loop hangs All Posts)." );
			$this->assertLessThan( 10, $run['deliveries'], $scenario );
		}
	}

	public function testAPostPublishedByQuickEditGetsItsNumber(): void {
		$published = $this->harness( 'publish' )['published'];
		$this->assertSame( [ '5,6', '7', '8' ], $published['requests'], 'Only the newly published post is asked about.' );
		$this->assertSame( '77', $published['cell8']['text'] );
		$this->assertFalse( $published['cell8']['stale'], 'A note from Google is a tooltip, not the old-figures mark.' );
		$this->assertSame( 'Google may withhold small numbers.', $published['cell8']['title'] );
	}

	public function testCellsWaitingForAnAnswerKeepWaiting(): void {
		$run = $this->harness( 'pending' );
		$this->assertSame( [ '…', '…' ], $run['whilePending'], 'Opening Quick Edit mid-request doesn\'t turn "loading" into "no figure".' );
		$this->assertSame( [ '1,234', '0' ], $run['afterReply'] );
	}

	public function testAPostNewerThanGooglesFiguresSaysNewNotZero(): void {
		[ $new, $old ] = $this->harness( 'fresh' )['cells'];
		$this->assertSame( 'New', $new['text'] );
		$this->assertStringContainsString( 'latest figures', $new['title'] );
		$this->assertSame( '12', $old['text'] );
		$this->assertStringStartsWith( 'Includes about 10 views', $old['title'], 'A post\'s own note leads its tooltip.' );
		$this->assertTrue( $old['stale'], 'A post listed in "dim" (a counter stand-in) is dimmed…' );
		$this->assertFalse( $new['stale'], '…and only that post.' );
	}

	public function testLongListsAreAskedForInPiecesTheServerReads(): void {
		$run = $this->harness( 'chunks' );
		$this->assertSame( [ 200, 50 ], $run['sizes'], 'At most 200 per request (the server reads no more), one request at a time.' );
		$this->assertSame( 250, $run['distinct'] );
		$this->assertSame( 250, $run['filled'], 'Every post on the page gets its number.' );
	}

	public function testAHiddenYourPostsWidgetAsksNothingUntilShown(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$script = '';
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'admin_url' )->justReturn( 'https://e.test/wp-admin/admin-ajax.php' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'wp_print_inline_script_tag' )->alias( static function ( $js ) use ( &$script ) {
			$script = $js;
		} );
		$options = new Options();
		$reports = new Reports( $options );
		ob_start();
		( new AuthorViews( $options, $reports, new Explorer( $options, $reports ) ) )->renderWidget();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<button type="button" data-range="mtd" aria-pressed="true">Month to date</button><button type="button" data-range="24h" aria-pressed="false">24 hours</button><button type="button" data-range="7d" aria-pressed="false">7 days</button><button type="button" data-range="30d" aria-pressed="false">30 days</button>', $html );
		$file = tempnam( sys_get_temp_dir(), 'pa-widget-' );
		file_put_contents( $file, $script );
		$run = function ( string $mode ) use ( $node, $file ): array {
			$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/widget-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . $mode . ' 2>&1' );
			$out  = json_decode( (string) $json, true );
			$this->assertIsArray( $out, 'Harness output: ' . $json );
			return $out;
		};
		$saved   = $run( 'saved' );
		$blocked = $run( 'blocked' );
		$expired = $run( 'expired' );
		$offline = $run( 'offline' );
		$busy    = $run( 'busy' );
		$legacy  = $run( 'legacy' );
		unlink( $file );

		$this->assertStringContainsString( '<p id="pa-my-posts-status" class="screen-reader-text" role="status"></p><div id="pa-my-posts">', $html, 'Not a live region (the whole box is replaced on every pick): a status line is.' );
		$this->assertSame( 0, $saved['hidden'], 'Hidden or collapsed: no request.' );
		$this->assertSame( [ '30d' ], $saved['pressedAtStart'], 'The period this browser picked last is marked at once…' );
		$this->assertSame( [ 'precision_analytics_my_posts:30d' ], $saved['shown']['requests'], '…and asked for.' );
		$this->assertStringStartsWith( '<p class="pa-big"><strong>12</strong> views in 30d</p>', $saved['shown']['html'] );
		$this->assertSame( '12 views in 30d', $saved['shown']['status'], 'The headline is announced, not the whole box.' );
		$this->assertNull( $saved['shown']['busy'], 'Not marked busy once answered.' );
		$this->assertSame( 1, $saved['again'], 'Opened again: already loaded.' );
		$this->assertSame( [ [ 'precision_analytics_my_posts:24h' ], [ '24h' ], '24h', '12 views in 24h' ], [ $saved['picked']['requests'], $saved['picked']['pressed'], $saved['picked']['saved'], $saved['picked']['status'] ], 'A pick is asked for, marked and remembered.' );
		$this->assertSame( [ 'precision_analytics_my_posts:7d', 'precision_analytics_my_posts:30d' ], $saved['raced']['requests'] );
		$this->assertStringContainsString( 'views in 30d', $saved['raced']['html'], 'A slower answer to an earlier pick doesn\'t replace the newest.' );
		$this->assertSame( [ '30d' ], $saved['raced']['pressed'] );

		$this->assertSame( [ 'precision_analytics_my_posts:mtd' ], $blocked['shown']['requests'], 'No storage (a private window): month to date, and no error.' );
		$this->assertSame( [ [ 'mtd' ], [ 'precision_analytics_my_posts:mtd' ] ], [ $legacy['pressedAtStart'], $legacy['shown']['requests'] ], 'A period picked before "Month to date" came: everyone starts at month to date once.' );
		$this->assertStringContainsString( 'views in 24h', $blocked['picked']['html'], 'Picking still works.' );

		$this->assertSame( [ 'precision_analytics_my_posts:24h' ], $expired['expired']['requests'] );
		$this->assertStringStartsWith( '[pa-note: This page has been open a while. Reload it to see your numbers.]<p class="pa-big"><strong>12</strong> views in 30d', $expired['expired']['html'], 'An expired page: the figures already shown stay, with the reason above them…' );
		$this->assertSame( [ '30d' ], $expired['expired']['pressed'], '…their period marked again…' );
		$this->assertSame( 'This page has been open a while. Reload it to see your numbers.', $expired['expired']['status'], '…and the reason announced.' );
		$this->assertNull( $expired['expired']['busy'] );
		$this->assertSame( [ 'precision_analytics_my_posts:24h', 'precision_analytics_my_posts:24h' ], $expired['retried']['requests'], 'The same pick can be tried again.' );
		$this->assertStringContainsString( 'views in 24h', $expired['retried']['html'] );
		$this->assertSame( [ '24h' ], $expired['retried']['pressed'] );

		$this->assertSame( '<p>Couldn\'t load views right now.</p>', $offline['shown']['html'], 'No reply and nothing shown yet: says so.' );
		$this->assertSame( 2, count( $offline['again']['requests'] ), 'Opened again: asks again.' );
		$this->assertStringContainsString( 'views in 30d', $offline['again']['html'] );

		$this->assertSame( '<p>Lots of these numbers were asked for in the last minute.</p>', $busy['shown']['html'], 'No figures to show yet: the server\'s reason…' );
		$this->assertSame( 'Lots of these numbers were asked for in the last minute.', $busy['shown']['status'] );
		$this->assertSame( 2, count( $busy['again']['requests'] ), '…and the same period can be asked again.' );
	}
}
