<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;

defined( 'ABSPATH' ) || exit;

/**
 * The pieces of Top posts beyond Google's processed figures: the views its
 * live report has seen since those figures end (kept by LiveTally), merged
 * in so a range runs up to now; the site view counter's own ranking, the
 * "second opinion" source; and which post types it lists.
 */
final class TopPosts {

	/**
	 * The post types Top posts lists: posts only by default — not pages,
	 * archives or other paths GA4 ranks.
	 *
	 * @return string[]
	 */
	public static function postTypes(): array {
		/**
		 * The post types listed on Reports → Top posts.
		 *
		 * @param string[] $types Default: [ 'post' ].
		 */
		return array_values( array_filter( (array) apply_filters( 'precision_analytics/top_posts_post_types', [ 'post' ] ), 'is_string' ) );
	}

	/**
	 * Google's live-report views per post since $since (the time its
	 * processed figures end), only posts with some.
	 *
	 * @param array<string,mixed>|null $state LiveTally's state (default: stored).
	 * @return array<int,int> post ID => views
	 */
	public static function live( int $since, ?array $state = null ): array {
		if ( $since <= 0 ) {
			return [];
		}
		return LiveTally::topUp( array_fill_keys( LiveTally::postIds( $since, $state ), $since ), $state );
	}

	/**
	 * Google's rows (Explorer::withPosts()) with the live views added: a row
	 * gains 'live' (the views added) and 'google' (whether Google's processed
	 * figures list it — users and engagement come only from those); a post
	 * of one of $types that only the live report has seen gets a row of its
	 * own — the busiest ones only, as many as could make the list (a busy
	 * site's live report can name a thousand posts). Most viewed first, at
	 * most $limit.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<int,int>                 $live  post ID => views.
	 * @param string[]                       $types Post types a live-only post may be.
	 * @return array<int,array<string,mixed>>
	 */
	public static function merge( array $rows, array $live, int $limit, array $types ): array {
		foreach ( $rows as &$row ) {
			$id            = $row['post'] instanceof \WP_Post ? (int) $row['post']->ID : 0;
			$add           = $id > 0 ? (int) ( $live[ $id ] ?? 0 ) : 0;
			$row['views']  = (int) $row['views'] + $add;
			$row['live']   = $add;
			$row['google'] = true;
			unset( $live[ $id ] );
		}
		unset( $row );
		arsort( $live );
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( 'intval', array_slice( array_keys( $live ), 0, 3 * $limit ) ), false, false );
		}
		$added = 0;
		foreach ( $live as $id => $views ) {
			if ( $added >= $limit || $views <= 0 ) {
				break; // $limit of them outrank any further down.
			}
			$post = Explorer::publicPost( (int) $id );
			if ( null === $post || ! in_array( $post->post_type, $types, true ) ) {
				continue;
			}
			$rows[] = [
				'path'       => '',
				'title'      => '',
				'views'      => (int) $views,
				'users'      => 0,
				'engagement' => 0.0,
				'post'       => $post,
				'url'        => '',
				'live'       => (int) $views,
				'google'     => false,
			];
			++$added;
		}
		usort( $rows, static fn( $a, $b ) => (int) $b['views'] <=> (int) $a['views'] );
		$rows = array_slice( $rows, 0, $limit );
		foreach ( $rows as &$row ) {
			if ( ! $row['google'] ) {
				$row['url'] = (string) get_permalink( $row['post'] );
			}
		}
		unset( $row );
		return $rows;
	}

	/**
	 * When a range starts and ends for the counter, on the GA4 property's
	 * clock (as Google's day ranges are; the site's until it is known):
	 * the last 6 hours up to now (from the start of the hour five hours ago,
	 * as Google's source counts them); today; yesterday (to midnight); the
	 * last 7 or 30 days as Google counts them (from midnight 6 or 29 days ago).
	 *
	 * @return array{0:int,1:?int} [from, to (null: up to now)]
	 */
	public static function counterRange( string $range, int $now, string $tz ): array {
		$midnight = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( Explorer::zone( $tz ) )->setTime( 0, 0 );
		$hours    = Explorer::hoursBack( Explorer::hourLabel( $now, $tz ), 0, Explorer::RECENT_HOURS, $tz );
		return match ( $range ) {
			'today'     => [ $midnight->getTimestamp(), null ],
			'yesterday' => [ $midnight->modify( '-1 day' )->getTimestamp(), $midnight->getTimestamp() ],
			'7d'        => [ $midnight->modify( '-6 days' )->getTimestamp(), null ],
			'30d'       => [ $midnight->modify( '-29 days' )->getTimestamp(), null ],
			default     => [ ( $hours ? Explorer::hourStart( (string) end( $hours ), $tz ) : null ) ?? intdiv( $now, 3600 ) * 3600 - ( Explorer::RECENT_HOURS - 1 ) * 3600, null ],
		};
	}

	/**
	 * The counter's most viewed posts in a range: every counted view (not
	 * credited by network, as what readers see as trending is — this is a
	 * count, not a ranking that must resist gaming). Any type of post — the
	 * page leaves out the types it doesn't list, so $limit has room for them.
	 * Kept a minute for the last 6 hours, longer for longer ranges.
	 *
	 * @return array<int,int> post ID => views (estimates), most viewed first
	 */
	public static function counter( int $from, ?int $to, int $limit = 60 ): array {
		$key  = 'precision_analytics_topc_' . md5( $from . '|' . (string) $to . '|' . $limit );
		$kept = get_transient( $key );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		$views = CounterStore::windowViews( $from, $limit, 0, $to );
		if ( null === $views ) {
			return []; // The query failed: nothing kept, so the next load asks again.
		}
		$span = ( $to ?? time() ) - $from;
		set_transient( $key, $views, null !== $to ? 3600 : ( $span <= 6 * 3600 ? 60 : ( $span <= 86400 ? 120 : 600 ) ) );
		return $views;
	}
}
