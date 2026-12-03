<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\Gap;
use OrchardGrove\PrecisionAnalytics\Counter\Store;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * Reports → Ad blocking → "GA4 against the site's own count": the days
 * compared, the property's days in hours, the tally in all, by rank and by
 * day, the text, and the round trip to Google and the counter.
 */
final class GapTest extends TestCase {

	use FakeGoogle;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private static function ago( int $days ): string {
		return gmdate( 'Y-m-d', (int) strtotime( 'today -' . $days . ' days UTC' ) );
	}

	public function testOnlyDaysTheCounterKeepsAndGoogleHasFinishedAreCompared(): void {
		$today = '2026-11-25';
		$this->assertSame( [ '2026-11-01', '2026-11-23' ], Gap::window( '2026-11-01', '2026-11-25', $today ), 'Google\'s last ' . Gap::SETTLING . ' days are left out.' );
		$this->assertSame( [ '2026-11-01', '2026-11-20' ], Gap::window( '2026-11-01', '2026-11-20', $today ) );
		$this->assertSame( [ '2026-10-23', '2026-11-23' ], Gap::window( '2026-08-27', '2026-11-25', $today ), 'No further back than the counter\'s ' . Store::KEEP_DAYS . ' days, less the part-days at the edge.' );
		$this->assertSame( [ '2026-11-23', '2026-11-23' ], Gap::window( '2026-11-23', '2026-11-25', $today ), 'One day is enough.' );
		$this->assertNull( Gap::window( '2026-11-24', '2026-11-25', $today ), 'Only days Google may still be filling in.' );
		$this->assertNull( Gap::window( '2026-09-01', '2026-10-01', $today ), 'Only days the counter no longer keeps.' );
	}

	public function testADayIsTheHoursOfThatDayOnThePropertysClock(): void {
		$bounds = Gap::dayBounds( [ '2026-10-31', '2026-11-01', '2026-11-02' ], 'America/New_York' );
		$this->assertSame( strtotime( '2026-10-31 04:00 UTC' ), $bounds['2026-10-31'][0] );
		$this->assertSame( 24 * 3600, $bounds['2026-10-31'][1] - $bounds['2026-10-31'][0] );
		$this->assertSame( 25 * 3600, $bounds['2026-11-01'][1] - $bounds['2026-11-01'][0], 'Clocks go back: a 25-hour day.' );
		$this->assertSame( $bounds['2026-11-01'][1], $bounds['2026-11-02'][0], 'Each day starts where the one before ends.' );
		$this->assertSame( strtotime( '2026-11-02 05:00 UTC' ), $bounds['2026-11-02'][0] );
	}

	public function testHoursAreAddedUpByTheDayTheyStartIn(): void {
		$bounds = Gap::dayBounds( [ '2026-11-01', '2026-11-02' ], 'UTC' );
		$start  = $bounds['2026-11-01'][0];
		$hourly = [
			$start - 3600          => 999, // The day before: dropped.
			$start                 => 10,
			$start + 23 * 3600     => 20,
			$start + 24 * 3600     => 30, // The next day's first hour.
			$start + 47 * 3600     => 40,
			$start + 48 * 3600     => 999, // After the last day: dropped.
		];
		$this->assertSame( [ '2026-11-01' => 30, '2026-11-02' => 70 ], Gap::byDay( $hourly, $bounds ) );
		$this->assertSame( [ '2026-11-01' => 0, '2026-11-02' => 0 ], Gap::byDay( [], $bounds ), 'A day with nothing counted is 0, not missing.' );
	}

