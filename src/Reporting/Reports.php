<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Reporting\Auth\AuthInterface;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\OAuthAuth;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountAuth;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Typed reads over the cached GA4 reports, plus the refresh methods the sync
 * cron calls. Front-end consumers call the read methods only; a cache miss
 * triggers a single best-effort live fetch so data appears before the first
 * cron tick, and every window read is registered so the cron keeps it fresh
 * for as long as something reads it (a week).
 *
 * Failure behavior: API errors fall through to the last good cached value —
 * or, when there is none, are negative-cached briefly so page views don't
 * retry the API. The retry window is armed BEFORE a live fetch, so concurrent
 * requests during the (up to 20s) in-flight call serve empty instead of
 * stacking their own API calls.
 *
 * Cache keys are per WINDOW only. The GA4 request doesn't depend on
 * post_type — that filter is applied at read time in hydrate() — so keying by
 * post_type would only duplicate identical payloads and API calls.
 */
final class Reports {

	/** Seconds an API error (or in-flight fetch) blocks further live attempts. */
	public const ERROR_RETRY_DELAY = 60;

	/** Ranked rows stored per window — plenty for count<=50 even after filtering. */
	public const MAX_RANKED = 500;

	/** Fingerprint of the last method/account/property a Data API call succeeded for. */
	public const VERIFIED_OPTION = 'precision_analytics_reporting_verified';

	/** When summary() was last read (the sync refreshes it only while something reads it). */
	public const SUMMARY_READ_OPTION = 'precision_analytics_summary_read';

	/** The GA4 property's time zone, as Google last reported it (hour windows are in its clock). */
	public const TIME_ZONE_OPTION = 'precision_analytics_property_tz';

	/** Largest popular-posts windows: 30 days by the hour, two years by the day. */
	public const MAX_HOURS = 720;
	public const MAX_DAYS  = 730;

	/** The smallest request that proves access (Test connection, and a sync with nothing else to do). */
	private const PROOF_REQUEST = [
		'dateRanges' => [ [ 'startDate' => '1daysAgo', 'endDate' => 'today' ] ],
		'metrics'    => [ [ 'name' => 'activeUsers' ] ],
		'limit'      => 1,
	];

	/** Something read within this long is kept warm by the sync. */
	private const READ_WITHIN = 604800;

	public function __construct(
		private Options $options,
		private ?DataApiClient $client = null
	) {}

	public function isConfigured(): bool {
		return $this->options->bool( 'reporting.enabled' )
			&& '' !== trim( $this->options->str( 'reporting.property_id' ) )
			&& $this->auth()->isConfigured();
	}

	/** Newest fetch timestamp across all cached entries (0 if never). */
	public function lastSync(): int {
		$all  = get_option( Cache::OPTION, [] );
		$last = 0;
		if ( is_array( $all ) ) {
			foreach ( $all as $entry ) {
				$last = max( $last, (int) ( $entry['fetched'] ?? 0 ) );
			}
		}
		return $last;
	}

	// --- Summary ----------------------------------------------------------

	/** @return array{totalUsers:int,sessions:int,screenPageViews:int} */
	public function summary(): array {
		self::noteRead( self::SUMMARY_READ_OPTION );
		$data = self::servable( 'summary:28d' );
		if ( null === $data ) {
			self::arm( 'summary:28d' );
			$data = $this->refreshSummary();
		}
		return [
			'totalUsers'      => (int) ( $data['totalUsers'] ?? 0 ),
			'sessions'        => (int) ( $data['sessions'] ?? 0 ),
			'screenPageViews' => (int) ( $data['screenPageViews'] ?? 0 ),
		];
	}

	/** @return array<string,int> */
	public function refreshSummary(): array {
		$request = [
			'dateRanges' => [ [ 'startDate' => '28daysAgo', 'endDate' => 'today' ] ],
			'metrics'    => [ [ 'name' => 'totalUsers' ], [ 'name' => 'sessions' ], [ 'name' => 'screenPageViews' ] ],
		];

		$response = $this->client()->runReport( $this->withHosts( $request ) );
		$this->noteAccess( $response );
		if ( is_wp_error( $response ) ) {
			return $this->lastGoodOrNegative( 'summary:28d' );
		}

		$values = $response['rows'][0]['metricValues'] ?? [];
		$data   = [
			'totalUsers'      => (int) ( $values[0]['value'] ?? 0 ),
			'sessions'        => (int) ( $values[1]['value'] ?? 0 ),
			'screenPageViews' => (int) ( $values[2]['value'] ?? 0 ),
		];
		Cache::put( 'summary:28d', $data, time() );
		return $data;
	}

