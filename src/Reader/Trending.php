<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use OrchardGrove\PrecisionAnalytics\Clicks\Scope;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Reporting\DataApiClient;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * What's trending: one definition, shared by the badge, the Trending Now
 * boxes, search and the JSON readers' pages fetch.
 *
 * From the site view counter (this site's own counts, minutes old): the
 * stories with the most views over the last N hours, published within the
 * last few days, not by an excluded author or in an excluded category. The
 * top `count` of those trend, as long as each has a fair share of the top
 * story's views (and a few sampled views at least, so one lucky beacon on a
 * quiet night can't make a story "trending").
 *
 * Recomputed every five minutes by the tally cron (and by a reader's
 * request when the cron is late) into one option; readers only ever read
 * that option. Each author's most read stories of the week are refreshed
 * hourly into the same option.
 */
final class Trending {

	public const OPTION = 'precision_analytics_trending';

	/** A snapshot older than this is ignored: the cron has stopped, so it isn't "now" any more. */
	public const STALE = 1800;

	/** Stories kept in ranked order (enough for every box on a page). */
	public const RANKED = 20;

	/** Seconds between refreshes of each author's weekly most read. */
	public const AUTHOR_REFRESH = 3600;

	/** Stories kept per author (one more than shown, for the current one). */
	public const AUTHOR_TOP = 4;

	/** Fewest sampled views a story needs to trend. */
	public const MIN_SAMPLES = 3;

	/** Windows a box can list the most read stories over, besides what's trending ('all': all time). */
	public const WINDOWS = [ '1h', '3h', '6h', '12h', '24h', '2d', '3d', '7d', '14d', '30d', 'all' ];

	/** A source's seconds for window 'all': the all-time totals, not a span of the counter's hours. */
	public const ALL_TIME = -1;

	/** Stories a window's list keeps: enough for the longest box after the furthest offset. */
	public const LIST_KEEP = 60;

	/** Box sources /now has been asked to serve, with when a page last showed each (not autoloaded). */
	public const SOURCES_OPTION = 'precision_analytics_box_sources';

	/** At most this many box sources are served (the most recently shown), so pages can't make /now serve hundreds. */
	public const MAX_SOURCES = 16;

	/** In SOURCES_OPTION: when a page last showed a box with view counts (so /now may send counts). */
	private const COUNTS = 'counts';

	/** In SOURCES_OPTION: per source, how far down its list a page's boxes reach (so /now sends enough). */
	private const DEPTHS = 'depths';

	/** The most viewed posts a window's list is picked from: room for a short "published within" on a long window. */
	private const WINDOW_POOL = 1000;

	/** @var array<string,array<int,int>|null> This request's counter answers by window, shared by its published-within variants. */
	private static array $pools = [];

	/** @var array<string,mixed>|null This request's copy of the stored snapshot. */
	private static ?array $memo = null;

	public function __construct( private Options $options ) {}

	// --- Refresh (cron) ----------------------------------------------------

	/**
	 * Recompute the trending list (and, hourly, the authors' weekly most
	 * read) from the counter and store it.
	 *
	 * Views are credited by network breadth (Store::windowViews $per_net),
	 * and a story needs MIN_SAMPLES counted views to be listed at all.
	 *
	 * @param bool|null $authors The authors' week: true = now (a settings save), false = not this time
	 *                           (a reader's request), null = on the hourly schedule (cron).
	 * @return array<string,mixed> The stored snapshot.
	 */
	public function refresh( ?int $now = null, ?bool $authors = null ): array {
		$now   = $now ?? time();
		$state = self::read();
		if ( ! $this->options->bool( 'counter.enabled' ) || ! get_option( CounterStore::DB_VERSION_OPTION ) ) {
			return $state;
		}

		$settings = $this->settings();
		$rate     = Counter::rate( $this->options );
		$min      = self::MIN_SAMPLES * $rate;
		$views    = array_filter( CounterStore::windowViews( $now - $settings['window_hours'] * 3600, 200, $rate ) ?? [], static fn( $v ) => $v >= $min );
		$meta     = self::meta( array_keys( $views ) );
		$ranked   = self::rank( $views, $meta, $settings + [ 'excluded_terms' => self::inCategories( array_keys( $views ), $settings['exclude_categories'] ) ], $now );

		$state['at']       = $now;
		$state['window']   = $settings['window_hours'];
		$state['ranked']   = $ranked;
		$state['trending'] = self::pick( $ranked, $settings['count'], $settings['floor_pct'], $min );

		if ( true === $authors || ( null === $authors && $now - (int) ( $state['authors_at'] ?? 0 ) >= self::AUTHOR_REFRESH ) ) {
			$week                = CounterStore::windowViews( $now - 7 * 86400, 3000, $rate ) ?? [];
			$state['authors']    = self::authorTops( $week, self::meta( array_keys( $week ) ), self::guestBylines( array_keys( $week ) ) );
			$state['authors_at'] = $now;
		}

		update_option( self::OPTION, $state, false );
		self::$memo = $state;
		return $state;
	}

	/**
	 * The trending settings, normalised.
	 *
	 * @return array{window_hours:int,count:int,floor_pct:int,max_age_days:int,exclude_authors:int[],exclude_categories:string[],types:string[]}
	 */
	public function settings(): array {
		$window = $this->options->int( 'reader.window_hours', 3 );
		return [
			'window_hours'       => in_array( $window, [ 1, 3, 6, 24 ], true ) ? $window : 3,
			'count'              => max( 1, min( 20, $this->options->int( 'reader.count', 5 ) ) ),
			'floor_pct'          => max( 0, min( 100, $this->options->int( 'reader.floor_pct', 25 ) ) ),
			'max_age_days'       => max( 1, min( 90, $this->options->int( 'reader.max_age_days', 7 ) ) ),
			'exclude_authors'    => self::authorIds( $this->options->str( 'reader.exclude_authors' ) ),
			'exclude_categories' => array_values( array_filter( array_map( 'sanitize_title', Scope::tokens( $this->options->str( 'reader.exclude_categories' ) ) ) ) ),
			'types'              => Counter::postTypes(),
		];
	}

	/**
	 * The most read stories over a window ending now, by the trending rules
	 * (counted types, no password, the excluded authors and categories, at
	 * least MIN_SAMPLES counted views), published within $published days (0:
	 * any time). Kept for longer the longer the window (a week's list barely
	 * moves in a minute), and one request at a time rebuilds it: the others
	 * keep using the old copy. With no copy at all (a first build, a cache
	 * flush), a page ($wait) waits a moment for that request's and /now
	 * answers without — never a query each. /now also serves an old copy at
	 * once and rebuilds it after its response is sent. $seconds ALL_TIME: by
	 * the all-time totals [pa_views] counts from (real views, no starting extra).
	 *
	 * @return array<int,int> post ID => views, most read first, at most LIST_KEEP.
	 */
	public function windowList( int $seconds, int $published, ?int $now = null, bool $wait = true ): array {
		$now = $now ?? time();
		if ( ! $this->options->bool( 'counter.enabled' ) || ! get_option( CounterStore::DB_VERSION_OPTION ) ) {
			return [];
		}
		if ( self::ALL_TIME === $seconds && (int) get_option( CounterStore::DB_VERSION_OPTION ) < 3 ) {
			return []; // No all-time totals before schema 3.
		}
		$key  = 'precision_analytics_list_' . md5( $seconds . '|' . $published . '|' . wp_json_encode( $this->settings() ) );
		$kept = self::kept( $key );
		if ( null !== $kept && $now - (int) $kept['at'] < self::listTtl( $seconds ) ) {
			return $kept['views'];
		}
		if ( ! self::lock( $key ) ) {
			return null !== $kept ? $kept['views'] : ( $wait ? self::await( $key ) : [] );
		}
		if ( null !== $kept && ! $wait ) {
			add_action(
				'shutdown',
				function () use ( $key, $seconds, $published, $kept ): void {
					NowEndpoint::finishResponse();
					try {
						$this->build( $key, $seconds, $published, time(), $kept );
					} finally {
						self::unlock( $key );
					}
				},
				1001
			);
			return $kept['views'];
		}
		try {
			return $this->build( $key, $seconds, $published, $now, $kept );
		} finally {
			self::unlock( $key );
		}
	}

	/**
	 * Work a window's list out and keep it (a day: an old copy beats none).
	 * If the counter can't answer, the old copy stays, to be tried again in
	 * a minute — an empty list would leave no box on pages cached meanwhile.
	 *
	 * @param array{at:int,views:array<int,int>}|null $kept
	 * @return array<int,int>
	 */
	private function build( string $key, int $seconds, int $published, int $now, ?array $kept ): array {
		$settings = $this->settings();
		$rate     = Counter::rate( $this->options );
		if ( self::ALL_TIME === $seconds ) {
			// "Published within" goes into the query: the most viewed of all time are mostly old stories.
			$pool = self::$pools[ $seconds . '|' . $published . '|' . $now ] ??= CounterStore::topAllTime( self::WINDOW_POOL, $settings['types'], $published > 0 ? $now - $published * 86400 : 0 );
		} else {
			$pool = self::$pools[ $seconds . '|' . $rate . '|' . $now ] ??= CounterStore::windowViews( $now - $seconds, self::WINDOW_POOL, $rate );
		}
		if ( null === $pool ) {
			if ( null !== $kept ) {
				set_transient( $key, [ 'at' => $now - self::listTtl( $seconds ) + 60, 'views' => $kept['views'] ], 86400 );
			}
			return $kept['views'] ?? [];
		}
		$min    = self::MIN_SAMPLES * $rate;
		$views  = array_filter( $pool, static fn( $v ) => $v >= $min );
		$ranked = self::rank(
			$views,
			self::meta( array_keys( $views ) ),
			[ 'max_age_days' => $published > 0 ? $published : 36500 ] + $settings + [ 'excluded_terms' => self::inCategories( array_keys( $views ), $settings['exclude_categories'] ) ],
			$now,
			self::LIST_KEEP
		);
		$out = [];
		foreach ( $ranked as [ $id, $count ] ) {
			$out[ (int) $id ] = (int) $count;
		}
		set_transient( $key, [ 'at' => $now, 'views' => $out ], 86400 );
		return $out;
	}

	/** @return array{at:int,views:array<int,int>}|null A window's kept list ($fresh: as stored now, not as this request first read it). */
	private static function kept( string $key, bool $fresh = false ): ?array {
		$kept = $fresh ? DataApiClient::freshTransient( $key ) : get_transient( $key );
		return is_array( $kept ) && isset( $kept['at'], $kept['views'] ) && is_array( $kept['views'] ) ? $kept : null;
	}

	/** A list another request is building for the first time: up to two seconds for its copy, else none. */
	private static function await( string $key ): array {
		for ( $i = 0; $i < 20; $i++ ) {
			usleep( 100000 );
			$kept = self::kept( $key, true );
			if ( null !== $kept ) {
				return $kept['views'];
			}
		}
		return [];
	}

	/** Seconds a window's list is kept fresh: a minute up to six hours, five up to two days, else (and all time) fifteen. */
	public static function listTtl( int $seconds ): int {
		if ( self::ALL_TIME === $seconds ) {
			return 900;
		}
		return $seconds <= 6 * 3600 ? 60 : ( $seconds <= 2 * 86400 ? 300 : 900 );
	}

	/**
	 * Stories published within $days days, from post ID => views (order kept).
	 *
	 * @param array<int,int> $views
	 * @return array<int,int>
	 */
	public static function publishedWithin( array $views, int $days, ?int $now = null ): array {
		$oldest = ( $now ?? time() ) - $days * 86400;
		$meta   = self::meta( array_keys( $views ) );
		return array_filter( $views, static fn( $id ) => ( $meta[ $id ]['date'] ?? 0 ) >= $oldest, ARRAY_FILTER_USE_KEY );
	}

	/**
	 * A box's source as "window.published" — "trending.0", "7d.0", "24h.2",
	 * "all.0" — or null if it isn't one: what's trending, or one of WINDOWS,
	 * and the days a story must have been published within (0–90; 0: any time).
	 *
	 * @return array{window:string,seconds:int,published:int,key:string}|null
	 */
	public static function source( string $window, int $published ): ?array {
		$window = strtolower( trim( $window ) );
		if ( $published < 0 || $published > 90 || ( 'trending' !== $window && ! in_array( $window, self::WINDOWS, true ) ) ) {
			return null;
		}
		$seconds = match ( $window ) {
			'trending' => 0,
			'all'      => self::ALL_TIME,
			default    => (int) $window * ( str_ends_with( $window, 'd' ) ? 86400 : 3600 ),
		};
		return [ 'window' => $window, 'seconds' => $seconds, 'published' => $published, 'key' => $window . '.' . $published ];
	}

	/** @return array{window:string,seconds:int,published:int,key:string}|null */
	public static function parseKey( string $key ): ?array {
		return preg_match( '/^([a-z0-9]{2,8})\.(\d{1,2})$/', $key, $m ) ? self::source( $m[1], (int) $m[2] ) : null;
	}

	/**
	 * Note that a page shows a box from this source, so /now will serve its
	 * list (it serves no others: each is a query, and anyone can ask) — and,
	 * with $counts, that a box shows view counts, so /now may send them;
	 * $depth: how many of the list's stories the page script needs to refill
	 * the box (its offset, its count, the stories earlier boxes of the list
	 * showed and the current post), kept as the deepest any page needed. One
	 * write a day per source at most (or when a box needs more of it);
	 * sources no page has shown for a month go, and only the MAX_SOURCES most
	 * recently shown are kept.
	 */
	public static function noteSource( string $key, ?int $now = null, bool $counts = false, int $depth = 0 ): void {
		$now               = $now ?? time();
		$stored            = get_option( self::SOURCES_OPTION, [] );
		[ $seen, $depths ] = self::splitSources( $stored );
		$depth             = min( self::LIST_KEEP, $depth );
		$deeper            = 'trending.0' !== $key && $depth > max( self::RANKED, (int) ( $depths[ $key ] ?? 0 ) ); // /now sends RANKED anyway.
		$due               = array_filter(
			[ 'trending.0' === $key ? '' : $key, $counts ? self::COUNTS : '' ],
			static fn( $k ) => '' !== $k && $now - (int) ( $seen[ $k ] ?? 0 ) >= 86400
		);
		if ( ! $due && ! $deeper ) {
			return;
		}
		// Onto the copy as stored now, not as this request first read it: two pages noting at once mustn't undo each other.
		[ $seen, $depths ] = self::splitSources( self::freshOption( self::SOURCES_OPTION ) ?? $stored );
		foreach ( $due as $k ) {
			$seen[ $k ] = max( $now, (int) ( $seen[ $k ] ?? 0 ) );
		}
		if ( $deeper ) {
			$depths[ $key ] = max( $depth, (int) ( $depths[ $key ] ?? 0 ) );
		}
		$seen    = array_filter( $seen, static fn( $at ) => $now - (int) $at < 30 * 86400 );
		$sources = array_diff_key( $seen, [ self::COUNTS => 0 ] );
		arsort( $sources );
		$sources = array_slice( $sources, 0, self::MAX_SOURCES, true );
		$depths  = array_intersect_key( $depths, $sources );
		update_option( self::SOURCES_OPTION, $sources + array_intersect_key( $seen, [ self::COUNTS => 0 ] ) + ( $depths ? [ self::DEPTHS => $depths ] : [] ), false );
	}

	/**
	 * The sources option as [source => when last shown (and the counts
	 * note), source => depth].
	 *
	 * @return array{0:array<string,int>,1:array<string,int>}
	 */
	private static function splitSources( mixed $stored ): array {
		$seen   = is_array( $stored ) ? $stored : [];
		$depths = is_array( $seen[ self::DEPTHS ] ?? null ) ? $seen[ self::DEPTHS ] : [];
		unset( $seen[ self::DEPTHS ] );
		return [ $seen, $depths ];
	}

	/** An option as the database holds it this moment, past this request's caches (null: not stored, or no database to ask). */
	private static function freshOption( string $name ): mixed {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_string( $raw ) ? maybe_unserialize( $raw ) : null;
	}

	/** How many of a source's stories pages' boxes need (0: no more than usual). */
	public static function sourceDepth( string $key ): int {
		$seen = get_option( self::SOURCES_OPTION, [] );
		return is_array( $seen ) && is_array( $seen[ self::DEPTHS ] ?? null ) ? (int) ( $seen[ self::DEPTHS ][ $key ] ?? 0 ) : 0;
	}

	/** Whether a page has shown a box with view counts in the last month. */
	public static function countsShown(): bool {
		$seen = get_option( self::SOURCES_OPTION, [] );
		return is_array( $seen ) && isset( $seen[ self::COUNTS ] );
	}

	/** Whether pages have shown a box from this source lately. */
	public static function sourceInUse( string $key ): bool {
		$seen = get_option( self::SOURCES_OPTION, [] );
		return is_array( $seen ) && isset( $seen[ $key ] );
	}

	/** One rebuild of a list at a time: an object-cache lock where there is one, else a short transient. */
	private static function lock( string $key ): bool {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $key . '_lock', 1, 'precision_analytics', 60 );
		}
		if ( false !== get_transient( $key . '_lock' ) ) {
			return false;
		}
		set_transient( $key . '_lock', 1, 60 );
		return true;
	}

	private static function unlock( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key . '_lock', 'precision_analytics' );
			return;
		}
		delete_transient( $key . '_lock' );
	}

	// --- Pure helpers (unit-tested) ------------------------------------------

	/**
	 * The stories that may trend, most viewed first: published, of a counted
	 * type, no password, recent enough, not by an excluded author or in an
	 * excluded category.
	 *
	 * @param array<int,int>                                                       $views    post ID => views.
	 * @param array<int,array{author:int,date:int,type:string,status:string,password:bool}> $meta post ID => facts.
	 * @param array<string,mixed>                                                  $settings settings() plus excluded_terms (post IDs in excluded categories).
	 * @return array<int,array{0:int,1:int}> [post ID, views], at most $limit.
	 */
	public static function rank( array $views, array $meta, array $settings, int $now, int $limit = self::RANKED ): array {
		$oldest   = $now - (int) $settings['max_age_days'] * 86400;
		$excluded = array_flip( array_map( 'intval', (array) ( $settings['excluded_terms'] ?? [] ) ) );
		$out      = [];
		foreach ( $views as $id => $count ) {
			$m = $meta[ $id ] ?? null;
			if (
				null === $m || 'publish' !== $m['status'] || $m['password']
				|| ! in_array( $m['type'], (array) $settings['types'], true )
				|| $m['date'] < $oldest
				|| in_array( $m['author'], (array) $settings['exclude_authors'], true )
				|| isset( $excluded[ $id ] )
			) {
				continue;
			}
			$out[] = [ (int) $id, (int) $count ];
		}
		usort( $out, static fn( $a, $b ) => $b[1] <=> $a[1] ?: $b[0] <=> $a[0] );
		return array_slice( $out, 0, $limit );
	}

	/**
	 * The trending IDs: the first $count ranked stories with at least
	 * $floor_pct % of the top story's views, and at least $min_views.
	 *
	 * @param array<int,array{0:int,1:int}> $ranked
	 * @return int[]
	 */
	public static function pick( array $ranked, int $count, int $floor_pct, int $min_views ): array {
		if ( ! $ranked ) {
			return [];
		}
		$floor = max( $min_views, (int) ceil( $ranked[0][1] * $floor_pct / 100 ) );
		$out   = [];
		foreach ( array_slice( $ranked, 0, $count ) as [ $id, $views ] ) {
			if ( $views >= $floor ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Each author's most read stories of the week, skipping guest and
	 * syndicated bylines (their GA4 and WordPress authors differ).
	 *
	 * @param array<int,int>                    $week  post ID => views over 7 days.
	 * @param array<int,array<string,mixed>>    $meta  post ID => facts (as rank()).
	 * @param int[]                             $guest post IDs with a guest byline.
	 * @return array<int,int[]> author ID => post IDs, most read first.
	 */
	public static function authorTops( array $week, array $meta, array $guest ): array {
		$guest = array_flip( $guest );
		$types = Counter::postTypes();
		$out   = [];
		arsort( $week );
		foreach ( $week as $id => $views ) {
			$m = $meta[ $id ] ?? null;
			if ( null === $m || 'publish' !== $m['status'] || $m['password'] || isset( $guest[ $id ] ) || ! in_array( $m['type'], $types, true ) || $views <= 0 ) {
				continue;
			}
			if ( count( $out[ $m['author'] ] ?? [] ) < self::AUTHOR_TOP ) {
				$out[ $m['author'] ][] = (int) $id;
			}
		}
		ksort( $out );
		return $out;
	}

	// --- Reading (any request) ----------------------------------------------

	/**
	 * The stored snapshot, or an empty one when it is missing or stale.
	 *
	 * @return array{at:int,ranked:array<int,array{0:int,1:int}>,trending:int[],authors:array<int,int[]>}
	 */
	public static function snapshot( ?int $now = null ): array {
		$state = self::$memo ?? ( self::$memo = self::read() );
		$fresh = ( $now ?? time() ) - (int) ( $state['at'] ?? 0 ) < self::STALE;
		return [
			'at'       => (int) ( $state['at'] ?? 0 ),
			'ranked'   => $fresh ? (array) ( $state['ranked'] ?? [] ) : [],
			'trending' => $fresh ? array_map( 'intval', (array) ( $state['trending'] ?? [] ) ) : [],
			'authors'  => (array) ( $state['authors'] ?? [] ), // A week's list keeps for a while.
		];
	}

	public static function isTrending( int $post_id ): bool {
		return in_array( $post_id, self::snapshot()['trending'], true );
	}

	/** @return int[] Ranked post IDs, most viewed first. */
	public static function rankedIds(): array {
		return array_map( static fn( $row ) => (int) $row[0], self::snapshot()['ranked'] );
	}

	/** @return array<int,int> post ID => views in the window. */
	public static function rankedViews(): array {
		$out = [];
		foreach ( self::snapshot()['ranked'] as [ $id, $views ] ) {
			$out[ (int) $id ] = (int) $views;
		}
		return $out;
	}

	/** @return int[] An author's most read stories this week. */
	public static function authorTop( int $author ): array {
		return array_map( 'intval', (array) ( self::snapshot()['authors'][ $author ] ?? [] ) );
	}

	/**
	 * How old the snapshot is, in seconds (PHP_INT_MAX if never made).
	 * $fresh reads the database itself, past this request's caches — to see
	 * a refresh another request has just made.
	 */
	public static function age( ?int $now = null, bool $fresh = false ): int {
		$state = $fresh ? self::readFresh() : self::read();
		$at    = (int) ( $state['at'] ?? 0 );
		return $at > 0 ? ( $now ?? time() ) - $at : PHP_INT_MAX;
	}

	/** @return array<string,mixed> */
	private static function readFresh(): array {
		global $wpdb;
		$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$state = is_string( $raw ) ? maybe_unserialize( $raw ) : [];
		return is_array( $state ) ? $state : [];
	}

	/** Forget this request's copy (tests; after a refresh elsewhere). */
	public static function forget(): void {
		self::$memo  = null;
		self::$pools = [];
	}

	// --- Storage and lookups -------------------------------------------------

	/** @return array<string,mixed> */
	private static function read(): array {
		$state = get_option( self::OPTION, [] );
		return is_array( $state ) ? $state : [];
	}

	/**
	 * The facts rank() needs, for many posts in one query.
	 *
	 * @param int[] $ids
	 * @return array<int,array{author:int,date:int,type:string,status:string,password:bool}>
	 */
	public static function meta( array $ids ): array {
		global $wpdb;
		$out = [];
		foreach ( array_chunk( array_values( array_filter( array_map( 'intval', $ids ) ) ), 1000 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT ID, post_author, post_date_gmt, post_type, post_status, post_password FROM {$wpdb->posts} WHERE ID IN ({$in})", $chunk ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				ARRAY_A
			);
			foreach ( $rows ?: [] as $r ) {
				$date               = strtotime( (string) $r['post_date_gmt'] . ' UTC' );
				$out[ (int) $r['ID'] ] = [
					'author'   => (int) $r['post_author'],
					'date'     => false === $date ? 0 : $date,
					'type'     => (string) $r['post_type'],
					'status'   => (string) $r['post_status'],
					'password' => '' !== (string) $r['post_password'],
				];
			}
		}
		return $out;
	}

	/**
	 * Which of these posts are in any of the given categories.
	 *
	 * @param int[]    $ids
	 * @param string[] $slugs
	 * @return int[]
	 */
	private static function inCategories( array $ids, array $slugs ): array {
		if ( ! $ids || ! $slugs ) {
			return [];
		}
		$terms = [];
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', $slug, 'category' );
			if ( $term ) {
				$terms[] = (int) $term->term_taxonomy_id;
			}
		}
		if ( ! $terms ) {
			return [];
		}
		global $wpdb;
		$ids  = array_values( array_map( 'intval', $ids ) );
		$in_t = implode( ',', array_fill( 0, count( $terms ), '%d' ) );
		$in_p = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$in_t}) AND object_id IN ({$in_p})", array_merge( $terms, $ids ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			)
		);
	}

	/**
	 * Posts with a guest or syndicated byline: a non-empty value in one of
	 * these meta keys (filter: precision_analytics/guest_byline_meta_keys).
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	private static function guestBylines( array $ids ): array {
		/**
		 * Meta keys that hold a guest or syndicated byline.
		 *
		 * @param string[] $keys Default [ 'author' ].
		 */
		$keys = array_values( array_filter( (array) apply_filters( 'precision_analytics/guest_byline_meta_keys', [ 'author' ] ), 'is_string' ) );
		if ( ! $ids || ! $keys ) {
			return [];
		}
		global $wpdb;
		$out = [];
		$in_k = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		foreach ( array_chunk( array_values( array_map( 'intval', $ids ) ), 1000 ) as $chunk ) {
			$in_p = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$out  = array_merge(
				$out,
				array_map(
					'intval',
					(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ({$in_k}) AND meta_value <> '' AND post_id IN ({$in_p})", array_merge( $keys, $chunk ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					)
				)
			);
		}
		return $out;
	}

	/** Whether a post carries a guest or syndicated byline. */
	public static function hasGuestByline( int $post_id ): bool {
		return '' !== self::guestByline( $post_id );
	}

	/** A post's guest or syndicated byline (the first of those meta keys with a value), or ''. */
	public static function guestByline( int $post_id ): string {
		/** This filter is documented in guestBylines(). */
		foreach ( (array) apply_filters( 'precision_analytics/guest_byline_meta_keys', [ 'author' ] ) as $key ) {
			$value = is_string( $key ) ? get_post_meta( $post_id, $key, true ) : '';
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	/**
	 * Usernames, author slugs or user IDs to user IDs (unknown ones skipped).
	 *
	 * @return int[]
	 */
	public static function authorIds( string $raw ): array {
		$ids = [];
		foreach ( Scope::tokens( $raw ) as $token ) {
			if ( ctype_digit( $token ) ) {
				$ids[] = (int) $token;
				continue;
			}
			$user = get_user_by( 'login', $token ) ?: get_user_by( 'slug', $token );
			if ( $user ) {
				$ids[] = (int) $user->ID;
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}
}