	public function testTheTallyIsInAllByGooglesRankAndByDay(): void {
		$google  = [];
		$counter = [];
		for ( $id = 1; $id <= 150; $id++ ) {
			$google[ $id ]  = 1000 - $id;
			$counter[ $id ] = 2 * ( 1000 - $id );
		}
		unset( $counter[150] ); // Google's last: none counted.
		$days = [ '2026-11-01', '2026-11-02', '2026-11-03' ];
		$t    = Gap::tally( $google, $counter, [ '2026-11-01' => 100, '2026-11-02' => 200 ], [ '2026-11-01' => 150, '2026-11-02' => 200, '2026-11-03' => 5 ], $days );

		$this->assertSame( 150, $t['posts'] );
		$this->assertSame( array_sum( $google ), $t['google'] );
		$this->assertSame( array_sum( $counter ), $t['counter'] );
		$this->assertEqualsWithDelta( array_sum( $counter ) / array_sum( $google ), $t['ratio'], 1e-9 );

		$this->assertSame( [ [ 1, 20 ], [ 21, 100 ], [ 101, 150 ] ], array_map( static fn( $b ) => [ $b['from'], $b['to'] ], $t['bands'] ), 'Bands at ' . implode( ', ', Gap::BANDS ) . ', the last cut short.' );
		$this->assertSame( array_sum( array_slice( $google, 0, 20 ) ), $t['bands'][0]['google'] );
		$this->assertSame( 2.0, $t['bands'][0]['ratio'] );
		$this->assertSame( array_sum( array_slice( $google, 20, 80 ) ), $t['bands'][1]['google'] );
		$this->assertSame( array_sum( array_slice( $counter, 100 ) ), $t['bands'][2]['counter'], 'A post the counter has none for counts 0.' );
		$this->assertLessThan( 2.0, $t['bands'][2]['ratio'] );

		$this->assertSame( $days, array_keys( $t['days'] ) );
		$this->assertSame( [ 'google' => 100, 'counter' => 150, 'ratio' => 1.5 ], $t['days']['2026-11-01'] );
		$this->assertSame( 1.0, $t['days']['2026-11-02']['ratio'] );
		$this->assertSame( [ 'google' => 0, 'counter' => 5, 'ratio' => null ], $t['days']['2026-11-03'], 'No Google views that day: no share.' );

		$few = Gap::tally( [ 7 => 50, 8 => 40 ], [ 7 => 60 ], [], [], [] );
		$this->assertCount( 1, $few['bands'], 'Two posts: one band.' );
		$this->assertSame( [ 1, 2 ], [ $few['bands'][0]['from'], $few['bands'][0]['to'] ] );
		$this->assertNull( Gap::tally( [], [], [], [], [] )['ratio'] );
	}

	private static function sample( float $ratio = 1.6 ): array {
		return Gap::tally(
			[ 1 => 6000, 2 => 4000 ],
			[ 1 => (int) round( 6000 * $ratio ), 2 => (int) round( 4000 * $ratio ) ],
			[ '2026-11-01' => 5000, '2026-11-02' => 5000 ],
			[ '2026-11-01' => (int) round( 5000 * ( $ratio - 0.1 ) ), '2026-11-02' => (int) round( 5000 * ( $ratio + 0.1 ) ) ],
			[ '2026-11-01', '2026-11-02' ]
		);
	}

	public function testItSaysHowMuchMoreTheCounterCountedAndWhatAdBlockingExplains(): void {
		$html = Gap::render( self::sample(), '2026-11-01', '2026-11-02', 1.22, [ 'Google <left out> some rows.' ], 10 );
		$this->assertStringContainsString( 'November 1, 2026 – November 2, 2026, for Google&#039;s 2 most-viewed posts: the counter counted 160% of Google&#039;s views (16,000 against 10,000).', $html );
		$this->assertStringContainsString( 'GA4 saw about 63 of every 100 views of these posts that the counter counted.', $html );
		$this->assertStringContainsString( 'Readers blocking Google&#039;s tag alone (above, the same days) would put it near 122%.', $html );
		$this->assertStringContainsString( 'The rest is views GA4 misses for other reasons', $html, 'Well over what ad blocking explains.' );
		$this->assertStringContainsString( '<th scope="row">Posts 1–2</th><td class="num"><strong>160%</strong></td><td class="num">10,000</td><td class="num">16,000</td>', $html );
		$this->assertStringContainsString( '<summary>By day: from 150% to 170%</summary>', $html );
		$this->assertStringContainsString( '<th scope="row">November 1, 2026</th><td class="num"><strong>150%</strong></td><td class="num">5,000</td><td class="num">7,500</td>', $html );
		$this->assertStringContainsString( 'Google &lt;left out&gt; some rows.', $html, 'Notes are escaped.' );
		$this->assertStringContainsString( 'estimates from its sample (1 in 10). Google&#039;s last 2 days aren&#039;t compared', $html );
		$this->assertStringNotContainsString( 'likely losing views', $html );
		$this->assertStringNotContainsString( 'Rough:', $html );

		$near = Gap::render( self::sample( 1.25 ), '2026-11-01', '2026-11-02', 1.22, [], 10 );
		$this->assertStringContainsString( 'would put it near 122%.', $near );
		$this->assertStringNotContainsString( 'The rest is', $near, 'Within 5 points of what ad blocking explains: nothing else to say.' );

		$bare = Gap::render( self::sample(), '2026-11-01', '2026-11-02', null, [], 10 );
		$this->assertStringNotContainsString( 'Readers blocking', $bare, 'No ad-block measurement: no expectation.' );
	}

