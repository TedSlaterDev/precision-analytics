<?php
/**
 * Global template tags for theme authors. Loaded in the global namespace.
 *
 * @package OrchardGrove\PrecisionAnalytics
 */

use OrchardGrove\PrecisionAnalytics\Plugin;
use OrchardGrove\PrecisionAnalytics\Reporting\PopularPosts;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'pa_popular_posts' ) ) {
	/**
	 * The most popular posts for a window, as an array of
	 * [ 'post' => WP_Post, 'views' => int ] rows.
	 *
	 * @param array<string,mixed> $args window|count|post_type.
	 * @return array<int,array{post:WP_Post,views:int}>
	 */
	function pa_popular_posts( array $args = [] ): array {
		$args    = PopularPosts::normalize( $args );
		$reports = new Reports( Plugin::instance()->options() );
		return $reports->popularPosts( $args['window'], $args['count'], $args['post_type'] );
	}
}

if ( ! function_exists( 'pa_the_popular_posts' ) ) {
	/**
	 * Echo the popular-posts list markup.
	 *
	 * @param array<string,mixed> $args window|count|post_type|show_views.
	 */
	function pa_the_popular_posts( array $args = [] ): void {
		$normal = PopularPosts::normalize( $args );
		$items  = pa_popular_posts( $args );
		echo PopularPosts::render( $items, $normal ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped within render().
	}
}

if ( ! function_exists( 'pa_get_report' ) ) {
	/**
	 * Fetch a cached report by name. Currently: "summary".
	 *
	 * @return array<string,mixed>
	 */
	function pa_get_report( string $type = 'summary' ): array {
		$reports = new Reports( Plugin::instance()->options() );
		return 'summary' === $type ? $reports->summary() : [];
	}
}

if ( ! function_exists( 'pa_is_trending' ) ) {
	/**
	 * Whether a post is trending right now (reader features on, from the
	 * site view counter).
	 */
	function pa_is_trending( ?int $post_id = null ): bool {
		$options = Plugin::instance()->options();
		$post_id = $post_id ?? (int) get_the_ID();
		return $options->bool( 'reader.enabled' ) && $post_id > 0 && class_exists( \OrchardGrove\PrecisionAnalytics\Reader\Trending::class ) && \OrchardGrove\PrecisionAnalytics\Reader\Trending::isTrending( $post_id );
	}
}

if ( ! function_exists( 'pa_trending_badge' ) ) {
	/**
	 * Echo the TRENDING badge for a trending post — for post cards in a
	 * theme template, inside the element that holds the card's image (give
	 * that element position: relative). Prints nothing otherwise, or when
	 * "On homepage cards" is off.
	 *
	 * @param int|null $post_id Defaults to the current post.
	 * @param string   $context 'card' (on the image, top left) or 'inline'.
	 */
	function pa_trending_badge( ?int $post_id = null, string $context = 'card' ): void {
		if ( pa_is_trending( $post_id ) && Plugin::instance()->options()->bool( 'reader.badge_cards' ) ) {
			echo \OrchardGrove\PrecisionAnalytics\Reader\Render::badge( $context ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Render.
		}
	}
}

if ( ! function_exists( 'pa_trending_box' ) ) {
	/**
	 * Echo a Trending Now box (reader features on).
	 *
	 * @param array<string,mixed> $args The [pa_trending] options — layout (list|cards|strip|plain),
	 *                                  count, offset, title, window ('3h'…'30d' or 'all';
	 *                                  default: the Reader tab's trending list), published (days),
	 *                                  images, numbers, author, views (no|before|after), short,
	 *                                  size, color, utm_source.
	 */
	function pa_trending_box( array $args = [] ): void {
		if ( ! Plugin::instance()->options()->bool( 'reader.enabled' ) || ! class_exists( \OrchardGrove\PrecisionAnalytics\Reader\Render::class ) ) {
			return;
		}
		// The shortcode's options (window, published, images, numbers, views…); by default the Reader tab's trending list, as a strip of four.
		$html = \OrchardGrove\PrecisionAnalytics\Reader\Render::box(
			array_intersect_key( $args, array_flip( [ 'window', 'published', 'count', 'offset', 'layout', 'images', 'numbers', 'author', 'views', 'short', 'size', 'color', 'title', 'utm_source' ] ) ) + [
				'layout'  => 'strip',
				'count'   => 4,
				'current' => is_singular() ? (int) get_queried_object_id() : 0,
				'counts'  => Plugin::instance()->options()->bool( 'reader.box_counts' ),
			]
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Render.
	}
}

if ( ! function_exists( 'pa_author_most_read' ) ) {
	/** Echo the current article author's most read stories this week (reader features on). */
	function pa_author_most_read(): void {
		if ( Plugin::instance()->options()->bool( 'reader.enabled' ) && is_singular() && class_exists( \OrchardGrove\PrecisionAnalytics\Reader\Render::class ) ) {
			echo \OrchardGrove\PrecisionAnalytics\Reader\Render::authorList( (int) get_queried_object_id(), 3 ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Render.
		}
	}
}

if ( ! function_exists( 'pa_popular_post_ids' ) ) {
	/**
	 * The most read post IDs over a rolling window, from the site view
	 * counter (minutes old; never waits on Google). [] when the counter is
	 * off — keep a fallback in the template.
	 *
	 *   pa_popular_post_ids( [ 'window' => '3h', 'count' => 25, 'exclude_authors' => [ 90 ] ] );
	 *
	 * @param array<string,mixed> $args window ('3h', '24h', '7d'; up to 35d), count (1–100),
	 *                                  post_type, exclude_ids, exclude_authors, min_views,
	 *                                  with_views (true: [ id => views ]).
	 * @return int[]|array<int,int>
	 */
	function pa_popular_post_ids( array $args = [] ): array {
		if ( ! class_exists( \OrchardGrove\PrecisionAnalytics\Reader\Popular::class ) ) {
			return [];
		}
		return ( new \OrchardGrove\PrecisionAnalytics\Reader\Popular( Plugin::instance()->options() ) )->ids( $args );
	}
}

if ( ! function_exists( 'pa_get_views' ) ) {
	/**
	 * A post's view count as [pa_views] shows it: the site view counter's
	 * all-time total (from WP Popular Posts' count when that was imported),
	 * plus the starting extra for new posts when one is set. 0 for a post
	 * whose count isn't shown, or with the counter off.
	 *
	 * @param int $post_id Default: the current post.
	 */
	function pa_get_views( int $post_id = 0 ): int {
		$post = get_post( $post_id > 0 ? $post_id : (int) get_the_ID() );
		if ( ! $post instanceof WP_Post || ! class_exists( \OrchardGrove\PrecisionAnalytics\Counter\ViewCount::class ) || ! Plugin::instance()->options()->bool( 'counter.enabled' ) ) {
			return 0;
		}
		return \OrchardGrove\PrecisionAnalytics\Counter\ViewCount::shown( $post );
	}
}

if ( ! function_exists( 'pa_views' ) ) {
	/**
	 * Echo a post's view count as [pa_views] prints it, kept current on
	 * cached pages: pa_views() for an eye and "624 views", pa_views( 0, [ 'short' =>
	 * true, 'label' => false ] ) for an eye and "2.5k".
	 *
	 * @param int                 $post_id Default: the current post.
	 * @param array<string,mixed> $args    short (false), icon (true), label (true).
	 */
	function pa_views( int $post_id = 0, array $args = [] ): void {
		if ( class_exists( \OrchardGrove\PrecisionAnalytics\Counter\ViewCount::class ) ) {
			echo \OrchardGrove\PrecisionAnalytics\Counter\ViewCount::html( $post_id, $args, Plugin::instance()->options() ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped within html().
		}
	}
}
