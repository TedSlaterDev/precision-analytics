<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

defined( 'ABSPATH' ) || exit;

/**
 * A running count of each post's views from Google's live (Realtime)
 * report, for the hours Google's processed figures don't cover yet.
 *
 * Realtime only shows the last 30 minutes, so this asks every few minutes
 * (cron, plus the Posts list and Live while someone has them open) for views
 * per page title per minute, and keeps them: a minute is refined while it is
 * still inside Realtime's window, then final, rolled into an hourly total.
 * Hours Google has processed are dropped (its own figures count them).
 * Titles are matched to posts the way Live does it. It also keeps how many
 * minutes of each hour it heard about, so the site view counter can fill
 * the minutes it missed (blend()).
 *
 * Stored in one option (not autoloaded), written at most once a poll.
 */
final class LiveTally {

	public const OPTION = 'precision_analytics_live_tally';

	/** Seconds between polls (Realtime's window is 30 minutes; a gap longer than that loses minutes). */
	public const GAP = 300;

	/** Realtime's window: minutes 0–29 ago. */
	private const WINDOW = 30;

	/** Hourly totals older than this are dropped regardless (seconds). */
	private const KEEP = 172800;

	/** Hours just before Google's data ends are kept this long too (a cached figure may be older than Google's newest hour). */
	private const MARGIN = 10800;

	public function __construct(
		private Reports $reports,
		private Explorer $explorer
	) {}

	/** Poll if the last one was GAP or more ago (and reporting is set up). */
	public function maybePoll(): void {
		if ( $this->reports->isConfigured() && time() - (int) ( self::read()['polled'] ?? 0 ) >= self::GAP ) {
			$this->poll();
		}
	}

	/** Ask Realtime for views per title per minute and fold them in. One at a time. */
	public function poll(): bool {
		if ( ! self::lock() ) {
			return false;
		}
		try {
			$response = $this->reports->client()->runRealtimeReport(
				[
					'dimensions' => [ [ 'name' => 'unifiedScreenName' ], [ 'name' => 'minutesAgo' ] ],
					'metrics'    => [ [ 'name' => 'screenPageViews' ] ],
					'limit'      => 10000,
				]
			);
			if ( is_wp_error( $response ) ) {
				return false;
			}
			$rows   = self::rows( $response );
			$titles = $this->explorer->postsForTitles( array_values( array_unique( array_column( $rows, 'title' ) ) ) );
			$now    = intdiv( time(), 60 );
			$fresh  = [];
			foreach ( $rows as $row ) {
				$id = $titles[ $row['title'] ] ?? 0;
				if ( $id > 0 && $row['ago'] >= 0 && $row['ago'] < self::WINDOW ) {
					$minute                  = $now - $row['ago'];
					$fresh[ $minute ][ $id ] = ( $fresh[ $minute ][ $id ] ?? 0 ) + $row['views'];
				}
			}
			self::write( self::merge( self::read(), $fresh, $now, $this->explorer->dataThrough() ) );
			return true;
		} finally {
			self::unlock();
		}
	}

	/**
	 * Each post's live views from $since (a timestamp: when the Google
	 * figure it tops up ends) to now. A tally hour that $since falls inside
	 * (a half-hour time zone's figures end at :30) counts for its part after
	 * $since, taken as evenly spread.
	 *
	 * @param array<int,int>      $since post ID => timestamp.
	 * @param array<string,mixed> $state Defaults to the stored tally.
	 * @return array<int,int> post ID => views (only posts with some).
	 */
	public static function topUp( array $since, ?array $state = null ): array {
		$state = $state ?? self::read();
		$out   = [];
		$part  = [];
		foreach ( (array) ( $state['hours'] ?? [] ) as $hour => $posts ) {
			foreach ( (array) $posts as $id => $views ) {
				if ( ! isset( $since[ $id ] ) ) {
					continue;
				}
				$share = self::after( (int) $hour, $since[ $id ] );
				if ( 1.0 === $share ) {
					$out[ $id ] = ( $out[ $id ] ?? 0 ) + (int) $views;
				} elseif ( $share > 0 ) {
					$part[ $id ] = ( $part[ $id ] ?? 0 ) + (int) $views * $share;
				}
			}
		}
		foreach ( $part as $id => $views ) {
			$out[ $id ] = ( $out[ $id ] ?? 0 ) + (int) round( $views );
		}
		foreach ( (array) ( $state['minutes'] ?? [] ) as $minute => $posts ) {
			foreach ( (array) $posts as $id => $views ) {
				if ( isset( $since[ $id ] ) && 60 * (int) $minute >= $since[ $id ] ) {
					$out[ $id ] = ( $out[ $id ] ?? 0 ) + (int) $views;
				}
			}
		}
		return array_filter( $out );
	}

