<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Clicks;

defined( 'ABSPATH' ) || exit;

/**
 * Click + view storage, as daily aggregates — never one row per event.
 *
 * pa_clicks: one row per day × post × link, holding that day's clicks. It
 * grows with the number of distinct links clicked per day (hundreds), not
 * with traffic. pa_views: one row per day × post, holding the ESTIMATED page
 * views (each sampled beacon adds the sampling rate) and how many beacons
 * the estimate rests on, so the report can show its margin of error.
 * Increments are single atomic INSERT … ON DUPLICATE KEY UPDATEs, so
 * concurrent hits can't lose counts. Days are in the site's timezone.
 */
final class Store {

	public const DB_VERSION        = '2'; // 2: + pa_views.
	public const DB_VERSION_OPTION = 'precision_analytics_clicks_db';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pa_clicks';
	}

	public static function viewsTable(): string {
		global $wpdb;
		return $wpdb->prefix . 'pa_views';
	}

	/** Create/upgrade the tables when the stored schema version is stale. */
	public static function maybeInstall(): void {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Create both tables. dbDelta() can report success without creating
	 * anything, so the version option is only written once SHOW TABLES
	 * confirms they exist — a failed install retries next time.
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$clicks  = self::table();
		$views   = self::viewsTable();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			[
				"CREATE TABLE {$clicks} (
					day date NOT NULL,
					post_id bigint(20) unsigned NOT NULL,
					url_hash char(32) NOT NULL,
					url varchar(2048) NOT NULL,
					domain varchar(191) NOT NULL,
					clicks int(10) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (day,post_id,url_hash),
					KEY post_day (post_id,day),
					KEY domain_day (domain,day)
				) {$charset};",
				"CREATE TABLE {$views} (
					day date NOT NULL,
					post_id bigint(20) unsigned NOT NULL,
					views int(10) unsigned NOT NULL DEFAULT 0,
					samples int(10) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (day,post_id),
					KEY post_day (post_id,day)
				) {$charset};",
			]
		);

		if ( ! self::exists() ) {
			return false;
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		return true;
	}

	/**
	 * Recreate missing tables although tracking is on — enabled outside the
	 * settings screen (WP-CLI, an options import) or carried over by a
	 * migration that skipped custom tables, where the version option says
	 * "installed". True only if a table was missing and both now exist.
	 */
	public static function repair(): bool {
		return ! self::exists() && self::install();
	}

	/** Both tables present? */
	public static function exists(): bool {
		return self::tableExists( self::table() ) && self::tableExists( self::viewsTable() );
	}

	/** Either table present — i.e. there may be data worth repairing for. */
	public static function anyExists(): bool {
		return self::tableExists( self::table() ) || self::tableExists( self::viewsTable() );
	}

	private static function tableExists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() . ', ' . self::viewsTable() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		delete_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Add one sampled view, worth $weight page views (the sampling rate).
	 * Returns false if the write failed.
	 */
	public static function addView( string $day, int $post_id, int $weight ): bool {
		global $wpdb;
		$table  = self::viewsTable();
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (day, post_id, views, samples) VALUES (%s, %d, %d, 1) ON DUPLICATE KEY UPDATE views = views + %d, samples = samples + 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$day,
				$post_id,
				$weight,
				$weight
			)
		);
		return false !== $result;
	}

	/**
	 * Record that views were being counted for $post_id on $day, even if no
	 * sampled view has arrived yet (a 0/0 row). The CTR numerator counts only
	 * clicks on such days, so clicks from a period when views were off can't
	 * inflate a click-through rate. One no-op write per click when it exists.
	 */
	public static function markViewDay( string $day, int $post_id ): void {
		global $wpdb;
		$table = self::viewsTable();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (day, post_id, views, samples) VALUES (%s, %d, 0, 0) ON DUPLICATE KEY UPDATE post_id = post_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$day,
				$post_id
			)
		);
	}

	/**
	 * Per-post clicks made on days views were being counted — the CTR
	 * numerator (see markViewDay()).
	 *
	 * @return array<int,int> post_id => clicks
	 */
	public static function clicksOnViewDays( string $from, string $to ): array {
		global $wpdb;
		$clicks = self::table();
		$views  = self::viewsTable();
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT c.post_id, SUM(c.clicks) AS clicks FROM {$clicks} c INNER JOIN {$views} v ON v.day = c.day AND v.post_id = c.post_id WHERE c.day BETWEEN %s AND %s GROUP BY c.post_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to
			),
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = (int) $r['clicks'];
		}
		return $out;
	}

	/**
	 * Estimated views per post for a day range (every post with any views).
	 *
	 * @return array<int,array{views:int,samples:int}> post_id => totals
	 */
	public static function viewsByPost( string $from, string $to, int $limit = 500 ): array {
		global $wpdb;
		$table = self::viewsTable();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_id, SUM(views) AS views, SUM(samples) AS samples FROM {$table} WHERE day BETWEEN %s AND %s GROUP BY post_id ORDER BY views DESC, post_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to,
				$limit
			),
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = [ 'views' => (int) $r['views'], 'samples' => (int) $r['samples'] ];
		}
		return $out;
	}

	/**
	 * Estimated views per post for a day range, for the given posts only.
	 *
	 * @param int[] $ids
	 * @return array<int,array{views:int,samples:int}> post_id => totals (posts with some)
	 */
	public static function viewsFor( string $from, string $to, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return [];
		}
		$table = self::viewsTable();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT post_id, SUM(views) AS views, SUM(samples) AS samples FROM {$table} WHERE day BETWEEN %s AND %s AND post_id IN ({$in}) GROUP BY post_id", array_merge( [ $from, $to ], $ids ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %d placeholders.
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = [ 'views' => (int) $r['views'], 'samples' => (int) $r['samples'] ];
		}
		return $out;
	}

	/** @return array{views:int,samples:int} */
	public static function viewsTotal( string $from, string $to ): array {
		global $wpdb;
		$table = self::viewsTable();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COALESCE(SUM(views),0) AS views, COALESCE(SUM(samples),0) AS samples FROM {$table} WHERE day BETWEEN %s AND %s", $from, $to ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return [ 'views' => (int) ( $row['views'] ?? 0 ), 'samples' => (int) ( $row['samples'] ?? 0 ) ];
	}

	/**
	 * Clicks and estimated views per day, for the report's chart. ctr_clicks
	 * holds only clicks made where views were being counted (see
	 * markViewDay()), as in the headline click-through rate.
	 *
	 * @return array<string,array{clicks:int,ctr_clicks:int,views:int,samples:int}> Y-m-d => totals, oldest first (days with a row only)
	 */
	public static function daily( string $from, string $to ): array {
		global $wpdb;
		$clicks = self::table();
		$views  = self::viewsTable();
		$blank  = [ 'clicks' => 0, 'ctr_clicks' => 0, 'views' => 0, 'samples' => 0 ];
		$out    = [];
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT c.day, SUM(c.clicks) AS clicks, SUM(CASE WHEN v.post_id IS NULL THEN 0 ELSE c.clicks END) AS ctr_clicks FROM {$clicks} c LEFT JOIN {$views} v ON v.day = c.day AND v.post_id = c.post_id WHERE c.day BETWEEN %s AND %s GROUP BY c.day", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to
			),
			ARRAY_A
		);
		foreach ( $rows ?: [] as $r ) {
			$out[ (string) $r['day'] ] = [ 'clicks' => (int) $r['clicks'], 'ctr_clicks' => (int) $r['ctr_clicks'] ] + $blank;
		}
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT day, SUM(views) AS views, SUM(samples) AS samples FROM {$views} WHERE day BETWEEN %s AND %s GROUP BY day", $from, $to ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		foreach ( $rows ?: [] as $r ) {
			$day         = (string) $r['day'];
			$out[ $day ] = [ 'views' => (int) $r['views'], 'samples' => (int) $r['samples'] ] + ( $out[ $day ] ?? $blank );
		}
		ksort( $out );
		return $out;
	}

	/** The first day any click or view was recorded (Y-m-d), or null before the first. */
	public static function firstDay(): ?string {
		global $wpdb;
		$clicks = self::table();
		$views  = self::viewsTable();
		$day    = $wpdb->get_var( "SELECT MIN(day) FROM ( SELECT MIN(day) AS day FROM {$clicks} UNION ALL SELECT MIN(day) FROM {$views} ) t" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_string( $day ) && '' !== $day ? $day : null;
	}

	/**
	 * Daily per-post rows for the posts CSV: every day/post pair with views
	 * or clicks.
	 *
	 * @return array<int,array{day:string,post_id:int,views:int,samples:int,clicks:int}>
	 */
	public static function dailyPosts( string $from, string $to ): array {
		global $wpdb;
		$clicks = self::table();
		$views  = self::viewsTable();
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT day, post_id, SUM(views) AS views, SUM(samples) AS samples, SUM(clicks) AS clicks FROM ( SELECT day, post_id, views, samples, 0 AS clicks FROM {$views} WHERE day BETWEEN %s AND %s UNION ALL SELECT day, post_id, 0, 0, clicks FROM {$clicks} WHERE day BETWEEN %s AND %s ) t GROUP BY day, post_id ORDER BY day, post_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to,
				$from,
				$to
			),
			ARRAY_A
		);
		return array_map(
			static fn( $r ) => [ 'day' => (string) $r['day'], 'post_id' => (int) $r['post_id'], 'views' => (int) $r['views'], 'samples' => (int) $r['samples'], 'clicks' => (int) $r['clicks'] ],
			$rows ?: []
		);
	}

	/** Add one click. Returns false if the write failed. */
	public static function increment( string $day, int $post_id, string $url, string $domain ): bool {
		global $wpdb;
		$table  = self::table();
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (day, post_id, url_hash, url, domain, clicks) VALUES (%s, %d, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE clicks = clicks + 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$day,
				$post_id,
				md5( $url ),
				$url,
				substr( $domain, 0, 191 )
			)
		);
		return false !== $result;
	}

	/**
	 * Per-post totals for a day range, busiest first.
	 *
	 * @return array<int,array{post_id:int,clicks:int}>
	 */
	public static function byPost( string $from, string $to, int $limit = 500 ): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_id, SUM(clicks) AS clicks FROM {$table} WHERE day BETWEEN %s AND %s GROUP BY post_id ORDER BY clicks DESC, post_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to,
				$limit
			),
			ARRAY_A
		);
		return array_map( static fn( $r ) => [ 'post_id' => (int) $r['post_id'], 'clicks' => (int) $r['clicks'] ], $rows ?: [] );
	}

	/**
	 * Clicks per post for a day range, for the given posts only.
	 *
	 * @param int[] $ids
	 * @return array<int,int> post_id => clicks (posts with some)
	 */
	public static function clicksFor( string $from, string $to, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return [];
		}
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT post_id, SUM(clicks) AS clicks FROM {$table} WHERE day BETWEEN %s AND %s AND post_id IN ({$in}) GROUP BY post_id", array_merge( [ $from, $to ], $ids ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %d placeholders.
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = (int) $r['clicks'];
		}
		return array_filter( $out );
	}

	/**
	 * Per-link totals for the given posts, busiest first within each post.
	 * ctr_clicks counts only clicks made on days views were being counted
	 * for that post (see markViewDay()).
	 *
	 * @param int[] $post_ids
	 * @return array<int,array<int,array{url:string,domain:string,clicks:int,ctr_clicks:int}>> post_id => links
	 */
	public static function linksFor( array $post_ids, string $from, string $to ): array {
		global $wpdb;
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( ! $post_ids ) {
			return [];
		}
		$clicks = self::table();
		$views  = self::viewsTable();
		$in     = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per ID in $in.
				"SELECT c.post_id, MAX(c.url) AS url, MAX(c.domain) AS domain, SUM(c.clicks) AS clicks, SUM(CASE WHEN v.post_id IS NULL THEN 0 ELSE c.clicks END) AS ctr_clicks FROM {$clicks} c LEFT JOIN {$views} v ON v.day = c.day AND v.post_id = c.post_id WHERE c.day BETWEEN %s AND %s AND c.post_id IN ({$in}) GROUP BY c.post_id, c.url_hash ORDER BY c.post_id, clicks DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( [ $from, $to ], $post_ids )
			),
			ARRAY_A
		);

		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ][] = [ 'url' => (string) $r['url'], 'domain' => (string) $r['domain'], 'clicks' => (int) $r['clicks'], 'ctr_clicks' => (int) $r['ctr_clicks'] ];
		}
		return $out;
	}

	/**
	 * Destination view: domains busiest first, each with its URLs.
	 *
	 * @return array<int,array{domain:string,clicks:int,urls:array<int,array{url:string,clicks:int}>}>
	 */
	public static function byDomain( string $from, string $to, int $limit = 200 ): array {
		global $wpdb;
		$table   = self::table();
		$domains = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT domain, SUM(clicks) AS clicks FROM {$table} WHERE day BETWEEN %s AND %s GROUP BY domain ORDER BY clicks DESC, domain LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to,
				$limit
			),
			ARRAY_A
		) ?: [];
		if ( ! $domains ) {
			return [];
		}

		$names = array_column( $domains, 'domain' );
		$in    = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$urls  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s per domain in $in.
				"SELECT domain, MAX(url) AS url, SUM(clicks) AS clicks FROM {$table} WHERE day BETWEEN %s AND %s AND domain IN ({$in}) GROUP BY domain, url_hash ORDER BY clicks DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( [ $from, $to ], $names )
			),
			ARRAY_A
		) ?: [];

		$by = [];
		foreach ( $urls as $u ) {
			$by[ (string) $u['domain'] ][] = [ 'url' => (string) $u['url'], 'clicks' => (int) $u['clicks'] ];
		}
		return array_map(
			static fn( $d ) => [ 'domain' => (string) $d['domain'], 'clicks' => (int) $d['clicks'], 'urls' => $by[ (string) $d['domain'] ] ?? [] ],
			$domains
		);
	}

	/**
	 * Every row in range, for CSV export.
	 *
	 * @return array<int,array{day:string,post_id:int,url:string,domain:string,clicks:int}>
	 */
	public static function rows( string $from, string $to ): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT day, post_id, url, domain, clicks FROM {$table} WHERE day BETWEEN %s AND %s ORDER BY day, post_id, clicks DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to
			),
			ARRAY_A
		);
		return array_map(
			static fn( $r ) => [ 'day' => (string) $r['day'], 'post_id' => (int) $r['post_id'], 'url' => (string) $r['url'], 'domain' => (string) $r['domain'], 'clicks' => (int) $r['clicks'] ],
			$rows ?: []
		);
	}

	/** Total clicks in range. */
	public static function total( string $from, string $to ): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COALESCE(SUM(clicks),0) FROM {$table} WHERE day BETWEEN %s AND %s", $from, $to ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}
