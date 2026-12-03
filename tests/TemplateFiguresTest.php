<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\AuthorViews;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\LiveTally;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * The figures pa_post_views() and pa_post_views_between() hand a theme
 * template (author reports, where views × RPM becomes money): a period
 * running today starts at its first midnight, a counter stand-in that holds
 * only part of a post's views is left out rather than passed off as the
 * whole, and a settled period's copy outlives its freshness so a failed
 * refresh has it to fall back on.
 */
final class TemplateFiguresTest extends TestCase {

	use FakeGoogle;

	/** @var array<int,\WP_Post> */
	private array $posts = [];

	/** @var array<int,int> post ID => published (Unix time) */
	private array $born = [];

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
		foreach ( [ 5, 9 ] as $id ) {
			$this->posts[ $id ] = new \WP_Post( [ 'ID' => $id, 'post_author' => 7, 'post_status' => 'publish' ] );
		}
		Functions\when( 'get_post_status' )->alias( fn( $id ) => isset( $this->posts[ (int) $id ] ) ? $this->posts[ (int) $id ]->post_status : false );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ (int) $id ] ?? null );
		Functions\when( 'get_permalink' )->alias( static fn( $p ) => 'https://example.test/p' . ( is_object( $p ) ? $p->ID : $p ) . '/' );
		Functions\when( 'get_post_time' )->alias( fn( $format, $gmt, $id ) => $this->born[ (int) ( is_object( $id ) ? $id->ID : $id ) ] ?? time() - 10 * 86400 );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
		Functions\when( 'human_time_diff' )->justReturn( 'a while' );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 73 ];
		$this->options[ Reports::TIME_ZONE_OPTION ]   = 'UTC';
		$this->options[ LiveTally::OPTION ]           = [ 'polled' => time() ]; // No Realtime poll.
	}

	private function figures( array $ids, ?array $period ): array {
		$options = new Options();
		$reports = new Reports( $options );
		return ( new AuthorViews( $options, $reports, new Explorer( $options, $reports ) ) )->figures( $ids, $period );
	}

	private function googleIsDown(): void {
		$this->google = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ];
	}

	public function testAPeriodRunningTodayIsNotToppedUpWithTheViewsBeforeItsFirstDay(): void {
		$midnight = ( new \DateTimeImmutable( 'today', new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		foreach ( [ 2, 7 ] as $lag ) {
			// Early in the day, Google's newest processed hour is still yesterday's: $lag hours before midnight.
			$newest       = gmdate( 'YmdH', $midnight - $lag * 3600 );
			$this->report = static fn( $req ) => match ( count( $req['dimensions'] ?? [] ) . ( $req['dimensions'][0]['name'] ?? '' ) ) {
				'1dateHour' => [ 'rows' => [ self::row( [ $newest ], [ 100000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
				'1pagePath' => [ 'rows' => [ self::row( [ '/p5/' ], [ 0 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
				default     => [ 'rows' => [] ],
			};
			$this->transients = [];
			// The counter: 300 views since midnight, 1,000 in each of yesterday's last hours Google hasn't processed.
			$this->counterRows = [ [ 5, $midnight, 300 ] ];
			for ( $k = 1; $k < $lag; $k++ ) {
				$this->counterRows[] = [ 5, $midnight - $k * 3600, 1000 ];
			}
			$today  = gmdate( 'Y-m-d', $midnight );
			$period = AuthorViews::period( $today, $today );
			$this->assertSame( 300, $this->figures( [ 5 ], $period )['views']['5'] ?? null, "Google $lag h behind: today's views only." );
		}
	}

	public function testACounterStandInHoldingOnlyPartOfAPostsViewsIsLeftOutOfTheTemplatesFigures(): void {
		$this->googleIsDown();
		$this->born[5]     = time() - 400 * 86400; // Long before the 35 days the counter keeps.
		$this->born[9]     = time() - 10 * 86400;  // Within them: the counter has all of its views.
		$this->counterRows = [ [ 5, time() - 20 * 86400, 3000 ], [ 9, time() - 5 * 86400, 800 ] ];

		$figures = $this->figures( [ 5, 9 ], null );
		$this->assertSame( [ '5' => 3000, '9' => 800 ], $figures['views'], 'The Views column still shows both, dimmed with a tip saying whose count it is.' );
		$this->assertEqualsCanonicalizing( [ '5', '9' ], $figures['dim'] );

		$this->transients = [];
		$this->assertSame( [ 9 => 800 ], AuthorViews::forTemplate( new Options(), [ 5, 9 ] ), 'A 400-day-old post\'s last 35 days are not its views since publication: left out, not passed off as them.' );

		// A period reaching back past the counter's 35 days: the same; one inside them: the counter's count stands in.
		$this->transients = [];
		$this->assertSame( [ 9 => 800 ], AuthorViews::forTemplate( new Options(), [ 5, 9 ], AuthorViews::period( gmdate( 'Y-m-d', time() - 60 * 86400 ), gmdate( 'Y-m-d' ) ) ) );
		$this->transients = [];
		$this->assertSame( [ 5 => 3000, 9 => 800 ], AuthorViews::forTemplate( new Options(), [ 5, 9 ], AuthorViews::period( gmdate( 'Y-m-d', time() - 30 * 86400 ), gmdate( 'Y-m-d' ) ) ) );
	}

	public function testTheReportSaysWhichPostsAreMissingAndWhichFiguresAreTheCountersOwn(): void {
		$this->googleIsDown();
		$this->born[5]     = time() - 400 * 86400; // The counter holds only its last 35 days: no figure.
		$this->born[9]     = time() - 10 * 86400;  // The counter has all of it: its count stands in, marked.
		$this->posts[77]   = new \WP_Post( [ 'ID' => 77, 'post_status' => 'draft' ] );
		$this->counterRows = [ [ 5, time() - 20 * 86400, 3000 ], [ 9, time() - 5 * 86400, 800 ] ];

		$report = AuthorViews::report( new Options(), [ 5, 9, 77, 9 ] );
		$this->assertSame( [ 9 => 800 ], $report['views'] );
		$this->assertSame( 800, $report['total'] );
		$this->assertSame( [ 5 ], $report['missing'], 'Not 0: not known on this load. The draft is in no list.' );
		$this->assertSame( [ 9 ], $report['estimated'] );
		$this->assertStringContainsString( 'Google couldn\'t answer for 1 post just now, so its views aren\'t included: reload in a minute or two.', $report['message'] );
		$this->assertStringContainsString( 'For 1 post the figure is this site\'s own count (it samples 1 in 73 views), not Google\'s.', $report['message'] );
		$this->assertSame( [ 9 => 800 ], AuthorViews::forTemplate( new Options(), [ 5, 9 ] ), 'pa_post_views() is the same figures, without the lists.' );
	}

	public function testTheReportMarksTheCountersStandInWhereGooglesFigureCameUpShortAndAnOldCopy(): void {
		$recent        = gmdate( 'YmdH', time() - 3 * 3600 );
		$through       = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		$this->born[5] = time() - 86400;
		$this->report  = static fn( $req ) => match ( count( $req['dimensions'] ?? [] ) . ( $req['dimensions'][0]['name'] ?? '' ) ) {
			'1dateHour' => [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
			'1pagePath' => [ 'rows' => [ self::row( [ '/p5/' ], [ 20 ] ), self::row( [ '/p9/' ], [ 500 ] ) ], 'metadata' => [ 'timeZone' => 'UTC', 'dataLossFromOtherRow' => true ] ],
			default     => [ 'rows' => [] ],
		};
		$this->counterRows = [ [ 5, $through - 7200, 900 ], [ 9, $through - 7200, 600 ] ];

		$report = AuthorViews::report( new Options(), [ 5, 9 ] );
		$this->assertSame( 900, $report['views'][5], 'Google\'s 20 against the counter\'s 900: an "(other)" loss.' );
		$this->assertSame( [ 5 ], $report['estimated'], '9\'s 500 stands: the counter\'s 600 is no sign of a loss.' );
		$this->assertSame( [], $report['missing'] );
		$this->assertFalse( $report['stale'] );
		$this->assertSame( $through, $report['as_of'] );
		$this->assertStringNotContainsString( 'couldn\'t answer', $report['message'] );

		// Two hours on, Google is down: the copies kept from the last load answer, and the report says how old they are.
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( is_array( $this->transients[ $key ] ) && isset( $this->transients[ $key ]['f'] ) ) {
				$this->transients[ $key ]['f'] = time() - 7200;
			}
		}
		$this->googleIsDown();
		$report = AuthorViews::report( new Options(), [ 9 ] );
		$this->assertSame( [ 9 => 500 ], $report['views'] );
		$this->assertTrue( $report['stale'] );
		$this->assertSame( [], $report['missing'] );
		$this->assertStringContainsString( 'Google didn\'t answer just now.', $report['message'] );
	}

	public function testTheReportTakesAnyNumberOfPostsTwoHundredAtATime(): void {
		$rows = [];
		for ( $id = 1000; $id < 1450; $id++ ) {
			$this->posts[ $id ] = new \WP_Post( [ 'ID' => $id, 'post_status' => 'publish' ] );
			$rows[]             = self::row( [ '/p' . $id . '/' ], [ 10 ] );
		}
		$this->report = static fn( $req ) => match ( $req['dimensions'][0]['name'] ?? '' ) {
			'pagePath' => [ 'rows' => $rows, 'metadata' => [ 'timeZone' => 'UTC' ] ],
			default    => [ 'rows' => [] ],
		};
		$report = AuthorViews::report( new Options(), range( 1000, 1449 ) );
		$this->assertCount( 450, $report['views'] );
		$this->assertSame( 4500, $report['total'] );
		$this->assertSame( [], $report['missing'] );
		$this->assertSame( '', $report['message'] );
		$this->assertCount( 3, $this->requestsFor( 'pagePath' ), '200, 200 and 50.' );
		$this->assertCount( 200, AuthorViews::forTemplate( new Options(), range( 1000, 1449 ) ), 'pa_post_views() keeps its 200.' );
	}

	public function testASettledPeriodsCopyOutlivesItsFreshnessSoAFailedRefreshFallsBackOnIt(): void {
		$this->report = static fn( $req ) => match ( $req['dimensions'][0]['name'] ?? '' ) {
			'pagePath' => [ 'rows' => [ self::row( [ '/p5/' ], [ 10000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
			default    => [ 'rows' => [] ],
		};
		$period = AuthorViews::period( gmdate( 'Y-m-d', time() - 30 * 86400 ), gmdate( 'Y-m-d', time() - 20 * 86400 ) );
		$this->assertSame( [ 5 => 10000 ], AuthorViews::forTemplate( new Options(), [ 5 ], $period ) );
		$ttls = array_values( array_filter( $this->ttls, static fn( $key ) => str_contains( (string) $key, '_pr_' ), ARRAY_FILTER_USE_KEY ) );
		$this->assertSame( [ 2 * 86400 ], $ttls, 'Fresh for a day, kept a day longer.' );

		// A day and a bit later Google is down: the day-old copy still answers.
		$key                     = array_key_first( array_filter( $this->transients, static fn( $k ) => str_contains( (string) $k, '_pr_' ), ARRAY_FILTER_USE_KEY ) );
		$this->transients[ $key ]['f'] = time() - 86400 - 600;
		$this->googleIsDown();
		$this->assertSame( [ 5 => 10000 ], AuthorViews::forTemplate( new Options(), [ 5 ], $period ) );
	}
}
