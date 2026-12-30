<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Sampling\Sampler;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Tracking\Dimensions;
use WP_Error;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The GA4 queries behind the Reports page and the authors' numbers: live
 * (Realtime API), top posts, traffic sources, an author's posts, and views
 * per post for the Posts list.
 *
 * Unlike the cron-warmed shortcode/block reports, these are fetched when
 * someone looks and kept briefly (a minute for live, five for the hourly
 * views, ten for today, an hour for past days). Each result is
 * {data, notes, fetched, tz, error, stale}:
 *   - one refresh at a time: while a copy exists, a request that finds
 *     another refresh under way shows that copy instead of asking Google too;
 *   - on a failure the last good copy is served (kept a day) with the error
 *     alongside; with no copy the error is remembered briefly (a minute;
 *     seconds for "busy"; the client's back-off for Google outages);
 *   - day ranges (today, yesterday, 7 and 30 days) belong to the GA4
 *     property's calendar day, so after its midnight an old copy is neither
 *     served nor used as a fallback.
 *
 * Copies are keyed by plugin version, access fingerprint (sign-in method,
 * account, property) and host filter, so neither an upgrade nor a switch of
 * property shows another shape's or property's numbers.
 */
final class Explorer {

	public const TOP_RANGES    = [ '6h', 'today', 'yesterday', '7d', '30d' ];
	/**
	 * The shape of what remember() keeps. Bump it when a fetch's result
	 * changes shape (a key added, renamed or read differently), so new code
	 * never reads an old copy. It is not the plugin version: an update that
	 * changes no shape keeps every report copy and author figure, so authors
	 * don't wait on Google again after each upload.
	 */
	public const CACHE_VERSION = 1;

	public const SOURCE_RANGES = [ '6h', 'today', 'yesterday', '7d', '30d' ];

	/** The periods of AI readers (30 days is the default). */
	public const AI_RANGES = [ '7d', '30d', '90d' ];

	/** The "Last 6 hours" range (the default for Top posts and Traffic sources). */
	public const RECENT_HOURS = 6;

	/** The periods of an author's "Your posts" widget (7d is the default). */
	public const AUTHOR_RANGES = [ 'mtd', '24h', '7d', '30d' ];

	/** The "Your posts" widget's period until the author picks another: this month so far. */
	public const AUTHOR_DEFAULT = 'mtd';

	/** The earliest date the GA4 Data API accepts. */
	private const GA4_START = 1439510400; // 2015-08-14.

	private const KEEP         = 86400; // A good copy outlives its freshness, for errors.
	private const ERROR_PAUSE  = 60;
	private const BUSY_PAUSE   = 15;
	private const LOCK_TTL     = 150;   // Longer than the slowest refresh (3 × 20 s Realtime, 2 × 20 s core, sign-in).
	private const PATH_FRESH   = 3600;  // Views per path (since publication).
	private const SETTLED      = 86400; // Views per path over a period that ended days ago.
	private const MISS_TTL     = 600;   // A path that maps to no post is looked up again after this.
	private const FETCH_BUDGET = 30;    // Uncached Google requests a minute for authors' numbers, site-wide.
	private const VIEWS        = [ 'name' => 'screenPageViews' ];
	private const BY_VIEWS     = [ [ 'desc' => true, 'metric' => [ 'metricName' => 'screenPageViews' ] ] ];

	/** By this hour after the property's midnight, Google is taken to have finished yesterday. */
	private const YESTERDAY_SETTLED = 8;

	/** …and in its first hours, a small last hour may still be filling in. */
	private const YESTERDAY_FILLING = 2;

	/** Yesterday's views by hour: asked alongside a "Yesterday" report to see whether Google has finished it. */
	private const YESTERDAY_HOURLY = [
		'dateRanges' => [ [ 'startDate' => 'yesterday', 'endDate' => 'yesterday' ] ],
		'dimensions' => [ [ 'name' => 'dateHour' ] ],
		'metrics'    => [ self::VIEWS ],
		'limit'      => 30,
	];

	public function __construct(
		private Options $options,
		private Reports $reports
	) {}

	// --- Queries ----------------------------------------------------------

	/**
	 * The last 30 minutes: active users, users per minute, the pages they
	 * are on (by title — the Realtime API has no page path — leaving out the
	 * homepage and Google's "(other)" bucket), devices and countries.
	 */
	public function live(): array {
		return $this->remember(
			'live',
			60,
			function () {
				$client  = $this->reports->client();
				$minutes = $client->runRealtimeReport(
					[
						'dimensions' => [ [ 'name' => 'minutesAgo' ] ],
						'metrics'    => [ [ 'name' => 'activeUsers' ] ],
						'limit'      => 60,
					]
				);
				if ( is_wp_error( $minutes ) ) {
					return $minutes;
				}
				$pages = $client->runRealtimeReport(
					[
						'dimensions' => [ [ 'name' => 'unifiedScreenName' ] ],
						'metrics'    => [ [ 'name' => 'activeUsers' ], self::VIEWS ],
						'orderBys'   => [ [ 'desc' => true, 'metric' => [ 'metricName' => 'activeUsers' ] ] ],
						'limit'      => 25, // Room for the rows left out.
					]
				);
				if ( is_wp_error( $pages ) ) {
					return $pages;
				}
				// One request for both: every visitor has one device and one country.
				$where = $client->runRealtimeReport(
					[
						'dimensions' => [ [ 'name' => 'deviceCategory' ], [ 'name' => 'country' ] ],
						'metrics'    => [ [ 'name' => 'activeUsers' ] ],
						'limit'      => 1000,
					]
				);
				if ( is_wp_error( $where ) ) {
					return $where;
				}
				$data          = self::liveData( $minutes, $pages, $where, $this->homeSkipTitles() );
				$data['pages'] = $this->linkPages( $data['pages'] );
				return [ 'data' => $data ];
			}
		);
	}

	/**
	 * Pages ranked by views for a range (see TOP_RANGES), as Google's
	 * processed figures have them: data['rows'], with 'through' — where those
	 * figures end, for Google's live report to top them up from (0: nothing
	 * to top up, as for Yesterday, or unknown) — and 'from', when the range
	 * starts on the property's clock (a top-up never starts before it).
	 */
	public function topPosts( string $range ): array {
		$range = in_array( $range, self::TOP_RANGES, true ) ? $range : '6h';
		if ( '6h' === $range ) {
			return $this->recentTop();
		}
		return $this->remember(
			'top:' . $range,
			self::ttl( $range ),
			function () use ( $range ) {
				$requests = self::pagesRequests( [ 'dateRanges' => [ self::dateRange( $range ) ] ], 250 );
				if ( 'yesterday' === $range ) {
					$requests[] = self::YESTERDAY_HOURLY;
				}
				$batch = $this->batch( $requests );
				if ( is_wp_error( $batch ) ) {
					return $batch;
				}
				// Where these figures end, asked after them (not from a copy): a newer
				// hour than the rows have is then undercounted, never counted twice.
				$hourly  = 'yesterday' === $range ? null : $this->fetchHourly();
				$through = is_array( $hourly ) ? (int) self::throughOf( $hourly['data'] ) : 0;
				$tz      = is_array( $hourly ) && '' !== $hourly['tz'] ? $hourly['tz'] : self::timeZoneOf( $batch[1] );
				$out     = [
					'data'  => [
						'rows'    => self::titled( $batch[1], $batch[0] ),
						'from'    => 'yesterday' === $range ? 0 : self::dayRangeStart( $range, $tz, time() ),
						'through' => $through,
					],
					'notes' => self::notes( $batch[0], $batch[1] ),
					'tz'    => self::timeZoneOf( $batch[1] ),
				];
				return 'yesterday' === $range ? self::checkYesterday( $out, $batch[2] ?? [] ) : $out;
			},
			[ 'day' => true ]
		);
	}

	/**
	 * Top posts for the real last RECENT_HOURS hours, before now: Google's
	 * processed figures for the hours of that window it has (none, when it
	 * is further behind than that — a busy property can be hours behind),
	 * 'through' where they end — the live report tops them up from there —
	 * and 'from', when the window starts. The hours Google has are judged as
	 * recentHours() judges them (a newest hour still filling in is left to
	 * the live report).
	 */
	public function recentTop(): array {
		$hourly = $this->hourly();
		$data   = is_array( $hourly['data'] ) ? $hourly['data'] : null;
		if ( null === $data ) {
			return $hourly;
		}
		$tz      = (string) $data['timezone'];
		$window  = self::hoursBack( self::hourLabel( time(), $tz ), 0, self::RECENT_HOURS, $tz );
		$from    = $window ? (int) self::hourStart( (string) $window[ count( $window ) - 1 ], $tz ) : time() - self::RECENT_HOURS * 3600;
		$anchor  = self::anchorHour( (array) $data['series'], $tz );
		$hours   = null === $anchor ? [] : array_values( array_filter( $window, static fn( $hour ) => strcmp( (string) $hour, $anchor ) <= 0 ) );
		$start   = null === $anchor ? null : self::hourStart( $anchor, $tz );
		$through = null === $start ? $from : max( $from, $start + ( self::isRepeatedHour( $anchor, $tz ) ? 7200 : 3600 ) );
		$result  = $hourly;
		$rows    = [];
		$share   = null;
		$recent  = $this->recentHours( true );
		if ( $hours && is_array( $recent['data'] ) && $hours === array_values( (array) ( $recent['data']['hours'] ?? [] ) ) ) {
			$rows   = (array) $recent['data']['rows']; // The same hours as the "Last 6 hours" copy (Google is up to date): its pages.
			$share  = $recent['data']['host_share'] ?? null;
			$result = $recent;
		} elseif ( $hours ) {
			$series = (array) $data['series'];
			$result = $this->remember(
				'top6:' . md5( implode( ',', $hours ) ),
				300,
				function () use ( $hours, $series ) {
					$requests                          = self::pagesRequests( self::hoursFilter( $hours ), 250 );
					$requests[1]['metricAggregations'] = [ 'TOTAL' ];
					$batch                             = $this->batch( $requests );
					if ( is_wp_error( $batch ) ) {
						return $batch;
					}
					$out = [ 'rows' => self::titled( $batch[1], $batch[0] ) ];
					// This hostname's share of the property's views in these hours (as recentHours() works it out).
					$property = array_sum( array_intersect_key( $series, array_flip( $hours ) ) );
					$here     = $batch[1]['totals'][0]['metricValues'][0]['value'] ?? null;
					if ( $this->reports->reportHosts() && is_numeric( $here ) && $property >= 1000 ) {
						$out['host_share'] = (float) $here / $property;
					}
					return [ 'data' => $out, 'notes' => self::notes( ...$batch ), 'tz' => self::timeZoneOf( $batch[1] ) ];
				}
			);
			if ( ! is_array( $result['data'] ) ) {
				return $result;
			}
			$share = $result['data']['host_share'] ?? null;
			$rows  = (array) $result['data']['rows'];
		} else {
			$result['notes'] = [];
		}
		$result['data'] = [
			'rows'     => $rows,
			'from'     => $from,
			'through'  => $through,
			'hours'    => $hours,
			'timezone' => $tz,
		] + ( null !== $share ? [ 'host_share' => $share ] : [] );
		return $result;
	}

	/**
	 * Pages over the last RECENT_HOURS hours. GA4 dates have no hours, so this
	 * asks for views per hour first and ends the window at the newest hour
	 * Google has (or the one before, while that newest hour has under half
	 * the views of the hour before — still filling in); the pages are then
	 * filtered to those hours. $peek: the stored copy only, never Google.
	 *
	 * @return array{data:array{rows:array,series:array<string,int>,anchor:?string,timezone:string,hours?:string[]}|null,notes:string[],fetched:int,tz:string,error:?WP_Error,stale:bool}
	 */
	public function recentHours( bool $peek = false ): array {
		return $this->remember(
			'hours',
			300,
			function () {
				// The whole property's hours, not just this hostname's: how far behind
				// Google is applies to the property (and a quiet hostname, such as a
				// staging copy, would otherwise look many hours behind).
				$hourly = $this->reports->client()->runReport(
					[
						'dateRanges' => [ [ 'startDate' => 'yesterday', 'endDate' => 'today' ] ],
						'dimensions' => [ [ 'name' => 'dateHour' ] ],
						'metrics'    => [ self::VIEWS ],
						'limit'      => 100,
					]
				);
				if ( is_wp_error( $hourly ) ) {
					return $hourly;
				}
				Reports::noteTimeZone( $hourly );
				$tz     = self::timeZoneOf( $hourly );
				$series = self::hourSeries( $hourly );
				$anchor = self::anchorHour( $series, $tz );
				$data   = [
					'rows'     => [],
					'series'   => $series,
					'anchor'   => $anchor,
					'timezone' => $tz,
				];
				if ( null === $anchor ) {
					return [ 'data' => $data, 'tz' => $tz ];
				}
				$data['hours']                       = self::hoursBack( $anchor, 0, self::RECENT_HOURS, $tz );
				$requests                            = self::pagesRequests( self::hoursFilter( $data['hours'] ), 250 );
				$requests[1]['metricAggregations'] = [ 'TOTAL' ];
				$batch                               = $this->batch( $requests );
				if ( is_wp_error( $batch ) ) {
					return $batch;
				}
				$data['rows'] = self::titled( $batch[1], $batch[0] );
				// This hostname's share of the property's views in these hours (when
				// reports are limited to it): near zero on a staging copy.
				$property = array_sum( array_intersect_key( $series, array_flip( $data['hours'] ) ) );
				$here     = $batch[1]['totals'][0]['metricValues'][0]['value'] ?? null;
				if ( $this->reports->reportHosts() && is_numeric( $here ) && $property >= 1000 ) {
					$data['host_share'] = (float) $here / $property;
				}
				return [
					'data'  => $data,
					'notes' => self::notes( ...$batch ),
					'tz'    => $tz,
				];
			},
			[ 'peek' => $peek ]
		);
	}

	/**
	 * Where Google's processed figures end: the end of the newest hour it has
	 * any views for, property-wide (null if unknown). A figure from Google
	 * covers up to here; live views top it up from here. (Its newest hour may
	 * still be filling in — starting after it undercounts that hour a little
	 * rather than counting any view twice.) From the "Last 6 hours" copy when
	 * recent, else one small hourly request kept 15 minutes.
	 */
	public function dataThrough(): ?int {
		$data = $this->hourly()['data'];
		return is_array( $data ) ? self::throughOf( $data ) : null;
	}

	/**
	 * The end of the newest hour in an hourly series (null if none).
	 *
	 * @param array{series?:array<string,int>,timezone?:string} $data
	 */
	private static function throughOf( array $data ): ?int {
		$series = (array) ( $data['series'] ?? [] );
		$newest = $series ? (string) array_key_last( $series ) : '';
		$tz     = (string) ( $data['timezone'] ?? '' );
		$start  = '' === $newest ? null : self::hourStart( $newest, $tz );
		return null === $start ? null : $start + ( self::isRepeatedHour( $newest, $tz ) ? 7200 : 3600 );
	}

	/** Midnight today ('today'), or 6 or 29 days ago ('7d', '30d'), on the property's clock ($tz). */
	private static function dayRangeStart( string $range, string $tz, int $now ): int {
		return 'today' === $range
			? ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( self::zone( $tz ) )->setTime( 0, 0 )->getTimestamp()
			: self::rangeStart( $range, $tz, $now );
	}

	/**
	 * The property's views per hour (yesterday and today) and its time zone:
	 * the "Last 6 hours" copy's when recent, else one small request kept 15
	 * minutes.
	 *
	 * @return array{data:array{series:array<string,int>,timezone:string}|null,notes:string[],fetched:int,tz:string,error:?WP_Error,stale:bool}
	 */
	private function hourly(): array {
		$recent = $this->recentHours( true );
		if ( is_array( $recent['data'] ) && time() - $recent['fetched'] < 900 ) {
			$recent['data'] = [ 'series' => (array) $recent['data']['series'], 'timezone' => (string) $recent['data']['timezone'] ];
			return $recent;
		}
		return $this->remember( 'through', 900, fn() => $this->fetchHourly() );
	}

	/**
	 * The property's views per hour, yesterday and today, asked now: all of
	 * it, not just this hostname's (how far behind Google is applies to the
	 * whole property).
	 *
	 * @return array{data:array{series:array<string,int>,timezone:string},tz:string}|WP_Error
	 */
	private function fetchHourly(): array|WP_Error {
		$hourly = $this->reports->client()->runReport(
			[
				'dateRanges' => [ [ 'startDate' => 'yesterday', 'endDate' => 'today' ] ],
				'dimensions' => [ [ 'name' => 'dateHour' ] ],
				'metrics'    => [ self::VIEWS ],
				'limit'      => 100,
			]
		);
		if ( is_wp_error( $hourly ) ) {
			return $hourly;
		}
		Reports::noteTimeZone( $hourly );
		$tz = self::timeZoneOf( $hourly );
		return [ 'data' => [ 'series' => self::hourSeries( $hourly ), 'timezone' => $tz ], 'tz' => $tz ];
	}

	/**
	 * A "Yesterday" copy, checked against yesterday's hours (asked in the same
	 * batch): while Google hasn't processed its last hour yet, the copy says
	 * where its figures end and is kept ten minutes, not an hour. Only in the
	 * hours after the property's midnight (later, a missing late hour just
	 * had no views). In the first two, an 11 pm hour with under half of 10
	 * pm's views — real traffic, at least 20 — is taken as still filling in,
	 * the way the six-hour window judges its newest hour.
	 *
	 * @param array{data:mixed,notes:string[],tz:string} $out
	 * @param array<string,mixed>                         $hourly dateHour × views for yesterday.
	 * @return array{data:mixed,notes:string[],tz:string,ttl?:int}
	 */
	private static function checkYesterday( array $out, array $hourly, ?int $now = null ): array {
		$series = self::hourSeries( $hourly );
		$tz     = '' !== self::timeZoneOf( $hourly ) ? self::timeZoneOf( $hourly ) : (string) $out['tz'];
		$local  = ( new \DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( self::zone( $tz ) );
		$hour   = (int) $local->format( 'G' );
		if ( ! $series || $hour >= self::YESTERDAY_SETTLED ) {
			return $out;
		}
		$anchor = (string) array_key_last( $series );
		$hours  = array_keys( $series );
		if ( $hour < self::YESTERDAY_FILLING && count( $hours ) > 1 && $series[ $hours[ count( $hours ) - 2 ] ] >= 20 ) {
			$anchor = (string) self::anchorHour( $series, $tz );
		}
		$last  = $local->modify( '-1 day' )->format( 'Ymd' ) . '23';
		$start = self::hourStart( $anchor, $tz );
		if ( strcmp( $anchor, $last ) >= 0 || null === $start ) {
			return $out;
		}
		$end            = $start + ( self::isRepeatedHour( $anchor, $tz ) ? 7200 : 3600 );
		$out['notes'][] = sprintf(
			/* translators: %s: a time of day. */
			__( 'Google hasn\'t finished processing yesterday yet; its figures end at %s.', 'precision-analytics' ),
			wp_date( (string) get_option( 'time_format', 'g:i a' ), $end )
		);
		$out['ttl'] = 600;
		return $out;
	}

	/** Channels, referrers, devices and countries for a range (see SOURCE_RANGES). */
	public function sources( string $range ): array {
		$range = in_array( $range, self::SOURCE_RANGES, true ) ? $range : '6h';
		return $this->remember(
			'src:' . $range,
			self::ttl( $range ),
			function () use ( $range ) {
				$base   = [
					'dateRanges'         => [ self::dateRange( $range ) ],
					'metrics'            => [ [ 'name' => 'sessions' ], [ 'name' => 'activeUsers' ], self::VIEWS ],
					'metricAggregations' => [ 'TOTAL' ],
					'orderBys'           => [ [ 'desc' => true, 'metric' => [ 'metricName' => 'sessions' ] ] ],
				];
				$window = [];
				if ( '6h' === $range ) {
					// The same hours as Top posts' "Last 6 hours" — and when those
					// can't be refreshed, say so rather than reuse old hours.
					$hours = $this->recentHours();
					if ( null !== $hours['error'] ) {
						return $hours['error'];
					}
					$anchor = is_array( $hours['data'] ) ? $hours['data']['anchor'] : null;
					$tz     = is_array( $hours['data'] ) ? (string) $hours['data']['timezone'] : '';
					if ( null === $anchor ) {
						return [ 'data' => array_fill_keys( [ 'channels', 'referrers', 'devices', 'countries' ], [ 'rows' => [], 'total' => 0 ] ) + [ 'anchor' => null, 'timezone' => $tz ] ];
					}
					$list   = self::hoursBack( (string) $anchor, 0, self::RECENT_HOURS, $tz );
					$base   = array_merge( $base, self::hoursFilter( $list ) );
					$window = [ 'anchor' => $anchor, 'timezone' => $tz, 'hours' => $list ];
					if ( isset( $hours['data']['host_share'] ) ) {
						$window['host_share'] = $hours['data']['host_share'];
					}
				}
				$requests = [
					$base + [ 'dimensions' => [ [ 'name' => 'sessionDefaultChannelGroup' ] ], 'limit' => 20 ],
					$base + [ 'dimensions' => [ [ 'name' => 'sessionSource' ], [ 'name' => 'sessionMedium' ] ], 'limit' => 15 ],
					$base + [ 'dimensions' => [ [ 'name' => 'deviceCategory' ] ], 'limit' => 10 ],
					$base + [ 'dimensions' => [ [ 'name' => 'country' ] ], 'limit' => 15 ],
				];
				if ( 'yesterday' === $range ) {
					$requests[] = self::YESTERDAY_HOURLY; // The fifth (batchRunReports takes five).
				}
				$batch = $this->batch( $requests );
				if ( is_wp_error( $batch ) ) {
					return $batch;
				}
				$out = [
					'data'  => [
						'channels'  => self::table( $batch[0] ),
						'referrers' => self::table( $batch[1], ' / ' ),
						'devices'   => self::table( $batch[2] ),
						'countries' => self::table( $batch[3] ),
					] + $window,
					'notes' => self::notes( $batch[0], $batch[1], $batch[2], $batch[3] ),
					'tz'    => self::timeZoneOf( $batch[0] ),
				];
				return 'yesterday' === $range ? self::checkYesterday( $out, $batch[4] ?? [] ) : $out;
			},
			[ 'day' => '6h' !== $range ]
		);
	}

	/**
	 * Sessions from AI services for a range (see AI_RANGES and AiSources):
	 * by day and source, the totals, every session by day (for the share),
	 * and the pages those readers landed on. Days reach back twice the range
	 * so the range can be compared with the one before it. One batch of four
	 * reports. With $only (a service's exact GA4 sources) it is that
	 * service's figures, cached under the service's own name.
	 *
	 * @param string[] $only
	 */
	public function aiReaders( string $range, array $only = [], string $service = '' ): array {
		$range = in_array( $range, self::AI_RANGES, true ) ? $range : '30d';
		$days  = (int) $range;
		$also  = AiSources::lines( $this->options->str( 'reporting.ai_also' ) );
		$never = AiSources::lines( $this->options->str( 'reporting.ai_never' ) );
		$name  = 'ai:' . $range . ':' . substr( md5( implode( "\n", $also ) . '|' . implode( "\n", $never ) ), 0, 8 )
			. ( $only ? ':' . substr( md5( $service . '|' . implode( "\n", $only ) ), 0, 8 ) : '' );
		return $this->remember(
			$name,
			self::ttl( $range ),
			function () use ( $range, $days, $also, $never, $only ) {
				$dates    = [ self::dateRange( $range ) ];
				$twice    = [ [ 'startDate' => ( 2 * $days - 2 ) . 'daysAgo', 'endDate' => 'today' ] ];
				$ai       = AiSources::filter( $also, $never, $only );
				$sessions = [ 'name' => 'sessions' ];
				$by       = [ [ 'desc' => true, 'metric' => [ 'metricName' => 'sessions' ] ] ];
				$batch    = $this->batch(
					[
						[ 'dateRanges' => $twice, 'dimensions' => [ [ 'name' => 'date' ], [ 'name' => 'sessionSource' ] ], 'metrics' => [ $sessions ], 'dimensionFilter' => $ai, 'limit' => 25000 ],
						[ 'dateRanges' => $dates, 'dimensions' => [ [ 'name' => 'sessionSource' ] ], 'metrics' => [ $sessions, [ 'name' => 'activeUsers' ], self::VIEWS ], 'dimensionFilter' => $ai, 'metricAggregations' => [ 'TOTAL' ], 'orderBys' => $by, 'limit' => 250 ],
						[ 'dateRanges' => $twice, 'dimensions' => [ [ 'name' => 'date' ] ], 'metrics' => [ $sessions ], 'limit' => 400 ],
						[ 'dateRanges' => $dates, 'dimensions' => [ [ 'name' => 'landingPage' ] ], 'metrics' => [ $sessions, self::VIEWS ], 'dimensionFilter' => $ai, 'metricAggregations' => [ 'TOTAL' ], 'orderBys' => $by, 'limit' => 100 ],
					]
				);
				if ( is_wp_error( $batch ) ) {
					return $batch;
				}
				$tz    = '' !== self::timeZoneOf( $batch[0] ) ? self::timeZoneOf( $batch[0] ) : self::timeZoneOf( $batch[2] );
				$today = ( new \DateTimeImmutable( '@' . time() ) )->setTimezone( self::zone( $tz ) )->format( 'Y-m-d' );
				return [
					'data'  => AiSources::summarize( $batch[0], $batch[1], $batch[2], $batch[3] ?? [], $today, $days ),
					'notes' => self::notes( ...$batch ),
					'tz'    => $tz,
				];
			},
			[ 'day' => true ]
		);
	}

	/**
	 * Where readers landed, as posts: each path's post (pages that are the
	 * same post added together), busiest first, the first $limit of them;
	 * with how many sessions the rest of the posts had, how many began on
	 * the front page (or the posts page), and how many on pages that aren't
	 * posts (archives, searches, "(not set)").
	 *
	 * @param array<int,array{path:string,sessions:int,views:int}> $pages
	 * @return array{posts:array<int,array{path:string,title:string,sessions:int,views:int,post:?WP_Post,url:string}>,shown:int,more:int,front:int,other:int}
	 */
	public function landingPosts( array $pages, int $limit ): array {
		$home  = array_filter( [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ] );
		$out   = [];
		$front = 0;
		$other = 0;
		foreach ( $pages as $page ) {
			$path     = (string) ( $page['path'] ?? '' );
			$sessions = (int) ( $page['sessions'] ?? 0 );
			if ( '/' === $path ) {
				$front += $sessions;
				continue;
			}
			$post = self::isSkippedPath( $path ) ? null : $this->postForPath( $path );
			if ( ! $post ) {
				$other += $sessions;
				continue;
			}
			if ( in_array( $post->ID, $home, true ) ) {
				$front += $sessions;
				continue;
			}
			$key = 'p' . $post->ID;
			if ( isset( $out[ $key ] ) ) {
				$out[ $key ]['sessions'] += $sessions;
				$out[ $key ]['views']    += (int) ( $page['views'] ?? 0 );
				continue;
			}
			$out[ $key ] = [
				'path'     => $path,
				'title'    => '',
				'sessions' => $sessions,
				'views'    => (int) ( $page['views'] ?? 0 ),
				'post'     => $post,
				'url'      => (string) get_permalink( $post ),
			];
		}
		usort( $out, static fn( $a, $b ) => [ $b['sessions'], $b['views'] ] <=> [ $a['sessions'], $a['views'] ] );
		$posts = array_slice( $out, 0, max( 1, $limit ) );
		$shown = (int) array_sum( array_column( $posts, 'sessions' ) );
		return [
			'posts' => $posts,
			'shown' => $shown,
			'more'  => (int) array_sum( array_column( $out, 'sessions' ) ) - $shown,
			'front' => $front,
			'other' => $other,
		];
	}

	/**
	 * Views since publication for these posts, by permalink path. Each
	 * path's count is kept on its own (an hour, and a day as a fallback), so
	 * a list page only asks Google about paths it hasn't seen lately; posts
	 * with no views are remembered as 0. 'grouped': the posts whose figure
	 * came from an answer in which Google grouped rows into "(other)".
	 *
	 * @param int[] $post_ids
	 * @return array{views:array<int,int>,through:array<int,int>,error:?WP_Error,stale:bool,fetched:int,notes:string[],grouped:int[]}
	 */
	public function postViews( array $post_ids ): array {
		$out     = [ 'views' => [], 'through' => [], 'error' => null, 'stale' => false, 'fetched' => 0, 'notes' => [], 'grouped' => [] ];
		$home    = self::pathOf( (string) home_url( '/' ) );
		$by_path = [];
		$born    = [];
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $id ) {
			$path = $id > 0 ? self::pathOf( (string) get_permalink( $id ) ) : '';
			// Plain permalinks ("/?p=1") all have the homepage's path: no per-post figure.
			if ( ! self::isSkippedPath( $path ) && $path !== $home ) {
				$by_path[ $path ][] = $id;
				$published          = get_post_time( 'U', true, $id );
				$born[ $path ]      = min( $born[ $path ] ?? PHP_INT_MAX, is_numeric( $published ) ? (int) $published : time() );
			}
		}
		if ( ! $by_path ) {
			return $out;
		}

		$now     = time();
		$known   = [];
		$missing = [];
		foreach ( array_keys( $by_path ) as $path ) {
			$hit = get_transient( $this->pathKey( $path ) );
			// A copy from before the post's date changed (a story bumped to today) counts from the old date: not kept.
			if ( is_array( $hit ) && isset( $hit['v'], $hit['f'] ) && ( ! isset( $hit['b'] ) || (int) $hit['b'] === (int) gmdate( 'Ymd', $born[ $path ] ) ) ) {
				$known[ $path ] = $hit;
				if ( $now - (int) $hit['f'] < self::PATH_FRESH ) {
					continue;
				}
			}
			$missing[] = $path;
		}
		if ( $missing ) {
			sort( $missing );
			$batch = array_slice( $missing, 0, 200 );
			// Views since publication: a post has none from before it, so one
			// request from the oldest post's day (less one, for time zones) covers all.
			$since   = min( array_map( static fn( $path ) => $born[ $path ] ?? time(), $batch ) ) - 86400;
			$fetched = $this->fetchPathViews( $batch, gmdate( 'Y-m-d', max( $since, self::GA4_START ) ) );
			if ( is_wp_error( $fetched ) ) {
				$out['error'] = $fetched;
			} else {
				foreach ( $batch as $path ) {
					$known[ $path ] = [
						'v' => (int) ( $fetched['views'][ $path ] ?? 0 ),
						'f' => $now,
						't' => (int) $fetched['through'],
						'n' => $fetched['notes'],
						'b' => (int) gmdate( 'Ymd', $born[ $path ] ), // The day it counts from (by day, as Google is asked).
						'o' => ! empty( $fetched['grouped'] ),        // Google grouped rows into "(other)": the figure may be short.
					];
					set_transient( $this->pathKey( $path ), $known[ $path ], self::KEEP );
				}
			}
		}

		$oldest = $now;
		foreach ( $by_path as $path => $ids ) {
			if ( ! isset( $known[ $path ] ) ) {
				continue;
			}
			foreach ( $ids as $id ) {
				$out['views'][ $id ]   = (int) $known[ $path ]['v'];
				$out['through'][ $id ] = (int) ( $known[ $path ]['t'] ?? 0 );
				if ( ! empty( $known[ $path ]['o'] ) ) {
					$out['grouped'][] = $id;
				}
			}
			$oldest       = min( $oldest, (int) $known[ $path ]['f'] );
			$out['notes'] = array_merge( $out['notes'], (array) ( $known[ $path ]['n'] ?? [] ) );
			if ( $now - (int) $known[ $path ]['f'] >= self::PATH_FRESH ) {
				$out['stale'] = true;
			}
		}
		$out['fetched'] = $out['views'] ? $oldest : 0;
		$out['notes']   = array_values( array_unique( $out['notes'] ) );
		return $out;
	}

	/**
	 * Views from $start to $end (Y-m-d, both days included, on the
	 * property's calendar) for these posts, by permalink path — as
	 * postViews(), over a fixed period. A period that ended a few days ago
	 * is settled, so its counts are kept a day; one still running, or only
	 * just over, an hour. 'through': for a period that runs to today, where
	 * Google's figures end (live views top them up from there); 0 otherwise.
	 *
	 * @param int[] $post_ids
	 * @return array{views:array<int,int>,through:array<int,int>,error:?WP_Error,stale:bool,fetched:int,notes:string[],grouped:int[]}
	 */
	public function rangeViews( array $post_ids, string $start, string $end ): array {
		$out     = [ 'views' => [], 'through' => [], 'error' => null, 'stale' => false, 'fetched' => 0, 'notes' => [], 'grouped' => [] ];
		$home    = self::pathOf( (string) home_url( '/' ) );
		$by_path = [];
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $id ) {
			$path = $id > 0 ? self::pathOf( (string) get_permalink( $id ) ) : '';
			if ( ! self::isSkippedPath( $path ) && $path !== $home ) {
				$by_path[ $path ][] = $id;
			}
		}
		if ( ! $by_path ) {
			return $out;
		}

		$tz      = Reports::hoursZone();
		$today   = self::today( $tz );
		$running = str_replace( '-', '', $end ) >= $today;
		$settled = ! $running && ( new \DateTimeImmutable( $end, self::zone( $tz ) ) )->modify( '+3 days' )->format( 'Ymd' ) < $today;
		$fresh   = $settled ? self::SETTLED : self::PATH_FRESH;
		$now     = time();
		$known   = [];
		$missing = [];
		foreach ( array_keys( $by_path ) as $path ) {
			$hit = get_transient( $this->rangeKey( $path, $start, $end ) );
			if ( is_array( $hit ) && isset( $hit['v'], $hit['f'] ) ) {
				$known[ $path ] = $hit;
				if ( $now - (int) $hit['f'] < $fresh ) {
					continue;
				}
			}
			$missing[] = $path;
		}
		if ( $missing ) {
			sort( $missing );
			$batch   = array_slice( $missing, 0, 200 );
			$fetched = $this->fetchPathViews( $batch, $start, $running ? 'today' : $end );
			if ( is_wp_error( $fetched ) ) {
				$out['error'] = $fetched;
			} else {
				foreach ( $batch as $path ) {
					$known[ $path ] = [
						'v' => (int) ( $fetched['views'][ $path ] ?? 0 ),
						'f' => $now,
						't' => (int) $fetched['through'],
						'n' => $fetched['notes'],
						'o' => ! empty( $fetched['grouped'] ), // Google grouped rows into "(other)": the figure may be short.
					];
					set_transient( $this->rangeKey( $path, $start, $end ), $known[ $path ], self::KEEP + $fresh ); // Outlives its freshness by KEEP, so a failed refresh has it to fall back on.
				}
			}
		}

		$oldest = $now;
		foreach ( $by_path as $path => $ids ) {
			if ( ! isset( $known[ $path ] ) ) {
				continue;
			}
			foreach ( $ids as $id ) {
				$out['views'][ $id ]   = (int) $known[ $path ]['v'];
				$out['through'][ $id ] = $running ? (int) ( $known[ $path ]['t'] ?? 0 ) : 0;
				if ( ! empty( $known[ $path ]['o'] ) ) {
					$out['grouped'][] = $id;
				}
			}
			$oldest       = min( $oldest, (int) $known[ $path ]['f'] );
			$out['notes'] = array_merge( $out['notes'], (array) ( $known[ $path ]['n'] ?? [] ) );
			if ( $now - (int) $known[ $path ]['f'] >= $fresh ) {
				$out['stale'] = true;
			}
		}
		$out['fetched'] = $out['views'] ? $oldest : 0;
		$out['notes']   = array_values( array_unique( $out['notes'] ) );
		return $out;
	}

	/**
	 * Google's most viewed posts of $types from $start to $end (Y-m-d, both
	 * included, property days): post ID => views, busiest first, up to
	 * $limit posts, from the 3 × $limit busiest paths (a post's paths added
	 * together), and the paths behind each. The front page and paths that
	 * aren't a public post are left out. Kept a day: meant for days already
	 * over.
	 *
	 * @param string[] $types
	 * @return array{views:array<int,int>,paths:array<int,string[]>,notes:string[],tz:string,error:?WP_Error,stale:bool}
	 */
	public function rangePosts( string $start, string $end, int $limit, array $types ): array {
		$result = $this->remember(
			'range-top:' . $start . '|' . $end . '|' . $limit,
			self::SETTLED,
			function () use ( $start, $end, $limit ) {
				$response = $this->runReport(
					[
						'dateRanges' => [ [ 'startDate' => $start, 'endDate' => $end ] ],
						'dimensions' => [ [ 'name' => 'pagePath' ] ],
						'metrics'    => [ self::VIEWS ],
						'orderBys'   => self::BY_VIEWS,
						'limit'      => $limit * 3,
					]
				);
				if ( is_wp_error( $response ) ) {
					return $response;
				}
				$rows = array_map( static fn( array $p ): array => [ $p['path'], $p['views'] ], self::pages( $response ) );
				return [ 'data' => $rows, 'notes' => self::notes( $response ), 'tz' => self::timeZoneOf( $response ) ];
			}
		);
		$out  = [ 'views' => [], 'paths' => [], 'notes' => $result['notes'], 'tz' => $result['tz'], 'error' => $result['error'], 'stale' => $result['stale'] ];
		$skip = array_filter( [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ] );
		foreach ( is_array( $result['data'] ) ? $result['data'] : [] as [ $path, $views ] ) {
			if ( self::isSkippedPath( (string) $path ) ) {
				continue;
			}
			$post = $this->postForPath( (string) $path );
			if ( ! $post || in_array( $post->ID, $skip, true ) || ! in_array( $post->post_type, $types, true ) ) {
				continue;
			}
			if ( ! isset( $out['views'][ $post->ID ] ) && count( $out['views'] ) >= $limit ) {
				continue; // Full: a further path of a post already in still adds to it.
			}
			$out['views'][ $post->ID ]   = ( $out['views'][ $post->ID ] ?? 0 ) + (int) $views;
			$out['paths'][ $post->ID ][] = (string) $path;
		}
		arsort( $out['views'] );
		return $out;
	}

	/**
	 * Google's views of these paths, day by day from $start to $end
	 * (property days): Y-m-d => views, in one batch of up to five requests
	 * of 200 paths (the first 1,000 paths). Kept a day.
	 *
	 * @param string[] $paths
	 * @return array{data:mixed,notes:string[],fetched:int,tz:string,error:?WP_Error,stale:bool} data: array<string,int>
	 */
	public function pathsByDay( array $paths, string $start, string $end ): array {
		$paths = array_slice( array_values( array_unique( $paths ) ), 0, 1000 );
		sort( $paths );
		return $this->remember(
			'range-days:' . md5( $start . '|' . $end . '|' . implode( "\n", $paths ) ),
			self::SETTLED,
			function () use ( $paths, $start, $end ) {
				if ( ! $paths ) {
					return [ 'data' => [] ];
				}
				$requests = [];
				foreach ( array_chunk( $paths, 200 ) as $chunk ) {
					$requests[] = [
						'dateRanges'      => [ [ 'startDate' => $start, 'endDate' => $end ] ],
						'dimensions'      => [ [ 'name' => 'date' ] ],
						'metrics'         => [ self::VIEWS ],
						'dimensionFilter' => [ 'filter' => [ 'fieldName' => 'pagePath', 'inListFilter' => [ 'values' => $chunk ] ] ],
						'limit'           => 1000,
					];
				}
				$batch = $this->batch( $requests );
				if ( is_wp_error( $batch ) ) {
					return $batch;
				}
				$days = [];
				foreach ( $batch as $response ) {
					foreach ( is_array( $response['rows'] ?? null ) ? $response['rows'] : [] as $row ) {
						$day = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
						if ( 8 === strlen( $day ) && ctype_digit( $day ) ) {
							$iso          = self::isoDay( $day );
							$days[ $iso ] = ( $days[ $iso ] ?? 0 ) + (int) ( $row['metricValues'][0]['value'] ?? 0 );
						}
					}
				}
				ksort( $days );
				return [ 'data' => $days, 'notes' => self::notes( ...$batch ), 'tz' => self::timeZoneOf( $batch[0] ?? [] ) ];
			}
		);
	}

	/**
	 * An author's posts this month so far, or over the last 24 hours, 7 days
	 * or 30 days (AUTHOR_RANGES), by the Author attribute GA4 receives (their display
	 * name — so the caller must keep only rows that map to the user's own
	 * posts: names aren't unique and can be changed). Without that attribute
	 * — or before it is registered as a custom dimension in GA4 — it falls
	 * back to the author's 50 newest posts, by path. 'truncated': Google had
	 * more rows than the 500 returned. 'start': when the period begins;
	 * 'through': where Google's figures end (0 if unknown), for live views
	 * to top them up from.
	 */
	public function authorPosts( WP_User $user, string $range = self::AUTHOR_DEFAULT ): array {
		$range = in_array( $range, self::AUTHOR_RANGES, true ) ? $range : self::AUTHOR_DEFAULT;
		$param = ( new Dimensions( $this->options ) )->paramName( 'author' );
		$name  = (string) $user->display_name;
		$by    = $this->options->bool( 'attributes.author' ) && '' !== $name ? 'dimension' : 'paths';
		return $this->remember(
			'au3:' . md5( $range . '|' . $by . '|' . $param . '|' . $name . '|' . $user->ID ),
			'24h' === $range ? 900 : 1800,
			function () use ( $param, $name, $by, $user, $range ) {
				if ( ! $this->budgetAllows() ) {
					return self::busyError();
				}
				// Where Google's figures end — first: its hourly copy also stores the property's time
				// zone, which the request's dates (the 1st of the month, the 24 hours) are built in.
				$through = (int) $this->dataThrough();
				$hours   = '24h' === $range ? Reports::lastHours( 24 ) : [];
				if ( 'dimension' === $by ) {
					$filter   = [
						'andGroup' => [
							'expressions' => [
								[ 'filter' => [ 'fieldName' => 'customEvent:' . $param, 'stringFilter' => [ 'matchType' => 'EXACT', 'value' => $name, 'caseSensitive' => true ] ] ],
								[ 'notExpression' => [ 'filter' => [ 'fieldName' => 'pagePath', 'inListFilter' => [ 'values' => $this->homePaths() ] ] ] ],
							],
						],
					];
					$response = $this->runReport( self::authorRequest( $filter, $range, $hours ) );
					if ( ! is_wp_error( $response ) ) {
						return [ 'data' => $this->authorData( $response, 'dimension', $range, $hours, $through ), 'notes' => self::notes( $response ), 'tz' => self::timeZoneOf( $response ) ];
					}
					if ( 400 !== ( $response->get_error_data()['status'] ?? 0 ) ) {
						return $response;
					}
					// Google doesn't know the dimension (not registered yet): use paths.
				}
				$home  = self::pathOf( (string) home_url( '/' ) );
				$paths = [];
				foreach ( get_posts( [ 'author' => $user->ID, 'post_status' => 'publish', 'posts_per_page' => 50, 'fields' => 'ids', 'no_found_rows' => true ] ) as $id ) {
					$path = self::pathOf( (string) get_permalink( (int) $id ) );
					if ( ! self::isSkippedPath( $path ) && $path !== $home ) {
						$paths[] = $path;
					}
				}
				if ( ! $paths ) {
					return [ 'data' => [ 'pages' => [], 'truncated' => false, 'by' => 'paths', 'range' => $range, 'start' => self::rangeStart( $range, '', time(), $hours ), 'through' => 0 ] ];
				}
				$response = $this->runReport( self::authorRequest( [ 'filter' => [ 'fieldName' => 'pagePath', 'inListFilter' => [ 'values' => array_values( array_unique( $paths ) ) ] ] ], $range, $hours ) );
				return is_wp_error( $response ) ? $response : [ 'data' => $this->authorData( $response, 'paths', $range, $hours, $through ), 'notes' => self::notes( $response ), 'tz' => self::timeZoneOf( $response ) ];
			},
			[ 'day' => '24h' !== $range ] // Day ranges move at the property's midnight.
		);
	}

	/**
	 * Rows with their WordPress post where the path maps to one; the front
	 * page, the posts page and non-content paths are left out, and rows that
	 * resolve to the same post are merged. Paths that don't map (an archive,
	 * or a post this database doesn't have) keep GA4's page title — unless
	 * $types is given: then only posts of those types are kept.
	 *
	 * @param array<int,array<string,mixed>> $rows  Rows with a 'path', busiest first.
	 * @param string[]|null                  $types Post types to keep (null: every page).
	 * @return array<int,array<string,mixed>> Each row plus 'post' (?WP_Post) and 'url' ('' = no link).
	 */
	public function withPosts( array $rows, int $limit, ?array $types = null ): array {
		$skip = array_filter( [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ] );
		$out  = [];
		$at   = [];
		foreach ( array_slice( $rows, 0, max( 1, $limit ) * 3 ) as $row ) {
			$path = (string) ( $row['path'] ?? '' );
			if ( self::isSkippedPath( $path ) ) {
				continue;
			}
			$post = $this->postForPath( $path );
			if ( $post && in_array( $post->ID, $skip, true ) ) {
				continue;
			}
			if ( null !== $types && ( ! $post || ! in_array( $post->post_type, $types, true ) ) ) {
				continue;
			}
			if ( $post && isset( $at[ $post->ID ] ) ) {
				$out[ $at[ $post->ID ] ] = self::merge( $out[ $at[ $post->ID ] ], $row );
				continue;
			}
			$out[] = $row + [
				'post' => $post,
				'url'  => $post ? (string) get_permalink( $post ) : self::siteUrl( $path ),
			];
			if ( $post ) {
				$at[ $post->ID ] = count( $out ) - 1;
			}
		}
		usort( $out, static fn( $a, $b ) => (int) ( $b['views'] ?? 0 ) <=> (int) ( $a['views'] ?? 0 ) );
		return array_slice( $out, 0, $limit );
	}

	/**
	 * A caveat when this site's own sampling drops visitors before they reach
	 * GA4, so every count here covers only the visitors kept. '' when off.
	 */
	public function samplingNote(): string {
		if ( ! $this->options->bool( 'sampling.enabled' ) ) {
			return '';
		}
		$rate = max( 0, min( 100, $this->options->int( 'sampling.rate', 100 ) ) );
		// The rules the sampler really uses (comments and malformed lines don't count), and only those that drop visitors.
		$dropping = array_filter( ( new Sampler( $this->options ) )->rules(), static fn( $rule ) => $rule['rate'] < 100 );
		if ( $dropping ) {
			return __( 'Sampling rules are on (Settings → General → Sampling), so these counts cover only the visitors those rules keep.', 'precision-analytics' );
		}
		if ( $rate >= 100 ) {
			return '';
		}
		return sprintf(
			/* translators: %d: percentage of visitors tracked. */
			__( 'This site sends data for %d%% of visitors (Settings → General → Sampling); these counts cover only those visitors.', 'precision-analytics' ),
			$rate
		);
	}

	/**
	 * The byline to show for a post (filter: precision_analytics/post_author_name,
	 * e.g. a guest-author meta field). Ownership checks keep using post_author.
	 */
	public static function authorName( WP_Post $post ): string {
		/**
		 * The author name shown for a post in Reports and the Outgoing clicks report and CSV.
		 *
		 * @param string  $name Default: the post author's display name.
		 * @param WP_Post $post
		 */
		return (string) apply_filters( 'precision_analytics/post_author_name', (string) get_the_author_meta( 'display_name', (int) $post->post_author ), $post );
	}

	/**
	 * A published post anyone may view, or null — never a draft, a private
	 * post or an internal type (reusable blocks, field groups, forms).
	 */
	public static function publicPost( int $id ): ?WP_Post {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post instanceof WP_Post && 'publish' === $post->post_status && is_post_publicly_viewable( $post ) ? $post : null;
	}

	/** Whether a path carries a post-ID query (url_to_postid() would trust it outright). */
	public static function hasIdQuery( string $path ): bool {
		return 1 === preg_match( '#[?&](p|page_id|attachment_id)=#i', $path );
	}

	// --- Pure helpers (unit-tested) --------------------------------------

	/**
	 * GA4's dates for a range; 'mtd' runs from the 1st of this month on the
	 * property's clock ($tz; GA4 has no relative name for it).
	 *
	 * @return array{startDate:string,endDate:string}
	 */
	public static function dateRange( string $range, string $tz = '', ?int $now = null ): array {
		return match ( $range ) {
			'today'     => [ 'startDate' => 'today', 'endDate' => 'today' ],
			'yesterday' => [ 'startDate' => 'yesterday', 'endDate' => 'yesterday' ],
			'mtd'       => [ 'startDate' => ( new \DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( self::zone( $tz ) )->format( 'Y-m-01' ), 'endDate' => 'today' ],
			'30d'       => [ 'startDate' => '29daysAgo', 'endDate' => 'today' ],
			'90d'       => [ 'startDate' => '89daysAgo', 'endDate' => 'today' ],
			default     => [ 'startDate' => '6daysAgo', 'endDate' => 'today' ], // Last 7 days, including today.
		};
	}

	/**
	 * How long a range's copy stays fresh. Today keeps changing; ranges that
	 * end yesterday change less — but every day range moves at the
	 * property's midnight, which remember() handles separately.
	 */
	public static function ttl( string $range ): int {
		return match ( $range ) {
			'today' => 600,
			'6h'    => 300,
			default => 3600,
		};
	}

	/**
	 * Rows by page path, busiest first: views, users, average engagement time
	 * per user (seconds) and the page title with the most views. Users only
	 * add up correctly when there is one row per path (see titled()).
	 *
	 * @param array<string,mixed> $response
	 * @return array<int,array{path:string,title:string,views:int,users:int,engagement:float}>
	 */
	public static function pages( array $response ): array {
		$by = [];
		foreach ( is_array( $response['rows'] ?? null ) ? $response['rows'] : [] as $row ) {
			$path = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			if ( '' === $path || '(not set)' === $path || '(other)' === $path ) {
				continue;
			}
			$title = (string) ( $row['dimensionValues'][1]['value'] ?? '' );
			$views = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			$page  = $by[ $path ] ?? [ 'path' => $path, 'title' => '', 'views' => 0, 'users' => 0, 'seconds' => 0.0, 'best' => -1 ];
			if ( '' !== $title && '(not set)' !== $title && $views > $page['best'] ) {
				$page['title'] = $title;
				$page['best']  = $views;
			}
			$page['views']   += $views;
			$page['users']   += (int) ( $row['metricValues'][1]['value'] ?? 0 );
			$page['seconds'] += (float) ( $row['metricValues'][2]['value'] ?? 0 );
			$by[ $path ]      = $page;
		}
		usort( $by, static fn( $a, $b ) => [ $b['views'], $a['path'] ] <=> [ $a['views'], $b['path'] ] );
		return array_map(
			static fn( $p ) => [
				'path'       => $p['path'],
				'title'      => $p['title'],
				'views'      => $p['views'],
				'users'      => $p['users'],
				'engagement' => $p['users'] > 0 ? $p['seconds'] / $p['users'] : 0.0,
			],
			$by
		);
	}

	/**
	 * Rows from a pagePath-only report (so users and engagement are counted
	 * once per page, not once per headline variant), each with the title the
	 * pagePath × pageTitle report saw most for its path.
	 *
	 * @param array<string,mixed> $figures pagePath × views, activeUsers, userEngagementDuration.
	 * @param array<string,mixed> $titles  pagePath × pageTitle × views.
	 * @return array<int,array{path:string,title:string,views:int,users:int,engagement:float}>
	 */
	public static function titled( array $figures, array $titles ): array {
		$names = array_column( self::pages( $titles ), 'title', 'path' );
		return array_map(
			static function ( $row ) use ( $names ) {
				$row['title'] = (string) ( $names[ $row['path'] ] ?? '' );
				return $row;
			},
			self::pages( $figures )
		);
	}

	/**
	 * A breakdown table: one row per dimension value (several dimensions
	 * joined by $joiner) with sessions, users, views and its share of all
	 * sessions in the range.
	 *
	 * @param array<string,mixed> $response
	 * @return array{rows:array<int,array{name:string,sessions:int,users:int,views:int,share:float}>,total:int}
	 */
	public static function table( array $response, string $joiner = ' · ' ): array {
		$rows = [];
		foreach ( is_array( $response['rows'] ?? null ) ? $response['rows'] : [] as $row ) {
			$name   = implode( $joiner, array_map( static fn( $d ) => (string) ( $d['value'] ?? '' ), is_array( $row['dimensionValues'] ?? null ) ? $row['dimensionValues'] : [] ) );
			$rows[] = [
				'name'     => $name,
				'sessions' => (int) ( $row['metricValues'][0]['value'] ?? 0 ),
				'users'    => (int) ( $row['metricValues'][1]['value'] ?? 0 ),
				'views'    => (int) ( $row['metricValues'][2]['value'] ?? 0 ),
			];
		}
		$total = (int) ( $response['totals'][0]['metricValues'][0]['value'] ?? 0 );
		if ( $total <= 0 ) {
			$total = array_sum( array_column( $rows, 'sessions' ) );
		}
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['share'] = $total > 0 ? $row['sessions'] / $total : 0.0;
		}
		return [ 'rows' => $rows, 'total' => $total ];
	}

	/**
	 * Realtime responses → active users (sum over devices: each visitor has
	 * one), users per minute (index 0 = this minute), the top 15 pages (without
	 * $skip_titles or Google's "(other)" / "(not set)"), devices, countries.
	 *
	 * @param array<string,mixed> $minutes     minutesAgo × activeUsers.
	 * @param array<string,mixed> $pages       unifiedScreenName × activeUsers, views.
	 * @param array<string,mixed> $where       deviceCategory × country × activeUsers.
	 * @param string[]            $skip_titles Page titles to leave out (the homepage's).
	 * @return array{active:int,minutes:int[],pages:array<int,array{title:string,users:int,views:int}>,devices:array<string,int>,countries:array<string,int>}
	 */
	public static function liveData( array $minutes, array $pages, array $where, array $skip_titles = [] ): array {
		$per_minute = array_fill( 0, 30, 0 );
		foreach ( is_array( $minutes['rows'] ?? null ) ? $minutes['rows'] : [] as $row ) {
			$ago = (int) ( $row['dimensionValues'][0]['value'] ?? -1 );
			if ( $ago >= 0 && $ago < 30 ) {
				$per_minute[ $ago ] = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			}
		}
		$titles = [];
		$skip   = array_merge( [ '', '(other)', '(not set)' ], $skip_titles );
		foreach ( is_array( $pages['rows'] ?? null ) ? $pages['rows'] : [] as $row ) {
			$title = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			if ( in_array( $title, $skip, true ) || count( $titles ) >= 15 ) {
				continue;
			}
			$titles[] = [
				'title' => $title,
				'users' => (int) ( $row['metricValues'][0]['value'] ?? 0 ),
				'views' => (int) ( $row['metricValues'][1]['value'] ?? 0 ),
			];
		}
		$devices   = [];
		$countries = [];
		foreach ( is_array( $where['rows'] ?? null ) ? $where['rows'] : [] as $row ) {
			$users                 = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			$device                = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			$country               = (string) ( $row['dimensionValues'][1]['value'] ?? '' );
			$devices[ $device ]    = ( $devices[ $device ] ?? 0 ) + $users;
			$countries[ $country ] = ( $countries[ $country ] ?? 0 ) + $users;
		}
		arsort( $devices );
		arsort( $countries );
		return [
			'active'    => array_sum( $devices ),
			'minutes'   => $per_minute,
			'pages'     => $titles,
			'devices'   => $devices,
			'countries' => array_slice( $countries, 0, 10, true ),
		];
	}

	/**
	 * The homepage's own titles from a pageTitle report filtered to its
	 * path(s): at most $max, each with at least $share of the path's views,
	 * so a few spoofed hits to "/" can't hide a story from Live.
	 *
	 * @param array<string,mixed> $response pageTitle × views, with TOTAL.
	 * @return string[]
	 */
	public static function mainTitles( array $response, float $share = 0.1, int $max = 3 ): array {
		$rows  = is_array( $response['rows'] ?? null ) ? $response['rows'] : [];
		$total = (int) ( $response['totals'][0]['metricValues'][0]['value'] ?? 0 );
		if ( $total <= 0 ) {
			$total = array_sum( array_map( static fn( $r ) => (int) ( $r['metricValues'][0]['value'] ?? 0 ), $rows ) );
		}
		$out = [];
		foreach ( $rows as $row ) {
			$title = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			$views = (int) ( $row['metricValues'][0]['value'] ?? 0 );
			if ( '' !== $title && '(not set)' !== $title && '(other)' !== $title && $total > 0 && $views >= $share * $total ) {
				$out[] = $title;
				if ( count( $out ) >= $max ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Views per hour, oldest first.
	 *
	 * @param array<string,mixed> $response dateHour × views.
	 * @return array<string,int> "YYYYMMDDHH" => views.
	 */
	public static function hourSeries( array $response ): array {
		$series = [];
		foreach ( is_array( $response['rows'] ?? null ) ? $response['rows'] : [] as $row ) {
			$hour = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			if ( 1 === preg_match( '/^\d{10}$/', $hour ) ) {
				$series[ $hour ] = ( $series[ $hour ] ?? 0 ) + (int) ( $row['metricValues'][0]['value'] ?? 0 );
			}
		}
		ksort( $series, SORT_STRING );
		return $series;
	}

	/**
	 * The hour the recent window ends at: the newest hour with data — or the
	 * hour before it while the newest has under half that hour's views (it
	 * is still filling in, or Google hasn't processed it yet). A daylight-
	 * saving fall-back hour label holds two real hours, so its views count
	 * half as the base.
	 *
	 * @param array<string,int> $series
	 */
	public static function anchorHour( array $series, string $tz = '' ): ?string {
		if ( ! $series ) {
			return null;
		}
		$hours  = array_keys( $series );
		$newest = (string) $hours[ count( $hours ) - 1 ];
		if ( count( $hours ) < 2 ) {
			return $newest;
		}
		$before = (string) $hours[ count( $hours ) - 2 ];
		$base   = (float) $series[ $before ] / ( self::isRepeatedHour( $before, $tz ) ? 2 : 1 );
		return $series[ $newest ] < 0.5 * $base ? $before : $newest;
	}

	/**
	 * $count real hours ending $skip hours before $anchor, as the GA4
	 * property labels them (newest first). Steps by the clock in $tz, so a
	 * spring-forward hour that doesn't exist is skipped and a fall-back
	 * label is listed once (GA4 merges its two hours under one label) —
	 * including when $anchor is that label: it ends after its second hour.
	 *
	 * @return string[]
	 */
	public static function hoursBack( string $anchor, int $skip, int $count, string $tz = '' ): array {
		$start = self::hourStart( $anchor, $tz );
		if ( null === $start ) {
			return [];
		}
		if ( self::isRepeatedHour( $anchor, $tz ) ) {
			$start += 3600;
		}
		$out  = [];
		$seen = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$label = self::hourLabel( $start - 3600 * ( $skip + $i ), $tz );
			if ( ! isset( $seen[ $label ] ) ) {
				$seen[ $label ] = true;
				$out[]          = $label;
			}
		}
		return $out;
	}

	public static function shiftHour( string $hour, int $by, string $tz = '' ): string {
		$start = self::hourStart( $hour, $tz );
		return null === $start ? $hour : self::hourLabel( $start + 3600 * $by, $tz );
	}

	/** The timestamp an hour label starts at in $tz (the first, for a repeated fall-back label). */
	public static function hourStart( string $hour, string $tz = '' ): ?int {
		if ( 1 !== preg_match( '/^\d{10}$/', $hour ) ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( '!YmdH', $hour, self::zone( $tz ) );
		return false === $time ? null : $time->getTimestamp();
	}

	public static function hourLabel( int $timestamp, string $tz = '' ): string {
		return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( self::zone( $tz ) )->format( 'YmdH' );
	}

	/** Whether a label names two real hours (the daylight-saving fall-back hour). */
	public static function isRepeatedHour( string $hour, string $tz = '' ): bool {
		$start = self::hourStart( $hour, $tz );
		return null !== $start && self::hourLabel( $start + 3600, $tz ) === $hour;
	}

	/** A time zone by name, else the site's (or UTC). */
	public static function zone( string $tz ): \DateTimeZone {
		if ( '' !== $tz ) {
			try {
				return new \DateTimeZone( $tz );
			} catch ( \Exception $e ) {
				unset( $e ); // Not a zone name: fall through.
			}
		}
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
	}

	/**
	 * Match page titles (as browsers report them: often the post title plus
	 * " * Site * by Author", with typographic quotes) to posts or GA4 paths.
	 * A post matches when the page title is its title, or starts with it and
	 * then a separator (* | • : » ~, or a dash with spaces round it); the
	 * longest such title wins. Titles under 8 characters never match by
	 * prefix. Where GA4 also recorded the exact title under a path, that
	 * path comes back too, so the caller can prefer it when it maps to a
	 * different post.
	 *
	 * @param string[]             $titles Page titles.
	 * @param array<int,string>    $posts  Post ID => title.
	 * @param array<string,string> $ga     GA4 page title => path.
	 * @return array<string,array{id?:int,path?:string}> Page title => match.
	 */
	public static function linkTitles( array $titles, array $posts, array $ga ): array {
		$by_post = [];
		foreach ( $posts as $id => $title ) {
			$by_post[ (int) $id ] = self::normalTitle( (string) $title );
		}
		$by_ga = [];
		foreach ( $ga as $title => $path ) {
			$key = self::normalTitle( (string) $title );
			if ( '' !== $key && ! isset( $by_ga[ $key ] ) ) {
				$by_ga[ $key ] = (string) $path;
			}
		}
		$out = [];
		foreach ( $titles as $title ) {
			$page = self::normalTitle( (string) $title );
			if ( '' === $page ) {
				continue;
			}
			$best = 0;
			$long = 0;
			foreach ( $by_post as $id => $post ) {
				$len = strlen( $post );
				if ( $len <= $long || '' === $post ) {
					continue;
				}
				if ( $page === $post || ( $len >= 8 && str_starts_with( $page, $post ) && 1 === preg_match( '/^\s*[*|•:»~]|^\s+-\s/u', substr( $page, $len ) ) ) ) {
					$best = $id;
					$long = $len;
				}
			}
			$hit = [];
			if ( $best > 0 ) {
				$hit['id'] = $best;
			}
			if ( isset( $by_ga[ $page ] ) ) {
				$hit['path'] = $by_ga[ $page ];
			}
			if ( $hit ) {
				$out[ (string) $title ] = $hit;
			}
		}
		return $out;
	}

	/** A title folded for matching: entities decoded, typographic quotes and dashes plain, spaces collapsed, lower case. */
	public static function normalTitle( string $title ): string {
		$title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = strtr(
			$title,
			[
				'‘' => "'",
				'’' => "'",
				'′' => "'",
				'“' => '"',
				'”' => '"',
				'″' => '"',
				'–' => '-',
				'—' => '-',
				'…' => '...',
			]
		);
		$title = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $title );
		return strtolower( trim( $title ) );
	}

	/**
	 * Plain-language notes for what Google did to a result.
	 *
	 * @param array<string,mixed> ...$responses
	 * @return string[]
	 */
	public static function notes( array ...$responses ): array {
		$notes = [];
		foreach ( $responses as $response ) {
			$meta = is_array( $response['metadata'] ?? null ) ? $response['metadata'] : [];
			if ( ! empty( $meta['samplingMetadatas'] ) ) {
				$share = self::sampleShare( (array) $meta['samplingMetadatas'] );
				if ( null !== $share && ( ! isset( $sample ) || $share < $sample ) ) {
					$sample = $share;
				}
				$notes['sampled'] = isset( $sample )
					? sprintf(
						/* translators: %s: a percentage, e.g. "12" or "0.4". */
						__( 'For a site this busy, Google works these figures out from a sample (about %s%% of the data), so they are estimates. Rankings and shares hold; exact counts may differ a little.', 'precision-analytics' ),
						$sample >= 1 ? number_format_i18n( $sample ) : ( $sample >= 0.1 ? number_format_i18n( $sample, 1 ) : '0.1' )
					)
					: __( 'For a site this busy, Google works these figures out from a sample, so they are estimates. Rankings and shares hold; exact counts may differ a little.', 'precision-analytics' );
			}
			if ( ! empty( $meta['dataLossFromOtherRow'] ) ) {
				$notes['other'] = __( 'Google grouped some less-visited pages into "(other)", so smaller rows can be missing.', 'precision-analytics' );
			}
			if ( ! empty( $meta['subjectToThresholding'] ) ) {
				$notes['thresholded'] = __( 'Google may withhold small numbers to protect visitors\' privacy (this report is subject to thresholding).', 'precision-analytics' );
			}
		}
		return array_values( $notes );
	}

	/**
	 * The smallest share (percent) of the data Google read, from a response's
	 * samplingMetadatas; null if it doesn't say.
	 *
	 * @param array<int,mixed> $metas
	 */
	private static function sampleShare( array $metas ): ?float {
		$share = null;
		foreach ( $metas as $meta ) {
			$read  = is_array( $meta ) ? (float) ( $meta['samplesReadCount'] ?? 0 ) : 0.0;
			$space = is_array( $meta ) ? (float) ( $meta['samplingSpaceSize'] ?? 0 ) : 0.0;
			if ( $read > 0 && $space > 0 ) {
				$share = min( $share ?? 100.0, 100 * $read / $space );
			}
		}
		return $share;
	}

	/** The path of a URL ('' if none), as GA4's pagePath records it. */
	public static function pathOf( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' === $path && '' !== $url ? '/' : $path;
	}

	/**
	 * The front page, non-content paths, and anything that isn't a path on
	 * this site: GA4 data is spoofable, and "@evil.example/x" or
	 * ".evil.example/x" after our host would name another host.
	 */
	public static function isSkippedPath( string $path ): bool {
		return '' === $path || '/' !== $path[0] || '/' === $path || 1 === preg_match( '#^/(wp-(admin|login|json|content|includes)|feed)(/|$|\.)#', $path );
	}

	/** The time zone a Data API response is in (the property's). */
	public static function timeZoneOf( array $response ): string {
		return (string) ( $response['metadata']['timeZone'] ?? '' );
	}

	// --- Internals --------------------------------------------------------

	/**
	 * @param callable(): (array{data:mixed,notes?:string[],tz?:string,ttl?:int}|WP_Error) $fetch ttl: fresh for less than $ttl this time.
	 * @param array{day?:bool,peek?:bool}                                                     $opts day: a property-day range; peek: never fetch.
	 * @return array{data:mixed,notes:string[],fetched:int,tz:string,error:?WP_Error,stale:bool}
	 */
	private function remember( string $name, int $ttl, callable $fetch, array $opts = [] ): array {
		$key   = $this->key( $name );
		$entry = get_transient( $key );
		$entry = is_array( $entry ) && isset( $entry['fetched'] ) ? $entry : null;
		if ( null !== $entry && ! empty( $opts['day'] ) && ! self::sameDay( $entry ) ) {
			$entry = null; // Another day's copy: neither fresh nor a fallback.
		}
		$now = time();
		if ( null !== $entry && $now - (int) $entry['fetched'] < min( $ttl, (int) ( $entry['ttl'] ?? $ttl ) ) ) {
			return self::result( $entry );
		}
		if ( ! empty( $opts['peek'] ) ) {
			return self::result( $entry );
		}

		$paused = get_transient( $key . '_e' );
		if ( is_array( $paused ) && ! $this->pauseLifted( $paused ) ) {
			return self::result( $entry, self::errorFrom( $paused ) );
		}

		// One refresh at a time: with a copy to show, the rest keep showing it.
		$locked = false;
		if ( null !== $entry && wp_using_ext_object_cache() ) {
			if ( ! wp_cache_add( $key . '_lock', 1, 'precision_analytics', self::LOCK_TTL ) ) {
				return self::result( $entry );
			}
			$locked = true;
		}
		try {
			$fresh = $fetch();
		} finally {
			if ( $locked ) {
				wp_cache_delete( $key . '_lock', 'precision_analytics' );
			}
		}

		if ( is_wp_error( $fresh ) ) {
			set_transient( $key . '_e', self::errorArray( $fresh ), self::pauseFor( $fresh ) );
			return self::result( $entry, $fresh );
		}
		$tz    = (string) ( $fresh['tz'] ?? '' );
		$entry = [
			'data'    => $fresh['data'] ?? null,
			'notes'   => array_values( (array) ( $fresh['notes'] ?? [] ) ),
			'fetched' => $now,
			'tz'      => $tz,
			'day'     => self::today( $tz ),
		];
		if ( isset( $fresh['ttl'] ) ) {
			$entry['ttl'] = (int) $fresh['ttl'];
		}
		set_transient( $key, $entry, max( self::KEEP, $ttl ) );
		return self::result( $entry );
	}

	/**
	 * @param array<string,mixed>|null $entry
	 * @return array{data:mixed,notes:string[],fetched:int,tz:string,error:?WP_Error,stale:bool}
	 */
	private static function result( ?array $entry, ?WP_Error $error = null ): array {
		return [
			'data'    => $entry['data'] ?? null,
			'notes'   => (array) ( $entry['notes'] ?? [] ),
			'fetched' => (int) ( $entry['fetched'] ?? 0 ),
			'tz'      => (string) ( $entry['tz'] ?? '' ),
			'error'   => $error,
			'stale'   => null !== $error && null !== $entry,
		];
	}

	/** A cache key: plugin version, access, host filter and name. */
	private function key( string $name ): string {
		return 'precision_analytics_x_' . md5( $this->scope() . '|' . $name );
	}

	private function pathKey( string $path ): string {
		return 'precision_analytics_pv_' . md5( $this->scope() . '|' . $path );
	}

	private function rangeKey( string $path, string $start, string $end ): string {
		return 'precision_analytics_pr_' . md5( $this->scope() . '|' . $path . '|' . $start . '|' . $end );
	}

	private function scope(): string {
		return 'c' . self::CACHE_VERSION . '|' . $this->reports->accessFingerprint() . '|' . implode( ',', $this->reports->reportHosts() );
	}

	/** The property's calendar day now, "Ymd". */
	private static function today( string $tz ): string {
		return ( new \DateTimeImmutable( '@' . time() ) )->setTimezone( self::zone( $tz ) )->format( 'Ymd' );
	}

	/** @param array<string,mixed> $entry */
	private static function sameDay( array $entry ): bool {
		return isset( $entry['day'] ) && (string) $entry['day'] === self::today( (string) ( $entry['tz'] ?? '' ) );
	}

	/** A day range's freshness: shorter for yesterday while Google is still processing it. */
	/** @return array{code:string,message:string,data:array<string,mixed>} */
	private static function errorArray( WP_Error $error ): array {
		$data = $error->get_error_data();
		return [
			'code'    => (string) $error->get_error_code(),
			'message' => $error->get_error_message(),
			'data'    => is_array( $data ) ? $data : [],
		];
	}

	/** @param array<string,mixed> $paused */
	private static function errorFrom( array $paused ): WP_Error {
		return new WP_Error( (string) ( $paused['code'] ?? 'precision_analytics_api' ), (string) ( $paused['message'] ?? '' ), (array) ( $paused['data'] ?? [] ) );
	}

	/** How long an error holds off the next try: seconds for "busy", the client's back-off for outages. */
	private static function pauseFor( WP_Error $error ): int {
		$data = $error->get_error_data();
		return match ( $error->get_error_code() ) {
			'precision_analytics_busy'    => self::BUSY_PAUSE,
			'precision_analytics_backoff' => max( 1, (int) ( is_array( $data ) ? ( $data['until'] ?? 0 ) : 0 ) - time() ),
			default                       => self::ERROR_PAUSE,
		};
	}

	/**
	 * Whether a stored "Google is being given a break" pause is over early:
	 * the client's own pause has been lifted (a success, such as Test
	 * connection). Other stored errors run their course.
	 *
	 * @param array<string,mixed> $paused
	 */
	private function pauseLifted( array $paused ): bool {
		if ( 'precision_analytics_backoff' !== ( $paused['code'] ?? '' ) ) {
			return false;
		}
		$client = $this->reports->client();
		$method = $paused['data']['method'] ?? null;
		if ( is_string( $method ) ) {
			return $client->pausedUntil( $method ) <= time(); // Only the pause that held this report.
		}
		return max( $client->pausedUntil( 'runReport' ), $client->pausedUntil( 'runRealtimeReport' ) ) <= time();
	}

	private static function busyError(): WP_Error {
		return new WP_Error( 'precision_analytics_busy', __( 'Lots of these numbers were asked for in the last minute; try again shortly.', 'precision-analytics' ) );
	}

	/**
	 * A site-wide allowance for uncached Google requests from authors'
	 * numbers (filter: precision_analytics/author_fetch_budget, per minute),
	 * so no one can loop the endpoints into the GA4 quota.
	 */
	private function budgetAllows(): bool {
		/**
		 * Uncached Google requests a minute allowed for authors' numbers (Views column, Your posts).
		 *
		 * @param int $budget Default 30.
		 */
		$budget = max( 1, (int) apply_filters( 'precision_analytics/author_fetch_budget', self::FETCH_BUDGET ) );
		$bucket = 'precision_analytics_budget_' . intdiv( time(), 60 );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $bucket, 0, 'precision_analytics', 120 );
			$used = wp_cache_incr( $bucket, 1, 'precision_analytics' );
			return false === $used || (int) $used <= $budget;
		}
		$used = (int) get_transient( $bucket ) + 1;
		set_transient( $bucket, $used, 120 );
		return $used <= $budget;
	}

	/**
	 * @param string[] $paths
	 * @return array{views:array<string,int>,notes:string[]}|WP_Error
	 */
	private function fetchPathViews( array $paths, string $since, string $until = 'today' ): array|WP_Error {
		$pause  = 'precision_analytics_pv_e_' . md5( $this->scope() );
		$paused = get_transient( $pause );
		if ( is_array( $paused ) && ! $this->pauseLifted( $paused ) ) {
			return self::errorFrom( $paused );
		}
		if ( ! $this->budgetAllows() ) {
			return self::busyError();
		}
		$response = $this->runReport(
			[
				'dateRanges'      => [ [ 'startDate' => $since, 'endDate' => $until ] ],
				'dimensions'      => [ [ 'name' => 'pagePath' ] ],
				'metrics'         => [ self::VIEWS ],
				'dimensionFilter' => [ 'filter' => [ 'fieldName' => 'pagePath', 'inListFilter' => [ 'values' => array_values( $paths ) ] ] ],
				'limit'           => 1000,
			]
		);
		if ( is_wp_error( $response ) ) {
			set_transient( $pause, self::errorArray( $response ), self::pauseFor( $response ) );
			return $response;
		}
		return [
			'views'   => array_column( self::pages( $response ), 'views', 'path' ),
			'notes'   => self::notes( $response ),
			'through' => 'today' === $until ? (int) $this->dataThrough() : 0, // Where these figures end: live views top them up from here.
			'grouped' => self::grouped( $response ),
		];
	}

	/**
	 * Whether Google grouped rows into "(other)" in any of these answers
	 * (dataLossFromOtherRow): on a busy property a post's figure can then be
	 * short, or missing, though the post had views.
	 *
	 * @param array<string,mixed> ...$responses
	 */
	public static function grouped( array ...$responses ): bool {
		foreach ( $responses as $response ) {
			if ( ! empty( $response['metadata']['dataLossFromOtherRow'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The page titles GA4 has recorded for the homepage (and the posts page)
	 * today — only titles with a real share of its views — so Live can leave
	 * them out by title. Kept six hours; empty if Google can't say. Just
	 * after the property's midnight, before Google has today's hits, it
	 * uses yesterday's and asks again in ten minutes.
	 *
	 * @return string[]
	 */
	private function homeTitles(): array {
		$paths  = $this->homePaths();
		$result = $this->remember(
			'home-titles:' . md5( implode( "\n", $paths ) ),
			21600,
			function () use ( $paths ) {
				$titles = [];
				foreach ( [ 'today', 'yesterday' ] as $day ) {
					$response = $this->runReport(
						[
							'dateRanges'         => [ [ 'startDate' => $day, 'endDate' => $day ] ],
							'dimensions'         => [ [ 'name' => 'pageTitle' ] ],
							'metrics'            => [ self::VIEWS ],
							'dimensionFilter'    => [ 'filter' => [ 'fieldName' => 'pagePath', 'inListFilter' => [ 'values' => $paths ] ] ],
							'metricAggregations' => [ 'TOTAL' ],
							'orderBys'           => self::BY_VIEWS,
							'limit'              => 20,
						]
					);
					if ( is_wp_error( $response ) ) {
						return $response;
					}
					$titles = self::mainTitles( $response );
					if ( $titles ) {
						return [ 'data' => $titles, 'ttl' => 'today' === $day ? 21600 : 600 ];
					}
				}
				return [ 'data' => [], 'ttl' => 600 ];
			}
		);
		return is_array( $result['data'] ) ? $result['data'] : [];
	}

	/**
	 * Homepage titles to leave out of Live — minus any that is really a
	 * recent post's title (a story can't be hidden by recording it under
	 * "/"). Posts whose title starts with the site name are ignored here, so
	 * a post called "<Site name> …" can't un-hide the homepage.
	 *
	 * @return string[]
	 */
	private function homeSkipTitles(): array {
		$titles = $this->homeTitles();
		if ( ! $titles ) {
			return [];
		}
		$site  = self::normalTitle( (string) get_bloginfo( 'name' ) );
		$posts = array_filter(
			$this->recentPostTitles(),
			static fn( $title ) => '' === $site || ! str_starts_with( self::normalTitle( (string) $title ), $site )
		);
		$story = self::linkTitles( $titles, $posts, [] );
		return array_values( array_filter( $titles, static fn( $title ) => ! isset( $story[ $title ]['id'] ) ) );
	}

	/** @return string[] The homepage's path and the posts page's. */
	private function homePaths(): array {
		$paths      = [ '/' ];
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page > 0 ) {
			$path = self::pathOf( (string) get_permalink( $posts_page ) );
			if ( '' !== $path && '/' === $path[0] ) {
				$paths[] = $path;
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * Give Live's page titles their URLs: a post published in the last two
	 * weeks whose title the page title starts with (fresh posts, before
	 * Google has processed them) — unless GA4 recorded that exact title
	 * under a path that maps to a different post — else the page GA4
	 * recorded under that title in the last 6 hours. Reads the stored hours
	 * only: a Live refresh never waits on the 6-hour report.
	 *
	 * @param array<int,array{title:string,users:int,views:int}> $pages
	 * @return array<int,array{title:string,users:int,views:int,url:string}>
	 */
	/**
	 * Realtime page titles → post IDs (titles that don't belong to a public
	 * post are left out), matched as Live links them.
	 *
	 * @param string[] $titles
	 * @return array<string,int>
	 */
	public function postsForTitles( array $titles ): array {
		$ga     = [];
		$recent = $this->recentHours( true );
		foreach ( (array) ( $recent['data']['rows'] ?? [] ) as $row ) {
			if ( '' !== $row['title'] && ! self::isSkippedPath( $row['path'] ) && ! isset( $ga[ $row['title'] ] ) ) {
				$ga[ $row['title'] ] = $row['path'];
			}
		}
		$out = [];
		foreach ( self::linkTitles( $titles, $this->recentPostTitles(), $ga ) as $title => $hit ) {
			$by_path = isset( $hit['path'] ) ? $this->postForPath( (string) $hit['path'] ) : null;
			if ( isset( $hit['id'] ) && ( ! $by_path || $by_path->ID === (int) $hit['id'] ) ) {
				$out[ (string) $title ] = (int) $hit['id'];
			} elseif ( $by_path ) {
				$out[ (string) $title ] = $by_path->ID;
			}
		}
		return $out;
	}

	private function linkPages( array $pages ): array {
		if ( ! $pages ) {
			return $pages;
		}
		$ga     = [];
		$recent = $this->recentHours( true );
		foreach ( (array) ( $recent['data']['rows'] ?? [] ) as $row ) {
			if ( '' !== $row['title'] && ! self::isSkippedPath( $row['path'] ) && ! isset( $ga[ $row['title'] ] ) ) {
				$ga[ $row['title'] ] = $row['path'];
			}
		}
		$links = self::linkTitles( array_column( $pages, 'title' ), $this->recentPostTitles(), $ga );
		foreach ( $pages as $i => $page ) {
			$hit     = $links[ $page['title'] ] ?? [];
			$by_path = isset( $hit['path'] ) ? $this->postForPath( (string) $hit['path'] ) : null;
			$url     = '';
			if ( isset( $hit['id'] ) && ( ! $by_path || $by_path->ID === (int) $hit['id'] ) ) {
				$url = (string) get_permalink( (int) $hit['id'] );
			} elseif ( $by_path ) {
				$url = (string) get_permalink( $by_path );
			} elseif ( isset( $hit['path'] ) ) {
				$url = self::siteUrl( (string) $hit['path'] );
			}
			$pages[ $i ]['url'] = $url;
		}
		return $pages;
	}

	/**
	 * Titles of posts published in the last two weeks (newest 1,500), kept
	 * five minutes.
	 *
	 * @return array<int,string> Post ID => title.
	 */
	private function recentPostTitles(): array {
		$cached = get_transient( 'precision_analytics_recent_titles' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$types = array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) );
		if ( ! $types ) {
			return [];
		}
		$in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( $types, [ gmdate( 'Y-m-d H:i:s', time() - 14 * 86400 ) ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient just below.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND post_date >= %s ORDER BY post_date DESC LIMIT 1500", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %s placeholders.
		$titles = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$titles[ (int) $row['ID'] ] = (string) $row['post_title'];
		}
		set_transient( 'precision_analytics_recent_titles', $titles, 300 );
		return $titles;
	}

	/** @return array<int,array{name:string}> */
	private static function pageMetrics(): array {
		return [ self::VIEWS, [ 'name' => 'activeUsers' ], [ 'name' => 'userEngagementDuration' ] ];
	}

	/**
	 * The two reports behind a pages list: (0) pagePath × pageTitle views,
	 * to pick each page's title; (1) pagePath alone with views, users and
	 * engagement, so users aren't counted once per headline variant.
	 *
	 * @param array<string,mixed> $base Date range and/or filter.
	 * @return array<int,array<string,mixed>>
	 */
	private static function pagesRequests( array $base, int $limit ): array {
		return [
			$base + [
				'dimensions' => [ [ 'name' => 'pagePath' ], [ 'name' => 'pageTitle' ] ],
				'metrics'    => [ self::VIEWS ],
				'orderBys'   => self::BY_VIEWS,
				'limit'      => $limit * 2,
			],
			$base + [
				'dimensions' => [ [ 'name' => 'pagePath' ] ],
				'metrics'    => self::pageMetrics(),
				'orderBys'   => self::BY_VIEWS,
				'limit'      => $limit,
			],
		];
	}

	/**
	 * @param string[] $hours dateHour values.
	 * @return array<string,mixed>
	 */
	private static function hoursFilter( array $hours ): array {
		// Only the days those hours fall on: less for Google to read (and sample).
		$days  = array_map( static fn( $hour ) => substr( (string) $hour, 0, 8 ), array_values( $hours ) );
		$range = [ 'startDate' => '2daysAgo', 'endDate' => 'today' ];
		if ( $days && 8 === strlen( min( $days ) ) && ctype_digit( min( $days ) . max( $days ) ) ) {
			$range = [ 'startDate' => self::isoDay( min( $days ) ), 'endDate' => self::isoDay( max( $days ) ) ];
		}
		return [
			'dateRanges'      => [ $range ],
			'dimensionFilter' => [ 'filter' => [ 'fieldName' => 'dateHour', 'inListFilter' => [ 'values' => array_values( $hours ) ] ] ],
		];
	}

	/** "YYYYMMDD" → "YYYY-MM-DD" (a Data API date). */
	private static function isoDay( string $day ): string {
		return substr( $day, 0, 4 ) . '-' . substr( $day, 4, 2 ) . '-' . substr( $day, 6, 2 );
	}

	/**
	 * @param array<string,mixed> $filter
	 * @return array<string,mixed>
	 */
	/**
	 * @param array<string,mixed> $filter
	 * @param string[]            $hours  For 24h: the hour labels it covers.
	 */
	private static function authorRequest( array $filter, string $range = '7d', array $hours = [] ): array {
		$request = [
			'dateRanges'      => [ self::dateRange( $range, Reports::hoursZone() ) ],
			'dimensions'      => [ [ 'name' => 'pagePath' ], [ 'name' => 'pageTitle' ] ],
			'metrics'         => [ self::VIEWS ],
			'dimensionFilter' => $filter,
			'orderBys'        => self::BY_VIEWS,
			'limit'           => 500,
		];
		if ( '24h' === $range && $hours ) {
			// GA4 dates have no hours: the days those hours fall on, filtered to the hours.
			$window                     = self::hoursFilter( $hours );
			$request['dateRanges']      = $window['dateRanges'];
			$request['dimensionFilter'] = [ 'andGroup' => [ 'expressions' => [ $filter, $window['dimensionFilter'] ] ] ];
		}
		return $request;
	}

	/**
	 * @param array<string,mixed> $response
	 * @param string[]            $hours
	 * @param int                 $through Where Google's figures end (fetched before the request).
	 * @return array{pages:array<int,array<string,mixed>>,grouped:bool,truncated:bool,by:string,range:string,start:int,through:int}
	 */
	private function authorData( array $response, string $by, string $range, array $hours, int $through ): array {
		$returned = is_array( $response['rows'] ?? null ) ? count( $response['rows'] ) : 0;
		return [
			'pages'     => self::pages( $response ),
			'grouped'   => self::grouped( $response ), // Rows grouped into "(other)": some posts' figures can be short or missing.
			'truncated' => (int) ( $response['rowCount'] ?? 0 ) > $returned,
			'by'        => $by,
			'range'     => $range,
			'start'     => self::rangeStart( $range, self::timeZoneOf( $response ), time(), $hours ),
			'through'   => $through, // Where these figures end: live views top them up from here.
		];
	}

	/**
	 * When an author's period begins: for 24h, the start of the oldest of
	 * its hours; for mtd, the property's midnight on the 1st of this month;
	 * for 7d and 30d, its midnight 6 or 29 days ago (GA4's
	 * "6daysAgo"/"29daysAgo" to today), in $tz (the site's if '').
	 *
	 * @param string[] $hours For 24h: its hour labels, newest first.
	 */
	public static function rangeStart( string $range, string $tz, int $now, array $hours = [] ): int {
		if ( '24h' === $range ) {
			$oldest = $hours ? self::hourStart( (string) $hours[ count( $hours ) - 1 ], $tz ) : null;
			return $oldest ?? intdiv( $now, 3600 ) * 3600 - 23 * 3600;
		}
		if ( 'mtd' === $range ) {
			return ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( self::zone( $tz ) )->modify( 'first day of this month' )->setTime( 0, 0 )->getTimestamp();
		}
		$days = '30d' === $range ? 29 : 6;
		return ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( self::zone( $tz ) )->setTime( 0, 0 )->modify( '-' . $days . ' days' )->getTimestamp();
	}

	/**
	 * Two rows for one post: views and users added, engagement weighted by users.
	 *
	 * @param array<string,mixed> $into
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function merge( array $into, array $row ): array {
		$u1    = (int) ( $into['users'] ?? 0 );
		$u2    = (int) ( $row['users'] ?? 0 );
		$users = $u1 + $u2;
		if ( $users > 0 ) {
			$into['engagement'] = ( (float) ( $into['engagement'] ?? 0 ) * $u1 + (float) ( $row['engagement'] ?? 0 ) * $u2 ) / $users;
		}
		$into['views'] = (int) ( $into['views'] ?? 0 ) + (int) ( $row['views'] ?? 0 );
		$into['users'] = $users;
		return $into;
	}

	/** @param array<string,mixed> $request */
	private function runReport( array $request ): array|WP_Error {
		return $this->reports->client()->runReport( $this->reports->withHosts( $request ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $requests
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function batch( array $requests ): array|WP_Error {
		return $this->reports->client()->batchRunReports( array_map( [ $this->reports, 'withHosts' ], $requests ) );
	}

	private function postForPath( string $path ): ?WP_Post {
		$url = self::siteUrl( $path );
		if ( '' === $url || self::hasIdQuery( $path ) ) {
			return null;
		}
		$key = 'path_' . md5( $path );
		$id  = wp_cache_get( $key, 'precision_analytics' );
		if ( false !== $id ) {
			if ( (int) $id <= 0 ) {
				return null;
			}
			$post = self::publicPost( (int) $id );
			if ( $post ) {
				return $post;
			}
			wp_cache_delete( $key, 'precision_analytics' ); // That post went away: look again.
		}
		$id   = (int) url_to_postid( $url );
		$post = self::publicPost( $id );
		wp_cache_set( $key, $post ? $id : 0, 'precision_analytics', $post ? self::KEEP : self::MISS_TTL );
		return $post;
	}

	/** A path on this site's host ('' unless it starts with "/"; GA4 paths already include any subdirectory). */
	private static function siteUrl( string $path ): string {
		if ( ! str_starts_with( $path, '/' ) ) {
			return '';
		}
		$home = wp_parse_url( home_url() );
		$port = isset( $home['port'] ) ? ':' . $home['port'] : '';
		return ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . $port . $path;
	}
}
