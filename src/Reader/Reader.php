<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reader features (constructed only when reader.enabled is on):
 * 1. the TRENDING badge — above a trending story's headline, on search
 *    results, and on cards via pa_trending_badge();
 * 2. Trending Now — after the article text, on the 404 page, as a widget,
 *    and anywhere via [pa_trending] / pa_trending_box();
 * 3. "N reading now" beside the badge (Google's live report);
 * 4. the author's most read this week, after the article;
 * 5. trending matches first on search page 1;
 * 6. pa_popular_post_ids() for the newsletter (template-tags.php).
 * Each is its own setting, so any can be switched off on its own.
 *
 * Placement uses GeneratePress's hooks where they exist
 * (generate_before_entry_title, generate_after_main_content) and core's
 * the_content; other themes use the template tags and shortcodes.
 */
final class Reader implements ModuleInterface {

	private Trending $trending;
	private Reading $reading;

	/** Whether the end-of-article boxes were added (the_content can run more than once for the main post). */
	private bool $appended = false;

	public function __construct( private Options $options ) {
		$reports        = new Reports( $options );
		$this->trending = new Trending( $options );
		$this->reading  = new Reading( $options, $reports, new Explorer( $options, $reports ) );
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'generate_before_entry_title', [ $this, 'beforeTitle' ] );
		add_filter( 'the_content', [ $this, 'afterContent' ], 20 );
		add_action( 'generate_after_main_content', [ $this, 'after404' ] );
		add_action( 'widgets_init', [ self::class, 'registerWidget' ] );
		add_shortcode( 'pa_trending', [ $this, 'shortcodeTrending' ] );
		add_shortcode( 'pa_author_most_read', [ $this, 'shortcodeAuthor' ] );
		if ( $this->options->bool( 'reader.search_boost' ) ) {
			add_filter( 'the_posts', [ SearchBoost::class, 'apply' ], SearchBoost::PRIORITY, 2 );
		}
		( new NowEndpoint( $this->options, $this->trending, $this->reading ) )->register();
		add_action( 'wp_footer', [ $this, 'printScript' ], 99 );
	}

	public static function registerWidget(): void {
		if ( class_exists( \WP_Widget::class ) ) {
			register_widget( Widget::class );
		}
	}

	public function assets(): void {
		wp_enqueue_style( 'precision-analytics-reader', PRECISION_ANALYTICS_URL . 'assets/front/reader.css', [], PRECISION_ANALYTICS_VERSION );
	}

	/** The main post of a single view, rendered in the loop. */
	private function isArticle(): bool {
		$types = Counter::postTypes();
		return $types && is_singular( $types ) && in_the_loop() && is_main_query() && (int) get_the_ID() === (int) get_queried_object_id();
	}

	/**
	 * GeneratePress: the kicker above a recent article's headline (its badge
	 * shown while the story is trending — the page script keeps that current
	 * on cached pages); the badge on trending search results.
	 */
	public function beforeTitle(): void {
		if ( is_singular() ) {
			$id = (int) get_the_ID();
			if ( $this->options->bool( 'reader.badge_single' ) && $this->isArticle() && $this->isRecent( $id ) ) {
				// Without the refresh on cached pages, no row kept for a badge that could only show later, and no "reading now".
				$live     = $this->options->bool( 'reader.live_refresh' );
				$trending = Trending::isTrending( $id );
				if ( $live || $trending ) {
					echo Render::kicker( $id, $live && $this->reading->enabled(), $trending ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Render.
				}
			}
			return;
		}
		if ( is_search() && $this->options->bool( 'reader.badge_cards' ) && in_the_loop() && is_main_query() && Trending::isTrending( (int) get_the_ID() ) ) {
			echo '<div class="pa-kicker">' . Render::badge() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Render.
		}
	}

	/** Published recently enough to trend (the "Published within" setting). */
	private function isRecent( int $id ): bool {
		$published = get_post_time( 'U', true, $id );
		return is_numeric( $published ) && (int) $published >= time() - max( 1, min( 90, $this->options->int( 'reader.max_age_days', 7 ) ) ) * 86400;
	}

	/**
	 * After the article text: Trending Now (cards), then the author's most
	 * read — once per page, and not when the_content runs to make an excerpt.
	 */
	public function afterContent( mixed $content ): mixed {
		if ( ! is_string( $content ) || $this->appended || Render::unseen() || ! $this->isArticle() ) {
			return $content;
		}
		$this->appended = true;
		$id             = (int) get_the_ID();
		if ( $this->options->bool( 'reader.box_after_content' ) ) {
			$box = Render::box(
				[
					'layout'  => 'cards',
					'count'   => 4,
					'current' => $id,
					'counts'  => $this->options->bool( 'reader.box_counts' ),
					'target'  => $this->options->str( 'reader.box_target' ),
					'where'   => $this->options->str( 'reader.box_where' ),
				]
			);
			if ( '' !== $box ) {
				Render::markEndBox();
				$content .= $box;
			}
		}
		if ( $this->options->bool( 'reader.author_enabled' ) ) {
			$content .= Render::authorList( $id, 3, $this->options->str( 'reader.author_target' ), $this->options->str( 'reader.author_where' ) );
		}
		return $content;
	}

	/** GeneratePress: Trending Now on the 404 page. */
	public function after404(): void {
		if ( is_404() && $this->options->bool( 'reader.box_404' ) ) {
			echo Render::box( [ 'layout' => 'list', 'count' => 6, 'counts' => $this->options->bool( 'reader.box_counts' ) ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Render.
		}
	}

	/** The widget's box (the widget prints its own title). */
	public static function sidebarBox( Options $options, int $count ): string {
		if ( ! $options->bool( 'reader.enabled' ) ) {
			return '';
		}
		$single = is_singular();
		return Render::box(
			[
				'layout'     => 'list',
				'count'      => $count,
				'current'    => $single ? (int) get_queried_object_id() : 0,
				'widget'     => true,
				'hide_small' => $single && Render::endBoxShown(), // The end-of-article box above already lists them.
				'counts'     => $options->bool( 'reader.box_counts' ),
			]
		);
	}

	/**
	 * [pa_trending] — the most read stories over a window, for a sidebar or
	 * anywhere a shortcode works (Settings → Shortcode builder writes one):
	 * window="3h" (1h–30d, or all) published="7" (days; 0 = any time)
	 * count="5" (up to 25) offset="0" (places skipped at the top)
	 * layout="list|cards|strip|plain" images="yes" numbers="yes" author="no"
	 * date="no" views="no|before|after" short="no" size="small|medium|large"
	 * color="text|link" title="Trending Now" (empty: no heading)
	 * utm_source="" (each link's, ending in its position).
	 *
	 * @param array<string,string>|string $atts
	 */
	public function shortcodeTrending( $atts ): string {
		$atts = shortcode_atts( array_fill_keys( self::SHORTCODE_ATTS, null ), is_array( $atts ) ? $atts : [], 'pa_trending' );
		return Render::box(
			array_filter( $atts, static fn( $value ) => null !== $value ) + [
				'current'           => is_singular() ? (int) get_queried_object_id() : 0,
				'counts'            => $this->options->bool( 'reader.box_counts' ),
				'default_window'    => Render::DEFAULT_WINDOW,
				'default_published' => Render::DEFAULT_PUBLISHED,
			]
		);
	}

	/** The attributes [pa_trending] takes. */
	public const SHORTCODE_ATTS = [ 'window', 'published', 'count', 'offset', 'layout', 'images', 'numbers', 'author', 'date', 'views', 'short', 'size', 'color', 'title', 'utm_source' ];

	/** [pa_author_most_read] — on an article: the author's most read this week. */
	public function shortcodeAuthor(): string {
		return is_singular() ? Render::authorList( (int) get_queried_object_id(), 3 ) : '';
	}

	public function printScript(): void {
		if ( Render::isDynamic() ) {
			wp_print_inline_script_tag( Render::script( NowEndpoint::url(), $this->options->bool( 'reader.live_refresh' ) ), [ 'id' => 'precision-analytics-reader' ] );
		}
	}
}