	/**
	 * Each post's top-up from $since (as topUp()), in two parts: 'live',
	 * the tally's views; 'counter', the site view counter's views for the
	 * part of each hour the tally didn't hear about — all of an hour it
	 * never polled, none of one it polled throughout, and the share it
	 * missed of one in between (a counter hour is taken as evenly spread).
	 * Only whole counter hours from $since on count, as with tally hours.
	 *
	 * @param array<int,int>            $since   post ID => timestamp.
	 * @param array<int,array<int,int>> $counter post ID => [UTC hour start => views].
	 * @param array<string,mixed>|null  $state   Defaults to the stored tally.
	 * @return array<int,array{live:int,counter:int}> Only posts with some.
	 */
	public static function blend( array $since, array $counter, ?array $state, int $now ): array {
		$state = $state ?? self::read();
		$heard = [];
		foreach ( (array) ( $state['covered'] ?? [] ) as $hour => $minutes ) {
			$heard[ (int) $hour ] = (int) $minutes;
		}
		foreach ( array_keys( (array) ( $state['minutes'] ?? [] ) ) as $minute ) {
			$hour           = intdiv( 60 * (int) $minute, 3600 ) * 3600;
			$heard[ $hour ] = ( $heard[ $hour ] ?? 0 ) + 1;
		}
		$out = [];
		foreach ( self::topUp( $since, $state ) as $id => $views ) {
			$out[ $id ] = [ 'live' => $views, 'counter' => 0 ];
		}
		foreach ( $counter as $id => $hours ) {
			if ( ! isset( $since[ $id ] ) ) {
				continue;
			}
			$add = 0.0;
			foreach ( (array) $hours as $hour => $views ) {
				$hour = (int) $hour;
				$span = min( 3600, $now - $hour );
				if ( $hour < $since[ $id ] || $span <= 0 ) {
					continue;
				}
				$add += (int) $views * max( 0, $span - 60 * ( $heard[ $hour ] ?? 0 ) ) / $span;
			}
			$add = (int) round( $add );
			if ( $add > 0 ) {
				$out[ $id ] = [ 'live' => $out[ $id ]['live'] ?? 0, 'counter' => $add ];
			}
		}
		return $out;
	}

	/**
	 * The posts with live views from $from (a timestamp) on, counted the way
	 * topUp() counts them.
	 *
	 * @param array<string,mixed>|null $state Defaults to the stored tally.
	 * @return int[]
	 */
	public static function postIds( int $from, ?array $state = null ): array {
		$state = $state ?? self::read();
		$ids   = [];
		foreach ( (array) ( $state['hours'] ?? [] ) as $hour => $posts ) {
			if ( self::after( (int) $hour, $from ) > 0 ) {
				$ids += array_fill_keys( array_keys( array_filter( (array) $posts ) ), true );
			}
		}
		foreach ( (array) ( $state['minutes'] ?? [] ) as $minute => $posts ) {
			if ( 60 * (int) $minute >= $from ) {
				$ids += array_fill_keys( array_keys( array_filter( (array) $posts ) ), true );
			}
		}
		return array_map( 'intval', array_keys( $ids ) );
	}

	/** The share of the hour starting at $hour that comes at or after $since: 1, 0, or the part in between. */
	private static function after( int $hour, int $since ): float {
		return $hour >= $since ? 1.0 : max( 0.0, ( $hour + 3600 - $since ) / 3600 );
	}

