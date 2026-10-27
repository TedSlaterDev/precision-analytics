<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use Brain\Monkey\Actions;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Reader\Popular;
use OrchardGrove\PrecisionAnalytics\Reader\Trending;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * What's trending (one definition for the badge, the boxes and search),
 * each author's week, and pa_popular_post_ids() — all from the site view
 * counter's hourly rows, through a fake $wpdb that answers the real queries.
 */
final class ReaderTrendingTest extends TestCase {

	private const NOW = 1_760_000_000 - ( 1_760_000_000 % 3600 ) + 1800; // Half past an hour.

	/** @var array<string,mixed> Stored options by name. */
	private array $stored = [];

	/** @var array<int,array{0:int,1:int,2:int}> Counter rows: [post ID, hour start, views]. */
	private array $rows = [];

	/** @var array<int,array<string,mixed>> Posts by ID. */
	private array $posts = [];

	/** @var int[] Posts with a guest byline. */
	private array $guests = [];

	/** @var array<int,int> All-time totals by post (base + views). */
	private array $totals = [];

	/** @var array<string,string> Options as the database holds them this moment (serialized), when it differs from this request's copy. */
	private array $fresh = [];

	private object $db;

	protected function setUp(): void {
		parent::setUp();
		Trending::forget();
		$this->stored = [
			Options::OPTION                    => [ 'counter' => [ 'enabled' => true, 'rate' => 10 ], 'reader' => [ 'enabled' => true ] ],
			CounterStore::DB_VERSION_OPTION    => '1',
		];
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->stored[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->stored[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) $s ) ) );
		Functions\when( 'get_user_by' )->alias( static fn( $field, $value ) => 'promotedpost' === $value ? (object) [ 'ID' => 90 ] : false );
		Functions\when( 'get_term_by' )->justReturn( false );
		$test     = $this;
		$this->db = new class( $test ) {
			public string $prefix             = 'wp_';
			public string $posts              = 'wp_posts';
			public string $postmeta           = 'wp_postmeta';
			public string $term_relationships = 'wp_term_relationships';
			public string $options            = 'wp_options';
			/** @var array<int,array{0:string,1:array<int,mixed>}> */
			public array $calls = [];
			public string $last_error = '';
			public function __construct( private object $test ) {}
			public function prepare( string $sql, ...$args ): string {
				$this->calls[] = [ $sql, is_array( $args[0] ?? null ) ? $args[0] : $args ];
				return $sql;
			}
			/** @return array<int,array<string,mixed>> */
			public function get_results( string $sql ): array {
				return $this->test->answer( $sql, end( $this->calls )[1] );
			}
			/** @return array<int,string> */
			public function get_col( string $sql ): array {
				return $this->test->column( $sql, end( $this->calls )[1] );
			}
			public function get_var( string $sql ): ?string {
				return $this->test->scalar( $sql, end( $this->calls )[1] );
			}
		};
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Trending::forget();
		parent::tearDown();
	}

	/**
	 * The fake $wpdb's answers: the counter's window query (rows from the
	 * first hour asked, the oldest weighted by the share asked) and the posts query.
	 *
	 * @param array<int,mixed> $args
	 * @return array<int,array<string,mixed>>
	 */
	public function answer( string $sql, array $args ): array {
		if ( str_contains( $sql, 'wp_pa_view_totals' ) ) {
			// Store::topAllTime(): [types…, since (when asked), limit]; published, no password, of those types, since then.
			$limit = (int) array_pop( $args );
			$since = $args && preg_match( '/^\d{4}-\d\d-\d\d /', (string) end( $args ) ) ? (int) strtotime( (string) array_pop( $args ) . ' UTC' ) : 0;
			$totals = $this->totals;
			arsort( $totals );
			$out = [];
			foreach ( $totals as $id => $total ) {
				$p = $this->posts[ $id ] ?? null;
				if ( null === $p || 'publish' !== ( $p['status'] ?? 'publish' ) || '' !== ( $p['password'] ?? '' ) || ! in_array( $p['type'] ?? 'post', $args, true ) || ( $p['date'] ?? self::NOW - 3600 ) < $since || $total <= 0 ) {
					continue;
				}
				$out[] = [ 'post_id' => (string) $id, 'views' => (string) $total ];
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
			return $out;
		}
		if ( str_contains( $sql, 'wp_pa_pageviews' ) ) {
			// Store::windowViews(): [first hour, its share, first hour, limit], or for a closed range
			// [last hour, its share, first hour, its share, first hour, end, limit].
			[ $last, $tail, $first, $share, , $to, $limit ] = 7 === count( $args ) ? $args : [ -1, 1.0, $args[0], $args[1], 0, PHP_INT_MAX, $args[3] ];
			$sum = [];
			foreach ( $this->rows as [ $id, $hour, $views ] ) {
				if ( $hour >= $first && $hour < $to ) {
					$sum[ $id ] = ( $sum[ $id ] ?? 0 ) + $views * ( $hour === $last ? $tail : ( $hour === $first ? $share : 1 ) );
				}
			}
			arsort( $sum );
			$out = [];
			foreach ( array_slice( $sum, 0, $limit, true ) as $id => $views ) {
				$out[] = [ 'post_id' => (string) $id, 'views' => (string) round( $views ) ];
			}
			return $out;
		}
		if ( str_contains( $sql, 'FROM wp_posts' ) ) {
			$out = [];
			foreach ( $args as $id ) {
				if ( isset( $this->posts[ $id ] ) ) {
					$p     = $this->posts[ $id ];
					$out[] = [
						'ID'            => (string) $id,
						'post_author'   => (string) ( $p['author'] ?? 1 ),
						'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $p['date'] ?? self::NOW - 3600 ),
						'post_type'     => $p['type'] ?? 'post',
						'post_status'   => $p['status'] ?? 'publish',
						'post_password' => $p['password'] ?? '',
					];
				}
			}
			return $out;
		}
		return [];
	}

	/**
	 * @param array<int,mixed> $args
	 * @return array<int,string>
	 */
	public function column( string $sql, array $args ): array {
		return str_contains( $sql, 'wp_postmeta' ) ? array_map( 'strval', array_values( array_intersect( $this->guests, $args ) ) ) : [];
	}

	/** @param array<int,mixed> $args */
	public function scalar( string $sql, array $args ): ?string {
		return str_contains( $sql, 'option_value' ) ? ( $this->fresh[ (string) ( $args[0] ?? '' ) ] ?? null ) : null;
	}

	private function trending(): Trending {
		return new Trending( new Options() );
	}

	public function testTheWindowCountsItsOldestHourProRata(): void {
		$hour       = intdiv( self::NOW, 3600 ) * 3600;
		$this->rows = [ [ 5, $hour - 3 * 3600, 100 ], [ 5, $hour, 40 ], [ 6, $hour - 3600, 70 ] ];
		$views      = CounterStore::windowViews( self::NOW - 3 * 3600, 50 );
		[ $sql, $args ] = $this->db->calls[0];
		$this->assertSame( [ $hour - 3 * 3600, 0.5, $hour - 3 * 3600, 50 ], $args, 'The last 3 hours from half past: half of the first hour, then the rest in full.' );
		$this->assertStringContainsString( 'GROUP BY post_id', $sql );
		$this->assertSame( [ 5 => 90, 6 => 70 ], $views, '50 of the oldest hour\'s 100, plus 40.' );
	}

	public function testWhatReadersSeeCreditsEachNetworkOneSampleAnHour(): void {
		CounterStore::windowViews( self::NOW - 3 * 3600, 50, 77 );
		$this->assertStringContainsString( 'CASE WHEN nets = 0 THEN views ELSE LEAST(views, nets * 77) END', $this->db->calls[0][0], 'At most one sampled view per distinct network per post-hour; hours from before networks were counted count in full.' );
		CounterStore::windowViews( self::NOW - 3 * 3600, 50 );
		$this->assertStringNotContainsString( 'LEAST', $this->db->calls[1][0], 'Raw views when asked for.' );

		$this->rows = [];
		$before     = count( $this->db->calls );
		$this->trending()->refresh( self::NOW );
		$window = array_values( array_filter( array_slice( $this->db->calls, $before ), static fn( $c ) => str_contains( $c[0], 'wp_pa_pageviews' ) ) );
		$this->assertStringContainsString( 'nets * 10', $window[0][0], 'Trending ranks on credited views (the counter rate here is 1 in 10).' );
	}

	public function testOnlyRecentPublishedPostsOfCountedTypesFromAllowedAuthorsRank(): void {
		$meta = [
			1 => [ 'author' => 1, 'date' => self::NOW - 3600, 'type' => 'post', 'status' => 'publish', 'password' => false ],
			2 => [ 'author' => 1, 'date' => self::NOW - 3600, 'type' => 'post', 'status' => 'draft', 'password' => false ],
			3 => [ 'author' => 1, 'date' => self::NOW - 3600, 'type' => 'post', 'status' => 'publish', 'password' => true ],
			4 => [ 'author' => 1, 'date' => self::NOW - 3600, 'type' => 'page', 'status' => 'publish', 'password' => false ],
			5 => [ 'author' => 1, 'date' => self::NOW - 8 * 86400, 'type' => 'post', 'status' => 'publish', 'password' => false ],
			6 => [ 'author' => 90, 'date' => self::NOW - 3600, 'type' => 'post', 'status' => 'publish', 'password' => false ],
			7 => [ 'author' => 2, 'date' => self::NOW - 3600, 'type' => 'post', 'status' => 'publish', 'password' => false ],
			8 => [ 'author' => 2, 'date' => self::NOW - 6 * 86400, 'type' => 'post', 'status' => 'publish', 'password' => false ],
			9 => [ 'author' => 2, 'date' => self::NOW - 3600, 'type' => 'post', 'status' => 'publish', 'password' => false ],
		];
		$views    = [ 1 => 500, 2 => 900, 3 => 900, 4 => 900, 5 => 900, 6 => 900, 7 => 700, 8 => 500, 9 => 900, 99 => 900 ];
		$settings = [ 'max_age_days' => 7, 'types' => [ 'post' ], 'exclude_authors' => [ 90 ], 'excluded_terms' => [ 9 ] ];
		$this->assertSame( [ [ 7, 700 ], [ 8, 500 ], [ 1, 500 ] ], Trending::rank( $views, $meta, $settings, self::NOW ), 'No draft, password, page, 8-day-old, excluded-author, excluded-category or unknown post; ties by newest ID.' );
	}

	public function testTheTopStoriesTrendIfTheyHaveAFairShareAndEnoughSamples(): void {
		$ranked = [ [ 1, 1000 ], [ 2, 400 ], [ 3, 250 ], [ 4, 240 ], [ 5, 900 ] ];
		$this->assertSame( [ 1, 2, 3 ], Trending::pick( $ranked, 4, 25, 30 ), 'At most 4, each with at least 25% of the top story\'s 1,000.' );
		$this->assertSame( [ 1 ], Trending::pick( [ [ 1, 30 ], [ 2, 20 ] ], 5, 25, 30 ), 'A quiet site: one sampled beacon short of the minimum doesn\'t trend.' );
		$this->assertSame( [], Trending::pick( [ [ 1, 20 ] ], 5, 0, 30 ) );
		$this->assertSame( [], Trending::pick( [], 5, 25, 30 ) );
	}

	public function testEachAuthorKeepsTheirWeeksMostReadWithoutGuestBylines(): void {
		$meta  = [];
		$week  = [];
		foreach ( range( 1, 7 ) as $id ) {
			$meta[ $id ] = [ 'author' => $id <= 6 ? 3 : 4, 'date' => 0, 'type' => 'post', 'status' => 'publish', 'password' => false ];
			$week[ $id ] = $id * 10;
		}
		$meta[2]['status'] = 'draft';
		$tops              = Trending::authorTops( $week, $meta, [ 6 ] );
		$this->assertSame( [ 3 => [ 5, 4, 3, 1 ], 4 => [ 7 ] ], $tops, 'Most read first, four at most; no draft (2) or guest byline (6).' );
	}

	public function testRefreshStoresTheSnapshotAndTheAuthorsHourly(): void {
		$hour        = intdiv( self::NOW, 3600 ) * 3600;
		$this->posts = [ 5 => [ 'author' => 3 ], 6 => [ 'author' => 3 ], 7 => [ 'author' => 90 ], 8 => [ 'author' => 4 ] ];
		$this->rows  = [ [ 5, $hour, 1000 ], [ 6, $hour, 400 ], [ 7, $hour, 5000 ], [ 8, $hour, 100 ], [ 8, $hour - 5 * 86400, 900 ] ];
		$this->stored[ Options::OPTION ]['reader']['exclude_authors'] = 'promotedpost';
		$this->guests = [ 6 ];

		$state = $this->trending()->refresh( self::NOW );
		$this->assertSame( [ [ 5, 1000 ], [ 6, 400 ], [ 8, 100 ] ], $state['ranked'], 'The excluded author\'s 5,000 never ranks.' );
		$this->assertSame( [ 5, 6 ], $state['trending'], '8 has under 25% of the top story.' );
		$this->assertSame( [ 3 => [ 5 ], 4 => [ 8 ], 90 => [ 7 ] ], $state['authors'], 'The week: guest byline 6 left out.' );
		$this->assertSame( self::NOW, $state['authors_at'] );
		$this->assertSame( $state, $this->stored[ Trending::OPTION ] );
		$this->assertSame( [ 5, 6 ], Trending::snapshot( self::NOW + 60 )['trending'], 'Read back from the same request.' );

		$calls = count( $this->db->calls );
		$this->trending()->refresh( self::NOW + 300 );
		$weekly = array_filter( array_slice( $this->db->calls, $calls ), static fn( $c ) => str_contains( $c[0], 'wp_pa_pageviews' ) && $c[1][0] < self::NOW - 86400 );
		$this->assertSame( [], $weekly, 'The week is refreshed hourly, not every five minutes…' );
		$calls = count( $this->db->calls );
		$this->trending()->refresh( self::NOW + 600, true );
		$weekly = array_filter( array_slice( $this->db->calls, $calls ), static fn( $c ) => str_contains( $c[0], 'wp_pa_pageviews' ) && $c[1][0] < self::NOW - 86400 );
		$this->assertCount( 1, $weekly, '…unless a settings save asks for it now (the list may be empty from before any views).' );
	}

	public function testAStoryNeedsAFewSampledViewsToTrend(): void {
		$hour                                         = intdiv( self::NOW, 3600 ) * 3600;
		$this->posts                                  = [ 5 => [ 'author' => 3 ] ];
		$this->rows                                   = [ [ 5, $hour, 100 ] ];
		$this->stored[ Options::OPTION ]['counter']['rate'] = 50;
		$this->assertSame( [], $this->trending()->refresh( self::NOW )['trending'], 'At 1 in 50, 100 views is two beacons: not enough to call it trending.' );
		$this->rows = [ [ 5, $hour, 150 ] ];
		$this->assertSame( [ 5 ], $this->trending()->refresh( self::NOW )['trending'], 'Three beacons are.' );
	}

	public function testStoriesWithTooFewCountedViewsAreNotListedAtAll(): void {
		$hour        = intdiv( self::NOW, 3600 ) * 3600;
		$this->posts = [ 5 => [ 'author' => 3 ], 6 => [ 'author' => 3 ] ];
		$this->rows  = [ [ 5, $hour, 1000 ], [ 6, $hour, 20 ] ];
		$this->assertSame( [ [ 5, 1000 ] ], $this->trending()->refresh( self::NOW )['ranked'], 'Two sampled views (at 1 in 10) are too few even for the boxes, which list the ranked stories.' );
	}

	public function testANoLongerFreshSnapshotTrendsNothing(): void {
		$this->stored[ Trending::OPTION ] = [ 'at' => time() - Trending::STALE - 1, 'ranked' => [ [ 5, 100 ] ], 'trending' => [ 5 ], 'authors' => [ 3 => [ 5 ] ] ];
		$snapshot                          = Trending::snapshot();
		$this->assertSame( [ [], [] ], [ $snapshot['ranked'], $snapshot['trending'] ], 'The cron has stopped: nothing is "trending now".' );
		$this->assertSame( [ 5 ], Trending::authorTop( 3 ), 'A week\'s list keeps.' );
	}

	public function testRefreshDoesNothingWithoutTheCounter(): void {
		$this->stored[ Options::OPTION ]['counter']['enabled'] = false;
		$this->assertSame( [], $this->trending()->refresh( self::NOW ) );
		$this->assertSame( [], $this->db->calls );
	}

	/** @var array<string,mixed> */
	private array $transients = [];

	private function useTransients(): void {
		$this->transients = [];
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->transients[ $k ] );
				return true;
			}
		);
	}

	private function counterQueries(): int {
		return count( array_filter( $this->db->calls, static fn( $c ) => str_contains( $c[0], 'wp_pa_pageviews' ) ) );
	}

	public function testAWindowListsTheMostReadByTheTrendingRules(): void {
		$this->useTransients();
		$hour        = intdiv( self::NOW, 3600 ) * 3600;
		$this->posts = [
			5 => [ 'author' => 3, 'date' => self::NOW - 2 * 86400 ],
			6 => [ 'author' => 3, 'date' => self::NOW - 20 * 86400 ],
			7 => [ 'author' => 90 ],
			8 => [ 'author' => 3, 'type' => 'page' ],
			9 => [ 'author' => 3 ],
		];
		$this->rows  = [ [ 5, $hour - 3 * 86400, 500 ], [ 6, $hour - 86400, 900 ], [ 7, $hour, 5000 ], [ 8, $hour, 800 ], [ 9, $hour, 20 ] ];
		$this->stored[ Options::OPTION ]['reader']['exclude_authors'] = 'promotedpost';
		$this->assertSame( [ 6 => 900, 5 => 500 ], $this->trending()->windowList( 7 * 86400, 0, self::NOW ), 'The week\'s most read: not the excluded author, not a page, not two sampled views.' );
		$this->assertSame( [ 5 => 500 ], $this->trending()->windowList( 7 * 86400, 7, self::NOW ), 'Published within 7 days: the 20-day-old story goes.' );
		$this->assertSame( [], $this->trending()->windowList( 3600, 0, self::NOW ), 'Nothing counted this past hour that may be listed.' );
		$this->stored[ Options::OPTION ]['counter']['enabled'] = false;
		$this->assertSame( [], $this->trending()->windowList( 86400, 0, self::NOW + 9999 ), 'No counter, no list.' );
	}

	public function testAWindowsListIsKeptAndRebuiltByOneRequestAtATime(): void {
		$this->assertSame( [ 60, 60, 300, 300, 900, 900 ], array_map( [ Trending::class, 'listTtl' ], [ 3600, 6 * 3600, 24 * 3600, 2 * 86400, 3 * 86400, 30 * 86400 ] ) );
		$this->useTransients();
		$hour        = intdiv( self::NOW, 3600 ) * 3600;
		$this->posts = [ 5 => [ 'author' => 3 ] ];
		$this->rows  = [ [ 5, $hour - 86400, 900 ] ];
		$week        = 7 * 86400;
		$this->trending()->windowList( $week, 0, self::NOW );
		$this->assertSame( 1, $this->counterQueries() );
		$this->trending()->windowList( $week, 0, self::NOW + 899 );
		$this->assertSame( 1, $this->counterQueries(), 'A week\'s list is kept fifteen minutes.' );

		$this->rows = [ [ 5, $hour - 86400, 1200 ] ];
		$key        = 'precision_analytics_list_' . md5( $week . '|0|' . wp_json_encode( $this->trending()->settings() ) );
		$this->transients[ $key . '_lock' ] = 1; // Another request is rebuilding it.
		$this->assertSame( [ 5 => 900 ], $this->trending()->windowList( $week, 0, self::NOW + 901 ), 'Meanwhile, the old copy.' );
		$this->assertSame( 1, $this->counterQueries() );
		unset( $this->transients[ $key . '_lock' ] );
		$this->assertSame( [ 5 => 1200 ], $this->trending()->windowList( $week, 0, self::NOW + 902 ) );
		$this->assertArrayNotHasKey( $key . '_lock', $this->transients, 'The lock is let go.' );
	}

	public function testAnAllTimeListRanksTheTotalsByTheTrendingRules(): void {
		$this->assertSame( [ 'window' => 'all', 'seconds' => Trending::ALL_TIME, 'published' => 0, 'key' => 'all.0' ], Trending::source( 'All', 0 ) );
		$this->assertSame( 'all.7', Trending::parseKey( 'all.7' )['key'] );
		$this->assertSame( 900, Trending::listTtl( Trending::ALL_TIME ), 'All time barely moves: kept fifteen minutes.' );
		$this->useTransients();
		$this->posts  = [
			5  => [ 'author' => 3, 'date' => self::NOW - 400 * 86400 ],
			6  => [ 'author' => 3, 'date' => self::NOW - 2 * 86400 ],
			7  => [ 'author' => 90 ],
			8  => [ 'author' => 3, 'type' => 'page' ],
			9  => [ 'author' => 3, 'status' => 'draft' ],
			10 => [ 'author' => 3, 'password' => 'x' ],
		];
		$this->totals = [ 5 => 90000, 6 => 400, 7 => 50000, 8 => 70000, 9 => 99999, 10 => 88888 ];
		$this->stored[ Options::OPTION ]['reader']['exclude_authors'] = 'promotedpost';
		$this->assertSame( [], $this->trending()->windowList( Trending::ALL_TIME, 0, self::NOW ), 'No all-time totals before schema 3.' );
		$this->stored[ CounterStore::DB_VERSION_OPTION ] = '3';
		$this->assertSame( [ 5 => 90000, 6 => 400 ], $this->trending()->windowList( Trending::ALL_TIME, 0, self::NOW ), 'The most viewed of all time: not the excluded author, a page, a draft or a password post.' );
		$this->assertSame( [ 6 => 400 ], $this->trending()->windowList( Trending::ALL_TIME, 7, self::NOW ), 'Published this week: asked in the query itself (the all-time top is mostly old stories).' );
		$asked = array_values( array_filter( $this->db->calls, static fn( $c ) => str_contains( $c[0], 'wp_pa_view_totals' ) ) );
		$this->assertCount( 2, $asked, 'One query per published-within, each kept.' );
		$this->assertContains( gmdate( 'Y-m-d H:i:s', self::NOW - 7 * 86400 ), $asked[1][1] );
		$this->assertSame( 0, $this->counterQueries(), 'Not the hourly rows.' );
	}

	public function testAWindowsListKeepsEnoughForTheLongestBoxPastTheFurthestOffset(): void {
		$this->useTransients();
		$hour = intdiv( self::NOW, 3600 ) * 3600;
		foreach ( range( 1, 70 ) as $id ) {
			$this->posts[ $id ] = [ 'author' => 3 ];
			$this->rows[]       = [ $id, $hour, 1000 + $id ];
		}
		$list = $this->trending()->windowList( 86400, 0, self::NOW );
		$this->assertCount( Trending::LIST_KEEP, $list );
		$this->assertSame( 70, array_key_first( $list ) );
		$this->assertCount( Trending::RANKED, $this->trending()->refresh( self::NOW )['ranked'], 'What\'s trending keeps its twenty.' );
	}

	public function testHowFarPagesReachIntoAListIsKeptAsTheDeepestTheyNeed(): void {
		$writes = 0;
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( &$writes ) {
				++$writes;
				$this->stored[ $name ] = $value;
				return true;
			}
		);
		Trending::noteSource( '7d.0', self::NOW, false, 35 );
		$this->assertSame( 35, Trending::sourceDepth( '7d.0' ) );
		Trending::noteSource( '7d.0', self::NOW + 60, false, 30 );
		$this->assertSame( [ 1, 35 ], [ $writes, Trending::sourceDepth( '7d.0' ) ], 'Less deep: no write, no change.' );
		Trending::noteSource( '7d.0', self::NOW + 120, false, 99 );
		$this->assertSame( [ 2, Trending::LIST_KEEP ], [ $writes, Trending::sourceDepth( '7d.0' ) ], 'Deeper: written at once, at most what a list keeps.' );
		Trending::noteSource( '24h.0', self::NOW, true, 15 );
		$this->assertSame( 0, Trending::sourceDepth( '24h.0' ), 'No deeper than /now always sends: not kept.' );
		$this->assertTrue( Trending::countsShown() );
		Trending::noteSource( '3d.0', self::NOW + 31 * 86400 );
		$this->assertFalse( Trending::sourceInUse( '7d.0' ) );
		$this->assertSame( 0, Trending::sourceDepth( '7d.0' ), 'A source no page has shown for a month goes, and its depth with it.' );
	}

	public function testTwoPagesNotingAtOnceDontUndoEachOther(): void {
		Functions\when( 'maybe_unserialize' )->alias( static fn( $v ) => is_string( $v ) && false !== ( $u = @unserialize( $v ) ) ? $u : $v ); // phpcs:ignore
		$this->stored[ Trending::SOURCES_OPTION ] = [ '7d.0' => self::NOW - 2 * 86400 ]; // What this request read.
		// Meanwhile another page noted a deep all-time box.
		$this->fresh[ Trending::SOURCES_OPTION ] = serialize( [ '7d.0' => self::NOW - 2 * 86400, 'all.0' => self::NOW - 5, 'depths' => [ 'all.0' => 51 ] ] );
		Trending::noteSource( '7d.0', self::NOW ); // Due: a write.
		$kept = $this->stored[ Trending::SOURCES_OPTION ];
		$this->assertSame( self::NOW, $kept['7d.0'], 'This page\'s note…' );
		$this->assertSame( [ self::NOW - 5, 51 ], [ $kept['all.0'] ?? null, $kept['depths']['all.0'] ?? null ], '…on top of the other page\'s, not over it.' );

		$this->fresh = []; // No row to read (or no database): this request's copy is the base, as before.
		$this->stored[ Trending::SOURCES_OPTION ] = [ '24h.0' => self::NOW - 2 * 86400 ];
		Trending::noteSource( '24h.0', self::NOW );
		$this->assertSame( [ '24h.0' => self::NOW ], $this->stored[ Trending::SOURCES_OPTION ] );
	}

	public function testBoxSourcesAreCheckedAndTheOnesPagesShowAreNoted(): void {
		$this->assertSame( [ 'window' => '7d', 'seconds' => 604800, 'published' => 0, 'key' => '7d.0' ], Trending::source( '7D', 0 ) );
		$this->assertSame( 0, Trending::source( 'trending', 3 )['seconds'] );
		$this->assertNull( Trending::source( '5h', 0 ), 'Only the offered windows.' );
		$this->assertNull( Trending::source( '7d', 91 ) );
		$this->assertSame( '24h.2', Trending::parseKey( '24h.2' )['key'] );
		foreach ( [ '24h', '7d.0;x', 'x.1', '7d.-1', '' ] as $bad ) {
			$this->assertNull( Trending::parseKey( $bad ), $bad );
		}

		$writes = 0;
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( &$writes ) {
				++$writes;
				$this->stored[ $name ] = $value;
				return true;
			}
		);
		$this->stored[ Trending::SOURCES_OPTION ] = [ '30d.0' => self::NOW - 31 * 86400 ];
		Trending::noteSource( '7d.0', self::NOW );
		$this->assertSame( [ '7d.0' => self::NOW ], $this->stored[ Trending::SOURCES_OPTION ], 'Noted; one no page has shown for a month goes.' );
		Trending::noteSource( '7d.0', self::NOW + 3600 );
		$this->assertSame( 1, $writes, 'At most a write a day.' );
		Trending::noteSource( '7d.0', self::NOW + 86401 );
		$this->assertSame( 2, $writes );
		$this->assertTrue( Trending::sourceInUse( '7d.0' ) );
		$this->assertFalse( Trending::sourceInUse( '30d.0' ) );
	}

	public function testPopularPostIdsReadTheWindowAndHonourEveryFilter(): void {
		$this->assertSame( 10800, Popular::normalize( [] )['seconds'] );
		$this->assertSame( 7 * 86400, Popular::normalize( [ 'window' => '7d' ] )['seconds'] );
		$this->assertSame( CounterStore::KEEP_DAYS * 86400, Popular::normalize( [ 'window' => '99d' ] )['seconds'], 'No further back than the counter keeps.' );
		$this->assertSame( 10800, Popular::normalize( [ 'window' => 'all' ] )['seconds'] );
		$this->assertSame( 100, Popular::normalize( [ 'count' => 500 ] )['count'] );

		$hour        = intdiv( time(), 3600 ) * 3600;
		$this->posts = [ 5 => [ 'author' => 3 ], 6 => [ 'author' => 90 ], 7 => [ 'author' => 3, 'type' => 'page' ], 8 => [ 'author' => 3 ], 9 => [ 'author' => 3, 'status' => 'private' ] ];
		$this->rows  = [ [ 5, $hour, 500 ], [ 6, $hour, 900 ], [ 7, $hour, 800 ], [ 8, $hour, 50 ], [ 9, $hour, 700 ] ];
		$transients  = [];
		Functions\when( 'get_transient' )->alias( static fn( $k ) => $transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			static function ( $k, $v ) use ( &$transients ) {
				$transients[ $k ] = $v;
				return true;
			}
		);
		$popular = new Popular( new Options() );
		$this->assertSame( [ 5, 8 ], $popular->ids( [ 'exclude_authors' => [ 'promotedpost' ] ] ), 'Posts only, published, not the excluded author.' );
		$this->assertSame( [ 5 => 500 ], $popular->ids( [ 'exclude_authors' => [ 90 ], 'min_views' => 100, 'with_views' => true ] ) );
		$this->assertSame( [ 6, 5 ], $popular->ids( [ 'count' => 2 ] ) );
		$this->assertSame( [ 7 ], $popular->ids( [ 'post_type' => 'page' ] ) );
		$this->assertSame( [ 8 ], $popular->ids( [ 'exclude_ids' => [ 5, 6 ] ] ) );
		$this->assertNotEmpty( $transients, 'Kept a minute per set of arguments.' );

		$this->stored[ Options::OPTION ]['counter']['enabled'] = false;
		$this->assertSame( [], ( new Popular( new Options() ) )->ids(), 'Counter off: nothing (the template keeps its fallback).' );
	}

	/** A week's list built once, and its cache key. */
	private function weekList(): string {
		$this->useTransients();
		$hour        = intdiv( self::NOW, 3600 ) * 3600;
		$this->posts = [ 5 => [ 'author' => 3 ] ];
		$this->rows  = [ [ 5, $hour - 86400, 900 ] ];
		return 'precision_analytics_list_' . md5( 7 * 86400 . '|0|' . wp_json_encode( $this->trending()->settings() ) );
	}

	public function testWithNoCopyYetOnlyOneRequestRunsTheQuery(): void {
		$key = $this->weekList();
		$this->transients[ $key . '_lock' ] = 1; // Another request is building the first copy.
		$this->assertSame( [], $this->trending()->windowList( 7 * 86400, 0, self::NOW, false ), '/now: none yet (the box keeps what it shows)…' );
		$this->assertSame( 0, $this->counterQueries(), '…and no query of its own.' );
		$reads = 0;
		Functions\when( 'get_transient' )->alias(
			function ( $k ) use ( &$reads, $key ) {
				if ( $k === $key && ++$reads > 2 ) {
					$this->transients[ $key ] ??= [ 'at' => self::NOW, 'views' => [ 5 => 900 ] ]; // The other request has finished.
				}
				return $this->transients[ $k ] ?? false;
			}
		);
		$this->assertSame( [ 5 => 900 ], $this->trending()->windowList( 7 * 86400, 0, self::NOW ), 'A page waits a moment for that request\'s copy…' );
		$this->assertSame( 0, $this->counterQueries(), '…instead of running the query too.' );
	}

	public function testAFailedQueryKeepsTheOldCopyAndAsksAgainInAMinute(): void {
		$key  = $this->weekList();
		$week = 7 * 86400;
		$this->trending()->windowList( $week, 0, self::NOW );
		$this->db->last_error = 'MySQL server has gone away';
		$this->assertSame( [ 5 => 900 ], $this->trending()->windowList( $week, 0, self::NOW + 901 ), 'The counter couldn\'t answer: the old copy, not an empty box.' );
		$this->assertSame( [ 5 => 900 ], $this->trending()->windowList( $week, 0, self::NOW + 950 ), 'Kept a minute…' );
		$this->assertSame( 2, $this->counterQueries() );
		$this->db->last_error = '';
		$this->rows[0][2]     = 1200;
		$this->assertSame( [ 5 => 1200 ], $this->trending()->windowList( $week, 0, self::NOW + 962 ), '…then asked again.' );

		$this->transients     = [];
		$this->db->last_error = 'gone';
		$this->assertSame( [], $this->trending()->windowList( $week, 0, self::NOW + 2000 ) );
		$this->assertArrayNotHasKey( $key, $this->transients, 'No copy and no answer: nothing kept, so the next request asks.' );
	}

	public function testNowServesAnOldCopyAtOnceAndRebuildsItAfterItsResponse(): void {
		$key = $this->weekList();
		$this->trending()->windowList( 7 * 86400, 0, self::NOW );
		$job = null;
		Actions\expectAdded( 'shutdown' )->once()->whenHappen(
			static function ( $callback ) use ( &$job ) {
				$job = $callback;
			}
		);
		$this->assertSame( [ 5 => 900 ], $this->trending()->windowList( 7 * 86400, 0, self::NOW + 901, false ), 'The old copy, at once.' );
		$this->assertSame( 1, $this->counterQueries(), 'Nothing asked before the response is sent…' );
		$this->assertArrayHasKey( $key . '_lock', $this->transients, '…though this request has the rebuild.' );
		$job();
		$this->assertSame( 2, $this->counterQueries(), '…then rebuilt.' );
		$this->assertGreaterThan( self::NOW + 901, $this->transients[ $key ]['at'] );
		$this->assertArrayNotHasKey( $key . '_lock', $this->transients );
	}

	public function testAWindowsPublishedVariantsShareOneQueryWithRoomForAShortPublishedLimit(): void {
		$this->weekList();
		$this->trending()->windowList( 7 * 86400, 0, self::NOW );
		$this->trending()->windowList( 7 * 86400, 2, self::NOW );
		$this->assertSame( 1, $this->counterQueries(), 'One query for the window, filtered per variant.' );
		$args = array_values( array_filter( $this->db->calls, static fn( $c ) => str_contains( $c[0], 'wp_pa_pageviews' ) ) )[0][1];
		$this->assertSame( 1000, end( $args ), 'The 1,000 most viewed: a day-old story still makes a month\'s list of the last day\'s.' );
	}

	public function testAClosedRangeCountsTheHourItEndsInProRata(): void {
		$hour = intdiv( self::NOW, 3600 ) * 3600;
		$this->rows = [ [ 5, $hour - 86400, 100 ], [ 5, $hour - 3600, 40 ], [ 5, $hour, 60 ], [ 6, $hour + 3600, 999 ] ];
		$views      = CounterStore::windowViews( $hour - 86400 + 1800, 50, 0, $hour + 1800 ); // A half-hour time zone's "yesterday".
		[ $sql, $args ] = $this->db->calls[0];
		$this->assertSame( [ 5 => 120 ], $views, '50 + 40 + 30; nothing after the end.' );
		$this->assertSame( [ $hour, 0.5, $hour - 86400, 0.5, $hour - 86400, $hour + 1800, 50 ], $args, 'Half of the first hour, the hours between, and half of the last.' );
		$this->assertStringContainsString( 'WHEN hour = %d THEN views * %f WHEN hour = %d THEN views * %f ELSE views END', $sql );
		$this->assertStringContainsString( 'hour >= %d AND hour < %d', $sql );
	}
}
