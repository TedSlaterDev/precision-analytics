<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use OrchardGrove\PrecisionAnalytics\Clicks\Clicks;
use OrchardGrove\PrecisionAnalytics\Clicks\Links;
use OrchardGrove\PrecisionAnalytics\Clicks\ReportPage;

/**
 * Report date ranges, CSV cell safety, and the beacon script's contract.
 */
final class ClicksReportAndScriptTest extends TestCase {

	private const TODAY = '2026-10-16';

	public function testPresetRanges(): void {
		$this->assertSame( [ 'preset' => 'today', 'from' => '2026-10-16', 'to' => '2026-10-16' ], ReportPage::range( [ 'range' => 'today' ], self::TODAY ) );
		$this->assertSame( [ 'preset' => 'yesterday', 'from' => '2026-10-15', 'to' => '2026-10-15' ], ReportPage::range( [ 'range' => 'yesterday' ], self::TODAY ) );
		// "Last 7 days" includes today: 10-10 … 10-16.
		$this->assertSame( [ 'preset' => '7', 'from' => '2026-10-10', 'to' => '2026-10-16' ], ReportPage::range( [ 'range' => '7' ], self::TODAY ) );
		$this->assertSame( '2026-09-17', ReportPage::range( [ 'range' => '30' ], self::TODAY )['from'] );
	}

	public function testUnknownPresetFallsBackToSevenDays(): void {
		$this->assertSame( '7', ReportPage::range( [ 'range' => 'forever' ], self::TODAY )['preset'] );
		$this->assertSame( '7', ReportPage::range( [], self::TODAY )['preset'] );
	}

