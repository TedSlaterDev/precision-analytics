<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Error;
use WP_Post;
use WP_User;

/**
 * The Reports page's queries: the pure shaping helpers, the recent-hours
 * window (daylight saving included), exactly what is asked of Google, and
 * the short-lived cache — one refresh at a time, stale-on-error, error
 * pauses, property days, per-path counts and the site-wide budget.
 */
final class ExplorerTest extends TestCase {

	use FakeGoogle;

	private const NY = 'America/New_York';

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/** @return array<string,array<string,mixed>> Stored report copies (transient name => entry). */
	private function copies(): array {
		return array_filter( $this->transients, static fn( $v, $k ) => str_starts_with( $k, 'precision_analytics_x_' ) && ! str_ends_with( $k, '_e' ) && is_array( $v ) && isset( $v['fetched'] ), ARRAY_FILTER_USE_BOTH );
	}

	/** Make every stored copy $seconds older. */
	private function age( int $seconds ): void {
		foreach ( $this->copies() as $key => $entry ) {
			$this->transients[ $key ]['fetched'] -= $seconds;
		}
	}

	/** A report fake answering by first dimension. */
	private function answer( array $by_dimension ): void {
		$this->report = static fn( $request ) => $by_dimension[ $request['dimensions'][0]['name'] ?? '' ] ?? [ 'rows' => [] ];
	}

	// --- Pure helpers --------------------------------------------------------

	public function testPagesMergeTitlesByPathAndAverageEngagementPerUser(): void {
		$pages = Explorer::pages(
			[
				'rows' => [
					self::row( [ '/a/', 'Old title' ], [ 10, 4, 100 ] ),
					self::row( [ '/b/', 'B' ], [ 30, 10, 300 ] ),
					self::row( [ '/a/', 'New title' ], [ 25, 6, 50 ] ),
					self::row( [ '(not set)', 'x' ], [ 99, 1, 1 ] ),
					self::row( [ '(other)', 'y' ], [ 999, 1, 1 ] ),
					self::row( [ '/c/', '(not set)' ], [ 5, 0, 0 ] ),
				],
			]
		);
		$this->assertSame( [ '/a/', '/b/', '/c/' ], array_column( $pages, 'path' ), 'Busiest first; (not set) and (other) dropped.' );
		$this->assertSame( [ 'path' => '/a/', 'title' => 'New title', 'views' => 35, 'users' => 10, 'engagement' => 15.0 ], $pages[0] );
		$this->assertSame( '', $pages[2]['title'], 'No usable title.' );
		$this->assertSame( 0.0, $pages[2]['engagement'], 'No users: no division by zero.' );
		$this->assertSame( [], Explorer::pages( [] ) );
	}

	public function testTitledCountsUsersOncePerPage(): void {
		$rows = Explorer::titled(
			[ 'rows' => [ self::row( [ '/a/' ], [ 3000, 1200, 2400 ] ), self::row( [ '/b/' ], [ 10, 5, 50 ] ) ] ],
			[ 'rows' => [ self::row( [ '/a/', 'First headline' ], [ 1000, 900 ] ), self::row( [ '/a/', 'Edited headline' ], [ 2000, 1100 ] ) ] ]
		);
		$this->assertSame( [ 'path' => '/a/', 'title' => 'Edited headline', 'views' => 3000, 'users' => 1200, 'engagement' => 2.0 ], $rows[0], 'Users from the one-row-per-page report, not 900 + 1,100.' );
		$this->assertSame( '', $rows[1]['title'], 'No title row: no title.' );
	}

	public function testTableSharesComeFromGooglesTotal(): void {
		$table = Explorer::table(
			[
				'rows'   => [ self::row( [ 'google', 'organic' ], [ 60, 50, 90 ] ), self::row( [ 'x.com', 'referral' ], [ 20, 18, 25 ] ) ],
				'totals' => [ [ 'metricValues' => [ [ 'value' => '200' ] ] ] ],
			],
			' / '
		);
		$this->assertSame( 200, $table['total'] );
		$this->assertSame( 'google / organic', $table['rows'][0]['name'] );
		$this->assertSame( 0.3, $table['rows'][0]['share'], 'Share of ALL sessions, not just the rows shown.' );
		$this->assertSame( 0.75, Explorer::table( [ 'rows' => [ self::row( [ 'a' ], [ 3, 0, 0 ] ), self::row( [ 'b' ], [ 1, 0, 0 ] ) ] ] )['rows'][0]['share'], 'No totals: the rows\' sum.' );
	}

	public function testLiveDataAddsUpDevicesAndCountries(): void {
		$live = Explorer::liveData(
			[ 'rows' => [ self::row( [ '00' ], [ 7 ] ), self::row( [ '29' ], [ 2 ] ), self::row( [ '45' ], [ 9 ] ) ] ],
			[ 'rows' => array_merge( [ self::row( [ 'Site • Home' ], [ 90, 99 ] ), self::row( [ '(other)' ], [ 40, 41 ] ), self::row( [ 'Story' ], [ 5, 8 ] ), self::row( [ '(not set)' ], [ 3, 3 ] ) ], array_map( static fn( $i ) => self::row( [ 'More ' . $i ], [ 1, 1 ] ), range( 1, 20 ) ) ) ],
			[
				'rows' => [
					self::row( [ 'mobile', 'United States' ], [ 6 ] ),
					self::row( [ 'desktop', 'United States' ], [ 3 ] ),
					self::row( [ 'mobile', 'Canada' ], [ 1 ] ),
				],
			],
			[ 'Site • Home' ]
		);
		$this->assertSame( 10, $live['active'], 'The homepage\'s readers still count.' );
		$this->assertCount( 30, $live['minutes'] );
		$this->assertSame( [ 7, 2 ], [ $live['minutes'][0], $live['minutes'][29] ], 'minutesAgo 45 is outside the 30-minute strip.' );
		$this->assertSame( [ 'mobile' => 7, 'desktop' => 3 ], $live['devices'] );
		$this->assertSame( [ 'United States' => 9, 'Canada' => 1 ], $live['countries'] );
		$this->assertSame( [ 'title' => 'Story', 'users' => 5, 'views' => 8 ], $live['pages'][0], 'Homepage, (other) and (not set) left out.' );
		$this->assertCount( 15, $live['pages'] );
		$this->assertSame( 'More 14', $live['pages'][14]['title'] );
	}

	public function testHomepageTitlesNeedARealShareOfItsViews(): void {
		$response = [
			'rows'   => [ self::row( [ 'Site • Home' ], [ 900 ] ), self::row( [ 'Spoofed story * Site' ], [ 60 ] ), self::row( [ 'Site • Home (old)' ], [ 120 ] ) ],
			'totals' => [ [ 'metricValues' => [ [ 'value' => '1200' ] ] ] ],
		];
		$this->assertSame( [ 'Site • Home', 'Site • Home (old)' ], Explorer::mainTitles( $response ), 'At least 10% of the path\'s views.' );
		$this->assertSame( [ 'Site • Home' ], Explorer::mainTitles( $response, 0.1, 1 ), 'At most $max.' );
	}

	public function testTheRecentWindowEndsAtTheLastFullHour(): void {
		$series = Explorer::hourSeries( [ 'rows' => [ self::row( [ '2026101614' ], [ 900 ] ), self::row( [ '2026101612' ], [ 1000 ] ), self::row( [ '2026101613' ], [ 1100 ] ), self::row( [ 'junk' ], [ 5 ] ) ] ] );
		$this->assertSame( [ '2026101612' => 1000, '2026101613' => 1100, '2026101614' => 900 ], $series );
		$this->assertSame( '2026101614', Explorer::anchorHour( $series ), 'A newest hour with most of the hour before\'s views counts.' );
		$this->assertSame( '2026101613', Explorer::anchorHour( [ '2026101613' => 1100, '2026101614' => 300 ] ), 'Still filling in: end at the hour before.' );
		$this->assertSame( '2026101614', Explorer::anchorHour( [ '2026101614' => 3 ] ), 'Nothing to compare with.' );
		$this->assertNull( Explorer::anchorHour( [] ) );

		$this->assertSame( [ '2026101702', '2026101701', '2026101700', '2026101623' ], Explorer::hoursBack( '2026101702', 0, 4 ), 'Across midnight.' );
		$this->assertSame( [ '2026101620', '2026101619' ], Explorer::hoursBack( '2026101702', 6, 2 ) );
		$this->assertSame( '2026030100', Explorer::shiftHour( '2026022823', 1 ), 'Month end.' );
		$this->assertSame( [], Explorer::hoursBack( 'nope', 0, 3 ) );
	}

	public function testDaylightSavingHours(): void {
		// Fall back (2026-11-01, New York): label 01 holds two real hours.
		$this->assertTrue( Explorer::isRepeatedHour( '2026110101', self::NY ) );
		$this->assertFalse( Explorer::isRepeatedHour( '2026110102', self::NY ) );
		$this->assertSame( [ '2026110104', '2026110103', '2026110102', '2026110101', '2026110100' ], Explorer::hoursBack( '2026110104', 0, 6, self::NY ), 'Six real hours; 01 listed once.' );
		$this->assertSame( '2026110102', Explorer::anchorHour( [ '2026110101' => 2000, '2026110102' => 600 ], self::NY ), 'The doubled hour counts half as the base.' );
		$this->assertSame( [ '2026110101', '2026110100', '2026103123', '2026103122', '2026103121' ], Explorer::hoursBack( '2026110101', 0, 6, self::NY ), 'Ending on the doubled hour: it is two of the six.' );
		// Spring forward (2027-03-14): label 02 doesn't exist.
		$this->assertSame( [ '2027031405', '2027031404', '2027031403', '2027031401', '2027031400', '2027031323' ], Explorer::hoursBack( '2027031405', 0, 6, self::NY ) );
		$this->assertSame( '2027031401', Explorer::anchorHour( [ '2027031401' => 1000, '2027031403' => 100 ], self::NY ), 'Compared with the previous hour that exists.' );
		$this->assertSame( 'UTC', Explorer::zone( 'Not/AZone' )->getName(), 'A bad zone falls back to the site\'s.' );
	}

