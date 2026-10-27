<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Most read post IDs over a rolling window, from the site view counter —
 * for themes and the newsletter (pa_popular_post_ids()). Minutes old, never
 * waits on Google; [] when the counter is off.
 *
 * Kept for a minute per set of arguments, so a public page that calls it on
 * every load (a newsletter template) costs one query a minute.
 */
final class Popular {

	public function __construct( private Options $options ) {}

	/**
	 * @param array<string,mixed> $args window ('3h', '24h', '7d'; up to 35d), count (1–100),
	 *                                  post_type (string|string[]), exclude_ids (int[]),
	 *                                  exclude_authors (IDs or usernames), min_views (int),
	 *                                  with_views (bool: [id => views] instead of [id]).
	 * @return int[]|array<int,int>
	 */
	public function ids( array $args = [] ): array {
		$a = self::normalize( $args );
		if ( ! $this->options->bool( 'counter.enabled' ) || ! get_option( CounterStore::DB_VERSION_OPTION ) ) {
			return [];
		}
		$key    = 'precision_analytics_pop_' . md5( (string) wp_json_encode( $a ) );
		$cached = get_transient( $key );
		if ( ! is_array( $cached ) ) {
			$views  = CounterStore::windowViews( time() - $a['seconds'], max( 200, $a['count'] * 5 ), \OrchardGrove\PrecisionAnalytics\Counter\Counter::rate( $this->options ) ) ?? []; // Credited by network breadth, as trending is.
			$cached = self::filter( $views, Trending::meta( array_keys( $views ) ), $a );
			set_transient( $key, $cached, 60 );
		}
		return $a['with_views'] ? $cached : array_keys( $cached );
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array{seconds:int,count:int,types:string[],exclude_ids:int[],exclude_authors:int[],min_views:int,with_views:bool}
	 */
	public static function normalize( array $args ): array {
		$window  = strtolower( trim( (string) ( $args['window'] ?? '3h' ) ) );
		$seconds = preg_match( '/^(\d{1,4})\s*([hd])$/', $window, $m ) ? (int) $m[1] * ( 'd' === $m[2] ? 86400 : 3600 ) : 10800;
		$types   = $args['post_type'] ?? 'post';
		return [
			'seconds'         => max( 3600, min( CounterStore::KEEP_DAYS * 86400, $seconds ) ),
			'count'           => max( 1, min( 100, (int) ( $args['count'] ?? 10 ) ) ),
			'types'           => array_values( array_filter( array_map( 'strval', (array) $types ) ) ) ?: [ 'post' ],
			'exclude_ids'     => array_values( array_filter( array_map( 'intval', (array) ( $args['exclude_ids'] ?? [] ) ) ) ),
			'exclude_authors' => Trending::authorIds( implode( ',', array_map( 'strval', (array) ( $args['exclude_authors'] ?? [] ) ) ) ),
			'min_views'       => max( 0, (int) ( $args['min_views'] ?? 0 ) ),
			'with_views'      => ! empty( $args['with_views'] ),
		];
	}

	/**
	 * Keep published, password-free posts of the asked types, not excluded,
	 * with enough views; most viewed first, at most count.
	 *
	 * @param array<int,int>                 $views
	 * @param array<int,array<string,mixed>> $meta
	 * @param array<string,mixed>            $a normalize() output.
	 * @return array<int,int> post ID => views
	 */
	public static function filter( array $views, array $meta, array $a ): array {
		arsort( $views );
		$out = [];
		foreach ( $views as $id => $count ) {
			$m = $meta[ $id ] ?? null;
			if (
				null === $m || 'publish' !== $m['status'] || $m['password']
				|| ! in_array( $m['type'], $a['types'], true )
				|| in_array( (int) $id, $a['exclude_ids'], true )
				|| in_array( $m['author'], $a['exclude_authors'], true )
				|| $count < $a['min_views']
			) {
				continue;
			}
			$out[ (int) $id ] = (int) $count;
			if ( count( $out ) >= $a['count'] ) {
				break;
			}
		}
		return $out;
	}
}