	/** When the tally last heard from Realtime (0 if never). */
	public static function polled(): int {
		return (int) ( self::read()['polled'] ?? 0 );
	}

	// --- Pure helpers (unit-tested) --------------------------------------

	/**
	 * Fold a poll into the tally:
	 * - minutes inside Realtime's window take the poll's figures (a minute it
	 *   didn't list had no views it could match) — kept even when empty, as
	 *   minutes heard about;
	 * - minutes that have left the window are final: added to their hour,
	 *   and counted in the hour's 'covered' minutes;
	 * - hours Google has processed (with a margin) or older than KEEP go.
	 *
	 * @param array<string,mixed>          $state
	 * @param array<int,array<int,int>>    $fresh minute (epoch / 60) => [post ID => views].
	 * @return array{polled:int,minutes:array<int,array<int,int>>,hours:array<int,array<int,int>>,covered:array<int,int>}
	 */
	public static function merge( array $state, array $fresh, int $now_minute, ?int $through ): array {
		$minutes = (array) ( $state['minutes'] ?? [] );
		$hours   = (array) ( $state['hours'] ?? [] );
		$covered = (array) ( $state['covered'] ?? [] );
		$first   = $now_minute - self::WINDOW + 1;
		for ( $m = $first; $m <= $now_minute; $m++ ) {
			$minutes[ $m ] = $fresh[ $m ] ?? [];
		}
		foreach ( $minutes as $minute => $posts ) {
			if ( (int) $minute >= $first ) {
				continue;
			}
			$hour             = intdiv( 60 * (int) $minute, 3600 ) * 3600;
			$covered[ $hour ] = min( 60, (int) ( $covered[ $hour ] ?? 0 ) + 1 );
			foreach ( (array) $posts as $id => $views ) {
				$hours[ $hour ][ $id ] = ( $hours[ $hour ][ $id ] ?? 0 ) + (int) $views;
			}
			unset( $minutes[ $minute ] );
		}
		$floor = max( 60 * $now_minute - self::KEEP, null === $through ? 0 : $through - self::MARGIN );
		foreach ( array_keys( $hours + $covered ) as $hour ) {
			if ( (int) $hour + 3600 <= $floor ) {
				unset( $hours[ $hour ], $covered[ $hour ] );
			}
		}
		ksort( $minutes );
		ksort( $hours );
		ksort( $covered );
		return [
			'polled'  => 60 * $now_minute,
			'minutes' => $minutes,
			'hours'   => array_filter( $hours ),
			'covered' => $covered,
		];
	}

	/**
	 * Realtime rows as [title, minutes ago, views].
	 *
	 * @param array<string,mixed> $response
	 * @return array<int,array{title:string,ago:int,views:int}>
	 */
	public static function rows( array $response ): array {
		$out = [];
		foreach ( is_array( $response['rows'] ?? null ) ? $response['rows'] : [] as $row ) {
			$title = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
			$ago   = (string) ( $row['dimensionValues'][1]['value'] ?? '' );
			if ( '' !== $title && ctype_digit( $ago ) ) {
				$out[] = [
					'title' => $title,
					'ago'   => (int) $ago,
					'views' => (int) ( $row['metricValues'][0]['value'] ?? 0 ),
				];
			}
		}
		return $out;
	}

	// --- Storage -----------------------------------------------------------

	/** @return array<string,mixed> */
	private static function read(): array {
		$state = get_option( self::OPTION, [] );
		return is_array( $state ) ? $state : [];
	}

	/** @param array<string,mixed> $state */
	private static function write( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/** One poll at a time: an object-cache lock where there is one, else a short transient. */
	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( 'live_tally_lock', 1, 'precision_analytics', 60 );
		}
		if ( false !== get_transient( 'precision_analytics_tally_lock' ) ) {
			return false;
		}
		set_transient( 'precision_analytics_tally_lock', 1, 60 );
		return true;
	}

	private static function unlock(): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( 'live_tally_lock', 'precision_analytics' );
			return;
		}
		delete_transient( 'precision_analytics_tally_lock' );
	}
}
