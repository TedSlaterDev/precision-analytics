<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\Health;
use OrchardGrove\PrecisionAnalytics\Reader\Trending;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * The site view counter's health: whether it is still counting, whether
 * WordPress's five-minute job runs, how old the trending list is, and how
 * the counter's count of yesterday's top posts compares with Google's.
 */
final class CounterHealthTest extends TestCase {

	use FakeGoogle;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'human_time_diff' )->alias( static fn( $from, $to ) => round( abs( $to - $from ) / 60 ) . ' mins' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function local( array $change = [] ): array {
		return $change + [ 'last_hour' => 1200, 'this_hour' => 300, 'yesterday' => 30000, 'tally_due' => time() + 120, 'trending_age' => 240 ];
	}

	public function testAHealthyCounterSaysWhatItCountedAndNothingElse(): void {
		$lines = Health::lines( $this->local(), time() );
		$this->assertSame(
			[
				[ 'Views counted: 1,200 in the last full hour, 300 so far this hour, 30,000 yesterday.', false ],
				[ 'The five-minute job is running on time.', false ],
				[ 'The trending list was made 4 mins ago.', false ],
			],
			$lines
		);
		$this->assertCount( 2, Health::lines( $this->local( [ 'trending_age' => null ] ), time() ), 'Reader features off: no trending line.' );
	}

	public function testItWarnsWhenNothingWasCountedOrTheJobsDontRun(): void {
		$warnings = static fn( array $lines ): array => array_values( array_map( static fn( $l ) => $l[0], array_filter( $lines, static fn( $l ) => $l[1] ) ) );

		$this->assertStringStartsWith( 'Nothing was counted in the last full hour', $warnings( Health::lines( $this->local( [ 'last_hour' => 0 ] ), time() ) )[0] ?? '' );
		$this->assertSame( [], $warnings( Health::lines( $this->local( [ 'last_hour' => 0, 'yesterday' => 0 ] ), time() ) ), 'A site with no views yet: nothing wrong.' );
		$this->assertStringStartsWith( 'The five-minute job is 60 mins overdue', $warnings( Health::lines( $this->local( [ 'tally_due' => time() - 3600 ] ), time() ) )[0] ?? '' );
		$this->assertSame( [], $warnings( Health::lines( $this->local( [ 'tally_due' => time() - 600 ] ), time() ) ), 'A few minutes late is how WP-Cron works.' );
		$this->assertStringStartsWith( 'The five-minute job isn\'t scheduled', $warnings( Health::lines( $this->local( [ 'tally_due' => 0 ] ), time() ) )[0] ?? '' );
		$this->assertSame( [ 'The trending list was made 60 mins ago.' ], $warnings( Health::lines( $this->local( [ 'trending_age' => 3600 ] ), time() ) ), 'Older than ' . Trending::STALE . ' s.' );
		$this->assertSame( [ 'The trending list hasn\'t been made yet.' ], $warnings( Health::lines( $this->local( [ 'trending_age' => PHP_INT_MAX ] ), time() ) ) );
		$this->assertStringContainsString( '? in the last full hour', Health::lines( $this->local( [ 'last_hour' => null ] ), time() )[0][0], 'A failed query is a question mark, not 0.' );
	}

	public function testTheComparisonTakesGooglesTopPostsAndTheCountersCountForThem(): void {
		$google  = [];
		$counter = [];
		for ( $id = 1; $id <= 25; $id++ ) {
			$google[ $id ]  = 1000 * $id;
			$counter[ $id ] = 1000 * $id * 2;
		}
		unset( $counter[25] ); // The counter has none for Google's busiest.
		$cmp = Health::compare( $google, $counter );
		$this->assertSame( 20, $cmp['posts'] );
		$this->assertSame( 1000 * array_sum( range( 6, 25 ) ), $cmp['google'] );
		$this->assertSame( 2000 * array_sum( range( 6, 24 ) ), $cmp['counter'] );
		$this->assertEqualsWithDelta( 570 / 310, $cmp['ratio'], 0.0001 );
		$this->assertNull( Health::compare( [], [ 5 => 100 ] )['ratio'] );
	}

	public function testUnderEightyFivePercentOfGooglesViewsIsAWarningUnlessTooRoughToTell(): void {
		[ $text, $warn ] = Health::compareLine( [ 'posts' => 20, 'google' => 100000, 'counter' => 140000, 'ratio' => 1.4 ], 100 );
		$this->assertFalse( $warn );
		$this->assertStringStartsWith( 'Yesterday, for Google\'s 20 most-viewed posts, the counter counted 140% of Google\'s views (140,000 against 100,000).', $text );

		[ $text, $warn ] = Health::compareLine( [ 'posts' => 20, 'google' => 100000, 'counter' => 60000, 'ratio' => 0.6 ], 100, 1.41 );
		$this->assertTrue( $warn );
		$this->assertStringContainsString( 'counted 60% of Google\'s views', $text );
		$this->assertStringContainsString( 'Readers blocking Google\'s tag alone (Reports → Ad blocking) would put it near 141%.', $text );
		$this->assertStringContainsString( 'Under 85%, the counter is likely losing views', $text );

		[ $text, $warn ] = Health::compareLine( [ 'posts' => 3, 'google' => 400, 'counter' => 200, 'ratio' => 0.5 ], 10 );
		$this->assertFalse( $warn, '20 counted requests can\'t tell 50% from 100%.' );
		$this->assertStringContainsString( 'Rough: it rests on only 20 counted requests.', $text );

		$this->assertFalse( Health::compareLine( [ 'posts' => 0, 'google' => 0, 'counter' => 0, 'ratio' => null ], 100 )[1] );
	}

	public function testGooglesYesterdayIsComparedWithTheCountersSameHours(): void {
		$tz        = 'UTC';
		$midnight  = ( new \DateTimeImmutable( 'today', new \DateTimeZone( $tz ) ) )->getTimestamp();
		$day       = gmdate( 'Ymd', $midnight - 86400 );
		$posts     = [ 5 => 'post', 9 => 'post', 12 => 'page' ];
		Functions\when( 'url_to_postid' )->alias( static fn( $url ) => (int) ( preg_match( '#/p(\d+)/#', (string) $url, $m ) ? $m[1] : 0 ) );
		Functions\when( 'get_post' )->alias( static fn( $id ) => isset( $posts[ (int) $id ] ) ? new \WP_Post( [ 'ID' => (int) $id, 'post_type' => $posts[ (int) $id ], 'post_status' => 'publish' ] ) : null );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'get_permalink' )->alias( static fn( $p ) => 'https://example.test/p' . ( is_object( $p ) ? $p->ID : $p ) . '/' );
		$this->report = static function ( $request ) use ( $day, $tz ) {
			$dims = array_column( $request['dimensions'] ?? [], 'name' );
			return match ( implode( ',', $dims ) ) {
				'pagePath'           => [ 'rows' => [ self::row( [ '/p5/' ], [ 8000, 1, 1 ] ), self::row( [ '/p9/' ], [ 2000, 1, 1 ] ), self::row( [ '/p12/' ], [ 9000, 1, 1 ] ) ], 'metadata' => [ 'timeZone' => $tz ] ],
				'pagePath,pageTitle' => [ 'rows' => [ self::row( [ '/p5/', 'Five' ], [ 8000 ] ), self::row( [ '/p9/', 'Nine' ], [ 2000 ] ) ] ],
				'dateHour'           => [ 'rows' => array_map( static fn( $h ) => self::row( [ $day . sprintf( '%02d', $h ) ], [ 100 ] ), range( 0, 23 ) ), 'metadata' => [ 'timeZone' => $tz ] ],
				default              => [ 'rows' => [] ],
			};
		};
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 10 ];
		$this->options[ Reports::TIME_ZONE_OPTION ]   = $tz;
		$this->counterRows = [
			[ 5, $midnight - 86400, 6000 ],      // Yesterday's first hour.
			[ 5, $midnight - 3600, 4000 ],       // …and its last.
			[ 9, $midnight - 7200, 3000 ],
			[ 5, $midnight, 99999 ],             // Today: not yesterday's.
			[ 5, $midnight - 86400 - 3600, 99999 ], // The day before.
			[ 12, $midnight - 7200, 50 ],        // A page: not a type the counter counts.
		];
		[ $text, $warn ] = Health::google( new Options() );
		$this->assertStringContainsString( 'for Google\'s 2 most-viewed posts, the counter counted 130% of Google\'s views (13,000 against 10,000)', $text );
		$this->assertFalse( $warn );

		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 50 ];
		$this->assertStringContainsString( 'GA4 sampling is on', Health::google( new Options() )[0] );
	}

	public function testTheSettingsCardShowsTheLinesAndAsksGoogleAfterThePageLoads(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			public function esc_like( string $text ): string {
				return $text;
			}
			public function prepare( string $sql, ...$args ): string {
				return vsprintf( str_replace( [ '%s', '%d' ], [ "'%s'", '%d' ], $sql ), $args );
			}
			public function get_var( string $sql ): ?string {
				if ( str_starts_with( $sql, 'SHOW TABLES' ) ) {
					return 'wp_pa_pageviews';
				}
				return str_contains( $sql, 'SUM(views)' ) ? '0' : null;
			}
		};
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'wp_next_scheduled' )->justReturn( 0 );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		$scripts = [];
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( $js ) use ( &$scripts ) {
				$scripts[] = $js;
			}
		);
		$card = function (): string {
			ob_start();
			( new \ReflectionMethod( \OrchardGrove\PrecisionAnalytics\Settings\SettingsPage::class, 'counterHealth' ) )->invoke( new \OrchardGrove\PrecisionAnalytics\Settings\SettingsPage( new Options() ) );
			return (string) ob_get_clean();
		};

		$this->assertSame( '', $card(), 'Counter off: no card.' );

		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 10 ];
		$html = $card();
		$this->assertStringContainsString( '<th scope="row">Counter health</th>', $html );
		$this->assertStringContainsString( '<p class="description">Views counted: 0 in the last full hour', $html );
		$this->assertStringContainsString( '<p class="pa-warn">The five-minute job isn&#039;t scheduled', $html, 'A warning is styled as one.' );
		$this->assertStringContainsString( '<p id="pa-health-google" class="description" role="status">', $html, 'Google is asked after the page loads, not while it renders.' );
		$this->assertCount( 1, $scripts );
		$this->assertStringContainsString( '"action":"' . Health::ACTION . '"', $scripts[0] );
		$this->assertSame( [], $this->calls, 'Rendering the card asks Google nothing.' );

		unset( $this->options[ Options::OPTION ]['reporting'] );
		$this->assertStringContainsString( 'Connect reporting to compare', $card() );
		$this->assertCount( 1, $scripts, 'Nothing to fetch without reporting.' );
	}

	public function testTheCardsComparisonAnswersAdministratorsOnlyWithANonce(): void {
		$nonces = [];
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
		$page = new \OrchardGrove\PrecisionAnalytics\Settings\SettingsPage( new Options() );
		try {
			$page->handleCounterHealth();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( [ 'error', 403 ], [ $e->kind, $e->status ] );
		}
		$this->assertSame( [], $nonces );

		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_options' === $cap );
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 10 ];
		try {
			$page->handleCounterHealth();
			$this->fail( 'Expected the request to end.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( 'success', $e->kind );
			$this->assertSame( [ 'text', 'warn' ], array_keys( $e->data ) );
			$this->assertStringStartsWith( 'Google had no views yesterday', $e->data['text'] );
		}
		$this->assertSame( [ [ Health::ACTION, 'nonce' ] ], $nonces );
	}
}
