<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

defined( 'ABSPATH' ) || exit;

/**
 * The site view counter's storage: one row per hour × post, holding the
 * ESTIMATED views that hour (each sampled beacon adds the sampling rate) and
 * how many beacons the estimate rests on, and from how many distinct
 * networks (address blocks) they came — so what readers are shown as
 * "trending" can't be bought by one network sending many beacons
 * (windowViews() credits each network at most one sampled view an hour).
 * Hours are UTC, stored as the
 * hour's start (a Unix timestamp), so they line up with Google's hours and
 * the live tally's whatever the site's time zone. Rows older than KEEP_DAYS
 * are pruned once a day.
 *
 * Increments are single atomic INSERT … ON DUPLICATE KEY UPDATEs, so
 * concurrent beacons can't lose counts.
 *
 * Beside the hours, each post's all-time total ([pa_views]): 'base', where
 * it started (WP Popular Posts' all-time count, imported once —
 * importWpp()), plus 'views', every view counted since. The hours are
 * pruned; the totals are not.
 */
final class Store {

	public const DB_VERSION        = '3'; // 2: + nets (distinct networks per post-hour); 3: + all-time totals.
	public const DB_VERSION_OPTION = 'precision_analytics_counter_db';

	/** When WP Popular Posts' counts were imported, and for how many posts (not autoloaded). */
	public const IMPORTED_OPTION = 'precision_analytics_views_imported';

	/** When the last prune ran (not autoloaded). */
	public const PRUNED_OPTION = 'precision_analytics_counter_pruned';

	/** Days of hourly rows kept. */
	public const KEEP_DAYS = 35;