	// --- Popular posts ----------------------------------------------------

	/**
	 * Ranked posts for a window. $window is like "12h" (hours) or "7d" (days);
	 * unparseable input falls back to the default 7d window.
	 *
	 * @return array<int,array{post:WP_Post,views:int}>
	 */
	public function popularPosts( string $window = '7d', int $count = 5, string $post_type = '' ): array {
		$window = self::canonicalWindow( $window );

		// Register the window as read, so the sync cron keeps it fresh (and only while it is read).
		SignatureRegistry::touch( $window );

		$signature = self::popularSignature( $window );
		$ranked    = self::servable( $signature );
		if ( null === $ranked ) {
			self::arm( $signature );
			$ranked = $this->refreshPopularPosts( $window );
		}
		return $this->hydrate( is_array( $ranked ) ? $ranked : [], max( 1, $count ), $post_type );
	}

	/**
	 * Fetch, rank, and cache the popular-posts list for a window.
	 *
	 * @return array<int,array{key:string,views:int}>
	 */
	public function refreshPopularPosts( string $window ): array {
		$window    = self::canonicalWindow( $window );
		$signature = self::popularSignature( $window );
		$spec      = self::windowSpec( $window );
		$by_id     = $this->trackingByPostId();
		$dimension = $by_id ? 'customEvent:post_id' : 'pagePath';

		$hours_tz = self::hoursZone();
		if ( 'hour' === $spec['mode'] ) {
			// Only the window's hours (the property's clock), one row per page.
			$days_back = (int) ceil( $spec['amount'] / 24 ) + 1;
			$request   = [
				'dateRanges'      => [ [ 'startDate' => $days_back . 'daysAgo', 'endDate' => 'today' ] ],
				'dimensions'      => [ [ 'name' => $dimension ] ],
				'metrics'         => [ [ 'name' => 'screenPageViews' ] ],
				'dimensionFilter' => [ 'filter' => [ 'fieldName' => 'dateHour', 'inListFilter' => [ 'values' => self::lastHours( $spec['amount'] ) ] ] ],
				'orderBys'        => [ [ 'desc' => true, 'metric' => [ 'metricName' => 'screenPageViews' ] ] ],
				'limit'           => self::MAX_RANKED,
			];
			$cutoff = '';
		} else {
			$request = [
				'dateRanges' => [ [ 'startDate' => $spec['amount'] . 'daysAgo', 'endDate' => 'today' ] ],
				'dimensions' => [ [ 'name' => $dimension ] ],
				'metrics'    => [ [ 'name' => 'screenPageViews' ] ],
				'orderBys'   => [ [ 'desc' => true, 'metric' => [ 'metricName' => 'screenPageViews' ] ] ],
				'limit'      => 100,
			];
			$cutoff = '';
		}

		$response = $this->client()->runReport( $this->withHosts( $request ) );
		// Only a success says anything about access: a window's own failure (a
		// custom dimension GA4 doesn't have yet, a 5xx) isn't a lost key.
		if ( ! is_wp_error( $response ) ) {
			$this->noteAccess( $response );
			if ( 'hour' === $spec['mode'] && $hours_tz !== Explorer::timeZoneOf( $response ) && '' !== Explorer::timeZoneOf( $response ) ) {
				// The hours were labelled on another clock (the property changed zone or
				// hadn't been seen yet): ask again on the property's clock.
				$request['dimensionFilter'] = [ 'filter' => [ 'fieldName' => 'dateHour', 'inListFilter' => [ 'values' => self::lastHours( $spec['amount'] ) ] ] ];
				$response                   = $this->client()->runReport( $this->withHosts( $request ) );
			}
		}
		if ( is_wp_error( $response ) ) {
			return $this->lastGoodOrNegative( $signature );
		}

		// Cap the stored list: hour-mode aggregation can rank thousands of
		// keys, but reads never need more than MAX_RANKED even after
		// post-type filtering — don't bloat the cache option.
		$ranked = array_slice( self::rankRows( $response, false, $cutoff ), 0, self::MAX_RANKED );
		Cache::put( $signature, $ranked, time() );
		return $ranked;
	}

