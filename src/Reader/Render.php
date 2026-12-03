<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Markup for the reader features: the TRENDING badge, the kicker row above
 * a headline, the Trending Now box (list, cards or strip) and the author's
 * most read list. Everything is escaped here.
 *
 * Boxes on article pages are cached with the page (up to a day on busy
 * sites), so each box also carries a <template> of one item, and the page's
 * small script refreshes the items in place from the site-wide JSON
 * (NowEndpoint) — same size, so nothing on the page moves.
 */
final class Render {

	/** @var array<string,int[]> Stories already shown on this page, by list, so a second box of a list shows the next ones. */
	private static array $shown = [];

	/** @var array<string,array<int,int>> This request's lists, by source key (post ID => views). */
	private static array $lists = [];

	/** @var array<string,int> Boxes of each list printed so far, so the page script refills them in the same order. */
	private static array $order = [];

	/** Headline sizes a box can ask for. */
	public const SIZES = [ 'small', 'medium', 'large' ];

	/** A box's layouts: plain is one line of text — the top story's headline after the heading. */
	public const LAYOUTS = [ 'list', 'cards', 'strip', 'plain' ];

	/** Most stories a box lists. */
	public const MAX_COUNT = 25;

	/** Most places a box can skip at the top of its list (offset="1" starts at the second story). */
	public const MAX_OFFSET = 25;

	/** What a shortcode lists when it doesn't say: the Reader tab's default trending window. */
	public const DEFAULT_WINDOW    = '3h';
	public const DEFAULT_PUBLISHED = 7;

	/** Whether this page printed anything the script refreshes. */
	private static bool $dynamic = false;

	/** Whether the end-of-article box was printed (a sidebar box then hides on small screens). */
	private static bool $end_box = false;

	private static int $seq = 0;

	public static function reset(): void {
		self::$shown   = [];
		self::$lists   = [];
		self::$order   = [];
		self::$dynamic = false;
		self::$end_box = false;
		self::$seq     = 0;
	}

	public static function markEndBox(): void {
		self::$end_box = true;
	}

	public static function endBoxShown(): bool {
		return self::$end_box;
	}

	public static function isDynamic(): bool {
		return self::$dynamic;
	}

	// --- Badge and kicker ------------------------------------------------------

	/** The TRENDING badge. $context 'card' sits on a card's image (absolutely positioned). */
	public static function badge( string $context = 'inline' ): string {
		return '<span class="pa-badge' . ( 'card' === $context ? ' pa-badge--card' : '' ) . '">'
			. self::trendIcon()
			. esc_html__( 'Trending', 'precision-analytics' )
			. '</span>';
	}

	/**
	 * The row above a recent story's headline: the badge (shown when the
	 * story is trending) and a slot for "N reading now". Cached pages
	 * outlive what's trending, so the row is on every recent article and
	 * the page script shows or hides the badge from the site-wide list —
	 * the row keeps its height either way, so nothing below it moves.
	 */
	public static function kicker( int $post_id, bool $reading, bool $trending = true ): string {
		self::$dynamic = true;
		$slot          = $reading ? '<span class="pa-reading" data-pa-reading="' . esc_attr( (string) $post_id ) . '" hidden><span class="pa-reading__dot" aria-hidden="true"></span><span data-pa-reading-text></span></span>' : '';
		return '<div class="pa-kicker' . ( $trending ? '' : ' pa-kicker--off' ) . '" data-pa-kicker="' . esc_attr( (string) $post_id ) . '">' . self::badge() . $slot . '</div>';
	}

	// --- Trending Now box -------------------------------------------------------

