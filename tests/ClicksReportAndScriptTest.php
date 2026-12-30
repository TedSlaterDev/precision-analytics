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

	public function testTheDailyFiguresJoinClicksAndViewsByDay(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function prepare( string $sql, ...$args ): string {
				return $sql;
			}
			/** @return array<int,array<string,string>> */
			public function get_results( string $sql ): array {
				return str_contains( $sql, 'LEFT JOIN' )
					? [ [ 'day' => '2026-11-30', 'clicks' => '2000', 'ctr_clicks' => '1900' ], [ 'day' => '2026-11-28', 'clicks' => '7', 'ctr_clicks' => '0' ] ]
					: [ [ 'day' => '2026-11-30', 'views' => '25000', 'samples' => '2500' ], [ 'day' => '2026-11-29', 'views' => '300', 'samples' => '30' ] ];
			}
		};
		$this->assertSame(
			[
				'2026-11-28' => [ 'clicks' => 7, 'ctr_clicks' => 0, 'views' => 0, 'samples' => 0 ],
				'2026-11-29' => [ 'views' => 300, 'samples' => 30, 'clicks' => 0, 'ctr_clicks' => 0 ],
				'2026-11-30' => [ 'views' => 25000, 'samples' => 2500, 'clicks' => 2000, 'ctr_clicks' => 1900 ],
			],
			\OrchardGrove\PrecisionAnalytics\Clicks\Store::daily( '2026-11-28', '2026-11-30' ),
			'Oldest first; a day with only clicks or only views keeps zeros for the rest.'
		);
		unset( $GLOBALS['wpdb'] );
	}

	public function testTheChartAxisStepsAreRoundWholeNumbers(): void {
		$this->assertSame( [ 2500, 500 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 2061 ) );
		$this->assertSame( [ 1250, 250 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 1024 ) );
		$this->assertSame( [ 1000, 200 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 999 ) );
		$this->assertSame( [ 2000, 500 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 2000 ), 'A top at the highest day is fine.' );
		$this->assertSame( [ 12500, 2500 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 12000 ) );
		$this->assertSame( [ 15, 5 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 12 ), 'No 2.5 step for a small count.' );
		$this->assertSame( [ 8, 2 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 7 ) );
		$this->assertSame( [ 3, 1 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 3 ) );
		$this->assertSame( [ 1, 1 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 1 ) );
		$this->assertSame( [ 1, 1 ], \OrchardGrove\PrecisionAnalytics\Support\LineChart::scale( 0 ) );
	}

	public function testEveryDayOfTheRangeIsThereWithOrWithoutFigures(): void {
		$blank = [ 'clicks' => 0, 'ctr_clicks' => 0, 'views' => 0, 'samples' => 0 ];
		$one   = [ 'clicks' => 5, 'ctr_clicks' => 5, 'views' => 50, 'samples' => 5 ];
		$this->assertSame(
			[ '2026-11-29' => $one, '2026-11-30' => $blank, '2026-12-01' => $blank, '2026-12-02' => $one ],
			ReportPage::days( [ '2026-11-29' => $one, '2026-12-02' => $one ], '2026-11-29', '2026-12-02' )
		);
		$this->assertCount( 90, ReportPage::days( [], '2026-09-04', '2026-12-02' ) );
	}

	/** Five days, the last of them today: 1,000; none; 2,000; 1,500 (no views); 500 so far. */
	private function chartDays(): array {
		return ReportPage::days(
			[
				'2026-11-28' => [ 'clicks' => 1000, 'ctr_clicks' => 900, 'views' => 20000, 'samples' => 2000 ],
				'2026-11-30' => [ 'clicks' => 2000, 'ctr_clicks' => 2000, 'views' => 25000, 'samples' => 25000 ],
				'2026-12-01' => [ 'clicks' => 1500, 'ctr_clicks' => 1500, 'views' => 0, 'samples' => 0 ],
				'2026-12-02' => [ 'clicks' => 500, 'ctr_clicks' => 500, 'views' => 5000, 'samples' => 500 ],
			],
			'2026-11-28',
			'2026-12-02'
		);
	}

	private function stubChart(): void {
		\Brain\Monkey\Functions\stubEscapeFunctions();
		\Brain\Monkey\Functions\stubTranslationFunctions();
		\Brain\Monkey\Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		\Brain\Monkey\Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
		\Brain\Monkey\Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'date_format' === $name ? 'F j, Y' : $fallback );
	}

	public function testTheChartDrawsDailyClicksWithTodayDashed(): void {
		$this->stubChart();
		$html = ReportPage::dailyChart( $this->chartDays(), '2026-12-02', '2026-11-28' );

		// Up to 2,000: a 0–2,000 axis in steps of 500 (2,000 at 0, 0 at 200); five days 250 apart.
		$this->assertSame( 5, substr_count( $html, 'class="pa-trend__grid' ) );
		$this->assertStringContainsString( '<span style="top:-8px">2,000</span>', $html );
		$this->assertStringContainsString( '<span style="top:192px">0</span>', $html );
		$this->assertStringContainsString( '<path class="pa-trend__line pa-trend__s1" d="M0 100L250 200L500 0L750 50" vector-effect="non-scaling-stroke"/>', $html, 'A day with no clicks is 0, not a gap.' );
		$this->assertStringContainsString( '<path class="pa-trend__line pa-trend__sofar pa-trend__s1" d="M750 50L1000 150"', $html, 'Today, still under way, is dashed.' );
		$this->assertStringContainsString( '<path class="pa-trend__dot pa-trend__s1" d="M1000 150h0"', $html );
		$this->assertStringNotContainsString( 'pa-trend__legend', $html, 'One line: the title names it.' );
		$this->assertStringContainsString( '<figcaption class="pa-trend__title">Clicks per day<span class="screen-reader-text"> (November 28, 2026 – December 2, 2026).', $html );

		// A hover column a day, with its clicks, views and click-through rate.
		$this->assertSame( 5, substr_count( $html, '<g class="pa-trend__day">' ) );
		$this->assertStringContainsString( '<rect x="0" y="0" width="125" height="200"/>', $html );
		$this->assertStringContainsString( '<rect x="375" y="0" width="250" height="200"/><path class="pa-trend__cross" d="M500 0V200"', $html );
		$this->assertStringContainsString( "<title>November 28, 2026\n1,000 clicks\n≈20,000 views\n4.50% click-through rate</title>", $html, 'CTR from the 900 clicks made while views were counted.' );
		$this->assertStringContainsString( "<title>November 29, 2026\n0 clicks</title>", $html );
		$this->assertStringContainsString( "<title>November 30, 2026\n2,000 clicks\n25,000 views\n8.00% click-through rate</title>", $html, 'Every view counted: no ≈.' );
		$this->assertStringContainsString( "<title>December 1, 2026\n1,500 clicks</title>", $html, 'No views counted: no views or rate.' );
		$this->assertStringContainsString( "<title>December 2, 2026 (so far)\n500 clicks\n≈5,000 views\n10.0% click-through rate</title>", $html );

		$this->assertStringContainsString( '<span class="pa-trend__x0">Nov 28</span><span class="pa-trend__xm" style="left:50%">Nov 30</span><span class="pa-trend__x1">Dec 2</span>', $html );
		$this->assertStringContainsString( '<p class="description">Hover a day for its figures. The dashed end is today, still under way. The chart starts on November 28, 2026, the first day with figures.</p>', $html );
		$this->assertSame( 5, substr_count( $html, '<tr><th scope="row">' ) );
		$this->assertStringContainsString( '<tr><th scope="row">December 1, 2026</th><td class="num">1,500</td><td class="num">—</td><td class="num">—</td></tr>', $html );
		$this->assertStringContainsString( '<tr><th scope="row">December 2, 2026 (so far)</th><td class="num">500</td><td class="num">≈5,000</td><td class="num">10.0%</td></tr>', $html );
	}

	public function testAChartOfPastDaysIsOneSolidLine(): void {
		$this->stubChart();
		$html = ReportPage::dailyChart( $this->chartDays(), '2026-12-05' );
		$this->assertStringContainsString( '<path class="pa-trend__line pa-trend__s1" d="M0 100L250 200L500 0L750 50L1000 150"', $html );
		$this->assertStringNotContainsString( 'pa-trend__sofar', $html );
		$this->assertStringNotContainsString( 'so far', $html );
		$this->assertStringContainsString( '<p class="description">Hover a day for its figures.</p>', $html );
	}

	public function testTheChartNeedsTwoDaysAndAClick(): void {
		$this->stubChart();
		$days = $this->chartDays();
		$this->assertSame( '', ReportPage::dailyChart( array_slice( $days, 0, 1 ), '2026-12-02' ), 'One day: the total says it all.' );
		$this->assertSame( '', ReportPage::dailyChart( ReportPage::days( [], '2026-11-01', '2026-11-30' ), '2026-12-02' ), 'No clicks: no flat line.' );
		$this->assertSame( '', ReportPage::dailyChart( [], '2026-12-02' ) );
		$two = ReportPage::dailyChart( array_slice( $days, 3, 2 ), '2026-12-02' );
		$this->assertStringContainsString( '<path class="pa-trend__line pa-trend__s1" d="M0 0" ', $two, 'Yesterday and today: only the dashed stretch shows.' );
		$this->assertStringContainsString( 'd="M0 0L1000 133.3"', $two );
	}
}