	/** What importWpp() returns when WP Popular Posts stopped before the oldest hour kept. */
	public const TOO_LATE = -1;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pa_pageviews';
	}

	/** Each post's all-time total. */
	public static function totalsTable(): string {
		global $wpdb;
		return $wpdb->prefix . 'pa_view_totals';
	}

	/** WP Popular Posts' all-time counts (postid, pageviews). */
	public static function wppTable(): string {
		global $wpdb;
		return $wpdb->prefix . 'popularpostsdata';
	}

	/** Whether WP Popular Posts' all-time table is there (to import from). */
	public static function wppExists(): bool {
		global $wpdb;
		$wpp = self::wppTable();
		return $wpp === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpp ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** The start of the UTC hour $time falls in. */
	public static function hourOf( int $time ): int {
		return intdiv( $time, 3600 ) * 3600;
	}

	/** Create/upgrade the table when the stored schema version is stale. */
	public static function maybeInstall(): void {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Create the tables. dbDelta() can report success without creating
	 * anything, so the version option is only written once SHOW TABLES
	 * confirms they exist — a failed install retries next time. A new
	 * totals table starts from the hours kept (up to KEEP_DAYS of them).
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$totals  = self::totalsTable();
		$seed    = ! self::totalsExist();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			[
				"CREATE TABLE {$table} (
					post_id bigint(20) unsigned NOT NULL,
					hour int(10) unsigned NOT NULL,
					views int(10) unsigned NOT NULL DEFAULT 0,
					samples int(10) unsigned NOT NULL DEFAULT 0,
					nets smallint(5) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (post_id,hour),
					KEY hour (hour)
				) {$charset};",
				"CREATE TABLE {$totals} (
					post_id bigint(20) unsigned NOT NULL,
					base bigint(20) unsigned NOT NULL DEFAULT 0,
					views bigint(20) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (post_id)
				) {$charset};",
			]
		);

		if ( ! self::exists() || ! self::hasNets() || ! self::totalsExist() ) {
			return false;
		}
		if ( $seed ) {
			// Set (not added to): a beacon counted while this runs is in the hours summed.
			$wpdb->query( "INSERT INTO {$totals} (post_id, views) SELECT post_id, SUM(views) FROM {$table} GROUP BY post_id ON DUPLICATE KEY UPDATE views = VALUES(views)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		return true;
	}

	public static function totalsExist(): bool {
		global $wpdb;
		$totals = self::totalsTable();
		return $totals === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $totals ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Whether the table has the nets column (schema 2). */
	private static function hasNets(): bool {
		global $wpdb;
		return 'nets' === $wpdb->get_var( 'SHOW COLUMNS FROM ' . self::table() . " LIKE 'nets'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/** Recreate a missing table (see Clicks\Store::repair()). True only if it was missing and now exists. */
	public static function repair(): bool {
		return ! self::exists() && self::install();
	}

	public static function exists(): bool {
		global $wpdb;
		$table = self::table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() . ', ' . self::totalsTable() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		delete_option( self::DB_VERSION_OPTION );
		delete_option( self::PRUNED_OPTION );
		delete_option( self::IMPORTED_OPTION );
	}

	/**
	 * Add one sampled view in $hour, worth $weight views (the sampling
	 * rate); $new_net when it is the first this hour from its network —
	 * and to the post's all-time total. Returns false if the hour's write
	 * failed. A table still on an older schema (an upgrade whose install
	 * hasn't run yet) still counts the hour.
	 */
	public static function add( int $hour, int $post_id, int $weight, bool $new_net = false ): bool {
		global $wpdb;
		$table  = self::table();
		$nets   = $new_net ? 1 : 0;
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (post_id, hour, views, samples, nets) VALUES (%d, %d, %d, 1, %d) ON DUPLICATE KEY UPDATE views = views + %d, samples = samples + 1, nets = nets + %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id,
				$hour,
				$weight,
				$nets,
				$weight,
				$nets
			)
		);
		if ( false === $result ) {
			$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO {$table} (post_id, hour, views, samples) VALUES (%d, %d, %d, 1) ON DUPLICATE KEY UPDATE views = views + %d, samples = samples + 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$post_id,
					$hour,
					$weight,
					$weight
				)
			);
		}
		if ( false !== $result && (int) get_option( self::DB_VERSION_OPTION ) >= 3 ) {
			$totals = self::totalsTable();
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$totals} (post_id, views) VALUES (%d, %d) ON DUPLICATE KEY UPDATE views = views + %d", $post_id, $weight, $weight ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		return false !== $result;
	}

	/**
	 * Each post's all-time views: where its total started plus every view
	 * counted since. With $public, only published posts without a password
	 * (for anyone asking).
	 *
	 * @param int[] $post_ids
	 * @return array<int,int> post ID => views (posts with a total)
	 */
	public static function allTime( array $post_ids, bool $public = false ): array {
		global $wpdb;
		$post_ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) ), 0, 500 );
		if ( ! $post_ids ) {
			return [];
		}
		$totals = self::totalsTable();
		$in     = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$sql    = $public
			? "SELECT t.post_id, t.base + t.views AS views FROM {$totals} t INNER JOIN {$wpdb->posts} p ON p.ID = t.post_id WHERE t.post_id IN ({$in}) AND p.post_status = 'publish' AND p.post_password = ''"
			: "SELECT post_id, base + views AS views FROM {$totals} WHERE post_id IN ({$in})";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $post_ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %d placeholders.
		$out  = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = (int) $r['views'];
		}
		return $out;
	}

	/**
	 * The most viewed posts of all time (post ID => all-time views, most
	 * first): published, no password, of these types, published since
	 * $since (0: any time). Real views only — never the starting extra.
	 * Null when the query fails.
	 *
	 * @param string[] $types
	 * @return array<int,int>|null
	 */
	public static function topAllTime( int $limit, array $types, int $since = 0 ): ?array {
		global $wpdb;
		$types = array_values( array_filter( $types, 'is_string' ) );
		if ( ! $types || $limit < 1 ) {
			return [];
		}
		$totals = self::totalsTable();
		$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$after  = $since > 0 ? ' AND p.post_date_gmt >= %s' : '';
		$args   = array_merge( $types, $since > 0 ? [ gmdate( 'Y-m-d H:i:s', $since ) ] : [], [ $limit ] );
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.post_id, t.base + t.views AS views FROM {$totals} t INNER JOIN {$wpdb->posts} p ON p.ID = t.post_id WHERE p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN ({$in}){$after} AND t.base + t.views > 0 ORDER BY views DESC, t.post_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %s placeholders.
				$args
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return null;
		}
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = (int) $r['views'];
		}
		return $out;
	}

	/**
	 * Start each post's all-time total from WP Popular Posts' all-time count
	 * (its wp_popularpostsdata table): that count becomes the base, and of
	 * the views this counter had added to those posts, only those after WP
	 * Popular Posts' last recorded view stay — it has the earlier ones too.
	 * Copied while it is still counting, that is next to none; copied after
	 * it was turned off, every view since, from the hours kept (KEEP_DAYS;
	 * the hour it stopped in pro rata). Copied again with no view recorded
	 * since the last copy, only the base is refreshed: the counter has added
	 * every view since to the totals, older hours included. Posts it has no
	 * count for keep theirs. TOO_LATE, copying nothing, when it stopped
	 * before the oldest hour kept (the views counted in between can't be
	 * told apart any more); null when its table isn't there or the copy
	 * failed; else how many posts got a count.
	 */
	public static function importWpp( ?int $now = null ): ?int {
		global $wpdb;
		$wpp = self::wppTable();
		if ( ! self::totalsExist() || ! self::wppExists() ) {
			return null;
		}
		$now   = $now ?? time();
		$stop  = self::wppStopped( $now );
		$hour  = self::hourOf( $stop );
		$prior = get_option( self::IMPORTED_OPTION );
		$again = is_array( $prior ) && (int) ( $prior['from'] ?? 0 ) === $stop;
		if ( ! $again && $hour < self::hourOf( $now ) - self::KEEP_DAYS * 86400 ) {
			return self::TOO_LATE;
		}
		$end    = min( $now, $hour + 3600 );
		$share  = $end > $hour ? ( $end - $stop ) / ( $end - $hour ) : 0.0; // Of the views counted in the hour it stopped in, the part after.
		$types  = Counter::postTypes();
		$table  = self::table();
		$totals = self::totalsTable();
		$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$copied = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %s placeholders.
				"INSERT INTO {$totals} (post_id, base, views) SELECT d.postid, d.pageviews, COALESCE(h.since, 0) FROM {$wpp} d INNER JOIN {$wpdb->posts} p ON p.ID = d.postid LEFT JOIN (SELECT post_id, SUM(IF(hour = %d, ROUND(views * %f), views)) AS since FROM {$table} WHERE hour >= %d GROUP BY post_id) h ON h.post_id = d.postid WHERE d.pageviews > 0 AND p.post_type IN ({$in}) ON DUPLICATE KEY UPDATE base = VALUES(base)" . ( $again ? '' : ', views = VALUES(views)' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- only fixed SQL text is added.
				array_merge( [ $hour, $share, $hour ], $types )
			)
		);
		if ( false === $copied ) {
			return null;
		}
		$posts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpp} d INNER JOIN {$wpdb->posts} p ON p.ID = d.postid WHERE d.pageviews > 0 AND p.post_type IN ({$in})", $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		update_option( self::IMPORTED_OPTION, [ 'at' => $now, 'posts' => $posts, 'from' => $stop ], false );
		return $posts;
	}

	/**
	 * When WP Popular Posts recorded its last view: its newest last_viewed,
	 * written in the site's time zone. Never after $now; $now when there's
	 * none to read (nothing then carries over).
	 */
	private static function wppStopped( int $now ): int {
		global $wpdb;
		$last = (string) $wpdb->get_var( 'SELECT MAX(last_viewed) FROM ' . self::wppTable() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		try {
			$at = '' === $last ? $now : ( new \DateTimeImmutable( $last, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			$at = $now;
		}
		return $at > 0 ? min( $now, $at ) : $now; // A zero date says nothing.
	}

	/**
	 * Each post's views per hour, from the hour $from starts in.
	 *
	 * @param int[] $post_ids
	 * @return array<int,array<int,int>> post ID => [hour start => views]
	 */
	public static function hourly( array $post_ids, int $from ): array {
		global $wpdb;
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( ! $post_ids ) {
			return [];
		}
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per ID in $in.
				"SELECT post_id, hour, views FROM {$table} WHERE post_id IN ({$in}) AND hour >= %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $post_ids, [ self::hourOf( $from ) ] )
			),
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ][ (int) $r['hour'] ] = (int) $r['views'];
		}
		return $out;
	}

	/**
	 * The SQL for a counted-views sum: credited by network breadth when
	 * $per_net > 0 (as windowViews(): an hour's views from one network count
	 * at most $per_net), so a burst of forged beacons can't stand in for
	 * Google's figures.
	 */
	private static function credited( string $alias, int $per_net ): string {
		$col = '' === $alias ? '' : $alias . '.';
		return $per_net > 0 ? "CASE WHEN {$col}nets = 0 THEN {$col}views ELSE LEAST({$col}views, {$col}nets * " . (int) $per_net . ") END" : "{$col}views";
	}

	/**
	 * Each post's counted views over its own hours — post ID => [first hour
	 * start, last hour start], both counted whole — in one grouped query:
	 * post ID => [views, the first hour that had any].
	 *
	 * @param array<int,array{0:int,1:int}> $bounds
	 * @return array<int,array{views:int,first:int}>
	 */
	public static function spans( array $bounds, int $per_net = 0 ): array {
		global $wpdb;
		$clauses = [];
		$args    = [];
		foreach ( $bounds as $id => [ $first, $last ] ) {
			if ( (int) $id > 0 && (int) $last >= (int) $first ) {
				$clauses[] = '(post_id = %d AND hour >= %d AND hour <= %d)';
				array_push( $args, (int) $id, (int) $first, (int) $last );
			}
		}
		if ( ! $clauses ) {
			return [];
		}
		$table = self::table();
		$sum   = self::credited( '', $per_net );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT post_id, SUM({$sum}) AS views, MIN(hour) AS first FROM {$table} WHERE " . implode( ' OR ', $clauses ) . ' GROUP BY post_id', $args ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one set of placeholders per clause.
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = [ 'views' => (int) $r['views'], 'first' => (int) $r['first'] ];
		}
		return $out;
	}

	/**
	 * Each of an author's published posts' counted views in the whole hours
	 * between $from and $to (an hour straddling either isn't counted), post
	 * ID => [views, the first hour that had any] — one grouped query.
	 *
	 * @return array<int,array{views:int,first:int}>
	 */
	public static function authorSpan( int $author, int $from, int $to, int $per_net = 0 ): array {
		global $wpdb;
		$first = self::hourOf( $from ) < $from ? self::hourOf( $from ) + 3600 : self::hourOf( $from );
		$last  = $to - 3600; // The last hour that ends by $to.
		if ( $author <= 0 || $last < $first ) {
			return [];
		}
		$table = self::table();
		$sum   = self::credited( 'c', $per_net );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT c.post_id, SUM({$sum}) AS views, MIN(c.hour) AS first FROM {$table} c INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id WHERE c.hour >= %d AND c.hour <= %d AND p.post_author = %d AND p.post_status = 'publish' GROUP BY c.post_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$first,
				$last,
				$author
			),
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = [ 'views' => (int) $r['views'], 'first' => (int) $r['first'] ];
		}
		return $out;
	}

	/**
	 * The views per hour of one author's published posts, from the hour
	 * $from starts in (as hourly(), for posts not known in advance).
	 *
	 * @return array<int,array<int,int>> post ID => [hour start => views]
	 */
	public static function authorHourly( int $author, int $from ): array {
		global $wpdb;
		if ( $author <= 0 ) {
			return [];
		}
		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT c.post_id, c.hour, c.views FROM {$table} c INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id WHERE c.hour >= %d AND p.post_author = %d AND p.post_status = 'publish'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::hourOf( $from ),
				$author
			),
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ][ (int) $r['hour'] ] = (int) $r['views'];
		}
		return $out;
	}

	/**
	 * Each post's kept total and the first hour it covers.
	 *
	 * @param int[] $post_ids
	 * @return array<int,array{views:int,samples:int,first:int}> post ID => totals (posts with any)
	 */
	public static function totals( array $post_ids ): array {
		global $wpdb;
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( ! $post_ids ) {
			return [];
		}
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per ID in $in.
				"SELECT post_id, SUM(views) AS views, SUM(samples) AS samples, MIN(hour) AS first FROM {$table} WHERE post_id IN ({$in}) GROUP BY post_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$post_ids
			),
			ARRAY_A
		);
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = [ 'views' => (int) $r['views'], 'samples' => (int) $r['samples'], 'first' => (int) $r['first'] ];
		}
		return $out;
	}

	/**
	 * Each post's views over a rolling window ending now: the hours after
	 * $from in full, and the hour $from falls in pro rata (the part of it
	 * inside the window), so "the last 3 hours" means 180 minutes, not
	 * "this hour and the two before it". Most viewed first.
	 *
	 * With $per_net (the counter rate), each hour credits at most that many
	 * views per distinct network: what readers see as popular then needs
	 * many readers, not many beacons from a few networks. Hours counted
	 * before networks were (nets = 0) count in full.
	 *
	 * @return array<int,int>|null post ID => views (only posts with some); null if the query failed.
	 */
	public static function windowViews( int $from, int $limit, int $per_net = 0, ?int $to = null ): ?array {
		global $wpdb;
		$table  = self::table();
		$first  = self::hourOf( $from );
		$share  = ( $first + 3600 - $from ) / 3600; // Of the first hour, the part inside the window.
		$credit = $per_net > 0 ? 'CASE WHEN nets = 0 THEN views ELSE LEAST(views, nets * ' . (int) $per_net . ') END' : 'views';
		if ( null === $to ) {
			$sql = $wpdb->prepare(
				"SELECT post_id, ROUND(SUM(CASE WHEN hour = %d THEN {$credit} * %f ELSE {$credit} END)) AS views FROM {$table} WHERE hour >= %d GROUP BY post_id HAVING views > 0 ORDER BY views DESC, post_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$first,
				$share,
				$first,
				$limit
			);
		} else {
			// A closed range ("Yesterday"): up to $to, with the part of its hour before it (a half-hour time zone's midnight).
			$last = self::hourOf( $to );
			$tail = $last === $first ? ( $to - $from ) / 3600 : ( $to - $last ) / 3600;
			$sql  = $wpdb->prepare(
				"SELECT post_id, ROUND(SUM(CASE WHEN hour = %d THEN {$credit} * %f WHEN hour = %d THEN {$credit} * %f ELSE {$credit} END)) AS views FROM {$table} WHERE hour >= %d AND hour < %d GROUP BY post_id HAVING views > 0 ORDER BY views DESC, post_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$last,
				$tail,
				$first,
				$share,
				$first,
				$to,
				$limit
			);
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		if ( ! empty( $wpdb->last_error ) ) {
			return null; // The query failed (killed, timed out, connection lost): not the same as nothing counted.
		}
		$out = [];
		foreach ( $rows ?: [] as $r ) {
			$out[ (int) $r['post_id'] ] = (int) $r['views'];
		}
		return $out;
	}

	/**
	 * These posts' counted views together, hour by hour, from the hour
	 * starting at $first to the one starting at $last (both counted whole):
	 * hour start => views, in one grouped query; null if it failed.
	 *
	 * @param int[] $ids
	 * @return array<int,int>|null
	 */
	public static function hoursOf( array $ids, int $first, int $last ): ?array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( ! $ids || $last < $first ) {
			return [];
		}
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT hour, SUM(views) AS views FROM {$table} WHERE post_id IN ({$in}) AND hour >= %d AND hour <= %d GROUP BY hour", array_merge( $ids, [ $first, $last ] ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per ID.
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return null;
		}
		$out = [];
		foreach ( $rows as $r ) {
			$out[ (int) $r['hour'] ] = (int) $r['views'];
		}
		return $out;
	}

	/**
	 * Every post's counted views in the hours starting from $from up to (not
	 * including) $to — hour starts — in one query on the hour index; null if
	 * the query failed.
	 */
	public static function sumViews( int $from, int $to ): ?int {
		global $wpdb;
		$table = self::table();
		$sum   = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(views), 0) FROM {$table} WHERE hour >= %d AND hour < %d", self::hourOf( $from ), self::hourOf( $to ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		return null === $sum || ! empty( $wpdb->last_error ) ? null : (int) $sum;
	}

	/**
	 * Drop rows older than KEEP_DAYS, at most once a day, in batches so a
	 * long-unpruned table can't hold one big lock.
	 */
	public static function maybePrune( ?int $now = null ): void {
		$now = $now ?? time();
		if ( $now - (int) get_option( self::PRUNED_OPTION, 0 ) < 86400 || ! get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}
		update_option( self::PRUNED_OPTION, $now, false );
		global $wpdb;
		$table  = self::table();
		$cutoff = self::hourOf( $now ) - self::KEEP_DAYS * 86400;
		for ( $i = 0; $i < 20; $i++ ) {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE hour < %d LIMIT 10000", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			if ( ! is_int( $deleted ) || $deleted < 10000 ) {
				break;
			}
		}
	}
}