	public function testCustomRangeValidatesAndOrdersDates(): void {
		$this->assertSame(
			[ 'preset' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-05' ],
			ReportPage::range( [ 'range' => 'custom', 'from' => '2026-10-05', 'to' => '2026-10-01' ], self::TODAY ),
			'Reversed dates are swapped.'
		);
		$bad = ReportPage::range( [ 'range' => 'custom', 'from' => '2026-02-30', 'to' => "x' OR 1=1" ], self::TODAY );
		$this->assertSame( '2026-10-10', $bad['from'], 'Impossible date falls back.' );
		$this->assertSame( self::TODAY, $bad['to'], 'Garbage falls back to today.' );
	}

	public function testCsvCellsCannotBecomeFormulas(): void {
		foreach ( [ '=HYPERLINK("http://evil")', '+1+1', '-2', '@SUM(A1)', "\tx", "\rx" ] as $evil ) {
			$this->assertSame( "'" . $evil, ReportPage::csvCell( $evil ), $evil );
		}
		$this->assertSame( 'https://aff.example/', ReportPage::csvCell( 'https://aff.example/' ) );
		$this->assertSame( 42, ReportPage::csvCell( 42 ) );
		$this->assertSame( '', ReportPage::csvCell( '' ) );
	}

	public function testBeaconScriptContract(): void {
		$js = Clicks::script( 'https://example.com/wp-json/precision-analytics/v1/c' );

		$this->assertStringContainsString( '"https:\/\/example.com\/wp-json\/precision-analytics\/v1\/c"', $js, 'Endpoint is JSON-encoded in.' );
		$this->assertStringContainsString( 'a[' . Links::ATTR . ']', $js, 'Only marked links are reported.' );
		$this->assertStringContainsString( 'isTrusted', $js, 'Scripted clicks are ignored.' );
		$this->assertStringContainsString( '"auxclick"', $js, 'Middle-click counts.' );
		$this->assertStringContainsString( 'button!==1', $js, 'Right-click (auxclick button 2) does not count.' );
		$this->assertStringContainsString( 'sendBeacon', $js );
		$this->assertStringContainsString( 'type:"text/plain"', $js, 'No CORS preflight.' );
		$this->assertStringContainsString( 'o.n=Math.random()', $js, 'Per-beacon nonce defeats body-keyed caches.' );
		$this->assertStringContainsString( 'if(s[k])return;s[k]=1;', $js, 'Once per link per page view.' );
		$this->assertStringContainsString( 'addEventListener("click",h,true)', $js, 'Capture phase, so themes stopping propagation can\'t hide clicks.' );
		$this->assertStringNotContainsString( 'v:1', $js, 'No view beacon unless asked for.' );
		$this->assertStringNotContainsString( 'v:1', Clicks::script( 'https://example.com/c', 42, 0 ), 'Rate 0 = views off.' );
		$this->assertStringNotContainsString( 'v:1', Clicks::script( 'https://example.com/c', 0, 10 ), 'No post, no view.' );
	}

	public function testViewBeaconIsSampledAndSkipsPrerender(): void {
		$js = Clicks::script( 'https://example.com/c', 42, 10 );
		$this->assertStringContainsString( 'var r=10,', $js );
		$this->assertStringContainsString( 'if(Math.random()*r<1)x({p:42,v:1,r:r})', $js, '1 in r page loads, for this post, reporting the rate the page samples at.' );
		$this->assertStringContainsString( 'if(document.prerendering)document.addEventListener("prerenderingchange",w,{once:true});else w();', $js, 'A prerendered page counts only once it is shown.' );
	}

	public function testCtrAndViewError(): void {
		$this->assertSame( 2.5, ReportPage::ctr( 5, 200 ) );
		$this->assertNull( ReportPage::ctr( 3, 0 ), 'No views: no CTR, never a division by zero.' );
		// 1 in 10 sampled: 1,000 beacons for 10,000 views → ±3%.
		$this->assertEqualsWithDelta( 0.03, ReportPage::viewError( 10000, 1000 ), 0.0001 );
		// 2,000 views → 200 beacons → ±6.7%.
		$this->assertEqualsWithDelta( 0.0671, ReportPage::viewError( 2000, 200 ), 0.0001 );
		$this->assertSame( 0.0, ReportPage::viewError( 500, 500 ), 'Every view counted: exact.' );
		$this->assertNull( ReportPage::viewError( 0, 0 ) );
	}

	public function testMergePostsKeepsViewOnlyPostsAndSortsByClicksThenViews(): void {
		$rows = ReportPage::mergePosts(
			[ [ 'post_id' => 2, 'clicks' => 1 ], [ 'post_id' => 1, 'clicks' => 5 ] ],
			[ 3 => [ 'views' => 900, 'samples' => 90 ], 1 => [ 'views' => 100, 'samples' => 10 ], 4 => [ 'views' => 50, 'samples' => 5 ] ]
		);
		$this->assertSame( [ 1, 2, 3, 4 ], array_column( $rows, 'post_id' ) );
		$this->assertSame( [ 'post_id' => 1, 'clicks' => 5, 'views' => 100, 'samples' => 10, 'ctr_clicks' => 0 ], $rows[0] );
		$this->assertSame( [ 'post_id' => 3, 'clicks' => 0, 'views' => 900, 'samples' => 90, 'ctr_clicks' => 0 ], $rows[2], 'A post nobody clicked still shows.' );
	}

	public function testTheListsSortByAnyColumn(): void {
		$this->assertSame( [ 'by' => 'clicks', 'order' => 'desc' ], ReportPage::sort( [], 'post' ), 'Busiest first by default.' );
		$this->assertSame( [ 'by' => 'title', 'order' => 'asc' ], ReportPage::sort( [ 'sort' => 'title' ], 'post' ), 'A column\'s natural order: titles A to Z…' );
		$this->assertSame( [ 'by' => 'ctr', 'order' => 'desc' ], ReportPage::sort( [ 'sort' => 'CTR' ], 'post' ), '…figures highest first.' );
		$this->assertSame( [ 'by' => 'views', 'order' => 'asc' ], ReportPage::sort( [ 'sort' => 'views', 'order' => 'ASC' ], 'post' ) );
		$this->assertSame( [ 'by' => 'clicks', 'order' => 'desc' ], ReportPage::sort( [ 'sort' => 'domain' ], 'post' ), 'A column the view doesn\'t have: the default.' );
		$this->assertSame( [ 'by' => 'domain', 'order' => 'desc' ], ReportPage::sort( [ 'sort' => 'domain', 'order' => 'desc' ], 'domain' ) );
		$this->assertSame( [ 'by' => 'views', 'order' => 'desc' ], ReportPage::sort( [ 'sort' => 'views', 'order' => [ 'x' ] ], 'post' ), 'Junk order: the natural one.' );

		$rows   = [
			[ 'post_id' => 1, 'clicks' => 5, 'views' => 100, 'samples' => 10, 'ctr_clicks' => 5 ],  // 5%
			[ 'post_id' => 2, 'clicks' => 9, 'views' => 0, 'samples' => 0, 'ctr_clicks' => 0 ],      // no views: no CTR
			[ 'post_id' => 3, 'clicks' => 1, 'views' => 10, 'samples' => 1, 'ctr_clicks' => 1 ],    // 10%
			[ 'post_id' => 4, 'clicks' => 0, 'views' => 500, 'samples' => 50, 'ctr_clicks' => 0 ],   // 0%
		];
		$titles = [ 1 => '&#8220;Zebra&#8221; story', 2 => 'apple', 3 => 'Item 10', 4 => 'Item 9' ];
		$ids    = static fn( array $sorted ) => array_column( $sorted, 'post_id' );
		$this->assertSame( [ 3, 1, 4, 2 ], $ids( ReportPage::sortPosts( $rows, [ 'by' => 'ctr', 'order' => 'desc' ], $titles ) ), 'Highest rate first; no views to divide by: last.' );
		$this->assertSame( [ 4, 1, 3, 2 ], $ids( ReportPage::sortPosts( $rows, [ 'by' => 'ctr', 'order' => 'asc' ], $titles ) ), '…and last when turned round too.' );
		$this->assertSame( [ 4, 1, 3, 2 ], $ids( ReportPage::sortPosts( $rows, [ 'by' => 'views', 'order' => 'desc' ], $titles ) ) );
		$this->assertSame( [ 3, 1, 4, 2 ], $ids( ReportPage::sortPosts( $rows, [ 'by' => 'views', 'order' => 'asc' ], $titles ) ), 'No views counted: last either way.' );
		$this->assertSame( [ 2, 4, 3, 1 ], $ids( ReportPage::sortPosts( $rows, [ 'by' => 'title', 'order' => 'asc' ], $titles ) ), 'As read: case-insensitive, "Item 9" before "Item 10", opening quotes ignored.' );
		$this->assertSame( [ 1, 3, 4, 2 ], $ids( ReportPage::sortPosts( $rows, [ 'by' => 'title', 'order' => 'desc' ], $titles ) ) );
		$this->assertSame( [ 2, 1, 3, 4 ], $ids( ReportPage::sortPosts( $rows, [ 'by' => 'clicks', 'order' => 'desc' ], $titles ) ) );

		$domains = [ [ 'domain' => 'b.example', 'clicks' => 5, 'urls' => [] ], [ 'domain' => 'A.example', 'clicks' => 9, 'urls' => [] ], [ 'domain' => 'c.example', 'clicks' => 5, 'urls' => [] ] ];
		$this->assertSame( [ 'A.example', 'b.example', 'c.example' ], array_column( ReportPage::sortDomains( $domains, [ 'by' => 'domain', 'order' => 'asc' ] ), 'domain' ) );
		$this->assertSame( [ 'A.example', 'b.example', 'c.example' ], array_column( ReportPage::sortDomains( $domains, [ 'by' => 'clicks', 'order' => 'desc' ] ), 'domain' ), 'Ties by name.' );
		$this->assertSame( [ 'b.example', 'c.example', 'A.example' ], array_column( ReportPage::sortDomains( $domains, [ 'by' => 'clicks', 'order' => 'asc' ] ), 'domain' ) );
	}

	public function testTheHeadingsAreSortLinksThatKeepTheRange(): void {
		\Brain\Monkey\Functions\stubEscapeFunctions();
		\Brain\Monkey\Functions\stubTranslationFunctions();
		\Brain\Monkey\Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://e.test/wp-admin/' . $p );
		\Brain\Monkey\Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ) );
		$headings = new \ReflectionMethod( ReportPage::class, 'sortHeadings' );
		ob_start();
		$headings->invoke( null, [ 'preset' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-07' ], 'post', [ 'by' => 'clicks', 'order' => 'desc' ], [ 'title' => 'Post', 'views' => 'Views', 'clicks' => 'Clicks', 'ctr' => 'CTR' ] );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'range=custom&from=2026-10-01&to=2026-10-07&view=post&sort=title&order=asc">Post</a>', $html, 'A title column sorts A to Z first, keeping the dates.' );
		$this->assertStringContainsString( 'sort=views&order=desc">Views</a>', $html );
		$this->assertStringContainsString( 'sort=clicks&order=asc" class="is-sorted">Clicks<span class="pa-sort-arrow" aria-hidden="true">▼</span><span class="screen-reader-text"> (sorted descending)</span></a>', $html, 'The sorted column shows its direction, and a click turns it round.' );
		$this->assertStringStartsWith( '<div class="pa-click-cols" role="group" aria-label="Sort by"><span class="pa-click-sortname"><a ', $html );
		$this->assertStringEndsWith( 'CTR</a></span></div>', $html );
	}

	public function testCtrCountsOnlyClicksFromDaysViewsWereCounted(): void {
		$rows = ReportPage::mergePosts(
			[ [ 'post_id' => 1, 'clicks' => 5 ], [ 'post_id' => 2, 'clicks' => 40 ] ],
			[ 1 => [ 'views' => 100, 'samples' => 10 ] ],
			// Post 1: 3 of its 5 clicks were on view-counting days. Post 2: clicked only while views were off.
			[ 1 => 3 ]
		);
		$this->assertSame( 3, $rows[1]['ctr_clicks'] );
		$this->assertSame( 0, $rows[0]['ctr_clicks'] );
		$this->assertSame( 3, ReportPage::clicksWithViews( $rows ), 'Headline CTR numerator: 3 (3%), not 5 or 45.' );
		$capped = ReportPage::mergePosts( [ [ 'post_id' => 1, 'clicks' => 2 ] ], [], [ 1 => 9 ] );
		$this->assertSame( 2, $capped[0]['ctr_clicks'], 'Never more than the post\'s clicks.' );
	}

	public function testAPostInOnlyOneTopListGetsItsOtherFigureLookedUp(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			/** @var array<int,mixed> */
			private array $args = [];
			public function prepare( string $sql, ...$args ): string {
				$this->args = is_array( $args[0] ?? null ) ? $args[0] : $args;
				return $sql;
			}
			/** @return array<int,array<string,int>> */
			public function get_results( string $sql ): array {
				$only = static fn( array $rows, array $ids ) => array_values( array_filter( $rows, static fn( $r ) => in_array( $r['post_id'], $ids, true ) ) );
				$ids  = array_slice( $this->args, 2 );
				return match ( true ) {
					str_contains( $sql, 'INNER JOIN' ) => [ [ 'post_id' => 1, 'clicks' => 900 ], [ 'post_id' => 3, 'clicks' => 40 ] ], // On days views were counted.
					str_contains( $sql, 'post_id IN' ) && str_contains( $sql, 'SUM(clicks)' ) => $only( [ [ 'post_id' => 3, 'clicks' => 40 ] ], $ids ),
					str_contains( $sql, 'post_id IN' ) => $only( [ [ 'post_id' => 2, 'views' => 300, 'samples' => 30 ] ], $ids ),
					str_contains( $sql, 'SUM(clicks)' ) => [ [ 'post_id' => 1, 'clicks' => 900 ], [ 'post_id' => 2, 'clicks' => 500 ] ], // The top by clicks: not 3.
					default => [ [ 'post_id' => 3, 'views' => 50000, 'samples' => 500 ], [ 'post_id' => 1, 'views' => 10000, 'samples' => 100 ] ], // The top by views: not 2.
				};
			}
		};
		$rows = ( new \ReflectionMethod( ReportPage::class, 'postRows' ) )->invoke( null, '2026-10-01', '2026-10-30' );
		$by   = array_column( $rows, null, 'post_id' );
		$this->assertSame( [ 40, 50000, 40 ], [ $by[3]['clicks'], $by[3]['views'], $by[3]['ctr_clicks'] ], 'Past the top 500 by clicks: its 40 clicks looked up, not a false 0 (which a CTR sort would bring to the top).' );
		$this->assertSame( [ 500, 300 ], [ $by[2]['clicks'], $by[2]['views'] ], 'Past the top 500 by views: its views looked up.' );
		unset( $GLOBALS['wpdb'] );
	}
}
