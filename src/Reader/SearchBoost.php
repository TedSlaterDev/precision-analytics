<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Trending stories first on page 1 of search results.
 *
 * Reorders only the posts the search already returned for page 1: up to
 * three trending stories whose headline contains every search word move to
 * the top, most viewed first; everything else keeps its order. No SQL, no
 * change to counts or pagination, and nothing for the search plugin to
 * know about.
 *
 * Runs on `the_posts` at priority 100 — after SleekSearch trims its
 * look-ahead row (−1000) and before it counts results or falls back (1000).
 */
final class SearchBoost {

	public const PRIORITY = 100;

	/**
	 * @param mixed $posts
	 * @param mixed $query
	 * @return mixed
	 */
	public static function apply( $posts, $query ) {
		if ( ! is_array( $posts ) || count( $posts ) < 2 || ! $query instanceof WP_Query || ! self::eligible( $query ) ) {
			return $posts;
		}
		$terms = self::terms( $query );
		$trend = Trending::snapshot()['trending'];
		if ( ! $terms || ! $trend ) {
			return $posts;
		}
		$views = Trending::rankedViews();
		$found = [];
		foreach ( array_values( $posts ) as $pos => $post ) {
			$id = $post instanceof WP_Post ? (int) $post->ID : (int) $post;
			if ( in_array( $id, $trend, true ) ) {
				$title = $post instanceof WP_Post ? (string) $post->post_title : (string) get_post_field( 'post_title', $id );
				if ( self::titleMatches( $title, $terms ) ) {
					$found[] = [ $pos, $views[ $id ] ?? 0 ];
				}
			}
		}
		if ( ! $found ) {
			return $posts;
		}
		usort( $found, static fn( $a, $b ) => $b[1] <=> $a[1] ?: $a[0] <=> $b[0] );
		/**
		 * Most stories moved up.
		 *
		 * @param int $max Default 3.
		 */
		$max   = max( 0, (int) apply_filters( 'precision_analytics/search_boost_max', 3 ) );
		$up    = array_column( array_slice( $found, 0, $max ), 0 );
		$list  = array_values( $posts );
		$first = [];
		foreach ( $up as $pos ) {
			$first[] = $list[ $pos ];
		}
		foreach ( $list as $pos => $post ) {
			if ( ! in_array( $pos, $up, true ) ) {
				$first[] = $post;
			}
		}
		return $first;
	}

	private static function eligible( WP_Query $query ): bool {
		if ( ! $query->is_search() || is_admin() || $query->is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( max( 1, (int) $query->get( 'paged' ) ) !== 1 || false === $query->get( 'sleeksearch', true ) || '' !== (string) ( $query->query['orderby'] ?? '' ) ) {
			return false;
		}
		// The main search, or a query for the same words (a search plugin's fallback or mirror).
		if ( ! $query->is_main_query() ) {
			$main = $GLOBALS['wp_the_query'] ?? null;
			if ( ! $main instanceof WP_Query || (string) $main->get( 's' ) !== (string) $query->get( 's' ) ) {
				return false;
			}
		}
		/**
		 * Whether to move trending matches up for this search.
		 *
		 * @param bool     $boost
		 * @param WP_Query $query
		 */
		return (bool) apply_filters( 'precision_analytics/search_boost', true, $query );
	}

	/** @return string[] The search's positive words, folded. */
	public static function terms( WP_Query $query ): array {
		$exclude = (string) apply_filters( 'wp_query_search_exclusion_prefix', '-' );
		$out     = [];
		foreach ( (array) $query->get( 'search_terms' ) as $term ) {
			$term = trim( (string) $term );
			if ( '' === $term || ( '' !== $exclude && str_starts_with( $term, $exclude ) ) ) {
				continue;
			}
			$folded = self::fold( $term );
			if ( '' !== $folded ) {
				$out[] = $folded;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Whether every word starts a word in the title (case and typographic punctuation folded). */
	public static function titleMatches( string $title, array $terms ): bool {
		$title = self::fold( $title );
		foreach ( $terms as $term ) {
			if ( ! preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '/iu', $title ) ) {
				return false;
			}
		}
		return true;
	}

	private static function fold( string $text ): string {
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		$text = strtr( $text, [ '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-' ] );
		return trim( function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text ) );
	}
}