	public function testNotesNameWhatGoogleDid(): void {
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, (int) $d ) );
		$this->assertSame( [], Explorer::notes( [ 'metadata' => [] ], [] ) );
		$notes = Explorer::notes( [ 'metadata' => [ 'samplingMetadatas' => [ [ 'samplesReadCount' => '1' ] ], 'dataLossFromOtherRow' => true ] ], [ 'metadata' => [ 'subjectToThresholding' => true, 'dataLossFromOtherRow' => true ] ] );
		$this->assertCount( 3, $notes, 'Each once, across responses.' );
		$this->assertStringContainsString( 'from a sample', $notes[0] );
		$this->assertStringNotContainsString( '%', $notes[0], 'No share given: none claimed.' );
		$share = Explorer::notes( [ 'metadata' => [ 'samplingMetadatas' => [ [ 'samplesReadCount' => '45', 'samplingSpaceSize' => '1000' ], [ 'samplesReadCount' => '120', 'samplingSpaceSize' => '1000' ] ] ] ] );
		$this->assertStringContainsString( 'about 5% of the data', $share[0], 'The smallest share read (4.5%), whole numbers from 1%.' );
		$tiny = Explorer::notes( [ 'metadata' => [ 'samplingMetadatas' => [ [ 'samplesReadCount' => '4', 'samplingSpaceSize' => '1000' ] ] ] ] );
		$this->assertStringContainsString( 'about 0.4% of the data', $tiny[0] );
		$this->assertStringContainsString( 'Rankings and shares hold', $share[0] );
		$this->assertStringContainsString( '(other)', $notes[1] );
		$this->assertStringContainsString( 'may withhold', $notes[2], 'Subject to thresholding is not proof anything was withheld.' );
		$this->assertStringContainsString( 'thresholding', $notes[2] );
	}

	public function testPathsAndSkippedPaths(): void {
		$this->assertSame( '/2026/10/16/story/', Explorer::pathOf( 'https://example.com/2026/10/16/story/?utm=x' ) );
		$this->assertSame( '/', Explorer::pathOf( 'https://example.com' ) );
		$this->assertSame( '', Explorer::pathOf( '' ) );
		foreach ( [ '', '/', '/wp-admin/edit.php', '/wp-login.php', '/feed/', '/wp-json/x', '@evil.example/x', '.evil.example/x', ':443@evil.example/x', 'evil.example/x', ' /x', '\\\\evil' ] as $path ) {
			$this->assertTrue( Explorer::isSkippedPath( $path ), "skipped: {$path}" );
		}
		foreach ( [ '/story/', '/feedback/', '/tag/wp-cli/', '//x' ] as $path ) {
			$this->assertFalse( Explorer::isSkippedPath( $path ), $path );
		}
		$this->assertTrue( Explorer::hasIdQuery( '/x&p=55' ) );
		$this->assertTrue( Explorer::hasIdQuery( '/x?page_id=2' ) );
		$this->assertFalse( Explorer::hasIdQuery( '/map-of-places/' ) );

		// A second guard in case a caller ever skips isSkippedPath(): host + ".evil.example/x" is another host.
		$site_url = new \ReflectionMethod( Explorer::class, 'siteUrl' );
		foreach ( [ '.evil.example/x', '@evil.example/x', 'evil.example/x', '' ] as $path ) {
			$this->assertSame( '', $site_url->invoke( null, $path ), $path );
		}
		$this->assertSame( 'https://example.test/story/', $site_url->invoke( null, '/story/' ) );
	}

	public function testRangesAndFreshness(): void {
		$this->assertSame( [ 'startDate' => '6daysAgo', 'endDate' => 'today' ], Explorer::dateRange( '7d' ), 'Seven days including today.' );
		$this->assertSame( [ 'startDate' => '29daysAgo', 'endDate' => 'today' ], Explorer::dateRange( '30d' ) );
		$this->assertSame( [ 'startDate' => 'yesterday', 'endDate' => 'yesterday' ], Explorer::dateRange( 'yesterday' ) );
		$this->assertSame( Explorer::dateRange( '7d' ), Explorer::dateRange( 'nonsense' ) );
		$oct21 = (int) strtotime( '2026-10-21 15:00:00 UTC' );
		$this->assertSame( [ 'startDate' => '2026-10-01', 'endDate' => 'today' ], Explorer::dateRange( 'mtd', 'America/Chicago', $oct21 ), 'Month to date: from the 1st (GA4 has no name for it).' );
		$nov1 = (int) strtotime( '2026-11-01 03:00:00 UTC' ); // Still October 31 in Chicago.
		$this->assertSame( '2026-10-01', Explorer::dateRange( 'mtd', 'America/Chicago', $nov1 )['startDate'], 'On the property\'s clock, not UTC\'s.' );
		$this->assertSame( (int) strtotime( '2026-10-01 00:00:00 America/Chicago' ), Explorer::rangeStart( 'mtd', 'America/Chicago', $oct21 ), 'Its period begins at the property\'s midnight on the 1st.' );
		$this->assertSame( (int) strtotime( '2026-10-01 00:00:00 America/Chicago' ), Explorer::rangeStart( 'mtd', 'America/Chicago', (int) strtotime( '2026-10-01 05:00:00 UTC' ) ), 'On the 1st itself: from that midnight.' );
		$this->assertSame( [ 600, 300, 3600, 3600 ], [ Explorer::ttl( 'today' ), Explorer::ttl( '6h' ), Explorer::ttl( 'yesterday' ), Explorer::ttl( '30d' ) ] );
	}

	public function testPageTitlesMatchTheirPosts(): void {
		$posts = [
			10 => 'OUTRAGEOUS: City Barred Man – Because He Was Homeschooled (VIDEO)',
			11 => 'AOC\'s Prior Comments on Elon Musk Come Back',
			12 => 'Trump',
			13 => 'Trump Responds',
			14 => 'Trump Responds After Elon Musk Unveils Flying Tesla Roadster',
			15 => 'Fish &amp; Chips Tax',
			16 => 'Border Report * Part Two',
			17 => 'Border Report',
			18 => 'WATCH',
			19 => 'Biden Regime',
			20 => 'Big Story Today',
		];
		$links = Explorer::linkTitles(
			[
				'OUTRAGEOUS: City Barred Man – Because He Was Homeschooled (VIDEO) * The Gateway Pundit * by Mike LaChance',
				'AOC’s Prior Comments on Elon Musk Come Back * The Gateway Pundit * by Jim Hoft',
				'(VIDEO) Trump Responds After Elon Musk Unveils Flying Tesla Roadster | Site',
				'Trump Responds After Elon Musk Unveils Flying Tesla Roadster * Site',
				'Trump Responds Badly To Nothing',
				'Trump',
				'Fish & Chips Tax — Site',
				'An older story * Site',
				'Unknown * Site',
				'Border Report * Part Two * Site',
				'Border Report * Site',
				'WATCH: A Different Story * Site',
				'Biden Regime-Linked NGO * Site',
				'Big Story Today: The Sequel * Site',
			],
			$posts,
			[ 'An older story * Site' => '/2025/01/older/', 'Big Story Today: The Sequel * Site' => '/sequel/' ]
		);
		$this->assertSame( [ 'id' => 10 ], $links['OUTRAGEOUS: City Barred Man – Because He Was Homeschooled (VIDEO) * The Gateway Pundit * by Mike LaChance'], 'A dash inside the title doesn\'t cut it short.' );
		$this->assertSame( [ 'id' => 11 ], $links['AOC’s Prior Comments on Elon Musk Come Back * The Gateway Pundit * by Jim Hoft'], 'Curly and straight apostrophes match.' );
		$this->assertArrayNotHasKey( '(VIDEO) Trump Responds After Elon Musk Unveils Flying Tesla Roadster | Site', $links, 'The title must start the page title.' );
		$this->assertSame( [ 'id' => 14 ], $links['Trump Responds After Elon Musk Unveils Flying Tesla Roadster * Site'], 'The longest title wins.' );
		$this->assertArrayNotHasKey( 'Trump Responds Badly To Nothing', $links, 'A prefix needs a separator after it.' );
		$this->assertSame( [ 'id' => 12 ], $links['Trump'], 'Short titles match only exactly.' );
		$this->assertSame( [ 'id' => 15 ], $links['Fish & Chips Tax — Site'], 'Entities decoded; a spaced dash separates.' );
		$this->assertSame( [ 'path' => '/2025/01/older/' ], $links['An older story * Site'], 'Older posts: GA4\'s own title → path.' );
		$this->assertArrayNotHasKey( 'Unknown * Site', $links );
		$this->assertSame( [ 'id' => 16 ], $links['Border Report * Part Two * Site'], 'The longest matching title wins, whatever the order.' );
		$this->assertSame( [ 'id' => 17 ], $links['Border Report * Site'] );
		$this->assertArrayNotHasKey( 'WATCH: A Different Story * Site', $links, 'A short title is no prefix: "WATCH" isn\'t every "WATCH: …" story.' );
		$this->assertArrayNotHasKey( 'Biden Regime-Linked NGO * Site', $links, 'A hyphen without spaces is part of a word, not a separator.' );
		$this->assertSame( [ 'id' => 20, 'path' => '/sequel/' ], $links['Big Story Today: The Sequel * Site'], 'Both come back, so the caller can prefer the GA4 path.' );
	}

	// --- Queries, through the fake Google -----------------------------------

	public function testTopPostsBatchesTitlesAndFiguresAndServesTheCopy(): void {
		$this->answer(
			[
				'pagePath' => [ 'rows' => [ self::row( [ '/a/' ], [ 5, 2, 20 ] ) ], 'metadata' => [ 'dataLossFromOtherRow' => true, 'timeZone' => self::NY ] ],
			]
		);
		$this->report = function ( $request ) {
			$titles = 2 === count( $request['dimensions'] );
			return $titles
				? [ 'rows' => [ self::row( [ '/a/', 'A' ], [ 5 ] ) ] ]
				: [ 'rows' => [ self::row( [ '/a/' ], [ 5, 2, 20 ] ) ], 'metadata' => [ 'dataLossFromOtherRow' => true, 'timeZone' => self::NY ] ];
		};
		$first = $this->explorer()->topPosts( 'today' );
		$this->assertSame( [ 'path' => '/a/', 'title' => 'A', 'views' => 5, 'users' => 2, 'engagement' => 10.0 ], $first['data']['rows'][0] );
		$this->assertArrayHasKey( 'through', $first['data'], 'Where its figures end, for the live report to top up from.' );
		$this->assertCount( 1, $first['notes'] );
		$this->assertNull( $first['error'] );
		$this->assertSame( self::NY, $first['tz'] );
		$this->assertStringEndsWith( '/properties/123:batchRunReports', $this->calls[0]['url'] );
		[ $titles, $figures ] = $this->calls[0]['body']['requests'];
		$this->assertSame( [ [ 'startDate' => 'today', 'endDate' => 'today' ] ], $figures['dateRanges'] );
		$this->assertSame( [ 'pagePath', 'pageTitle' ], array_column( $titles['dimensions'], 'name' ) );
		$this->assertSame( [ 'screenPageViews' ], array_column( $titles['metrics'], 'name' ) );
		$this->assertSame( [ 'pagePath' ], array_column( $figures['dimensions'], 'name' ) );
		$this->assertSame( [ 'screenPageViews', 'activeUsers', 'userEngagementDuration' ], array_column( $figures['metrics'], 'name' ), 'Metric order is what pages() reads.' );
		$this->assertSame( [ 500, 250 ], [ $titles['limit'], $figures['limit'] ] );
		$this->assertSame( 'screenPageViews', $figures['orderBys'][0]['metric']['metricName'] );

		$asked = count( $this->calls );
		$this->explorer()->topPosts( 'today' );
		$this->assertCount( $asked, $this->calls, 'Fresh copy served.' );
		$yesterday = $this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( $asked + 1, $this->calls, 'Each range has its own copy.' );
		$this->assertSame( 0, $yesterday['data']['through'], 'A finished day: nothing to top up.' );
	}

	public function testDayRangesBelongToThePropertysDay(): void {
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/a/' ], [ 5, 2, 20 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ];
		$this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( 1, $this->calls );
		foreach ( $this->copies() as $key => $entry ) {
			$this->assertSame( gmdate( 'Ymd' ), $entry['day'] );
			$this->transients[ $key ]['day'] = '20000101'; // Fetched before the property's midnight.
		}
		$this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( 2, $this->calls, 'Another day\'s copy is never served as fresh.' );

		foreach ( $this->copies() as $key => $entry ) {
			$this->transients[ $key ]['day'] = '20000101';
		}
		$this->google = static fn() => [ 500, [ 'error' => [ 'code' => 500, 'message' => 'Backend error' ] ] ];
		$failed       = $this->explorer()->topPosts( 'yesterday' );
		$this->assertNull( $failed['data'], '…nor as the fallback when Google fails.' );
		$this->assertFalse( $failed['stale'] );
	}

	public function testYesterdayIsFlaggedWhileGoogleIsStillProcessingIt(): void {
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
		// A property where it is about 3 am now (the check applies in the hours after its midnight).
		$offset = 3 - (int) gmdate( 'G' );
		$offset = $offset < -12 ? $offset + 24 : ( $offset > 14 ? $offset - 24 : $offset );
		$tz     = $offset >= 0 ? 'Etc/GMT-' . $offset : 'Etc/GMT+' . ( -$offset );
		$day    = ( new \DateTimeImmutable( 'now', new \DateTimeZone( $tz ) ) )->modify( '-1 day' )->format( 'Ymd' );
		$ends   = gmdate( 'g:i a', \DateTimeImmutable::createFromFormat( '!YmdH', $day . '21', new \DateTimeZone( $tz ) )->getTimestamp() );
		$through      = '20';
		$this->report = static function ( $request ) use ( $day, $tz, &$through ) {
			if ( 'dateHour' !== ( $request['dimensions'][0]['name'] ?? '' ) ) {
				return [ 'rows' => [] ];
			}
			$rows = [];
			foreach ( range( 0, (int) $through ) as $h ) {
				$rows[] = self::row( [ $day . sprintf( '%02d', $h ) ], [ 1000 ] );
			}
			return [ 'rows' => $rows, 'metadata' => [ 'timeZone' => $tz ] ];
		};
		$top = $this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( 1, $this->calls, 'Yesterday\'s hours ride in the same batch: no extra request.' );
		$requests = $this->calls[0]['body']['requests'];
		$this->assertSame( [ 'dateHour' ], array_column( end( $requests )['dimensions'], 'name' ) );
		$this->assertSame( [ [ 'startDate' => 'yesterday', 'endDate' => 'yesterday' ] ], end( $requests )['dateRanges'] );
		$this->assertStringContainsString( 'hasn\'t finished processing yesterday yet; its figures end at ' . $ends, implode( ' ', $top['notes'] ), 'Through 20:00 → ends at 9 pm the property\'s time.' );

		$this->age( 700 );
		$this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( 2, $this->calls, 'An unfinished yesterday is kept ten minutes, not an hour…' );
		$this->age( 400 );
		$through = '23';
		$top     = $this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( 2, $this->calls, '…even when nobody has opened "Last 6 hours" (no other copy decides it).' );
		$this->age( 700 );
		$top = $this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( 3, $this->calls );
		$this->assertSame( [], $top['notes'], 'Finished: no note…' );
		$this->age( 700 );
		$this->explorer()->topPosts( 'yesterday' );
		$this->assertCount( 3, $this->calls, '…and kept the full hour.' );

		$this->transients = [];
		$through          = '20';
		$sources          = $this->explorer()->sources( 'yesterday' );
		$this->assertCount( 5, end( $this->calls )['body']['requests'], 'Traffic sources: four breakdowns + the hours.' );
		$this->assertStringContainsString( 'hasn\'t finished processing yesterday', implode( ' ', $sources['notes'] ) );
		$this->assertStringNotContainsString( 'finished processing', implode( ' ', $this->explorer()->topPosts( 'today' )['notes'] ), 'Only Yesterday asks.' );
	}

	public function testYesterdaysLastHourCountsOnlyOnceItHasRealViewsAndOnlyAfterMidnight(): void {
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
		$check  = new \ReflectionMethod( Explorer::class, 'checkYesterday' );
		$out    = [ 'data' => [], 'notes' => [], 'tz' => 'UTC' ];
		$hourly = static fn( array $views ) => [ 'rows' => array_map( static fn( $h, $v ) => self::row( [ '20261016' . $h ], [ $v ] ), array_keys( $views ), $views ), 'metadata' => [ 'timeZone' => 'UTC' ] ];
		$at     = static fn( string $when ) => ( new \DateTimeImmutable( $when, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();

		$filling = $check->invoke( null, $out, $hourly( [ '21' => 40000, '22' => 40000, '23' => 3000 ] ), $at( '2026-10-17 00:15' ) );
		$this->assertStringContainsString( 'its figures end at 11:00 pm', implode( ' ', $filling['notes'] ), '23:00 with a fraction of 22:00\'s views is still filling in.' );
		$this->assertSame( 600, $filling['ttl'] );

		$done = $check->invoke( null, $out, $hourly( [ '21' => 40000, '22' => 40000, '23' => 38000 ] ), $at( '2026-10-17 00:15' ) );
		$this->assertSame( [], $done['notes'] );
		$this->assertArrayNotHasKey( 'ttl', $done );

		$small = $check->invoke( null, $out, $hourly( [ '22' => 9, '23' => 4 ] ), $at( '2026-10-17 00:15' ) );
		$this->assertSame( [], $small['notes'], 'A handful of views: 4 after 9 is just a quiet hour, not one still filling in.' );
		$later = $check->invoke( null, $out, $hourly( [ '22' => 40000, '23' => 3000 ] ), $at( '2026-10-17 03:00' ) );
		$this->assertSame( [], $later['notes'], 'By 3 am a small 11 pm hour is what it was.' );
		$missing = $check->invoke( null, $out, $hourly( [ '21' => 40000, '22' => 40000 ] ), $at( '2026-10-17 03:00' ) );
		$this->assertStringContainsString( 'its figures end at 11:00 pm', implode( ' ', $missing['notes'] ), 'No 11 pm hour at all yet, before 8 am: still waiting for it.' );

		$quiet = $check->invoke( null, $out, $hourly( [ '20' => 3, '21' => 2 ] ), $at( '2026-10-17 14:00' ) );
		$this->assertSame( [], $quiet['notes'], 'In the afternoon, a missing 23:00 means nobody visited — not that Google is behind.' );
		$this->assertArrayNotHasKey( 'ttl', $quiet );
	}

	public function testAStoredWaitEndsWhenGoogleIsBackEarly(): void {
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		$answers      = $this->google;
		$this->google = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ];
		$this->explorer()->topPosts( 'today' ); // Google fails: the client pauses.
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( str_ends_with( $key, '_e' ) ) {
				unset( $this->transients[ $key ] );
			}
		}
		$held = $this->explorer()->topPosts( 'today' );
		$this->assertSame( 'precision_analytics_backoff', $held['error']->get_error_code(), 'While paused, the report stores the wait.' );
		$calls = count( $this->calls );

		// Test connection succeeds and lifts the client's pause.
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( str_starts_with( $key, 'precision_analytics_cb_' ) ) {
				unset( $this->transients[ $key ] );
			}
		}
		$this->google = $answers;
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/a/' ], [ 5, 2, 20 ] ) ] ];
		$back         = $this->explorer()->topPosts( 'today' );
		$this->assertNull( $back['error'], 'The stored "waits N more seconds" doesn\'t outlive the pause.' );
		$this->assertGreaterThan( $calls, count( $this->calls ) );
		// During an outage Live's Realtime pause runs too; lifting the core pause frees core reports anyway.
		$this->google = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ];
		$this->transients = [];
		$this->explorer()->topPosts( 'today' );
		$this->explorer()->live();
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( str_ends_with( $key, '_e' ) ) {
				unset( $this->transients[ $key ] );
			}
		}
		$this->assertSame( 'precision_analytics_backoff', $this->explorer()->topPosts( 'today' )['error']->get_error_code() );
		$this->assertSame( 'precision_analytics_backoff', $this->explorer()->live()['error']->get_error_code() );
		unset( $this->transients[ 'precision_analytics_cb_' . md5( 'core|123|pa@p.iam.gserviceaccount.com|service_account' ) ] ); // Test connection.
		$this->assertCount( 1, array_filter( array_keys( $this->transients ), static fn( $k ) => str_starts_with( $k, 'precision_analytics_cb_' ) ), 'Realtime still paused.' );
		$this->google = $answers;
		$this->assertNull( $this->explorer()->topPosts( 'today' )['error'], 'Core reports aren\'t held by Live\'s pause.' );
		$this->assertSame( 'precision_analytics_backoff', $this->explorer()->live()['error']->get_error_code(), 'Live waits for its own.' );
	}

	public function testOnlyAWaitEndsEarlyOtherErrorsRunTheirCourse(): void {
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'url_to_postid' )->justReturn( 0 );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new WP_Post( [ 'ID' => (int) $id, 'post_status' => 'publish' ] ) );
		Functions\when( 'get_permalink' )->alias( static fn( $post ) => 'https://example.test/p' . ( is_object( $post ) ? $post->ID : $post ) . '/' );
		$answers      = $this->google;
		$this->google = static fn() => [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'no' ] ] ];
		$this->explorer()->topPosts( 'today' );
		$this->explorer()->postViews( [ 5 ] );
		$calls        = count( $this->calls );
		$this->google = $answers; // Access restored, but nothing lifted a pause: the stored errors stand for their minute.
		$this->assertSame( 'precision_analytics_no_access', $this->explorer()->topPosts( 'today' )['error']->get_error_code() );
		$this->assertCount( $calls, $this->calls );

		// The Views column's wait ends early too.
		$this->transients = [];
		$this->google     = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ];
		Functions\when( 'get_post' )->alias( static fn( $id ) => new WP_Post( [ 'ID' => (int) $id, 'post_status' => 'publish' ] ) );
		Functions\when( 'get_permalink' )->alias( static fn( $post ) => 'https://example.test/p' . ( is_object( $post ) ? $post->ID : $post ) . '/' );
		$this->explorer()->postViews( [ 5 ] );
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( str_starts_with( $key, 'precision_analytics_pv_e_' ) ) {
				unset( $this->transients[ $key ] );
			}
		}
		$this->assertSame( 'precision_analytics_backoff', $this->explorer()->postViews( [ 5 ] )['error']->get_error_code() );
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( str_starts_with( $key, 'precision_analytics_cb_' ) ) {
				unset( $this->transients[ $key ] );
			}
		}
		$this->google = $answers;
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/p5/' ], [ 42 ] ) ] ];
		$this->assertNull( $this->explorer()->postViews( [ 5 ] )['error'] );
	}

	public function testAFailedRefreshServesTheLastCopyAndPausesRetries(): void {
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/a/' ], [ 5, 2, 20 ] ) ] ];
		$this->explorer()->topPosts( '30d' );
		$this->assertContains( 86400, $this->ttls, 'A good copy is kept a day, as the fallback.' );
		$this->age( 7200 ); // Two hours old: due a refresh.
		$this->google = static fn() => [ 500, [ 'error' => [ 'code' => 500, 'message' => 'Backend error' ] ] ];
		$stale        = $this->explorer()->topPosts( '30d' );
		$this->assertTrue( $stale['stale'] );
		$this->assertSame( '/a/', $stale['data']['rows'][0]['path'], 'The last good copy.' );
		$this->assertStringContainsString( 'Backend error', $stale['error']->get_error_message() );
		$pauses = array_filter( $this->ttls, static fn( $ttl, $name ) => str_starts_with( $name, 'precision_analytics_x_' ) && str_ends_with( $name, '_e' ), ARRAY_FILTER_USE_BOTH );
		$this->assertSame( [ 60 ], array_values( $pauses ), 'Retries pause a minute.' );

		$asked = count( $this->calls );
		$again = $this->explorer()->topPosts( '30d' );
		$this->assertCount( $asked, $this->calls, 'Paused: no new request.' );
		$this->assertTrue( $again['stale'] );

		$this->transients = [];
		$none             = $this->explorer()->topPosts( '30d' );
		$this->assertNull( $none['data'] );
		$this->assertFalse( $none['stale'] );
		$this->assertInstanceOf( WP_Error::class, $none['error'] );
	}

	public function testABusyGooglePausesOnlySeconds(): void {
		$this->google = static fn() => [ 429, [ 'error' => [ 'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted concurrent requests quota.' ] ] ];
		$result       = $this->explorer()->topPosts( 'today' );
		$this->assertSame( 'precision_analytics_busy', $result['error']->get_error_code() );
		$pauses = array_filter( $this->ttls, static fn( $ttl, $name ) => str_starts_with( $name, 'precision_analytics_x_' ) && str_ends_with( $name, '_e' ), ARRAY_FILTER_USE_BOTH );
		$this->assertSame( [ 15 ], array_values( $pauses ) );
	}

	public function testOneRefreshAtATime(): void {
		$this->persistent = true;
		$this->explorer()->live();
		$this->assertCount( 3, array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) ) );
		$this->age( 120 );

		$other        = null;
		$inner        = $this->report;
		$this->report = function ( $request ) use ( &$other, $inner ) {
			if ( null === $other ) {
				$other = $this->explorer()->live(); // Another request, mid-refresh.
			}
			return $inner( $request );
		};
		$this->google = function ( $url, $body ) {
			return [ 200, ( $this->report )( $body ) ];
		};
		$this->explorer()->live();
		$realtime = array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) );
		$this->assertCount( 6, $realtime, 'The second request asked Google nothing.' );
		$this->assertIsArray( $other['data'], 'It showed the copy it had.' );
		$this->assertNull( $other['error'] );
		$this->assertSame( [], array_filter( array_keys( $this->objectCache ), static fn( $k ) => str_ends_with( $k, '_lock' ) ), 'The lock is released.' );
	}

	public function testHomepageTitlesFallBackToYesterdayJustAfterMidnight(): void {
		$today        = [];
		$this->report = static function ( $request ) use ( &$today ) {
			if ( 'pageTitle' !== ( $request['dimensions'][0]['name'] ?? '' ) ) {
				return [ 'rows' => [] ];
			}
			return [ 'rows' => 'today' === $request['dateRanges'][0]['startDate'] ? $today : [ self::row( [ 'The Site • Home' ], [ 500 ] ) ] ];
		};
		$titles = new \ReflectionMethod( Explorer::class, 'homeTitles' );
		$this->assertSame( [ 'The Site • Home' ], $titles->invoke( $this->explorer() ), 'Google has nothing for today yet: yesterday\'s titles.' );
		$this->assertSame( [ 'today', 'yesterday' ], array_map( static fn( $r ) => $r['dateRanges'][0]['startDate'], $this->requestsFor( 'pageTitle' ) ) );
		$this->age( 300 );
		$titles->invoke( $this->explorer() );
		$this->assertCount( 2, $this->calls, 'Kept for now…' );
		$this->age( 400 );
		$today = [ self::row( [ 'The Site • Home' ], [ 50 ] ) ];
		$titles->invoke( $this->explorer() );
		$this->assertCount( 3, $this->calls, '…but asked again after ten minutes, not six hours.' );
		$this->age( 3600 );
		$titles->invoke( $this->explorer() );
		$this->assertCount( 3, $this->calls, 'Today\'s titles are kept the full six hours.' );
	}

	public function testLiveUsesTheRealtimeApiAndStoredCopiesOfTheRest(): void {
		$this->report = static fn( $request ) => [
			'rows' => match ( $request['dimensions'][0]['name'] ?? '' ) {
				'minutesAgo'        => [ self::row( [ '00' ], [ 3 ] ) ],
				'pageTitle'         => [ self::row( [ 'The Site • Home' ], [ 500 ] ) ],
				'unifiedScreenName' => [ self::row( [ 'The Site • Home' ], [ 9, 9 ] ), self::row( [ 'A story' ], [ 2, 2 ] ) ],
				default             => [],
			},
		];
		$live     = $this->explorer()->live();
		$realtime = array_values( array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) ) );
		$this->assertCount( 3, $realtime );
		$this->assertSame( [ [ 'activeUsers' ], [ 'activeUsers', 'screenPageViews' ], [ 'activeUsers' ] ], array_map( static fn( $c ) => array_column( $c['body']['metrics'], 'name' ), $realtime ) );
		$this->assertSame( [ 'minutesAgo', 'unifiedScreenName', 'deviceCategory' ], array_map( static fn( $c ) => $c['body']['dimensions'][0]['name'], $realtime ) );
		$this->assertCount( 4, $this->calls, 'Plus the homepage\'s titles — and no 6-hour report (Live reads its stored copy only).' );
		$home = $this->requestsFor( 'pageTitle' )[0];
		$this->assertSame( [ 'fieldName' => 'pagePath', 'inListFilter' => [ 'values' => [ '/' ] ] ], $home['dimensionFilter']['filter'] );
		$this->assertSame( [ [ 'startDate' => 'today', 'endDate' => 'today' ] ], $home['dateRanges'] );
		$this->assertSame( [ 'TOTAL' ], $home['metricAggregations'] );
		$this->assertSame( 3, $live['data']['minutes'][0] );
		$this->assertSame( [ 'A story' ], array_column( $live['data']['pages'], 'title' ), 'The homepage is left out by its GA4 title.' );

		foreach ( $this->copies() as $key => $entry ) {
			if ( isset( $entry['data']['active'] ) ) {
				unset( $this->transients[ $key ] ); // The minute is up.
			} else {
				$this->transients[ $key ]['fetched'] -= 7200; // Two hours on.
			}
		}
		$this->explorer()->live();
		$this->assertCount( 1, $this->requestsFor( 'pageTitle' ), 'Homepage titles come from their six-hour copy.' );
		$this->assertCount( 7, $this->calls );
	}

	public function testAStoryCantBeHiddenBehindTheHomepage(): void {
		$this->recentPosts = [ 31 => 'Big Story', 32 => 'Example Site Store' ];
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://example.test/?p=' . $id );
		Functions\when( 'url_to_postid' )->justReturn( 0 );
		$this->report = static fn( $request ) => [
			'rows'   => match ( $request['dimensions'][0]['name'] ?? '' ) {
				// "/" recorded under the real homepage title and (spoofed, with a real share) a story's.
				'pageTitle'         => [ self::row( [ 'Example Site • Home' ], [ 700 ] ), self::row( [ 'Big Story * Example Site' ], [ 300 ] ) ],
				'unifiedScreenName' => [ self::row( [ 'Example Site • Home' ], [ 50, 50 ] ), self::row( [ 'Big Story * Example Site' ], [ 40, 40 ] ) ],
				default             => [],
			},
			'totals' => [ [ 'metricValues' => [ [ 'value' => '1000' ] ] ] ],
		];
		$titles = array_column( $this->explorer()->live()['data']['pages'], 'title' );
		$this->assertSame( [ 'Big Story * Example Site' ], $titles, 'The story stays; the homepage — whose title a post called "Example Site Store" can\'t claim — stays hidden.' );
	}

	public function testLiveLinksTitlesToPostsAndGa4Paths(): void {
		$this->recentPosts = [ 21 => 'Fresh story' ];
		Functions\when( 'home_url' )->justReturn( 'https://e.test' );
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://e.test/?p=' . ( is_object( $id ) ? $id->ID : $id ) );
		Functions\when( 'url_to_postid' )->justReturn( 0 );
		$this->report = static fn( $request ) => [
			'rows' => match ( $request['dimensions'][0]['name'] ?? '' ) {
				'unifiedScreenName' => [ self::row( [ 'Fresh story * Site' ], [ 5, 5 ] ), self::row( [ 'Older story * Site' ], [ 3, 3 ] ), self::row( [ 'Off-site story' ], [ 2, 2 ] ), self::row( [ 'Mystery' ], [ 1, 1 ] ) ],
				'dateHour'          => [ self::row( [ '2026101613' ], [ 1000 ] ) ],
				'pagePath'          => 2 === count( $request['dimensions'] )
					? [ self::row( [ '/older/', 'Older story * Site' ], [ 50 ] ), self::row( [ '@evil.example/x', 'Off-site story' ], [ 40 ] ) ]
					: [ self::row( [ '/older/' ], [ 50, 40, 400 ] ), self::row( [ '@evil.example/x' ], [ 40, 30, 300 ] ) ],
				default             => [],
			},
		];
		$this->explorer()->recentHours(); // Top posts' 6 hours have been viewed: their titles are stored.
		$pages = array_column( $this->explorer()->live()['data']['pages'], 'url', 'title' );
		$this->assertSame( [ 'Fresh story * Site' => 'https://e.test/?p=21', 'Older story * Site' => 'https://e.test/older/', 'Off-site story' => '', 'Mystery' => '' ], $pages, 'A GA4 path that isn\'t a path on this site never becomes a link.' );
		$this->assertSame( 'post', $GLOBALS['wpdb']->prepared[0], 'Public post types…' );
		$this->assertNotContains( 'attachment', $GLOBALS['wpdb']->prepared, '…without attachments.' );
		$this->assertSame( [ 21 => 'Fresh story' ], $this->transients['precision_analytics_recent_titles'] );
		$this->assertSame( 300, $this->ttls['precision_analytics_recent_titles'], 'Recent titles kept five minutes.' );
	}

	public function testTheGa4PathWinsWhenItLeadsToADifferentPost(): void {
		$this->recentPosts = [ 21 => 'Big Story Today' ];
		Functions\when( 'get_permalink' )->alias( static fn( $p ) => 'https://example.test/?p=' . ( is_object( $p ) ? $p->ID : $p ) );
		Functions\when( 'url_to_postid' )->alias( static fn( $url ) => str_ends_with( $url, '/sequel/' ) ? 30 : 0 );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new WP_Post( [ 'ID' => (int) $id, 'post_status' => 'publish' ] ) );
		$this->report = static fn( $request ) => [
			'rows' => match ( $request['dimensions'][0]['name'] ?? '' ) {
				'unifiedScreenName' => [ self::row( [ 'Big Story Today: The Sequel * Site' ], [ 5, 5 ] ) ],
				'dateHour'          => [ self::row( [ '2026101613' ], [ 1000 ] ) ],
				'pagePath'          => 2 === count( $request['dimensions'] ) ? [ self::row( [ '/sequel/', 'Big Story Today: The Sequel * Site' ], [ 50 ] ) ] : [ self::row( [ '/sequel/' ], [ 50, 40, 400 ] ) ],
				default             => [],
			},
		];
		$this->explorer()->recentHours();
		$this->assertSame( 'https://example.test/?p=30', $this->explorer()->live()['data']['pages'][0]['url'] );
	}

	public function testLastSixHoursIsTheSixHoursBeforeNowWithTheHoursGoogleHas(): void {
		$label = static fn( int $ago ): string => Explorer::hourLabel( time() - $ago * 3600, self::NY );
		// Google has up to two hours ago; the hour after that is still filling in.
		$this->report = static fn( $request ) => match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
			'1dateHour' => [ 'rows' => [ self::row( [ $label( 3 ) ], [ 1000 ] ), self::row( [ $label( 2 ) ], [ 1000 ] ), self::row( [ $label( 1 ) ], [ 200 ] ) ], 'metadata' => [ 'timeZone' => self::NY ] ],
			'2pagePath' => [ 'rows' => [ self::row( [ '/b/', 'B' ], [ 400 ] ), self::row( [ '/a/', 'A' ], [ 900 ] ) ] ],
			'1pagePath' => [ 'rows' => [ self::row( [ '/b/' ], [ 400, 300, 300 ] ), self::row( [ '/a/' ], [ 900, 500, 1000 ] ) ] ],
			default     => [ 'rows' => [] ],
		};
		$top = $this->explorer()->topPosts( '6h' );
		$this->assertCount( 2, $this->calls, 'The hours, then those hours\' pages.' );
		$this->assertSame( [ 'dateHour' ], array_column( $this->calls[0]['body']['dimensions'], 'name' ) );
		$this->assertSame( self::NY, $this->options[ Reports::TIME_ZONE_OPTION ] ?? null, 'The property\'s zone is remembered for the synced hour windows.' );
		[ $titles, $figures ] = $this->calls[1]['body']['requests'];
		$hours = [ $label( 2 ), $label( 3 ), $label( 4 ), $label( 5 ) ];
		$this->assertSame( $hours, $figures['dimensionFilter']['filter']['inListFilter']['values'], 'Of the six hours before now, the ones Google has — not the one still filling in.' );
		$this->assertSame( $hours, $titles['dimensionFilter']['filter']['inListFilter']['values'] );
		$this->assertSame( [ '/a/', '/b/' ], array_column( $top['data']['rows'], 'path' ) );
		$this->assertSame( [ 'A', 500 ], [ $top['data']['rows'][0]['title'], $top['data']['rows'][0]['users'] ] );
		$this->assertSame( Explorer::hourStart( $label( 2 ), self::NY ) + 3600, $top['data']['through'], 'Google\'s figures end there; its live report goes on from there.' );
		$this->assertSame( Explorer::hourStart( $label( 5 ), self::NY ), $top['data']['from'], 'The window: from the hour five hours ago, until now.' );

		// Google is further behind than the window: no pages to ask for — the live report has all of it.
		$this->transients = [];
		$this->calls      = [];
		$this->report     = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $label( 9 ) ], [ 1000 ] ), self::row( [ $label( 8 ) ], [ 900 ] ) ], 'metadata' => [ 'timeZone' => self::NY ] ]
			: [ 'rows' => [] ];
		$late = $this->explorer()->topPosts( '6h' );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( [ [], [] ], [ $late['data']['rows'], $late['data']['hours'] ] );
		$this->assertSame( $late['data']['from'], $late['data']['through'] );
	}

	public function testSourcesAsksFourBreakdownsInOneBatch(): void {
		$this->report = static fn( $request ) => 'sessionDefaultChannelGroup' === $request['dimensions'][0]['name'] ? [ 'rows' => [ self::row( [ 'Organic Search' ], [ 10, 9, 20 ] ) ] ] : [ 'rows' => [] ];
		$data         = $this->explorer()->sources( 'yesterday' )['data'];
		$this->assertCount( 1, $this->calls );
		$requests = array_slice( $this->calls[0]['body']['requests'], 0, 4 ); // The fifth is yesterday's hours.
		$this->assertSame( [ [ 'sessionDefaultChannelGroup' ], [ 'sessionSource', 'sessionMedium' ], [ 'deviceCategory' ], [ 'country' ] ], array_map( static fn( $r ) => array_column( $r['dimensions'], 'name' ), $requests ) );
		foreach ( $requests as $request ) {
			$this->assertSame( [ 'sessions', 'activeUsers', 'screenPageViews' ], array_column( $request['metrics'], 'name' ), 'Metric order is what table() reads.' );
			$this->assertSame( 'sessions', $request['orderBys'][0]['metric']['metricName'] );
			$this->assertSame( [ 'TOTAL' ], $request['metricAggregations'] );
		}
		$this->assertSame( [ 20, 15, 10, 15 ], array_column( $requests, 'limit' ) );
		$this->assertSame( 'Organic Search', $data['channels']['rows'][0]['name'] );
		$this->assertSame( [], $data['countries']['rows'] );
	}

	public function testTrafficSourcesOverTheLastSixHours(): void {
		$this->report = static fn( $request ) => match ( $request['dimensions'][0]['name'] ?? '' ) {
			'dateHour'                   => [ 'rows' => [ self::row( [ '2026101612' ], [ 1000 ] ), self::row( [ '2026101613' ], [ 900 ] ) ], 'metadata' => [ 'timeZone' => self::NY ] ],
			'sessionDefaultChannelGroup' => [ 'rows' => [ self::row( [ 'Direct' ], [ 4, 4, 8 ] ) ] ],
			default                      => [ 'rows' => [] ],
		};
		$data = $this->explorer()->sources( 'nonsense' )['data'];
		$this->assertSame( 'Direct', $data['channels']['rows'][0]['name'], 'Last 6 hours by default.' );
		$hours = [ '2026101613', '2026101612', '2026101611', '2026101610', '2026101609', '2026101608' ];
		$this->assertSame( [ '2026101613', self::NY, $hours ], [ $data['anchor'], $data['timezone'], $data['hours'] ], 'The window is stored with the tables.' );
		$channel = $this->requestsFor( 'sessionDefaultChannelGroup' )[0];
		$this->assertSame( [ 'fieldName' => 'dateHour', 'inListFilter' => [ 'values' => $hours ] ], $channel['dimensionFilter']['filter'] );
		$this->assertSame( [ [ 'startDate' => '2026-10-16', 'endDate' => '2026-10-16' ] ], $channel['dateRanges'], 'Only the day those hours are on (less for Google to sample).' );
		$filter = new \ReflectionMethod( Explorer::class, 'hoursFilter' );
		$this->assertSame( [ [ 'startDate' => '2026-10-16', 'endDate' => '2026-10-17' ] ], $filter->invoke( null, [ '2026101702', '2026101701', '2026101700', '2026101623' ] )['dateRanges'], 'Across midnight: both days.' );
		$before = count( $this->calls );
		$this->assertIsArray( $this->explorer()->topPosts( 'nonsense' )['data'] );
		$this->assertCount( $before, $this->calls, 'Top posts reads the same hours copy: no new request.' );

		$this->transients = [];
		$this->calls      = [];
		$this->report     = static fn() => [ 'rows' => [] ];
		$empty            = $this->explorer()->sources( '6h' );
		$this->assertSame( [], $empty['data']['channels']['rows'], 'No hours yet: empty, not an error.' );
		$this->assertNull( $empty['error'] );
		$this->assertCount( 1, $this->calls );
	}

	public function testSourcesSaySoWhenTheHoursCantBeRefreshed(): void {
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ '2026101613' ], [ 1000 ] ) ] ]
			: [ 'rows' => [] ];
		$this->explorer()->recentHours();
		$this->age( 82800 ); // Last night's hours.
		$this->calls  = [];
		$this->google = static fn( $url ) => str_ends_with( $url, ':runReport' )
			? [ 429, [ 'error' => [ 'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Exhausted concurrent requests quota.' ] ] ]
			: [ 200, [ 'reports' => [ [], [], [], [] ] ] ];
		$result = $this->explorer()->sources( '6h' );
		$this->assertInstanceOf( WP_Error::class, $result['error'] );
		$this->assertSame( [], array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':batchRunReports' ) ), 'No tables for old hours.' );
	}

	public function testPostViewsKeepsEachPathsCount(): void {
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => [ 11 => 'https://e.test/one/', 12 => 'https://e.test/two/', 13 => 'https://e.test/one/', 14 => 'https://e.test/four/' ][ $id ] ?? false );
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/one/' ], [ 42 ] ) ], 'metadata' => [ 'subjectToThresholding' => true ] ];
		$paths        = fn() => array_values( array_filter( $this->calls, static fn( $c ) => 'pagePath' === ( $c['body']['dimensions'][0]['name'] ?? '' ) ) );
		$result       = $this->explorer()->postViews( [ 12, 11, 13, 11, 99 ] );
		ksort( $result['views'] );
		$this->assertSame( [ 11 => 42, 12 => 0, 13 => 42 ], $result['views'], 'Missing from GA4 = no views; unknown posts left out.' );
		$this->assertSame( [ '/one/', '/two/' ], $paths()[0]['body']['dimensionFilter']['filter']['inListFilter']['values'] );
		$this->assertSame( [ 'screenPageViews' ], array_column( $paths()[0]['body']['metrics'], 'name' ) );
		$this->assertSame( [ [ 'startDate' => gmdate( 'Y-m-d', time() - 3 * 86400 ), 'endDate' => 'today' ] ], $paths()[0]['body']['dateRanges'], 'Since publication (two days ago, less a day for time zones): every view, not just a week\'s.' );
		$this->assertFalse( $result['stale'] );
		$this->assertCount( 1, $result['notes'], 'Google\'s notes come along.' );
		$this->assertArrayHasKey( 11, $result['through'], 'Each figure says where Google\'s data ended when it was fetched.' );

		$this->explorer()->postViews( [ 12, 13, 14 ] );
		$this->assertSame( [ '/four/' ], $paths()[1]['body']['dimensionFilter']['filter']['inListFilter']['values'], 'Only the path not seen this hour.' );
		$this->explorer()->postViews( [ 14, 12 ] );
		$this->assertCount( 2, $paths(), 'A zero is remembered too.' );
		$this->assertSame( [ 'views' => [], 'through' => [], 'error' => null, 'stale' => false, 'fetched' => 0, 'notes' => [], 'grouped' => [] ], $this->explorer()->postViews( [] ) );
	}

	public function testAPostsCountIsAskedAgainWhenItsDateChanges(): void {
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://e.test/p' . $id . '/' );
		$born = (int) strtotime( gmdate( 'Y-m-d', time() - 30 * 86400 ) . ' 12:00:00 UTC' ); // Noon, so an hour later is still the same day.
		Functions\when( 'get_post_time' )->alias( static function () use ( &$born ) {
			return $born;
		} );
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/p1/' ], [ 900 ] ) ] ];
		$paths        = fn() => count( array_filter( $this->calls, static fn( $c ) => 'pagePath' === ( $c['body']['dimensions'][0]['name'] ?? '' ) ) );
		$this->explorer()->postViews( [ 1 ] );
		$born += 3600;
		$this->explorer()->postViews( [ 1 ] );
		$this->assertSame( 1, $paths(), 'The same day: its copy stands.' );
		$born = time() - 600; // Bumped to today: the copy counts from its old date.
		$this->explorer()->postViews( [ 1 ] );
		$this->assertSame( 2, $paths(), 'Asked again, from the new date.' );
		$last = array_values( array_filter( $this->calls, static fn( $c ) => 'pagePath' === ( $c['body']['dimensions'][0]['name'] ?? '' ) ) )[1];
		$this->assertSame( gmdate( 'Y-m-d', time() - 600 - 86400 ), $last['body']['dateRanges'][0]['startDate'] );
	}

	public function testPostViewsFallsBackAndRespectsTheBudget(): void {
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://e.test/p' . $id . '/' );
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/p1/' ], [ 7 ] ) ] ];
		$this->explorer()->postViews( [ 1 ] );
		foreach ( $this->transients as $key => $value ) {
			if ( str_starts_with( $key, 'precision_analytics_pv_' ) && is_array( $value ) && isset( $value['f'] ) ) {
				$this->transients[ $key ]['f'] -= 7200;
			}
		}
		$this->google = static fn() => [ 500, [ 'error' => [ 'code' => 500, 'message' => 'Backend error' ] ] ];
		$stale        = $this->explorer()->postViews( [ 1 ] );
		$this->assertSame( [ 1 => 7 ], $stale['views'], 'The last count, marked stale.' );
		$this->assertTrue( $stale['stale'] );
		$this->assertInstanceOf( WP_Error::class, $stale['error'] );

		$this->transients = [];
		$this->calls      = [];
		$this->google     = function ( $url, $body ) {
			return [ 200, [ 'rows' => [] ] ];
		};
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/author_fetch_budget' === $hook ? 1 : $value );
		$this->explorer()->postViews( [ 2 ] );
		$over = $this->explorer()->postViews( [ 3 ] );
		$this->assertCount( 1, array_filter( $this->calls, static fn( $c ) => 'pagePath' === ( $c['body']['dimensions'][0]['name'] ?? '' ) ), 'Past the budget: no request.' );
		$this->assertSame( 'precision_analytics_busy', $over['error']->get_error_code() );
	}

	public function testPostViewsSkipsPlainPermalinks(): void {
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://example.test/?p=' . $id );
		$this->assertSame( [], $this->explorer()->postViews( [ 5, 6 ] )['views'] );
		$this->assertSame( [], $this->calls, 'Every post has the homepage\'s path: nothing to ask.' );
	}

	public function testAuthorPostsFilterByTheirExactNameAndFallBackToTheirPosts(): void {
		$user               = new WP_User();
		$user->ID           = 7;
		$user->display_name = 'Jane Doe';
		$this->report       = static fn() => [ 'rows' => [ self::row( [ '/j/', 'J' ], [ 8 ] ) ], 'rowCount' => 600 ];
		$data               = $this->explorer()->authorPosts( $user )['data'];
		$author             = static fn( array $calls ): array => array_values( array_filter( $calls, static fn( $c ) => 2 === count( $c['body']['dimensions'] ?? [] ) ) ); // The author requests (path and title), not where Google's figures end.
		$request            = $author( $this->calls )[0]['body'];
		$this->assertSame(
			[
				'andGroup' => [
					'expressions' => [
						[ 'filter' => [ 'fieldName' => 'customEvent:post_author', 'stringFilter' => [ 'matchType' => 'EXACT', 'value' => 'Jane Doe', 'caseSensitive' => true ] ] ],
						[ 'notExpression' => [ 'filter' => [ 'fieldName' => 'pagePath', 'inListFilter' => [ 'values' => [ '/' ] ] ] ] ],
					],
				],
			],
			$request['dimensionFilter']
		);
		$this->assertSame( 500, $request['limit'] );
		$this->assertSame( [ 'dimension', true ], [ $data['by'], $data['truncated'] ], 'Google had more rows than it returned.' );
		$this->assertArrayNotHasKey( 'total', $data, 'No display-name total to misread as the author\'s.' );

		// Not registered in GA4 yet → Google says 400 → the author's newest posts by path.
		$this->transients = [];
		$this->calls      = [];
		Functions\when( 'get_posts' )->justReturn( [ 31, 32 ] );
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://e.test/p' . $id . '/' );
		$this->google = static fn( $url, $body ) => isset( $body['dimensionFilter']['andGroup'] )
			? [ 400, [ 'error' => [ 'code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Field customEvent:post_author is not a valid dimension.' ] ] ]
			: [ 200, [ 'rows' => [ self::row( [ '/p31/', 'P' ], [ 4 ] ) ] ] ];
		$data         = $this->explorer()->authorPosts( $user )['data'];
		$this->assertSame( [ '/p31/', '/p32/' ], $author( $this->calls )[1]['body']['dimensionFilter']['filter']['inListFilter']['values'] );
		$this->assertSame( [ 'paths', false ], [ $data['by'], $data['truncated'] ] );

		// WordPress in a subdirectory with plain permalinks: every post's path is "/blog/", the homepage.
		$this->transients = [];
		$this->calls      = [];
		Functions\when( 'home_url' )->justReturn( 'https://example.test/blog/' );
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://example.test/blog/?p=' . $id );
		$this->assertSame( [], $this->explorer()->authorPosts( $user )['data']['pages'] );
		$this->assertCount( 1, $author( $this->calls ), 'No request for the homepage on their behalf (only the dimension one).' );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );

		// Plain permalinks: every post's path is "/" — the homepage's views are nobody's.
		$this->transients = [];
		$this->calls      = [];
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://example.test/?p=' . $id );
		$data = $this->explorer()->authorPosts( $user )['data'];
		$this->assertSame( [], $data['pages'] );
		$this->assertCount( 1, $author( $this->calls ), 'No request for "/" on their behalf.' );

		// Any other failure is reported, not papered over.
		$this->transients = [];
		$this->calls      = [];
		$this->google     = static fn() => [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'no' ] ] ];
		$this->assertSame( 'precision_analytics_no_access', $this->explorer()->authorPosts( $user )['error']->get_error_code() );
		$this->assertCount( 1, $author( $this->calls ), 'No fallback request.' );
	}

	public function testWithPostsSkipsTheFrontPageAndKeepsGa4TitlesForUnknownPaths(): void {
		$this->options['page_on_front'] = 5;
		Functions\when( 'home_url' )->justReturn( 'https://e.test' );
		Functions\when( 'url_to_postid' )->alias( static fn( $url ) => [ 'https://e.test/home-2024/' => 5, 'https://e.test/story/' => 9 ][ $url ] ?? 0 );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new WP_Post( [ 'ID' => (int) $id, 'post_status' => 'publish' ] ) );
		Functions\when( 'get_permalink' )->alias( static fn( $post ) => 'https://e.test/?p=' . $post->ID );
		$rows = $this->explorer()->withPosts(
			[
				[ 'path' => '/', 'title' => 'Home', 'views' => 90 ],
				[ 'path' => '/home-2024/', 'title' => 'Home 2024', 'views' => 80 ],
				[ 'path' => '/story/', 'title' => 'GA title', 'views' => 70 ],
				[ 'path' => '@evil.example/x', 'title' => 'Off-site', 'views' => 65 ],
				[ 'path' => '/2026/10/new/', 'title' => 'This week\'s story', 'views' => 60 ],
				[ 'path' => '/more/', 'title' => 'More', 'views' => 50 ],
			],
			2
		);
		$this->assertSame( [ '/story/', '/2026/10/new/' ], array_column( $rows, 'path' ), 'Front page by path and by ID, and off-site paths, left out; limit applied after.' );
		$this->assertSame( 9, $rows[0]['post']->ID );
		$this->assertNull( $rows[1]['post'] );
		$this->assertSame( 'https://e.test/2026/10/new/', $rows[1]['url'], 'Unknown paths link to the path on this site.' );
	}

	public function testWithPostsMapsOnlyPublicPostsAndMergesDuplicates(): void {
		Functions\when( 'url_to_postid' )->alias( static fn( $url ) => match ( true ) { str_contains( $url, '/a/' ) => 5, str_contains( $url, '/block/' ) => 55, str_contains( $url, '/x&p=' ) => 9, default => 0 } );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new WP_Post( [ 'ID' => (int) $id, 'post_status' => 'publish' ] ) );
		Functions\when( 'is_post_publicly_viewable' )->alias( static fn( $post ) => 55 !== $post->ID );
		Functions\when( 'get_permalink' )->alias( static fn( $post ) => 'https://example.test/?p=' . $post->ID );
		$rows = $this->explorer()->withPosts(
			[
				[ 'path' => '/a/', 'title' => 'A', 'views' => 100, 'users' => 10, 'engagement' => 30.0 ],
				[ 'path' => '/block/', 'title' => 'Internal', 'views' => 90, 'users' => 1, 'engagement' => 1.0 ],
				[ 'path' => '/x&p=9', 'title' => 'Forged', 'views' => 80, 'users' => 1, 'engagement' => 1.0 ],
				[ 'path' => '/a/2/', 'title' => 'A (page 2)', 'views' => 0, 'users' => 0, 'engagement' => 0.0 ],
				[ 'path' => '/a-renamed/', 'title' => 'A', 'views' => 60, 'users' => 30, 'engagement' => 10.0 ],
			],
			10
		);
		$this->assertNull( $rows[1]['post'], 'A non-public object (a reusable block) isn\'t shown as a post.' );
		$this->assertSame( '/x&p=9', $rows[2]['path'] );
		$this->assertNull( $rows[2]['post'], 'A post-ID query never maps to that post.' );
		$merged = array_values( array_filter( $rows, static fn( $r ) => $r['post'] && 5 === $r['post']->ID ) );
		$this->assertCount( 1, $merged, 'Rows for one post are merged.' );
		$this->assertSame( [ 100, 10 ], [ $merged[0]['views'], $merged[0]['users'] ] );
	}

	public function testPathLookupsAreRecheckedWhenThePostGoesAway(): void {
		$target = 101;
		Functions\when( 'url_to_postid' )->alias( static function () use ( &$target ) {
			return $target;
		} );
		$trashed = false;
		Functions\when( 'get_post' )->alias( static function ( $id ) use ( &$trashed ) {
			return new WP_Post( [ 'ID' => (int) $id, 'post_status' => 101 === (int) $id && $trashed ? 'trash' : 'publish' ] );
		} );
		Functions\when( 'get_permalink' )->alias( static fn( $post ) => 'https://example.test/?p=' . $post->ID );
		$this->assertSame( 101, $this->explorer()->withPosts( [ [ 'path' => '/a/', 'views' => 1 ] ], 1 )[0]['post']->ID );
		$trashed = true;
		$target  = 102;
		$this->assertSame( 102, $this->explorer()->withPosts( [ [ 'path' => '/a/', 'views' => 1 ] ], 1 )[0]['post']->ID, 'The cached post went away: looked up again.' );

		$target = 0;
		$this->explorer()->withPosts( [ [ 'path' => '/nothing/', 'views' => 1 ] ], 1 );
		$this->assertSame( 0, $this->objectCache[ 'precision_analytics:path_' . md5( '/nothing/' ) ], 'A miss is remembered…' );
		$this->assertSame( 600, $this->objectTtls[ 'precision_analytics:path_' . md5( '/nothing/' ) ], '…for ten minutes, so a post published later is found.' );
		$this->assertSame( 86400, $this->objectTtls[ 'precision_analytics:path_' . md5( '/a/' ) ], 'A hit, a day.' );
	}

	public function testMergedRowsAreRankedByTheirCombinedViews(): void {
		Functions\when( 'url_to_postid' )->alias( static fn( $url ) => str_contains( $url, '/a/' ) ? 5 : 6 );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new WP_Post( [ 'ID' => (int) $id, 'post_status' => 'publish' ] ) );
		Functions\when( 'get_permalink' )->alias( static fn( $post ) => 'https://example.test/?p=' . $post->ID );
		$rows = $this->explorer()->withPosts(
			[
				[ 'path' => '/b/', 'title' => 'B', 'views' => 60, 'users' => 6, 'engagement' => 1.0 ],
				[ 'path' => '/a/', 'title' => 'A', 'views' => 50, 'users' => 5, 'engagement' => 1.0 ],
				[ 'path' => '/a/amp/', 'title' => 'A', 'views' => 30, 'users' => 3, 'engagement' => 1.0 ],
			],
			10
		);
		$this->assertSame( [ 5, 6 ], array_map( static fn( $r ) => $r['post']->ID, $rows ), 'A (50 + 30) now outranks B (60).' );
		$this->assertSame( [ 80, 60 ], array_column( $rows, 'views' ) );
	}

	public function testAnAuthorsPeriodStartsAtThePropertysMidnightOrItsOldestHour(): void {
		$at = static fn( string $utc ) => ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$now = $at( '2026-10-17 15:00' ); // 11 am in New York.
		$this->assertSame( $at( '2026-10-11 04:00' ), Explorer::rangeStart( '7d', self::NY, $now ), '"6daysAgo" to today: from midnight on the 11th, New York time.' );
		$this->assertSame( $at( '2026-09-18 04:00' ), Explorer::rangeStart( '30d', self::NY, $now ) );
		$this->assertSame( $at( '2026-11-01 04:00' ), Explorer::rangeStart( '7d', self::NY, $at( '2026-11-07 15:00' ) ), 'Across the clock change: midnight EDT, though it is EST now.' );
		$hours = Explorer::hoursBack( '2026101711', 0, 24, self::NY );
		$this->assertSame( $at( '2026-10-16 16:00' ), Explorer::rangeStart( '24h', self::NY, $now, $hours ), 'The oldest of its 24 hours (noon the day before).' );
		$this->assertSame( $at( '2026-10-16 16:00' ), Explorer::rangeStart( '24h', self::NY, $now ), 'No hours given: the same, by the clock.' );
	}

	public function testHostFilterWrapsEveryDataRequest(): void {
		$this->options[ Options::OPTION ]['reporting']['host_filter'] = true;
		$user               = new WP_User();
		$user->ID           = 7;
		$user->display_name = 'Jane';
		$this->explorer()->topPosts( 'today' );
		$this->explorer()->live();
		$this->explorer()->authorPosts( $user );
		$host = [ 'filter' => [ 'fieldName' => 'hostName', 'inListFilter' => [ 'values' => [ 'example.test', 'www.example.test', 'example-test.translate.goog', 'www-example-test.translate.goog' ] ] ] ];
		foreach ( $this->calls as $call ) {
			$requests = $call['body']['requests'] ?? [ $call['body'] ];
			foreach ( $requests as $request ) {
				if ( str_ends_with( $call['url'], ':runRealtimeReport' ) ) {
					$this->assertArrayNotHasKey( 'dimensionFilter', $request, 'Realtime has no host dimension.' );
					continue;
				}
				if ( [ [ 'name' => 'dateHour' ] ] === ( $request['dimensions'] ?? null ) && [ 'screenPageViews' ] === array_column( $request['metrics'] ?? [], 'name' ) && ! isset( $request['dimensionFilter'] ) ) {
					continue; // How far Google has processed is the property's, not this hostname's (see dataThrough()).
				}
				$filter = $request['dimensionFilter'];
				$this->assertTrue( $filter === $host || $host === ( $filter['andGroup']['expressions'][1] ?? null ), 'Every Data API request is limited to this site\'s hosts.' );
			}
		}
		$author = $this->requestsFor( 'pagePath' );
		$author = end( $author );
		$this->assertSame( 'customEvent:post_author', $author['dimensionFilter']['andGroup']['expressions'][0]['andGroup']['expressions'][0]['filter']['fieldName'], 'Existing filters are wrapped, not replaced.' );
	}

	public function testTheHoursAreThePropertysAndAQuietHostnameIsNoticed(): void {
		$this->options[ Options::OPTION ]['reporting']['host_filter'] = true;
		$this->report = static fn( $request ) => match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
			'1dateHour' => [ 'rows' => array_map( static fn( $h ) => self::row( [ '20261016' . $h ], [ 1000 ] ), [ '08', '09', '10', '11', '12', '13' ] ), 'metadata' => [ 'timeZone' => self::NY ] ],
			'1pagePath' => [ 'rows' => [ self::row( [ '/a/' ], [ 5, 4, 20 ] ) ], 'totals' => [ self::row( [], [ 5 ] ) ] ],
			default     => [ 'rows' => [] ],
		};
		$data   = $this->explorer()->recentHours()['data'];
		$series = $this->requestsFor( 'dateHour' )[0];
		$this->assertArrayNotHasKey( 'dimensionFilter', $series, 'How far behind Google is applies to the whole property, not this hostname.' );
		[ $titles, $figures ] = $this->calls[1]['body']['requests'];
		$this->assertSame( 'hostName', $figures['dimensionFilter']['andGroup']['expressions'][1]['filter']['fieldName'], 'The pages are still this hostname\'s.' );
		$this->assertSame( [ 'TOTAL' ], $figures['metricAggregations'] );
		$this->assertEqualsWithDelta( 5 / 6000, $data['host_share'], 0.0001, '5 of the property\'s 6,000 views in those hours.' );

		$this->transients = [];
		$this->options[ Options::OPTION ]['reporting']['host_filter'] = false;
		$this->assertArrayNotHasKey( 'host_share', $this->explorer()->recentHours()['data'], 'No hostname filter: nothing to compare.' );
	}

	public function testGooglesDataEndsAfterItsNewestHour(): void {
		$this->report = static fn( $request ) => [ 'rows' => [ self::row( [ '2026101613' ], [ 1000 ] ), self::row( [ '2026101614' ], [ 40 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ];
		$this->assertSame( gmmktime( 15, 0, 0, 10, 16, 2026 ), $this->explorer()->dataThrough(), 'The end of 14:00 — even barely filled, so no live view is counted twice.' );
	}

	public function testSamplingIsNamedWhenItThinsTheCounts(): void {
		$this->assertSame( '', $this->explorer()->samplingNote() );
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 100, 'rules' => '' ];
		$this->assertSame( '', $this->explorer()->samplingNote(), 'Everyone tracked: nothing to say.' );
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 25, 'rules' => '' ];
		$this->assertStringContainsString( '25%', $this->explorer()->samplingNote() );
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 100, 'rules' => 'post_type:page:10' ];
		$this->assertStringContainsString( 'rules', $this->explorer()->samplingNote() );		foreach ( [ "# post_type:page:10\n", "not a rule\npost_type::5", 'post_type:post:100' ] as $rules ) {
			$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 100, 'rules' => $rules ];
			$this->assertSame( '', $this->explorer()->samplingNote(), 'Comments, malformed lines and 100% rules drop nobody: ' . $rules );
		}
	}

	public function testBylinesCanBeReplaced(): void {
		$post = new WP_Post( [ 'ID' => 5, 'post_author' => 7 ] );
		Functions\when( 'get_the_author_meta' )->justReturn( 'Guest Contributor' );
		$this->assertSame( 'Guest Contributor', Explorer::authorName( $post ) );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/post_author_name' === $hook ? 'Real Byline' : $value );
		$this->assertSame( 'Real Byline', Explorer::authorName( $post ) );
	}

	public function testCopiesAreKeyedByVersionAccessAndHosts(): void {
		$scope = ( new \ReflectionMethod( Explorer::class, 'scope' ) )->invoke( $this->explorer() );
		$this->assertStringStartsWith( 'c' . Explorer::CACHE_VERSION . '|', $scope, 'A new cache shape never reads an old one.' );
		$this->assertStringNotContainsString( (string) PRECISION_ANALYTICS_VERSION, $scope, 'An update that changes no shape keeps every copy.' );

		$this->explorer()->topPosts( 'today' );
		$each = count( $this->calls );
		$this->options[ Options::OPTION ]['reporting']['property_id'] = '456';
		$this->explorer()->topPosts( 'today' );
		$this->assertCount( 2 * $each, $this->calls, 'Another property is asked afresh.' );
		$this->assertStringEndsWith( '/properties/456:batchRunReports', $this->calls[ $each ]['url'] );
		$this->options[ Options::OPTION ]['reporting']['host_filter'] = true;
		$this->explorer()->topPosts( 'today' );
		$this->assertCount( 3 * $each, $this->calls, '…and so is another host filter.' );
	}

	// --- Page helpers ----------------------------------------------------------

	public function testPageHelpers(): void {
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		$this->assertSame( '0:45', ReportsPage::duration( 44.6 ) );
		$this->assertSame( '2:05', ReportsPage::duration( 125 ) );
		$this->assertSame( '1:01:01', ReportsPage::duration( 3661 ) );
		$this->assertSame( '0:00', ReportsPage::duration( -3 ) );

		$svg = ReportsPage::bars( [ 0, 5, 10 ], 'Per <minute>' );
		$this->assertStringContainsString( 'aria-label="Per &lt;minute&gt;"', $svg );
		$this->assertSame( 3, substr_count( $svg, '<rect' ) );
		$this->assertStringContainsString( 'height="40"', $svg, 'The largest bar is full height.' );
		$this->assertStringContainsString( 'height="0"', $svg );
		$this->assertSame( '', ReportsPage::bars( [], 'x' ) );
	}
}