	public function testUnderGooglesCountOrOnFewRequestsItSaysSo(): void {
		$low = Gap::render( self::sample( 0.7 ), '2026-11-01', '2026-11-02', 1.22, [], 10 );
		$this->assertStringContainsString( 'the counter counted 70% of Google&#039;s views', $low );
		$this->assertStringNotContainsString( 'GA4 saw about', $low, 'GA4 saw more than the counter: no "of every 100".' );
		$this->assertStringContainsString( 'Under 85%, the counter is likely losing views', $low );

		$this->assertStringNotContainsString( 'likely losing views', Gap::render( self::sample( 0.9 ), '2026-11-01', '2026-11-02', null, [], 10 ), '90% is under Google but not a warning.' );
		$gapped = self::sample();
		$gapped['days']['2026-11-03'] = [ 'google' => 0, 'counter' => 40, 'ratio' => null ];
		$this->assertStringContainsString( '<summary>By day: from 150% to 170%</summary>', Gap::render( $gapped, '2026-11-01', '2026-11-03', null, [], 10 ), 'A day without Google\'s views doesn\'t count as 0%.' );

		$this->assertStringContainsString( 'Rough: the counter&#039;s figure rests on few counted requests.', Gap::render( self::sample(), '2026-11-01', '2026-11-02', null, [], 1000 ), '16,000 at 1 in 1,000 is 16 requests.' );
		$this->assertStringContainsString( 'Google had no views of posts the counter counts', Gap::render( Gap::tally( [], [], [], [], [] ), '2026-11-01', '2026-11-02', null, [], 10 ) );
	}

