<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\LiveTally;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * The live top-up for the Views column: Realtime views per post per minute,
 * refined while inside Realtime's 30-minute window, then rolled into hours,
 * dropped once Google has processed them, and added from where each Google
 * figure ends.
 */
final class LiveTallyTest extends TestCase {

	use FakeGoogle;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function tally(): LiveTally {
		$options = new Options();
		$reports = new Reports( $options );
		return new LiveTally( $reports, new Explorer( $options, $reports ) );
	}

	public function testMinutesAreRefinedThenRolledIntoTheirHour(): void {
		$now   = 29_000_000; // A minute number (epoch / 60): 29,000,000 × 60 = 1,740,000,000.
		$first = LiveTally::merge( [], [ $now - 1 => [ 5 => 10 ], $now => [ 5 => 3 ] ], $now, null );
		$this->assertSame( [ $now - 1 => [ 5 => 10 ], $now => [ 5 => 3 ] ], array_filter( $first['minutes'] ) );
		$this->assertSame( range( $now - 29, $now ), array_keys( $first['minutes'] ), 'Every minute of the window is kept as heard, views or not.' );

		// A later poll sees more for the same minute (Realtime still filling it): it replaces, never adds.
		$second = LiveTally::merge( $first, [ $now - 1 => [ 5 => 12 ], $now => [ 5 => 7 ] ], $now, null );
		$this->assertSame( [ 5 => 12 ], $second['minutes'][ $now - 1 ] );
		$gone = LiveTally::merge( [ 'minutes' => [ $now => [ 5 => 3, 6 => 4 ] ] ], [ $now => [ 5 => 3 ] ], $now, null );
		$this->assertSame( [ 5 => 3 ], $gone['minutes'][ $now ], 'Realtime\'s latest word on a minute stands, even when a post has dropped out of it.' );

		// Forty minutes on, both minutes have left Realtime's window: final, in their hour.
		$later = LiveTally::merge( $second, [], $now + 40, null );
		$this->assertSame( [], array_filter( $later['minutes'] ), 'Only the new window, with nothing in it.' );
		$hour  = intdiv( 60 * $now, 3600 ) * 3600;
		$this->assertSame( [ $hour => [ 5 => 19 ] ], $later['hours'], '12 + 7, counted once, in their hour (20 minutes in).' );
		$this->assertSame( 30, array_sum( $later['covered'] ), 'The first poll\'s 30 minutes were heard; the 10 after them, and the gap, never were.' );
		$this->assertSame( 60 * ( $now + 40 ), $later['polled'] );
	}

	public function testHoursGoogleHasProcessedAreDropped(): void {
		$now   = 29_000_000;
		$hour  = intdiv( 60 * $now, 3600 ) * 3600;
		$state = [ 'hours' => [ $hour - 7200 * 3 => [ 5 => 100 ], $hour - 3600 => [ 5 => 50 ], $hour => [ 5 => 20 ] ] ];
		$kept  = LiveTally::merge( $state, [], $now, $hour - 3600 + 10800 ); // Google's data ends 2 h after that hour; kept back 3 h.
		$this->assertArrayNotHasKey( $hour - 7200 * 3, $kept['hours'], 'Long since processed.' );
		$this->assertArrayHasKey( $hour - 3600, $kept['hours'], 'Inside the margin.' );
		$old = LiveTally::merge( [ 'hours' => [ $hour - 3 * 86400 => [ 5 => 9 ] ] ], [], $now, null );
		$this->assertSame( [], $old['hours'], 'Older than two days goes regardless.' );
	}

