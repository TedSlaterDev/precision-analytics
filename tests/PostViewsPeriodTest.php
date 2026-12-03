<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\AuthorViews;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;

/**
 * pa_post_views_between()'s period: dates on Google's calendar (the
 * property's time zone, as last reported), both days included, ending today
 * at the latest.
 */
final class PostViewsPeriodTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => Reports::TIME_ZONE_OPTION === $name ? 'America/Chicago' : $default );
	}

	public function testAMonthGoneByRunsFromTheStartOfItsFirstDayToTheStartOfTheDayAfter(): void {
		$zone   = new \DateTimeZone( 'America/Chicago' );
		$period = AuthorViews::period( '2026-01-01', '2026-01-31' );
		$this->assertSame(
			[
				'start' => '2026-01-01',
				'end'   => '2026-01-31',
				'from'  => ( new \DateTimeImmutable( '2026-01-01', $zone ) )->getTimestamp(),
				'to'    => ( new \DateTimeImmutable( '2026-02-01', $zone ) )->getTimestamp(),
			],
			$period,
			'Midnight to midnight on the property\'s clock (Chicago here), not UTC.'
		);
	}

	public function testAPeriodRunningPastTodayEndsToday(): void {
		$zone  = new \DateTimeZone( 'America/Chicago' );
		$today = new \DateTimeImmutable( 'today', $zone );
		$this->assertSame( [ $today->format( 'Y-m-01' ), $today->format( 'Y-m-d' ), $today->modify( '+1 day' )->getTimestamp() ], array_values( array_diff_key( (array) AuthorViews::period( $today->format( 'Y-m-01' ), $today->format( 'Y-m-t' ) ), [ 'from' => 0 ] ) ) );
		$this->assertSame( '2015-08-14', AuthorViews::period( '2001-01-01', '2015-12-31' )['start'] ?? null, 'Before Google\'s first date: from that date.' );
	}

	public function testTheReportTagCallsDatesThatArentAPeriodMissingNotZero(): void {
		require_once dirname( __DIR__ ) . '/src/template-tags.php';
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => 5 === (int) $id ? 'publish' : 'draft' );
		$report = pa_post_views_report( [ 5, 6 ], '2026-02-30', '2026-03-01' );
		$this->assertSame( [], $report['views'] );
		$this->assertSame( [ 5 ], $report['missing'], 'A template that checks "missing" never shows 0 as a complete total.' );
		$this->assertStringContainsString( 'Y-m-d', $report['message'] );
	}

	public function testNotADatePeriodStillToComeOrBackwardsIsNone(): void {
		$this->assertNull( AuthorViews::period( '2026-02-30', '2026-03-01' ), 'Not a date (no 30 February rolling into March).' );
		$this->assertNull( AuthorViews::period( '2026-1-01', '2026-01-31' ), 'Not Y-m-d.' );
		$this->assertNull( AuthorViews::period( '2099-01-01', '2099-01-31' ), 'Still to come.' );
		$this->assertNull( AuthorViews::period( '2026-03-01', '2026-02-01' ), 'Ends before it starts.' );
	}
}
