<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reader\Reading;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * "N reading now": what it asks Google's live report, how titles become
 * posts, and when it shows — rounded down, above a minimum, while fresh,
 * never with GA4 sampling on.
 */
final class ReaderReadingTest extends TestCase {

	use FakeGoogle;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
		$this->options[ Options::OPTION ]['reader'] = [ 'enabled' => true, 'reading_enabled' => true, 'reading_min' => 100 ];
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => number_format( (float) $n ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function reading(): Reading {
		$options = new Options();
		$reports = new Reports( $options );
		return new Reading( $options, $reports, new Explorer( $options, $reports ) );
	}

	public function testReaderCountsAlwaysRoundDown(): void {
		foreach ( [ 99 => 90, 100 => 100, 345 => 340, 999 => 990, 1000 => 1000, 1234 => 1200, 9999 => 9900, 10000 => 10000, 12345 => 12000, -5 => 0 ] as $n => $want ) {
			$this->assertSame( $want, Reading::roundDown( $n ), "{$n}" );
		}
	}

	public function testItAsksForReadersInTheLastFiveMinutesAndMatchesTitlesToPosts(): void {
		$this->recentPosts = [ 5 => 'Big Story', 6 => 'Other Story' ];
		$this->report      = static fn( $request ) => [
			'rows' => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
				? [ self::row( [ gmdate( 'YmdH', time() - 3 * 3600 ) ], [ 1000 ] ) ]
				: [ self::row( [ 'Big Story * Site' ], [ 1234 ] ), self::row( [ 'Other Story * Site' ], [ 99 ] ), self::row( [ 'Home' ], [ 5000 ] ) ],
		];
		$this->assertTrue( $this->reading()->refresh() );
		$realtime = array_values( array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) ) );
		$this->assertCount( 1, $realtime );
		$this->assertSame( [ [ 'startMinutesAgo' => 4, 'endMinutesAgo' => 0 ] ], $realtime[0]['body']['minuteRanges'] );
		$this->assertSame( [ 'activeUsers' ], array_column( $realtime[0]['body']['metrics'], 'name' ) );
		$this->assertSame( [ 5 => 1234, 6 => 99 ], $this->options[ Reading::OPTION ]['posts'], 'Titles matched to posts; the homepage isn\'t a post.' );
		$this->assertSame( [ 5 => '1,200+ reading now' ], $this->reading()->labels( [ 5, 6 ] ), 'Under the minimum of 100: not shown.' );
		$this->assertFalse( $this->reading()->stale(), 'Asked moments ago.' );
	}

	public function testAfterAGoogleErrorItBacksOffInsteadOfAskingOnEveryRequest(): void {
		$this->google = static fn() => [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'denied' ] ] ];
		$this->assertFalse( $this->reading()->refresh() );
		$this->assertSame( 1, $this->options[ Reading::OPTION ]['fails'] );
		$this->assertFalse( $this->reading()->stale(), 'A minute\'s pause after the first failure…' );
		$this->assertTrue( $this->reading()->stale( time() + 61 ) );
		$this->options[ Reading::OPTION ]['fails'] = 5;
		$this->assertFalse( $this->reading()->stale( time() + 899 ), '…growing to 15 minutes.' );
		$this->assertTrue( $this->reading()->stale( time() + 901 ) );
		$calls = count( $this->calls );
		$this->assertFalse( $this->reading()->refresh(), 'Still backing off: not even asked.' );
		$this->assertCount( $calls, $this->calls );
	}

	public function testItShowsNothingWhenOldOffOrSampled(): void {
		$this->options[ Reading::OPTION ] = [ 'at' => time() - Reading::MAX_AGE - 1, 'posts' => [ 5 => 5000 ] ];
		$this->assertSame( [], $this->reading()->labels( [ 5 ] ), 'Over three minutes old.' );
		$this->options[ Reading::OPTION ]['at'] = time();
		$this->assertSame( [ 5 => '5,000+ reading now' ], $this->reading()->labels( [ 5 ] ) );
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 50 ];
		$this->assertSame( [], $this->reading()->labels( [ 5 ] ), 'GA4 sees only half the readers: no count rather than a wrong one.' );
		$this->assertFalse( $this->reading()->refresh(), '…and Google isn\'t asked.' );
		unset( $this->options[ Options::OPTION ]['sampling'] );
		$this->options[ Options::OPTION ]['reader']['reading_enabled'] = false;
		$this->assertSame( [], $this->reading()->labels( [ 5 ] ) );

		$this->options[ Options::OPTION ]['reader'] = [ 'enabled' => true, 'reading_enabled' => true, 'reading_min' => 1 ];
		$this->options[ Reading::OPTION ]            = [ 'at' => time(), 'posts' => [ 5 => 8, 6 => 10 ] ];
		$this->assertSame( [ 6 => '10+ reading now' ], $this->reading()->labels( [ 5, 6 ] ), 'Never "0+": nothing under 10, whatever the minimum says.' );
	}
}