	public function testCoveredMinutesAreCountedPerHourAndGoWithTheirHour(): void {
		$base  = 1_740_000_000 - ( 1_740_000_000 % 3600 ); // An hour start.
		$m0    = intdiv( $base, 60 ); // Its first minute.
		$state = [];
		// Polls every 5 minutes for the hour's first 40 minutes, then nothing for an hour, then one more.
		for ( $t = $m0; $t <= $m0 + 40; $t += 5 ) {
			$state = LiveTally::merge( $state, [], $t, null );
		}
		$state = LiveTally::merge( $state, [], $m0 + 100, null );
		$this->assertSame( [ $base - 3600 => 29, $base => 41 ], $state['covered'], 'Minutes 0–40 of the hour were heard (and the 29 before it, by the first poll); 41–70 never were.' );
		$this->assertCount( 30, $state['minutes'], 'The last poll\'s window.' );
		$later = LiveTally::merge( $state, [], $m0 + 100, $base + 3600 + 10800 );
		$this->assertSame( [], $later['covered'], 'Dropped with the hours Google has processed.' );
	}

	public function testTheCounterFillsOnlyTheTimeTheTallyMissed(): void {
		$base  = 1_740_000_000 - ( 1_740_000_000 % 3600 );
		$now   = $base + 3 * 3600 + 1200; // 20 minutes into the fourth hour.
		$state = [
			'hours'   => [ $base => [ 5 => 300 ], $base + 3600 => [ 5 => 80 ] ],
			'covered' => [ $base => 60, $base + 3600 => 30 ],
			// The current hour: the last poll heard its first 15 minutes.
			'minutes' => array_fill_keys( range( intdiv( $base + 3 * 3600, 60 ) - 15, intdiv( $base + 3 * 3600, 60 ) + 14 ), [] ),
		];
		$state['minutes'][ intdiv( $base + 3 * 3600, 60 ) + 3 ] = [ 5 => 7 ];
		$counter = [
			5 => [
				$base - 3600     => 5000, // Before Google's figure ends: not counted.
				$base            => 999,  // Heard throughout: the tally's 300 stand.
				$base + 3600     => 120,  // Heard for half of it: half of the counter's.
				$base + 2 * 3600 => 90,   // Never heard (its last 15 minutes are in the window): the counter's, but that quarter.
				$base + 3 * 3600 => 40,   // 20 minutes so far, 15 heard: a quarter.
			],
			6 => [ $base => 50 ], // No Google figure to top up.
		];
		$blend = LiveTally::blend( [ 5 => $base ], $counter, $state, $now );
		$this->assertSame( [ 5 => [ 'live' => 387, 'counter' => 60 + 68 + 10 ] ], $blend, '300 + 80 + 7 live; 120 × ½ + 90 × ¾ (67.5) + 40 × ¼ from the counter.' );
		$this->assertSame( [ 5 => [ 'live' => 0, 'counter' => 50 ] ], LiveTally::blend( [ 5 => $base ], [ 5 => [ $base => 50 ] ], [], $now ), 'Never polled: all from the counter.' );
		$this->assertSame( [], LiveTally::blend( [ 5 => $base ], [], [], $now ) );
		$this->assertSame( [], LiveTally::blend( [ 5 => $base ], [ 5 => [ $now + 60 => 9 ] ], [], $now ), 'An hour not yet begun adds nothing.' );
	}

	public function testTheTopUpStartsWhereEachGoogleFigureEnds(): void {
		$base  = 1_740_000_000 - ( 1_740_000_000 % 3600 );
		$state = [
			'hours'   => [ $base - 3600 => [ 5 => 100, 6 => 1 ], $base => [ 5 => 40 ] ],
			'minutes' => [ intdiv( $base, 60 ) - 5 => [ 5 => 9 ], intdiv( $base, 60 ) + 70 => [ 5 => 4, 7 => 2 ] ],
		];
		$this->assertSame( [ 5 => 44 ], LiveTally::topUp( [ 5 => $base ], $state ), 'The hour before (and a minute in it) is in Google\'s figure already.' );
		$this->assertSame( [ 5 => 153, 6 => 1 ], LiveTally::topUp( [ 5 => $base - 3600, 6 => $base - 3600 ], $state ) );
		$this->assertSame( [], LiveTally::topUp( [ 9 => $base ], $state ), 'No live views: nothing.' );
	}