	/**
	 * A box's options from a shortcode's attributes, the template tag's
	 * arguments, the builder or the plugin's own boxes — validated, with
	 * defaults. window: 'trending' (the Reader tab's list, for the plugin's
	 * own boxes and the template tag) or one of Trending::WINDOWS;
	 * published: days (0: any time); views: none | before | after (the
	 * headline); $counts: the default for views (the "show view counts"
	 * setting) when nothing says. layout plain: the top story as one line of
	 * text ("Trending: <headline>"), so no images, numbers, counts or authors.
	 * utm_source: added to each link with the story's position
	 * (website_link_trending → ?utm_source=website_link_trending1).
	 * offset: places skipped at the top (1: start at the second story, which
	 * keeps its position, 2); author: "by {name}" under each headline;
	 * date: the day each story was published, on that line too.
	 *
	 * @param array<string,mixed> $atts
	 * @return array{layout:string,count:int,offset:int,heading:string,window:string,published:int,images:bool,numbers:bool,author:bool,date:bool,views:string,short:bool,size:string,color:string,utm:string}
	 */
	public static function boxArgs( array $atts, bool $counts = false, string $window = 'trending', int $published = 0 ): array {
		$flag   = static function ( mixed $value, bool $default ): bool {
			if ( is_bool( $value ) ) {
				return $value;
			}
			$value = strtolower( trim( (string) $value ) );
			return in_array( $value, [ 'yes', 'true', '1', 'on' ], true ) ? true : ( in_array( $value, [ 'no', 'false', '0', 'off' ], true ) ? false : $default );
		};
		$views  = strtolower( trim( (string) ( $atts['views'] ?? '' ) ) );
		$source = Trending::source( (string) ( $atts['window'] ?? $window ), (int) ( $atts['published'] ?? $published ) ) ?? Trending::source( $window, $published );
		$layout = (string) ( $atts['layout'] ?? '' );
		$layout = in_array( $layout, self::LAYOUTS, true ) ? $layout : 'list';
		$plain  = 'plain' === $layout;
		$size   = (string) ( $atts['size'] ?? '' );
		return [
			'layout'    => $layout,
			'count'     => $plain ? 1 : max( 1, min( self::MAX_COUNT, (int) ( $atts['count'] ?? 5 ) ) ),
			'offset'    => max( 0, min( self::MAX_OFFSET, (int) ( $atts['offset'] ?? 0 ) ) ),
			'heading'   => (string) ( $atts['title'] ?? $atts['heading'] ?? ( $plain ? __( 'Trending:', 'precision-analytics' ) : __( 'Trending Now', 'precision-analytics' ) ) ),
			'window'    => null !== $source ? $source['window'] : 'trending',
			'published' => null !== $source ? $source['published'] : 0,
			'images'    => ! $plain && $flag( $atts['images'] ?? null, true ),
			'numbers'   => ! $plain && $flag( $atts['numbers'] ?? null, true ),
			'author'    => ! $plain && $flag( $atts['author'] ?? null, false ),
			'date'      => ! $plain && $flag( $atts['date'] ?? null, false ),
			'views'     => match ( true ) {
				$plain                                                     => 'none',
				in_array( $views, [ 'before', 'after' ], true )            => $views,
				in_array( $views, [ 'yes', 'true', '1', 'on' ], true )      => 'after',
				in_array( $views, [ 'no', 'none', 'false', '0', 'off' ], true ) => 'none',
				default                                                    => $counts ? 'after' : 'none',
			},
			'short'     => ! $plain && $flag( $atts['short'] ?? null, false ),
			'size'      => ! $plain && in_array( $size, self::SIZES, true ) ? $size : '',
			'color'     => ! $plain && 'link' === ( $atts['color'] ?? '' ) ? 'link' : 'text',
			'utm'       => substr( (string) preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) ( $atts['utm_source'] ?? '' ) ), 0, 60 ),
		];
	}

	/**
	 * A Trending Now box, or '' when there is nothing to list.
	 *
	 * @param array<string,mixed> $args boxArgs() options (or a shortcode's attributes), plus:
	 *   current: the post on screen (never listed); counts: views' default;
	 *   widget: the caller prints the title; hide_small: hidden below 1025 px;
	 *   target + where: move it before | prepend | append | after that element;
	 *   preview: the settings page's builder (not noted as a source /now serves).
	 */
	public static function box( array $args ): string {
		if ( self::unseen() ) {
			return '';
		}
		$o       = self::boxArgs( $args, ! empty( $args['counts'] ), (string) ( $args['default_window'] ?? 'trending' ), (int) ( $args['default_published'] ?? 0 ) );
		$current = (int) ( $args['current'] ?? 0 );
		$key     = $o['window'] . '.' . $o['published'];
		$views   = self::views( $key );
		$earlier = self::$shown[ $key ] ?? [];
		$picks   = self::pick( array_keys( $views ), $current, $earlier, $o['count'], $o['offset'] );
		if ( ! $picks ) {
			return '';
		}

		self::prime( array_values( $picks ), $o['images'], $o['author'] );
		$items = '';
		foreach ( $picks as $rank => $id ) {
			$item = self::item( $id, 'none' === $o['views'] ? null : ( $views[ $id ] ?? 0 ), $o['author'], $o['date'] );
			if ( null !== $item ) {
				$items                 .= self::itemHtml( $item, $rank, $o );
				self::$shown[ $key ][] = $id;
			}
		}
		if ( '' === $items ) {
			return '';
		}
		self::$dynamic = true;
		if ( empty( $args['preview'] ) && self::readersPage() ) {
			// How far down the list the page script must see to refill this box as the server did.
			Trending::noteSource( $key, null, 'none' !== $o['views'], $o['offset'] + $o['count'] + count( $earlier ) + ( $current > 0 ? 1 : 0 ) );
		}

		$id      = 'pa-trending-' . ( ++self::$seq );
		$nth     = self::$order[ $key ] = ( self::$order[ $key ] ?? 0 ) + 1; // This list's first box on the page, its second…
		$heading = $o['heading'];
		$widget  = ! empty( $args['widget'] );
		$classes = 'pa-trending pa-trending--' . $o['layout']
			. ( $o['images'] ? '' : ' pa-trending--noimg' )
			. ( $o['numbers'] ? '' : ' pa-trending--nonum' )
			. ( '' === $o['size'] ? '' : ' pa-trending--' . $o['size'] )
			. ( 'link' === $o['color'] ? ' pa-trending--link' : '' )
			. ( empty( $args['hide_small'] ) ? '' : ' pa-hide-small' );
		$label   = $widget || '' === $heading ? ' aria-label="' . esc_attr( '' !== $heading ? $heading : __( 'Trending Now', 'precision-analytics' ) ) . '"' : ' aria-labelledby="' . esc_attr( $id ) . '"';
		$data    = ' data-pa-box data-pa-layout="' . esc_attr( $o['layout'] ) . '" data-pa-count="' . esc_attr( (string) $o['count'] ) . '" data-pa-current="' . esc_attr( (string) $current ) . '"'
			. ( 'trending.0' === $key ? '' : ' data-pa-src="' . esc_attr( $key ) . '"' )
			. ( 'none' === $o['views'] ? '' : ' data-pa-views="' . esc_attr( $o['views'] ) . '"' )
			. ( $o['short'] ? ' data-pa-short' : '' )
			. ( '' === $o['utm'] ? '' : ' data-pa-utm="' . esc_attr( $o['utm'] ) . '"' )
			. ( $o['offset'] > 0 ? ' data-pa-offset="' . esc_attr( (string) $o['offset'] ) . '"' : '' )
			. ( $o['author'] ? ' data-pa-author' : '' )
			. ( $o['date'] ? ' data-pa-date' : '' )
			// A later box of the list (it took the stories after the earlier ones), wherever it ends up on the page.
			. ( $nth > 1 ? ' data-pa-seq="' . esc_attr( (string) ( $nth - 1 ) ) . '"' : '' );
		$blank   = [ 'id' => 0, 'title' => '', 'url' => '#', 'image' => null, 'thumb' => null, 'views' => '', 'views_short' => '', 'author' => '', 'date' => '', 'date_iso' => '' ];

		if ( 'plain' === $o['layout'] ) {
			// One line in the theme's own styles — "Trending: <a class="mostpopular-ID"><span class="mostpopular-title">…" —
			// refreshed in place like the boxes (the span holds the story the script swaps).
			return '<strong class="pa-trending-plain"' . $data . self::placement( (string) ( $args['target'] ?? '' ), (string) ( $args['where'] ?? '' ) ) . '>'
				. ( '' === $heading ? '' : esc_html( $heading ) . ' ' )
				. '<span data-pa-list>' . $items . '</span>'
				. '<template data-pa-tpl>' . self::itemHtml( $blank, 1, $o ) . '</template>'
				. '</strong>';
		}

		return '<section class="' . esc_attr( $classes ) . '"' . $data . $label . self::placement( (string) ( $args['target'] ?? '' ), (string) ( $args['where'] ?? '' ) ) . '>'
			. ( $widget || '' === $heading ? '' : '<h2 class="pa-trending__title" id="' . esc_attr( $id ) . '">' . esc_html( $heading ) . '</h2>' )
			. '<ol class="pa-trending__list" data-pa-list>' . $items . '</ol>'
			. '<template data-pa-tpl>' . self::itemHtml( $blank, 1, $o ) . '</template>'
			. '</section>';
	}

	/**
	 * Whether what's being rendered now never reaches readers: the_content
	 * run to make an excerpt (an SEO plugin's description, social tags and
	 * schema each do) or anything in <head>. A box there prints nothing and
	 * takes no stories — otherwise the box readers do see skips ahead, one
	 * story for every excerpt made before it.
	 */
	public static function unseen(): bool {
		return doing_filter( 'get_the_excerpt' ) || doing_filter( 'the_excerpt' ) || doing_filter( 'wp_head' );
	}

	/**
	 * Whether readers see this page — not a draft or private post someone
	 * is previewing — so the boxes on it count as shown (Trending::noteSource()).
	 */
	private static function readersPage(): bool {
		if ( is_preview() ) {
			return false;
		}
		if ( function_exists( 'wp_is_serving_rest_request' ) ? wp_is_serving_rest_request() : ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			// No main query (the block editor loading a draft, say): the post being rendered decides.
			$post = get_post();
			return $post instanceof \WP_Post && 'publish' === $post->post_status;
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			return $post instanceof \WP_Post && 'publish' === $post->post_status;
		}
		return true;
	}

	/**
	 * A source's stories (post ID => views, most read first): the Reader
	 * tab's trending list, or the most read over a window — only those a box
	 * can show, so the server's places and the page script's agree. Once a
	 * request. $wait: see Trending::windowList() (false for /now).
	 *
	 * @return array<int,int>
	 */
	public static function views( string $key, bool $wait = true ): array {
		if ( isset( self::$lists[ $key ] ) ) {
			return self::$lists[ $key ];
		}
		$source = Trending::parseKey( $key );
		if ( null === $source ) {
			return [];
		}
		if ( 'trending' === $source['window'] ) {
			$views = Trending::rankedViews();
			$views = $source['published'] > 0 ? Trending::publishedWithin( $views, $source['published'] ) : $views;
		} else {
			$views = ( new Trending( new Options() ) )->windowList( $source['seconds'], $source['published'], null, $wait );
		}
		return self::$lists[ $key ] = self::showable( $views );
	}

	/**
	 * The stories item() would show — still published (a kept list can be
	 * minutes old), with a headline — in their order, the posts loaded with
	 * their terms and meta in one go for the rows built from them.
	 *
	 * @param array<int,int> $views
	 * @return array<int,int>
	 */
	private static function showable( array $views ): array {
		if ( ! $views ) {
			return [];
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( 'intval', array_keys( $views ) ), true, true );
		}
		return array_filter(
			$views,
			static function ( $id ): bool {
				$post = get_post( (int) $id );
				return $post instanceof \WP_Post && 'publish' === $post->post_status && '' !== self::title( $post );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Load what these stories' rows need in a few queries rather than
	 * several a story: their images' attachments and, for bylines, their
	 * authors (the posts themselves are loaded by showable()).
	 *
	 * @param int[] $ids
	 */
	public static function prime( array $ids, bool $images, bool $authors ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return;
		}
		if ( $images && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( array_filter( array_map( static fn( $id ) => (int) get_post_thumbnail_id( $id ), $ids ) ) ), false, true );
		}
		if ( $authors && function_exists( 'cache_users' ) ) {
			cache_users( array_values( array_unique( array_filter( array_map( static fn( $id ) => (int) ( get_post( $id )?->post_author ?? 0 ), $ids ) ) ) ) );
		}
	}

	/**
	 * Which stories a box shows: the ranked list without the current post,
	 * from place $offset + 1, skipping ones an earlier box on the page
	 * showed. Keys are each story's rank in that list (so a sidebar after an
	 * end-of-article box of four numbers its stories 5, 6, 7…, and offset 1
	 * starts at 2). The page script picks the same way.
	 *
	 * @param int[] $ranked
	 * @param int[] $shown
	 * @return array<int,int> rank => post ID
	 */
	public static function pick( array $ranked, int $current, array $shown, int $count, int $offset = 0 ): array {
		$out  = [];
		$rank = 0;
		foreach ( $ranked as $id ) {
			if ( $id === $current ) {
				continue;
			}
			++$rank;
			if ( $rank <= $offset || in_array( $id, $shown, true ) ) {
				continue;
			}
			$out[ $rank ] = $id;
			if ( count( $out ) >= $count ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * One story's data for a box (server and JSON alike), or null if it
	 * can't be shown. $author: "by {the byline readers see}" ('' if none).
	 *
	 * @return array{id:int,title:string,url:string,image:?array,thumb:?array,views:?string,views_short:?string,author:?string}|null
	 */
	public static function item( int $id, ?int $views = null, bool $author = false, bool $date = false ): ?array {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return null;
		}
		$title = self::title( $post );
		$url   = (string) get_permalink( $post );
		if ( '' === $title || '' === $url ) {
			return null;
		}
		/**
		 * Image sizes for Trending Now: 'image' for cards and the strip, 'thumb' for rows.
		 *
		 * @param array{image:string,thumb:string} $sizes
		 */
		$sizes = (array) apply_filters( 'precision_analytics/trending_image_sizes', [ 'image' => 'medium_large', 'thumb' => 'thumbnail' ] );
		[ $day, $iso ] = $date ? self::published( $post ) : [ null, null ];
		return [
			'id'    => (int) $post->ID,
			'title' => $title,
			'url'   => $url,
			'image' => self::image( (int) $post->ID, (string) ( $sizes['image'] ?? 'medium_large' ) ),
			'thumb' => self::image( (int) $post->ID, (string) ( $sizes['thumb'] ?? 'thumbnail' ) ),
			'views'       => null === $views ? null : sprintf(
				/* translators: %s: a number of views. */
				_n( '%s view', '%s views', $views, 'precision-analytics' ),
				number_format_i18n( $views )
			),
			'views_short' => null === $views ? null : sprintf(
				/* translators: %s: a number of views, perhaps shortened (159.3K). */
				_n( '%s view', '%s views', $views, 'precision-analytics' ),
				self::short( $views )
			),
			'author'      => $author ? self::byline( $post ) : null,
			'date'        => $day,
			'date_iso'    => $iso,
		];
	}

	/**
	 * The day a story was published, as readers see it (the site's date
	 * format, Settings → General; filter: precision_analytics/trending_date_format),
	 * and as an ISO 8601 time for <time datetime> — or two '' without a date.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function published( \WP_Post $post ): array {
		$ts = get_post_timestamp( $post );
		if ( false === $ts ) {
			return [ '', '' ];
		}
		/**
		 * The format of the dates Trending Now boxes show (date="yes"), as PHP's date() takes it.
		 *
		 * @param string   $format Default: the site's date format (Settings → General).
		 * @param \WP_Post $post   The story.
		 */
		$format = (string) apply_filters( 'precision_analytics/trending_date_format', (string) get_option( 'date_format', 'F j, Y' ), $post );
		return [ self::plain( (string) wp_date( '' !== $format ? $format : 'F j, Y', $ts ) ), gmdate( 'c', $ts ) ];
	}

	/** "by Jane Doe" — the byline readers see (filter: precision_analytics/post_author_name) — or '' without one. */
	private static function byline( \WP_Post $post ): string {
		// Wire and guest copy posted from a staff account carries its writer's name in a guest-byline field.
		$guest = Trending::guestByline( (int) $post->ID );
		/** This filter is documented in Explorer::authorName(). */
		$name = '' !== $guest ? (string) apply_filters( 'precision_analytics/post_author_name', $guest, $post ) : Explorer::authorName( $post );
		// WordPress keeps display names entity-encoded ("Tom &amp; Jerry"): plain text here, escaped once where it is printed.
		$name = self::plain( $name );
		/* translators: %s: an author's name. */
		return '' === $name ? '' : sprintf( __( 'by %s', 'precision-analytics' ), $name );
	}

	/** A story's headline as plain text (entities decoded, tags stripped), as boxes print it. */
	private static function title( \WP_Post $post ): string {
		return self::plain( get_the_title( $post ) );
	}

	private static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
	}

	/** A number as 980, 12.4K or 1.2M (one decimal, dropped when it is .0). */
	public static function short( int $n ): string {
		if ( $n < 1000 ) {
			return number_format_i18n( $n );
		}
		[ $value, $unit ] = $n < 999950 ? [ $n / 1000, 'K' ] : [ $n / 1000000, 'M' ];
		$value            = round( $value, 1 );
		return number_format_i18n( $value, floor( $value ) === $value ? 0 : 1 ) . $unit;
	}

	/**
	 * One story's row. Rank numbers lead a row (list, or no images), or sit
	 * on the image as a chip (cards, strip); a view count goes before the
	 * headline (inside it) or after it, on its own line; the author, on a
	 * line of its own after that; then the date, on its own line too (one
	 * shared line wraps badly in a sidebar).
	 *
	 * @param array{id:int,title:string,url:string,image:?array,thumb:?array,views:?string,views_short?:?string,author?:?string,date?:?string,date_iso?:?string} $item
	 * @param array{layout:string,images:bool,numbers:bool,author:bool,date:bool,views:string,short:bool}                                                         $o
	 */
	private static function itemHtml( array $item, int $rank, array $o ): string {
		$url = self::tracked( (string) $item['url'], $o['utm'], $rank );
		if ( 'plain' === $o['layout'] ) {
			return '<a class="mostpopular-' . esc_attr( (string) $item['id'] ) . '" href="' . esc_url( $url ) . '"><span class="mostpopular-title">' . esc_html( $item['title'] ) . '</span></a>';
		}
		$list   = 'list' === $o['layout'];
		$media  = '';
		if ( $o['images'] ) {
			$img   = $list ? $item['thumb'] : $item['image'];
			$sizes = $list ? '96px' : '(max-width: 600px) 90vw, 300px';
			$media = '<span class="pa-trending__media">'
				. ( $img ? self::img( $img, $sizes ) : '<img data-pa-f="img" alt="" sizes="' . esc_attr( $sizes ) . '" loading="lazy" decoding="async" hidden>' )
				. ( ! $list && $o['numbers'] ? '<span class="pa-trending__chip" data-pa-f="rank" aria-hidden="true">' . esc_html( (string) $rank ) . '</span>' : '' )
				. '</span>';
		}
		$lead   = $o['numbers'] && ( $list || ! $o['images'] ) ? '<span class="pa-trending__rank" data-pa-f="rank" aria-hidden="true">' . esc_html( (string) $rank ) . '</span>' : '';
		$count  = 'none' === $o['views'] ? null : (string) ( $o['short'] ? ( $item['views_short'] ?? '' ) : ( $item['views'] ?? '' ) );
		$before = null !== $count && 'before' === $o['views'] ? '<span class="pa-trending__views pa-trending__views--before" data-pa-f="views">' . esc_html( $count ) . '</span> ' : '';
		$after  = null !== $count && 'after' === $o['views'] ? '<span class="pa-trending__views" data-pa-f="views">' . esc_html( $count ) . '</span>' : '';
		$byline = $o['author'] ? '<span class="pa-trending__author" data-pa-f="author">' . esc_html( (string) ( $item['author'] ?? '' ) ) . '</span>' : '';
		$iso    = (string) ( $item['date_iso'] ?? '' );
		$date   = $o['date'] ? '<time class="pa-trending__date" data-pa-f="date"' . ( '' !== $iso ? ' datetime="' . esc_attr( $iso ) . '"' : '' ) . '>' . esc_html( (string) ( $item['date'] ?? '' ) ) . '</time>' : '';
		return '<li class="pa-trending__item" data-pa-id="' . esc_attr( (string) $item['id'] ) . '">'
			. $lead
			. '<a class="pa-trending__link" href="' . esc_url( $url ) . '" data-pa-f="link">'
			. $media
			. '<span class="pa-trending__text"><span class="pa-trending__headline">' . $before . '<span data-pa-f="title">' . esc_html( $item['title'] ) . '</span></span>'
			. $after
			. $byline
			. $date
			. '</span></a></li>';
	}

	/** A story's link with ?utm_source=<source><position> when the box has one (not the template's "#"). */
	public static function tracked( string $url, string $utm, int $rank ): string {
		return '' === $utm || '#' === $url ? $url : $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . 'utm_source=' . rawurlencode( $utm . $rank );
	}

	// --- Author's most read -------------------------------------------------------

	/**
	 * "More from {name}": the author's most read stories this week (or
	 * their latest, when too few were read), without the current one.
	 * '' for a guest byline or when fewer than two stories qualify.
	 */
	public static function authorList( int $post_id, int $count = 3, string $target = '', string $where = '' ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || Trending::hasGuestByline( $post_id ) ) {
			return '';
		}
		$author = (int) $post->post_author;
		$own    = static fn( array $list ): array => array_values( array_filter( $list, static fn( $id ) => $id !== $post_id && ! Trending::hasGuestByline( (int) $id ) ) );
		$ids    = $own( Trending::authorTop( $author ) );
		$sub    = __( 'Most read this week', 'precision-analytics' );
		if ( count( $ids ) < $count ) {
			// Their latest, skipping stories under someone else's byline (wire copy they posted).
			$ids = $own(
				array_map(
					'intval',
					get_posts(
						[
							'author'           => $author,
							'post_type'        => $post->post_type,
							'post_status'      => 'publish',
							'numberposts'      => $count * 3,
							'exclude'          => [ $post_id ],
							'fields'           => 'ids',
							'suppress_filters' => false,
							'no_found_rows'    => true,
						]
					)
				)
			);
			$sub = __( 'Latest stories', 'precision-analytics' );
		}
		$rows = '';
		$n    = 0;
		foreach ( array_slice( $ids, 0, $count ) as $id ) {
			$item = self::item( $id );
			if ( null === $item ) {
				continue;
			}
			++$n;
			$rows .= '<li class="pa-author-reads__item"><a class="pa-author-reads__link" href="' . esc_url( $item['url'] ) . '">'
				. '<span class="pa-author-reads__media">' . ( $item['thumb'] ? self::img( $item['thumb'], '120px' ) : '' ) . '</span>'
				. '<span class="pa-author-reads__text"><span class="pa-author-reads__headline">' . esc_html( $item['title'] ) . '</span>'
				. '<span class="pa-author-reads__date">' . esc_html( get_the_date( '', $id ) ) . '</span></span></a></li>';
		}
		if ( $n < 2 ) {
			return '';
		}
		$name = Explorer::authorName( $post ); // The byline readers see (filter: precision_analytics/post_author_name).
		$hid  = 'pa-author-reads-' . ( ++self::$seq );
		return '<section class="pa-author-reads" aria-labelledby="' . esc_attr( $hid ) . '"' . self::placement( $target, $where ) . '>'
			/* translators: %s: the author's name. */
			. '<h2 class="pa-author-reads__title" id="' . esc_attr( $hid ) . '">' . esc_html( sprintf( __( 'More from %s', 'precision-analytics' ), $name ) ) . '</h2>'
			. '<div class="pa-author-reads__sub">' . esc_html( $sub ) . '</div>' // Not a <p>: dark-mode themes recolour every paragraph.
			. '<ul class="pa-author-reads__list">' . $rows . '</ul></section>';
	}

	// --- Pieces -------------------------------------------------------------------

	/** The attributes that have the page script move a box to another element ('' when it stays put). */
	private static function placement( string $target, string $where ): string {
		if ( '' === trim( $target ) || ! in_array( $where, [ 'before', 'prepend', 'append', 'after' ], true ) ) {
			return '';
		}
		self::$dynamic = true;
		return ' data-pa-target="' . esc_attr( $target ) . '" data-pa-where="' . esc_attr( $where ) . '"';
	}

	/** @return array{src:string,srcset:string,w:int,h:int}|null */
	private static function image( int $post_id, string $size ): ?array {
		$thumb = (int) get_post_thumbnail_id( $post_id );
		$src   = $thumb > 0 ? wp_get_attachment_image_src( $thumb, $size ) : false;
		if ( ! is_array( $src ) || empty( $src[0] ) ) {
			return null;
		}
		$set = wp_get_attachment_image_srcset( $thumb, $size );
		return [ 'src' => (string) $src[0], 'srcset' => is_string( $set ) ? $set : '', 'w' => (int) $src[1], 'h' => (int) $src[2] ];
	}

	/** @param array{src:string,srcset:string,w:int,h:int} $img */
	private static function img( array $img, string $sizes ): string {
		return '<img data-pa-f="img" src="' . esc_url( $img['src'] ) . '"'
			. ( '' !== $img['srcset'] ? ' srcset="' . esc_attr( $img['srcset'] ) . '" sizes="' . esc_attr( $sizes ) . '"' : '' )
			. ' width="' . esc_attr( (string) $img['w'] ) . '" height="' . esc_attr( (string) $img['h'] ) . '" alt="" loading="lazy" decoding="async">';
	}

	private static function trendIcon(): string {
		return '<svg class="pa-badge__icon" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><polyline points="3 17 9 11 13 15 21 7"></polyline><polyline points="14 7 21 7 21 14"></polyline></svg>';
	}

	/**
	 * The page script (pure; its behaviour is tested in a browser). At once,
	 * it moves any box with a data-pa-target to that element (first match;
	 * before, at the start, at the end or after it) — the script prints at
	 * the end of the page, so the element is already there and the move
	 * happens before readers get that far. Then, once the
	 * page's own HTML is in and the browser is briefly idle — not after
	 * every ad has loaded, which on an ad-heavy page can take many seconds —
	 * fetch the site-wide JSON once (a new URL each minute, so the page
	 * cache serves each minute's copy) and
	 * - show or hide each kicker's badge by whether its story trends now;
	 * - fill each "N reading now" slot whose post has a label, if the copy
	 *   is at most MAX_AGE old;
	 * - refresh each Trending Now box in place, in the order the server printed
	 *   them (data-pa-seq; a box moved or inserted higher keeps its turn), skipping the
	 *   current post, the places before its offset and stories an earlier
	 *   box of the same list showed (with authors and dates, when a box shows them) —
	 *   only when the JSON has that list (the trending one only while fresh)
	 *   with enough stories to fill every box of it (else they all keep the
	 *   stories the server picked, which never repeat).
	 * No polling, no live region (WCAG 2.2.2 / 4.1.3). Without $refresh
	 * ("Keep cached pages current" off) it only moves boxes into place and
	 * never asks for the JSON.
	 */
	public static function script( string $endpoint, bool $refresh = true ): string {
		return '(function(){var e=' . wp_json_encode( $endpoint ) . ',d=document;'
			. ( $refresh
				? 'function go(){var boxes=d.querySelectorAll("[data-pa-box]"),slots=d.querySelectorAll("[data-pa-reading]"),kicks=d.querySelectorAll("[data-pa-kicker]");if(!boxes.length&&!slots.length&&!kicks.length)return;'
				// The lists the page's boxes show (beyond the Reader tab's trending list), and whether any shows views: one request asks for all of them.
				. 'var want={},cnt=0,au=0,dt=0;for(var q=0;q<boxes.length;q++){var sq=boxes[q].getAttribute("data-pa-src");if(sq){want[sq]=1;}if(boxes[q].hasAttribute("data-pa-views")){cnt=1;}if(boxes[q].hasAttribute("data-pa-author")){au=1;}if(boxes[q].hasAttribute("data-pa-date")){dt=1;}}var ks=Object.keys(want).sort();'
				. 'var u=e+(e.indexOf("?")<0?"?":"&")+"v="+Math.floor(Date.now()/60000)+(ks.length?"&w="+encodeURIComponent(ks.join(",")):"")+(cnt?"&c=1":"")+(au?"&a=1":"")+(dt?"&d=1":"");'
				. 'fetch(u,{credentials:"omit"}).then(function(r){return r.ok?r.json():null;}).then(function(j){if(!j)return;var now=j.now||Date.now()/1000;'
				. 'if(now-(j.at||0)<=' . Trending::STALE . '){var tr=j.trending||[];for(var k=0;k<kicks.length;k++){var on=tr.indexOf(+kicks[k].getAttribute("data-pa-kicker"))>=0;kicks[k].classList[on?"remove":"add"]("pa-kicker--off");}}'
				. 'if(j.reading&&now-(j.reading_at||0)<=' . Reading::MAX_AGE . '){for(var i=0;i<slots.length;i++){var s=slots[i],l=j.reading[s.getAttribute("data-pa-reading")];if(l){s.querySelector("[data-pa-reading-text]").textContent=l;s.hidden=false;}}}'
				// The trending list only while its snapshot is fresh; the others are worked out on request.
				. 'var fresh=now-(j.at||0)<=' . Trending::STALE . ',groups={},order=[];'
				. 'for(var b=0;b<boxes.length;b++){var sb=boxes[b].getAttribute("data-pa-src")||"",its=sb?(j.lists&&j.lists[sb]):(fresh?j.items:null);if(!its)continue;if(!groups[sb]){groups[sb]={its:its,boxes:[]};order.push(sb);}groups[sb].boxes.push(boxes[b]);}'
				// A list's boxes refresh together or not at all: one that can't fill keeps its stories, which the others' new picks could repeat.
				// In the order the server picked them (data-pa-seq), not the page's: a box can sit higher than one printed before it.
				. 'order.forEach(function(sb){var g=groups[sb],used={},plans=[];g.boxes.sort(function(x,y){return(+x.getAttribute("data-pa-seq")||0)-(+y.getAttribute("data-pa-seq")||0);});for(var i=0;i<g.boxes.length;i++){var p=plan(g.boxes[i],g.its,used);if(!p)return;plans.push(p);}plans.forEach(draw);});}).catch(function(){});}'
				. 'function plan(box,items,used){var cur=+box.getAttribute("data-pa-current")||0,off=+box.getAttribute("data-pa-offset")||0,n=+box.getAttribute("data-pa-count")||5,list=box.querySelector("[data-pa-list]"),tpl=box.querySelector("template[data-pa-tpl]");if(!list||!tpl||!tpl.content)return null;'
				. 'var picks=[],rank=0;for(var i=0;i<items.length&&picks.length<n;i++){var it=items[i];if(it.id===cur)continue;rank++;if(rank<=off||used[it.id])continue;picks.push([rank,it]);}'
				. 'if(picks.length<Math.min(n,list.children.length))return null;picks.forEach(function(p){used[p[1].id]=1;});return{box:box,list:list,tpl:tpl,picks:picks};}'
				. 'function tag(u,s,n){return s&&u?u+(u.indexOf("?")<0?"?":"&")+"utm_source="+encodeURIComponent(s+n):u;}'
				. 'function draw(q){var box=q.box,list=q.list,lay=box.getAttribute("data-pa-layout"),utm=box.getAttribute("data-pa-utm")||"",img=lay==="list"?"thumb":"image",frag=d.createDocumentFragment();'
				. 'q.picks.forEach(function(p){var it=p[1],li=q.tpl.content.firstElementChild.cloneNode(true),href=tag(it.url,utm,p[0]);'
				// The plain layout's story is the link itself: class mostpopular-ID, its headline in .mostpopular-title.
				. 'if(lay==="plain"){li.className="mostpopular-"+it.id;li.setAttribute("href",href);var h=li.querySelector(".mostpopular-title");if(h)h.textContent=it.title;frag.appendChild(li);return;}'
				. 'li.setAttribute("data-pa-id",it.id);'
				. 'var a=li.querySelector("[data-pa-f=link]"),t=li.querySelector("[data-pa-f=title]"),r=li.querySelector("[data-pa-f=rank]"),v=li.querySelector("[data-pa-f=views]"),w=li.querySelector("[data-pa-f=author]"),y=li.querySelector("[data-pa-f=date]"),m=li.querySelector("[data-pa-f=img]"),src=it[img];'
				. 'if(a)a.setAttribute("href",href);if(t)t.textContent=it.title;if(r)r.textContent=p[0];if(v)v.textContent=(box.hasAttribute("data-pa-short")?it.views_short:it.views)||"";if(w)w.textContent=it.author||"";if(y){y.textContent=it.date||"";if(it.date_iso){y.setAttribute("datetime",it.date_iso);}}'
				. 'if(m){if(src){m.setAttribute("src",src.src);if(src.srcset){m.setAttribute("srcset",src.srcset);}else{m.removeAttribute("srcset");}m.setAttribute("width",src.w);m.setAttribute("height",src.h);m.hidden=false;}else{m.removeAttribute("src");m.removeAttribute("srcset");m.hidden=true;}}'
				. 'frag.appendChild(li);});list.replaceChildren?list.replaceChildren(frag):(list.innerHTML="",list.appendChild(frag));}'
				: '' )
			. 'function place(){var ps=d.querySelectorAll("[data-pa-target]");for(var i=0;i<ps.length;i++){var el=ps[i],w=el.getAttribute("data-pa-where"),t=null;try{t=d.querySelector(el.getAttribute("data-pa-target"));}catch(z){}if(!t||t===el||el.contains(t))continue;'
			. 'try{if(w==="before"){t.parentNode.insertBefore(el,t);}else if(w==="after"){t.parentNode.insertBefore(el,t.nextSibling);}else if(w==="prepend"){t.insertBefore(el,t.firstChild);}else if(w==="append"){t.appendChild(el);}}catch(z){}}}'
			. 'place();'
			. ( $refresh
				? 'function start(){if(window.requestIdleCallback){window.requestIdleCallback(go,{timeout:1500});}else{setTimeout(go,200);}}'
					. 'if(d.readyState==="loading"){d.addEventListener("DOMContentLoaded",start,{once:true});}else{start();}'
				: '' )
			. '})();';
	}
}