	/** Google's top paths over the range and their days, and the counter's rows, for posts 5 and 9 (and page 12). */
	private function connected(): array {
		$from  = self::ago( 4 );
		$to    = self::ago( 2 );
		$start = strtotime( $from . ' 00:00 UTC' );
		$types = [ 5 => 'post', 9 => 'post', 12 => 'page' ];
		Functions\when( 'url_to_postid' )->alias( static fn( $url ) => (int) ( preg_match( '#/p(\d+)/#', (string) $url, $m ) ? $m[1] : 0 ) );
		Functions\when( 'get_post' )->alias( static fn( $id ) => isset( $types[ (int) $id ] ) ? new \WP_Post( [ 'ID' => (int) $id, 'post_type' => $types[ (int) $id ], 'post_status' => 'publish' ] ) : null );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		$this->report = static function ( $request ) use ( $from, $to ) {
			$dims = implode( ',', array_column( $request['dimensions'] ?? [], 'name' ) );
			if ( 'pagePath' === $dims ) {
				return [ 'rows' => [ self::row( [ '/p12/' ], [ 9000 ] ), self::row( [ '/p5/' ], [ 8000 ] ), self::row( [ '/p9/' ], [ 2000 ] ), self::row( [ '/p5/amp/' ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ];
			}
			if ( 'date' === $dims ) {
				$days = [ str_replace( '-', '', $from ) => 4000, gmdate( 'Ymd', strtotime( $from . ' +1 day UTC' ) ) => 3000, str_replace( '-', '', $to ) => 4000 ];
				return [ 'rows' => array_map( static fn( $d, $v ) => self::row( [ $d ], [ $v ] ), array_keys( $days ), $days ), 'metadata' => [ 'timeZone' => 'UTC' ] ];
			}
			return [ 'rows' => [] ];
		};
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 10 ];
		$this->options[ Reports::TIME_ZONE_OPTION ]   = 'UTC';
		$this->counterRows = [
			[ 5, $start, 6000 ],                   // The first day's first hour.
			[ 5, $start + 86400 + 3600, 5000 ],    // The second day.
			[ 9, $start + 3 * 86400 - 3600, 3000 ], // The last day's last hour.
			[ 5, $start + 3 * 86400, 99999 ],      // The day after: not compared.
			[ 5, $start - 3600, 99999 ],           // The day before.
			[ 12, $start + 3600, 50 ],             // A page: not a type the counter counts.
		];
		return [ $from, $to ];
	}

	public function testItComparesGooglesTopPostsWithTheCountersCountOfThemDayByDay(): void {
		[ $from, $to ] = $this->connected();
		$html          = ( new Gap( new Options() ) )->html( $from, self::ago( 0 ) );

		$this->assertStringContainsString( 'for Google&#039;s 2 most-viewed posts: the counter counted 127% of Google&#039;s views (14,000 against 11,000).', $html, 'Two paths of post 5 add up; the page is left out.' );
		$this->assertStringContainsString( '<summary>By day: from 75% to 167%</summary>', $html );
		$this->assertStringContainsString( '<td class="num"><strong>150%</strong></td><td class="num">4,000</td><td class="num">6,000</td>', $html, 'The first day.' );
		$this->assertStringContainsString( '<td class="num"><strong>75%</strong></td><td class="num">4,000</td><td class="num">3,000</td>', $html, 'The last day.' );

		$days = $this->requestsFor( 'date' );
		$this->assertCount( 1, $days );
		$this->assertSame( [ '/p5/', '/p5/amp/', '/p9/' ], $days[0]['dimensionFilter']['andGroup']['expressions'][0]['filter']['inListFilter']['values'] ?? $days[0]['dimensionFilter']['filter']['inListFilter']['values'] ?? null, 'Only the paths compared.' );
		$this->assertSame( [ [ 'startDate' => $from, 'endDate' => $to ] ], $this->requestsFor( 'pagePath' )[0]['dateRanges'], 'Today and yesterday are left out.' );

		$calls = count( $this->calls );
		$this->assertSame( $html, ( new Gap( new Options() ) )->html( $from, self::ago( 0 ) ) );
		$this->assertCount( $calls, $this->calls, 'The comparison is kept: asking again asks Google nothing.' );
		$kept = array_values( array_filter( array_keys( $this->transients ), static fn( $k ) => str_starts_with( $k, 'precision_analytics_gap_' ) ) );
		$this->assertCount( 1, $kept, 'The finished comparison is kept, not just Google\'s answers.' );
		$this->assertSame( 3600, $this->ttls[ $kept[0] ] );
		$this->transients[ $kept[0] ] = '<p>Kept.</p>';
		$this->assertSame( '<p>Kept.</p>', ( new Gap( new Options() ) )->html( $from, $to ), 'A kept comparison is shown as it is.' );
	}

	public function testWithSamplingOnOrNoDaysLeftThereIsNoComparison(): void {
		[ $from ] = $this->connected();
		$this->assertSame( '', ( new Gap( new Options() ) )->html( self::ago( 1 ), self::ago( 0 ) ) );
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 50 ];
		$this->assertStringContainsString( 'GA4 sampling is on', ( new Gap( new Options() ) )->html( $from, self::ago( 0 ) ) );
		$this->assertSame( [], $this->calls );
	}

	public function testGooglesTopPostsStopAtTheLimitButKeepAddingTheirOtherPaths(): void {
		[ $from, $to ] = $this->connected();
		$top           = $this->explorer()->rangePosts( $from, $to, 1, [ 'post' ] );
		$this->assertSame( [ 5 => 9000 ], $top['views'], 'Post 9 is past the limit; post 5\'s second path still counts.' );
		$this->assertSame( [ 5 => [ '/p5/', '/p5/amp/' ] ], $top['paths'] );
	}

	public function testGooglesDaysAreAddedUpAcrossItsRequests(): void {
		[ $from, $to ] = $this->connected();
		$this->report  = static fn( $request ) => [ 'rows' => [ self::row( [ str_replace( '-', '', $from ) ], [ count( $request['dimensionFilter']['filter']['inListFilter']['values'] ?? $request['dimensionFilter']['andGroup']['expressions'][0]['filter']['inListFilter']['values'] ?? [] ) ] ) ] ];
		$paths         = array_map( static fn( $i ) => '/p' . $i . '/', range( 1, 250 ) );
		$days          = $this->explorer()->pathsByDay( $paths, $from, $to );
		$this->assertSame( [ $from => 250 ], $days['data'], 'Two requests (200 paths, then 50), added up.' );
		$this->assertCount( 2, $this->requestsFor( 'date' ) );
	}

	public function testGoogleWithNoViewsOfCountedPostsSaysSo(): void {
		[ $from, $to ] = $this->connected();
		$this->report  = static fn( $request ) => [ 'rows' => [ self::row( [ '/p12/' ], [ 9000 ] ) ] ];
		$this->assertStringContainsString( '<p class="pa-warn">Google had no views of posts the counter counts', ( new Gap( new Options() ) )->html( $from, $to ) );
	}

	private function section( array $range ): array {
		$scripts = [];
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'wp_get_inline_script_tag' )->alias(
			static function ( $js ) use ( &$scripts ) {
				$scripts[] = $js;
				return '<script>' . $js . '</script>';
			}
		);
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function esc_like( string $text ): string {
				return $text;
			}
			public function prepare( string $sql, ...$args ): string {
				return $sql;
			}
			public function get_var( string $sql ): ?string {
				return 'wp_pa_pageviews';
			}
		};
		$html = ( new Gap( new Options() ) )->section( $range );
		return [ $html, $scripts ];
	}

	public function testTheSectionAsksAfterThePageLoadsForTheDaysItCanCompare(): void {
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 10 ];
		[ $html, $scripts ] = $this->section( [ 'from' => self::ago( 29 ), 'to' => self::ago( 0 ) ] );
		$this->assertStringContainsString( '<h3>GA4 against the site\'s own count</h3>', $html );
		$this->assertStringContainsString( '<div id="pa-gap" class="pa-gap" role="status">', $html );
		$this->assertCount( 1, $scripts );
		$this->assertStringContainsString( '"action":"' . Gap::ACTION . '"', $scripts[0] );
		$this->assertStringContainsString( '"from":"' . self::ago( 29 ) . '","to":"' . self::ago( 2 ) . '"', $scripts[0] );
		$this->assertSame( [], $this->calls, 'Showing the section asks Google nothing.' );

		[ $html, $scripts ] = $this->section( [ 'from' => self::ago( 1 ), 'to' => self::ago( 0 ) ] );
		$this->assertStringContainsString( 'Pick days within the last 33, ending 2 days ago at the latest', $html );
		$this->assertSame( [], $scripts );

		unset( $this->options[ Options::OPTION ]['reporting'] );
		[ $html, $scripts ] = $this->section( [ 'from' => self::ago( 29 ), 'to' => self::ago( 0 ) ] );
		$this->assertStringContainsString( 'Connect reporting (Settings → Reporting)', $html );
		$this->assertSame( [], $scripts );

		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => false ];
		$this->assertSame( '', $this->section( [ 'from' => self::ago( 29 ), 'to' => self::ago( 0 ) ] )[0], 'Counter off: no section.' );
	}

	public function testTheReportsPageRegistersTheComparison(): void {
		$options = new Options();
		$reports = new Reports( $options );
		( new \OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage( $options, $reports, new \OrchardGrove\PrecisionAnalytics\Reporting\Explorer( $options, $reports ), new \OrchardGrove\PrecisionAnalytics\Clicks\ReportPage( $options ) ) )->register();
		$this->assertNotFalse( has_action( 'wp_ajax_' . Gap::ACTION ) );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_' . Gap::ACTION ), 'Signed-in readers of Reports only.' );
	}

	public function testTheComparisonAnswersReportReadersOnlyWithANonce(): void {
		[ $from, $to ] = $this->connected();
		$nonces        = [];
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null, $status = null ) {
				throw new RequestEnded( 'error', $data, $status );
			}
		);
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data = null ) {
				throw new RequestEnded( 'success', $data );
			}
		);
		Functions\when( 'check_ajax_referer' )->alias(
			static function ( $action, $arg ) use ( &$nonces ) {
				$nonces[] = [ $action, $arg ];
				return 1;
			}
		);
		$_POST = [ 'from' => $from, 'to' => $to ];
		try {
			( new Gap( new Options() ) )->handle();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( [ 'error', 403 ], [ $e->kind, $e->status ] );
		}
		$this->assertSame( [], $nonces );

		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'edit_others_posts' === $cap );
		try {
			( new Gap( new Options() ) )->handle();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( 'success', $e->kind );
			$this->assertStringContainsString( 'the counter counted 127%', $e->data['html'] );
		} finally {
			$_POST = [];
		}
		$this->assertSame( [ [ Gap::ACTION, 'nonce' ] ], $nonces );
	}
}