	public function testTheTallyRunsOnItsOwnFiveMinuteCronAndGoesWithTheSync(): void {
		$scheduled = [];
		$cleared   = [];
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->alias( static function ( $time, $schedule, $hook ) use ( &$scheduled ) {
			$scheduled[ $hook ] = $schedule;
			return true;
		} );
		Functions\when( 'wp_clear_scheduled_hook' )->alias( static function ( $hook ) use ( &$cleared ) {
			$cleared[] = $hook;
			return 0;
		} );
		$actions = [];
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->alias( static function ( $hook ) use ( &$actions ) {
			$actions[] = $hook;
			return true;
		} );
		( new \OrchardGrove\PrecisionAnalytics\Reporting\Sync( new Options() ) )->register();
		$this->assertContains( 'precision_analytics_live_tally', $actions, 'The cron event runs the tally.' );
		\OrchardGrove\PrecisionAnalytics\Reporting\Sync::ensureScheduled();
		$this->assertSame( 'precision_analytics_five_minutes', $scheduled['precision_analytics_live_tally'] ?? null );
		\OrchardGrove\PrecisionAnalytics\Reporting\Sync::clear();
		$this->assertContains( 'precision_analytics_live_tally', $cleared );
	}

	public function testAPollCountsViewsPerPostFromRealtimeTitles(): void {
		$this->recentPosts = [ 5 => 'Big Story', 6 => 'Other Story' ];
		$this->report      = static fn( $request ) => [
			'rows' => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
				? [ self::row( [ gmdate( 'YmdH', time() - 3 * 3600 ) ], [ 1000 ] ) ]
				: [
					self::row( [ 'Big Story * Site', '00' ], [ 30 ] ),
					self::row( [ 'Big Story * Site', '01' ], [ 20 ] ),
					self::row( [ 'Other Story * Site', '00' ], [ 5 ] ),
					self::row( [ 'Somebody Else\'s Page', '00' ], [ 99 ] ),
				],
		];
		$this->assertTrue( $this->tally()->poll() );
		$realtime = array_values( array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) ) );
		$this->assertCount( 1, $realtime );
		$this->assertSame( [ 'unifiedScreenName', 'minutesAgo' ], array_column( $realtime[0]['body']['dimensions'], 'name' ) );
		$this->assertSame( [ 'screenPageViews' ], array_column( $realtime[0]['body']['metrics'], 'name' ) );
		$state = $this->options[ LiveTally::OPTION ];
		$this->assertSame( [ 5 => 50, 6 => 5 ], LiveTally::topUp( [ 5 => time() - 3600, 6 => time() - 3600 ], $state ), 'Titles matched to posts…' );
		foreach ( $state['minutes'] as $posts ) {
			$this->assertArrayNotHasKey( 0, $posts, '…and a page that isn\'t a post isn\'t stored at all.' );
		}
		$this->assertGreaterThan( time() - 120, LiveTally::polled() );

		$calls = count( $this->calls );
		$this->tally()->maybePoll();
		$this->assertCount( $calls, $this->calls, 'Polled moments ago: not again until five minutes have passed.' );
	}

	public function testAnHourTheFigureEndsInsideCountsForItsPartAfter(): void {
		$base  = 1_740_000_000 - ( 1_740_000_000 % 3600 );
		$state = [ 'hours' => [ $base => [ 5 => 600 ], $base + 3600 => [ 5 => 100 ] ], 'minutes' => [] ];
		$this->assertSame( [ 5 => 400 ], LiveTally::topUp( [ 5 => $base + 1800 ], $state ), 'A half-hour time zone\'s figures end at :30: half of that hour, then the next in full.' );
		$this->assertSame( [ 5 ], LiveTally::postIds( $base + 1800, [ 'hours' => [ $base => [ 5 => 600 ] ] ] ), 'Seen only in that hour: still a post with live views since.' );
		$this->assertSame( [], LiveTally::postIds( $base + 3600, [ 'hours' => [ $base => [ 5 => 600 ] ] ] ) );
	}
}