	/**
	 * Verify credentials with a minimal live request.
	 *
	 * @return true|\WP_Error
	 */
	public function testConnection(): bool|\WP_Error {
		if ( '' === trim( $this->options->str( 'reporting.property_id' ) ) ) {
			return new \WP_Error( 'precision_analytics_no_property', __( 'No GA4 property ID is set.', 'precision-analytics' ) );
		}

		$response = $this->client()->withoutBackoff()->runReport( self::PROOF_REQUEST );
		$this->noteAccess( $response, true );
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * What a successful Data API call proves: this sign-in method, account
	 * and property. Any change to them makes an earlier success stale.
	 */
	public function accessFingerprint(): string {
		$method = $this->options->str( 'reporting.auth_method', 'service_account' );
		$auth   = $this->auth();
		$who    = $auth instanceof ServiceAccountAuth ? ( $auth->summary()['email'] ?? '' ) : $method;
		return md5( $method . '|' . $who . '|' . trim( $this->options->str( 'reporting.property_id' ) ) );
	}

	/** Whether access has been proven for the current method, account and property. */
	public function isVerified(): bool {
		return get_option( self::VERIFIED_OPTION ) === $this->accessFingerprint();
	}

	/**
	 * Record what a Data API call proved. Success proves access; an error
	 * withdraws it — except a network hiccup or a used-up quota during a
	 * sync, which say nothing about access. A failed Test always withdraws.
	 */
	private function noteAccess( mixed $response, bool $explicit_test = false ): void {
		if ( ! is_wp_error( $response ) ) {
			update_option( self::VERIFIED_OPTION, $this->accessFingerprint(), false );
			self::noteTimeZone( is_array( $response ) ? $response : [] );
			return;
		}
		if ( $explicit_test || ! in_array( $response->get_error_code(), [ 'http_request_failed', 'precision_analytics_quota', 'precision_analytics_busy', 'precision_analytics_backoff' ], true ) ) {
			delete_option( self::VERIFIED_OPTION );
		}
	}

	/**
	 * Refresh what the cron keeps warm — only reports something read in the
	 * last week (the summary; popular-post windows served by the shortcode,
	 * block or template tags). With nothing to refresh, one minimal request
	 * still proves access for the settings screen. Copies nobody reads any
	 * more are dropped.
	 */
	public function syncAll(): void {
		if ( ! $this->isConfigured() ) {
			return;
		}
		SignatureRegistry::prune();
		$windows = array_values( array_unique( array_map( [ self::class, 'canonicalWindow' ], SignatureRegistry::all() ) ) );

		if ( time() - (int) get_option( self::SUMMARY_READ_OPTION, 0 ) <= self::READ_WITHIN ) {
			$this->refreshSummary();
		} elseif ( ! $windows ) {
			$this->noteAccess( $this->client()->runReport( self::PROOF_REQUEST ) );
		}
		foreach ( $windows as $window ) {
			$this->refreshPopularPosts( $window );
		}
		Cache::forgetExcept( array_merge( [ 'summary:28d' ], array_map( static fn( string $w ): string => self::popularSignature( $w ), $windows ) ) );
	}

	/**
	 * The site's hostnames for report filters: this site's host, its www /
	 * bare twin and their Google Translate proxy names — unless "Only count
	 * this site's hostname" is off (filter: precision_analytics/report_hosts;
	 * an empty list means no filter).
	 *
	 * @return string[]
	 */
	public function reportHosts(): array {
		$hosts = [];
		if ( $this->options->bool( 'reporting.host_filter' ) ) {
			$host  = strtolower( (string) wp_parse_url( (string) home_url(), PHP_URL_HOST ) );
			$hosts = '' !== $host ? self::hostVariants( $host ) : [];
		}
		/**
		 * Hostnames reports count (GA4 hostName); empty = the whole property.
		 *
		 * @param string[] $hosts Default: this site's host variants, or [] when the setting is off.
		 */
		$hosts = (array) apply_filters( 'precision_analytics/report_hosts', $hosts );
		return array_values( array_unique( array_filter( $hosts, static fn( $h ) => is_string( $h ) && '' !== $h ) ) );
	}

	/**
	 * A Data API request limited to reportHosts() (ANDed with any filter it has).
	 *
	 * @param array<string,mixed> $request
	 * @return array<string,mixed>
	 */
	public function withHosts( array $request ): array {
		$hosts = $this->reportHosts();
		if ( ! $hosts ) {
			return $request;
		}
		$host                       = [ 'filter' => [ 'fieldName' => 'hostName', 'inListFilter' => [ 'values' => $hosts ] ] ];
		$request['dimensionFilter'] = isset( $request['dimensionFilter'] ) ? [ 'andGroup' => [ 'expressions' => [ $request['dimensionFilter'], $host ] ] ] : $host;
		return $request;
	}

	/**
	 * example.com → example.com, www.example.com and their Google Translate
	 * proxy hosts (dashes doubled, dots to dashes, .translate.goog).
	 *
	 * @return string[]
	 */
	public static function hostVariants( string $host ): array {
		$bare = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		$www  = 'www.' . $bare;
		$goog = static fn( string $h ): string => str_replace( '.', '-', str_replace( '-', '--', $h ) ) . '.translate.goog';
		return [ $bare, $www, $goog( $bare ), $goog( $www ) ];
	}

	/**
	 * The last $amount hour labels ("YYYYMMDDHH") on the GA4 property's
	 * clock (as Google last reported it; the site's until then), newest first.
	 *
	 * @return string[]
	 */
	public static function lastHours( int $amount ): array {
		$tz  = self::hoursZone();
		$now = Explorer::hourLabel( time(), $tz );
		return Explorer::hoursBack( $now, 0, min( self::MAX_HOURS, max( 1, $amount ) ), $tz );
	}

	/** The zone hour labels are built in: the property's as last reported, else the site's. */
	public static function hoursZone(): string {
		$tz = (string) get_option( self::TIME_ZONE_OPTION, '' );
		if ( '' === $tz ) {
			$tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		}
		return $tz;
	}

	/**
	 * Remember the property's time zone from a Data API response (written
	 * only when it changes).
	 *
	 * @param array<string,mixed> $response
	 */
	public static function noteTimeZone( array $response ): void {
		$tz = Explorer::timeZoneOf( $response );
		if ( '' !== $tz && in_array( $tz, timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true ) && get_option( self::TIME_ZONE_OPTION, '' ) !== $tz ) {
			update_option( self::TIME_ZONE_OPTION, $tz, false );
		}
	}

	/** Note a read, at most hourly (an option write). */
	private static function noteRead( string $option ): void {
		if ( time() - (int) get_option( $option, 0 ) > 3600 ) {
			update_option( $option, time(), false );
		}
	}

	// --- Pure helpers (unit-tested) --------------------------------------

	/**
	 * Aggregate a runReport response into a ranked key => views list.
	 *
	 * @param array<string,mixed> $response
	 * @return array<int,array{key:string,views:int}>
	 */
	public static function rankRows( array $response, bool $hour_mode, string $cutoff ): array {
		$totals = [];
		foreach ( $response['rows'] ?? [] as $row ) {
			$dimensions = $row['dimensionValues'] ?? [];
			$metrics    = $row['metricValues'] ?? [];

			$key = (string) ( $dimensions[0]['value'] ?? '' );
			if ( '' === $key || '(not set)' === $key ) {
				continue;
			}
			if ( $hour_mode ) {
				$hour = (string) ( $dimensions[1]['value'] ?? '' );
				if ( '' !== $cutoff && $hour < $cutoff ) {
					continue;
				}
			}

			$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + (int) ( $metrics[0]['value'] ?? 0 );
		}

		arsort( $totals );

		$ranked = [];
		foreach ( $totals as $key => $views ) {
			$ranked[] = [ 'key' => (string) $key, 'views' => (int) $views ];
		}
		return $ranked;
	}

	/**
	 * @return array{mode:string,amount:int}
	 */
	public static function windowSpec( string $window ): array {
		$window = strtolower( trim( $window ) );
		if ( preg_match( '/^(\d{1,9})h$/', $window, $m ) ) {
			return [ 'mode' => 'hour', 'amount' => min( self::MAX_HOURS, max( 1, (int) $m[1] ) ) ];
		}
		if ( preg_match( '/^(\d{1,9})d$/', $window, $m ) ) {
			return [ 'mode' => 'day', 'amount' => min( self::MAX_DAYS, max( 1, (int) $m[1] ) ) ];
		}
		return [ 'mode' => 'day', 'amount' => 7 ];
	}

	/**
	 * The canonical window string for any input: "12H " → "12h", "0h" → "1h",
	 * and anything unparseable → "7d" (the windowSpec fallback). Everything
	 * that touches a cache key or the registry goes through this, so typo'd
	 * shortcode attributes can't mint junk cache entries or registry slots.
	 */
	public static function canonicalWindow( string $window ): string {
		$spec = self::windowSpec( $window );
		return $spec['amount'] . ( 'hour' === $spec['mode'] ? 'h' : 'd' );
	}

	// --- Internals --------------------------------------------------------

	/**
	 * Servable cached data for a signature, or null when a refresh is due.
	 *
	 * Good entries are always servable (freshness is the sync cron's job); a
	 * negative entry (error placeholder / in-flight marker) is servable only
	 * until its `retry_after` passes.
	 */
	private static function servable( string $signature ): mixed {
		$entry = Cache::entry( $signature );
		if ( null === $entry ) {
			return null;
		}
		if ( (int) ( $entry['fetched'] ?? 0 ) > 0 ) {
			return $entry['data'];
		}
		if ( isset( $entry['retry_after'] ) && time() < (int) $entry['retry_after'] ) {
			return $entry['data'];
		}
		return null;
	}

	/**
	 * Arm the retry window BEFORE a live fetch. The GA4 call can block for up
	 * to 20 seconds; without this, every request arriving during that window
	 * would see the same cache miss and stack its own API call. With it, an
	 * outage or cold cache costs at most ~one live attempt per retry window.
	 * A successful fetch immediately overwrites the marker with good data.
	 */
	private static function arm( string $signature ): void {
		Cache::putNegative( $signature, time() + self::retryDelay() );
	}

	/**
	 * Error fallback: serve the last good payload if one exists; otherwise
	 * re-arm the negative entry (pushing retry_after past the failed call)
	 * and serve empty.
	 *
	 * @return array<string,mixed>|array<int,mixed>
	 */
	private function lastGoodOrNegative( string $signature ): array {
		$entry = Cache::entry( $signature );
		if ( null !== $entry && (int) ( $entry['fetched'] ?? 0 ) > 0 ) {
			return is_array( $entry['data'] ) ? $entry['data'] : [];
		}
		Cache::putNegative( $signature, time() + self::retryDelay() );
		return [];
	}

	private static function retryDelay(): int {
		/**
		 * Filter how long (seconds) a failed or in-flight live fetch blocks
		 * further live attempts for the same report.
		 *
		 * @param int $delay Default 60.
		 */
		return max( 1, (int) apply_filters( 'precision_analytics/error_retry_delay', self::ERROR_RETRY_DELAY ) );
	}

	/**
	 * @param array<int,array{key:string,views:int}> $ranked
	 * @return array<int,array{post:WP_Post,views:int}>
	 */
	private function hydrate( array $ranked, int $count, string $post_type ): array {
		$by_id = $this->trackingByPostId();
		$out   = [];

		foreach ( $ranked as $row ) {
			if ( count( $out ) >= $count ) {
				break;
			}
			$post = $by_id ? Explorer::publicPost( (int) $row['key'] ) : $this->postFromPath( $row['key'] );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( '' !== $post_type && get_post_type( $post ) !== $post_type ) {
				continue;
			}
			$out[] = [
				'post'  => $post,
				'views' => (int) $row['views'],
			];
		}
		return $out;
	}

	private function postFromPath( string $path ): ?WP_Post {
		if ( Explorer::isSkippedPath( $path ) || Explorer::hasIdQuery( $path ) ) {
			return null;
		}
		return Explorer::publicPost( (int) url_to_postid( home_url( $path ) ) );
	}

	private static function popularSignature( string $window ): string {
		return 'pop:' . self::canonicalWindow( $window );
	}

	private function trackingByPostId(): bool {
		return $this->options->bool( 'attributes.post_id' );
	}

	private function auth(): AuthInterface {
		return 'oauth' === $this->options->str( 'reporting.auth_method', 'service_account' )
			? new OAuthAuth( $this->options )
			: new ServiceAccountAuth( $this->options );
	}

	/** The GA4 Admin API (read-only) with this site's credentials. */
	public function adminClient(): AdminApiClient {
		$auth = $this->auth();
		$key  = $auth instanceof ServiceAccountAuth ? ( $auth->summary() ?? [] ) : [];
		return new AdminApiClient(
			$auth,
			[
				'auth'     => $auth instanceof ServiceAccountAuth ? 'service_account' : 'oauth',
				'project'  => $key['project'] ?? '',
				'email'    => $key['email'] ?? '',
				'property' => trim( $this->options->str( 'reporting.property_id' ) ),
			]
		);
	}

	public function client(): DataApiClient {
		if ( null === $this->client ) {
			$auth     = $this->auth();
			$property = trim( $this->options->str( 'reporting.property_id' ) );
			$key      = $auth instanceof ServiceAccountAuth ? ( $auth->summary() ?? [] ) : [];
			// Context lets a failure name the account, project and property in its fix.
			$this->client = new DataApiClient(
				$auth,
				$property,
				[
					'service'  => 'analyticsdata.googleapis.com',
					'auth'     => $auth instanceof ServiceAccountAuth ? 'service_account' : 'oauth',
					'project'  => $key['project'] ?? '',
					'email'    => $key['email'] ?? '',
					'property' => $property,
				]
			);
		}
		return $this->client;
	}
}
