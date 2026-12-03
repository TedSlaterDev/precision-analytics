<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Settings;

use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Counter\ViewCount;
use OrchardGrove\PrecisionAnalytics\Reader\Reader;
use OrchardGrove\PrecisionAnalytics\Reader\Render;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Shortcode builder: choose what a [pa_trending] box lists and
 * how it looks, see it with this site's own stories, and copy the
 * shortcode. Nothing here is saved — the shortcode carries every choice,
 * so the same box can go in a sidebar widget, a post or a template.
 */
final class ShortcodeBuilder {

	public const ACTION = 'precision_analytics_shortcode_preview';

	/** Start the all-time view counts from WP Popular Posts' (admin-post). */
	public const IMPORT_ACTION = 'precision_analytics_import_views';

	/** Save the starting extra for new posts' shown counts (admin-post). */
	public const EXTRA_ACTION = 'precision_analytics_views_extra';

	public function __construct( private Options $options ) {}

	/** @return array<string,string> window => label */
	private static function windows(): array {
		return [
			'1h'  => __( 'the last hour', 'precision-analytics' ),
			'3h'  => __( 'the last 3 hours', 'precision-analytics' ),
			'6h'  => __( 'the last 6 hours', 'precision-analytics' ),
			'12h' => __( 'the last 12 hours', 'precision-analytics' ),
			'24h' => __( 'the last 24 hours', 'precision-analytics' ),
			'2d'  => __( 'the last 2 days', 'precision-analytics' ),
			'3d'  => __( 'the last 3 days', 'precision-analytics' ),
			'7d'  => __( 'the last 7 days', 'precision-analytics' ),
			'14d' => __( 'the last 14 days', 'precision-analytics' ),
			'30d' => __( 'the last 30 days', 'precision-analytics' ),
			'all' => __( 'all time', 'precision-analytics' ),
		];
	}

	/** @return array<int,string> days => label */
	private static function published(): array {
		return [
			0  => __( 'any time', 'precision-analytics' ),
			1  => __( 'the last day', 'precision-analytics' ),
			2  => __( 'the last 2 days', 'precision-analytics' ),
			3  => __( 'the last 3 days', 'precision-analytics' ),
			7  => __( 'the last 7 days', 'precision-analytics' ),
			14 => __( 'the last 14 days', 'precision-analytics' ),
			30 => __( 'the last 30 days', 'precision-analytics' ),
		];
	}

	/**
	 * Each option's value when a shortcode leaves it out (the builder writes only the others).
	 *
	 * @return array<string,string>
	 */
	public function defaults(): array {
		return [
			'window'     => Render::DEFAULT_WINDOW,
			'published'  => (string) Render::DEFAULT_PUBLISHED,
			'count'      => '5',
			'offset'     => '0',
			'layout'     => 'list',
			'images'     => 'yes',
			'numbers'    => 'yes',
			'author'     => 'no',
			'date'       => 'no',
			'views'      => $this->options->bool( 'reader.box_counts' ) ? 'after' : 'no',
			'short'      => 'no',
			'size'       => '',
			'color'      => 'text',
			'title'      => __( 'Trending Now', 'precision-analytics' ),
			'utm_source' => '',
		];
	}

	public function render(): void {
		$d      = $this->defaults();
		$select = static function ( string $id, array $choices, string $value ): string {
			$html = '<select id="' . esc_attr( $id ) . '">';
			foreach ( $choices as $key => $label ) {
				$html .= '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $key, $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			return $html . '</select>';
		};
		$row    = static function ( string $label, string $for, string $field, string $help = '' ): void {
			echo '<tr><th scope="row">' . ( '' !== $for ? '<label for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label>' : esc_html( $label ) ) . '</th><td>' . $field // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fields are built escaped above.
				. ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</td></tr>';
		};
		$check  = static fn( string $id, string $label, bool $on ): string => '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '"' . checked( $on, true, false ) . ' /> ' . esc_html( $label ) . '</label>';

		if ( ! $this->options->bool( 'reader.enabled' ) ) {
			echo '<div class="pa-inline-notice pa-callout">' . esc_html__( 'Reader features are off (Reader features tab), so [pa_trending] prints nothing on your site yet. The preview shows what it will look like.', 'precision-analytics' ) . '</div>';
		}
		if ( ! $this->options->bool( 'counter.enabled' ) ) {
			echo '<div class="pa-inline-notice pa-callout">' . esc_html__( 'The site view counter is off (Reporting tab). The box lists the stories it counts, so there is nothing to list until it is on.', 'precision-analytics' ) . '</div>';
		}

		echo '<table class="form-table pa-sc-form" role="presentation"><tbody>';
		$row( __( 'Stories', 'precision-analytics' ), 'pa-sc-window', esc_html__( 'Most read in', 'precision-analytics' ) . ' ' . $select( 'pa-sc-window', self::windows(), $d['window'] ), __( 'Counted by this site\'s view counter, with the authors and categories the Reader features tab leaves out of trending left out here too. All time: by each story\'s all-time views (the count [pa_views] shows, without the starting extra for new posts).', 'precision-analytics' ) );
		$row( __( 'Published in', 'precision-analytics' ), 'pa-sc-published', $select( 'pa-sc-published', self::published(), $d['published'] ), __( 'Only stories published this recently. "Any time" lets an older story that is being read again appear.', 'precision-analytics' ) );
		$row( __( 'How many', 'precision-analytics' ), 'pa-sc-count', '<input type="number" id="pa-sc-count" min="1" max="' . esc_attr( (string) Render::MAX_COUNT ) . '" step="1" value="' . esc_attr( $d['count'] ) . '" class="small-text" />', __( 'From 1 to 25. On a story\'s own page, that story is left out.', 'precision-analytics' ) );
		$row( __( 'Start at', 'precision-analytics' ), 'pa-sc-offset', esc_html__( 'Skip the top', 'precision-analytics' ) . ' <input type="number" id="pa-sc-offset" min="0" max="' . esc_attr( (string) Render::MAX_OFFSET ) . '" step="1" value="' . esc_attr( $d['offset'] ) . '" class="small-text" /> ' . esc_html__( 'stories', 'precision-analytics' ), __( '0 starts at the most read. 1 starts at the second, which keeps its place: numbered 2, its link tracked as 2. Up to 25.', 'precision-analytics' ) );
		$row(
			__( 'Layout', 'precision-analytics' ),
			'pa-sc-layout',
			$select(
				'pa-sc-layout',
				[
					'list'  => __( 'List — one story a row (sidebars)', 'precision-analytics' ),
					'cards' => __( 'Cards — two across (after an article)', 'precision-analytics' ),
					'strip' => __( 'Strip — four across (a homepage band)', 'precision-analytics' ),
					'plain' => __( 'Plain — one line ("Trending: Headline")', 'precision-analytics' ),
				],
				$d['layout']
			)
		);
		$row( __( 'Show', 'precision-analytics' ), '', $check( 'pa-sc-images', __( 'Images', 'precision-analytics' ), true ) . '<br />' . $check( 'pa-sc-numbers', __( 'Position numbers (1, 2, 3…)', 'precision-analytics' ), true ) . '<br />' . $check( 'pa-sc-author', __( 'Authors ("by Jane Doe" under each headline)', 'precision-analytics' ), false ) . '<br />' . $check( 'pa-sc-date', __( 'Dates (the day each story was published, in the site\'s date format)', 'precision-analytics' ), false ) );
		$row(
			__( 'View counts', 'precision-analytics' ),
			'pa-sc-views',
			$select(
				'pa-sc-views',
				[
					'no'     => __( 'None', 'precision-analytics' ),
					'before' => __( 'Before the headline — "159.3K VIEWS: Headline"', 'precision-analytics' ),
					'after'  => __( 'Below the headline', 'precision-analytics' ),
				],
				$d['views']
			) . '<br />' . $check( 'pa-sc-short', __( 'Short numbers (159.3K instead of 159,300)', 'precision-analytics' ), false ),
			__( 'The views in the chosen time, estimated by the site view counter.', 'precision-analytics' )
		);
		$row(
			__( 'Headline size', 'precision-analytics' ),
			'pa-sc-size',
			$select(
				'pa-sc-size',
				[
					''       => __( 'Default for the layout', 'precision-analytics' ),
					'small'  => __( 'Small', 'precision-analytics' ),
					'medium' => __( 'Medium', 'precision-analytics' ),
					'large'  => __( 'Large', 'precision-analytics' ),
				],
				$d['size']
			)
		);
		$row(
			__( 'Headline colour', 'precision-analytics' ),
			'pa-sc-color',
			$select(
				'pa-sc-color',
				[
					'text' => __( 'Text colour', 'precision-analytics' ),
					'link' => __( 'Your theme\'s link colour', 'precision-analytics' ),
				],
				$d['color']
			)
		);
		$row( __( 'Heading', 'precision-analytics' ), 'pa-sc-title', '<input type="text" id="pa-sc-title" class="regular-text" value="' . esc_attr( $d['title'] ) . '" maxlength="80" />', __( 'Leave it empty for no heading — in a widget that has its own title, for example. In the plain layout it comes before the headline, in bold with it.', 'precision-analytics' ) );
		$row( __( 'Link tracking', 'precision-analytics' ), 'pa-sc-utm', '<input type="text" id="pa-sc-utm" class="regular-text code" value="' . esc_attr( $d['utm_source'] ) . '" maxlength="60" placeholder="website_link_trending" pattern="[A-Za-z0-9_.\-]*" />', __( 'Optional: a utm_source for each link, ending in the story\'s position — website_link_trending gives ?utm_source=website_link_trending1 for the top story. Letters, numbers, _ . and - only.', 'precision-analytics' ) );
		echo '</tbody></table>';

		echo '<div class="pa-sc-out">';
		echo '<h2 class="pa-sc-h">' . esc_html__( 'Your shortcode', 'precision-analytics' ) . '</h2>';
		echo '<p class="pa-sc-copyrow"><textarea id="pa-sc-code" class="large-text code" rows="2" readonly aria-label="' . esc_attr__( 'Shortcode', 'precision-analytics' ) . '"></textarea> <button type="button" class="button button-primary" id="pa-sc-copy">' . esc_html__( 'Copy', 'precision-analytics' ) . '</button> <span id="pa-sc-copy-out" role="status"></span></p>';
		echo '<p class="description">' . esc_html__( 'Paste it into a Shortcode block, a widget (Appearance → Widgets: a Shortcode or Text widget), or a post. In a theme template:', 'precision-analytics' ) . ' <code id="pa-sc-php"></code></p>';
		echo '</div>';

		echo '<div class="pa-sc-preview-wrap">';
		echo '<h2 class="pa-sc-h">' . esc_html__( 'Preview', 'precision-analytics' ) . '</h2>';
		echo '<div class="pa-range" id="pa-sc-widths" role="group" aria-label="' . esc_attr__( 'Preview width', 'precision-analytics' ) . '">';
		foreach ( [ '300px' => __( 'Sidebar (300 px)', 'precision-analytics' ), '700px' => __( 'Article (700 px)', 'precision-analytics' ), 'none' => __( 'Full width', 'precision-analytics' ) ] as $width => $label ) {
			echo '<button type="button" data-w="' . esc_attr( $width ) . '" aria-pressed="' . ( '300px' === $width ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
		}
		echo '</div>';
		echo '<div class="pa-sc-stage"><div id="pa-sc-preview" class="pa-sc-preview" style="max-width:300px"><p class="description">' . esc_html__( 'Loading…', 'precision-analytics' ) . '</p></div></div>';
		echo '<p class="description">' . esc_html__( 'With this site\'s stories as they stand now, in the plugin\'s own styles; on your site, your theme\'s fonts (and, with "link colour", its link colour) apply.', 'precision-analytics' ) . '</p>';
		echo '</div>';

		$config = [
			'url'        => admin_url( 'admin-ajax.php' ),
			'action'     => self::ACTION,
			'nonce'      => wp_create_nonce( self::ACTION ),
			'defaults'   => $d,
			'plainTitle' => __( 'Trending:', 'precision-analytics' ),
			'copied'     => __( 'Copied.', 'precision-analytics' ),
			'manual'     => __( 'Selected: press Ctrl+C (⌘C on a Mac) to copy it.', 'precision-analytics' ),
			'failed'     => __( 'Couldn\'t load the preview. Reload the page to try again.', 'precision-analytics' ),
		];
		wp_print_inline_script_tag( 'window.paShortcodeBuilder=' . wp_json_encode( $config ) . ';' . self::script(), [ 'id' => 'precision-analytics-shortcode-builder' ] );
		$this->renderViewCounts();
	}

	/**
	 * [pa_views]: what it shows, its two common forms with the newest
	 * post's count, the template tag, and where the counts start (WP
	 * Popular Posts' all-time counts, imported once).
	 */
	private function renderViewCounts(): void {
		echo '<div class="pa-sc-views">';
		echo '<h2 class="pa-sc-h" id="pa-view-counts">' . esc_html__( 'View counts', 'precision-analytics' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'A post\'s all-time views, from the site view counter, for bylines and cards: [pa_views] shows the current post\'s (in a post loop, each post\'s); id="123" shows another\'s. On cached pages the counts are refreshed within a minute.', 'precision-analytics' ) . '</p>';
		$newest = get_posts( [ 'post_type' => Counter::postTypes(), 'post_status' => 'publish', 'numberposts' => 1, 'has_password' => false, 'fields' => 'ids' ] );
		$id     = (int) ( $newest[0] ?? 0 );
		echo '<table class="widefat striped pa-sc-views-forms"><tbody>';
		foreach (
			[
				[ __( 'In a byline', 'precision-analytics' ), '[pa_views]', [] ],
				[ __( 'On a card', 'precision-analytics' ), '[pa_views short="yes" label="no"]', [ 'short' => true, 'label' => false ] ],
			] as [ $where, $code, $args ]
		) {
			$shown = $id > 0 ? ViewCount::html( $id, $args, $this->options ) : '';
			echo '<tr><th scope="row">' . esc_html( $where ) . '</th><td><code>' . esc_html( $code ) . '</code></td><td>' . ( '' !== $shown ? $shown : '<span class="description">—</span>' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes.
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Options: short="yes" for 2.5k instead of 2,480; icon="no" without the eye; label="no" without the word "views" (screen readers still hear it). In a theme template:', 'precision-analytics' ) . ' <code>' . esc_html( "<?php if ( function_exists( 'pa_views' ) ) { pa_views( get_the_ID(), [ 'short' => true, 'label' => false ] ); } ?>" ) . '</code></p>';

		// Where the counts start.
		$imported = get_option( CounterStore::IMPORTED_OPTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only result of the import below.
		$result = isset( $_GET['pa_views_import'] ) ? sanitize_key( wp_unslash( $_GET['pa_views_import'] ) ) : '';
		if ( 'failed' === $result ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Couldn\'t copy WP Popular Posts\' counts: its table wasn\'t found, or the copy failed. Is the site view counter on?', 'precision-analytics' ) . '</p></div>';
		} elseif ( 'late' === $result ) {
			/* translators: %d: a number of days. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Nothing was copied: WP Popular Posts stopped counting more than %d days ago, and the counter keeps its hours only that long, so copying now would lose views counted since. The counts readers see are unchanged.', 'precision-analytics' ), CounterStore::KEEP_DAYS ) ) . '</p></div>';
		}
		if ( is_array( $imported ) && isset( $imported['at'], $imported['posts'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: a number of posts, 2: date and/or time. */
					_n( 'Counts start from WP Popular Posts\' all-time count for %1$s post, copied %2$s; the counter has added every view since.', 'Counts start from WP Popular Posts\' all-time counts for %1$s posts, copied %2$s; the counter has added every view since.', (int) $imported['posts'], 'precision-analytics' ),
					number_format_i18n( (int) $imported['posts'] ),
					ReportsPage::when( (int) $imported['at'] )
				)
			);
			$from = (int) ( $imported['from'] ?? 0 );
			if ( $from > 0 && (int) $imported['at'] - $from > 3600 ) {
				/* translators: date and/or time. */
				echo ' ' . esc_html( sprintf( __( 'WP Popular Posts had stopped counting %s; the views counted after that were kept.', 'precision-analytics' ), ReportsPage::when( $from ) ) );
			}
			echo '</p>';
		}
		if ( CounterStore::wppExists() ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( self::IMPORT_ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::IMPORT_ACTION ) . '" />';
			echo '<p><button type="submit" class="button">' . esc_html( is_array( $imported ) ? __( 'Copy WP Popular Posts\' counts again', 'precision-analytics' ) : __( 'Start from WP Popular Posts\' counts', 'precision-analytics' ) ) . '</button></p>';
			/* translators: %d: a number of days. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Copies each post\'s WP Popular Posts all-time count as its starting point, so the numbers readers see carry on. For those posts, the views this counter added before WP Popular Posts\' last recorded view are dropped (it counted them too), and those after it stay — so this still works after WP Popular Posts is turned off, within %d days of that (the counter keeps its hours that long). Copying again keeps the views counted since. Deleting WP Popular Posts on the Plugins screen removes its table, so copy first.', 'precision-analytics' ), CounterStore::KEEP_DAYS ) ) . '</p>';
			echo '</form>';
		} elseif ( ! is_array( $imported ) ) {
			echo '<p class="description">' . esc_html__( 'Counts start from the views the counter has kept (up to 35 days) and grow from there.', 'precision-analytics' ) . '</p>';
		}

		// A starting extra for new posts' shown counts.
		$x = ViewCount::extraSetting();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pa-sc-extra">';
		wp_nonce_field( self::EXTRA_ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::EXTRA_ACTION ) . '" />';
		echo '<p><strong>' . esc_html__( 'New posts start at', 'precision-analytics' ) . '</strong> ';
		printf(
			/* translators: 1: a number field, 2: a number field. */
			esc_html__( 'between %1$s and %2$s views', 'precision-analytics' ),
			'<input type="number" name="pa_extra_min" min="0" max="' . esc_attr( (string) ViewCount::EXTRA_MAX ) . '" step="1" value="' . esc_attr( (string) $x['min'] ) . '" class="small-text" aria-label="' . esc_attr__( 'Lowest', 'precision-analytics' ) . '" />', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
			'<input type="number" name="pa_extra_max" min="0" max="' . esc_attr( (string) ViewCount::EXTRA_MAX ) . '" step="1" value="' . esc_attr( (string) $x['max'] ) . '" class="small-text" aria-label="' . esc_attr__( 'Highest', 'precision-analytics' ) . '" />' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
		);
		echo ' <button type="submit" class="button">' . esc_html__( 'Save', 'precision-analytics' ) . '</button></p>';
		echo '<p class="description">' . esc_html(
			$x['max'] > 0
				? sprintf(
					/* translators: %s: date and/or time. */
					__( 'On for posts published since %s: each starts from its own number in the range, the same everywhere it is shown. Only these shown counts: reports, the Views column and Trending Now count real views only. 0 and 0 turns it off.', 'precision-analytics' ),
					ReportsPage::when( $x['since'] )
				)
				: __( 'Off. Like the views a theme can add to WP Popular Posts\' count when a post is published: each new post\'s shown count starts from its own number in the range, the same everywhere it is shown. Only posts published after you turn it on, and only these shown counts — reports, the Views column and Trending Now count real views only.', 'precision-analytics' )
		) . '</p>';
		echo '</form>';
		echo '</div>';
	}

	/** Save the starting extra (admin-post); turning it on starts it from now. */
	public function handleExtra(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'precision-analytics' ), 403 );
		}
		check_admin_referer( self::EXTRA_ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
		$min = isset( $_POST['pa_extra_min'] ) ? max( 0, min( ViewCount::EXTRA_MAX, (int) wp_unslash( $_POST['pa_extra_min'] ) ) ) : 0;
		$max = isset( $_POST['pa_extra_max'] ) ? max( 0, min( ViewCount::EXTRA_MAX, (int) wp_unslash( $_POST['pa_extra_max'] ) ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		[ $min, $max ] = [ min( $min, $max ), max( $min, $max ) ];
		$was           = ViewCount::extraSetting();
		if ( 0 === $max ) {
			delete_option( ViewCount::EXTRA_OPTION );
		} else {
			update_option( ViewCount::EXTRA_OPTION, [ 'min' => $min, 'max' => $max, 'since' => $was['since'] > 0 ? $was['since'] : time() ] );
		}
		wp_safe_redirect( add_query_arg( [ 'page' => 'precision-analytics', 'tab' => 'shortcodes' ], admin_url( 'admin.php' ) ) . '#pa-view-counts' );
		exit;
	}

	/** Copy WP Popular Posts' all-time counts (admin-post), then back to the tab. */
	public function handleImport(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'precision-analytics' ), 403 );
		}
		check_admin_referer( self::IMPORT_ACTION );
		$posts = null;
		if ( $this->options->bool( 'counter.enabled' ) ) {
			CounterStore::maybeInstall(); // The totals table, if this is the first look since the update.
			$posts = CounterStore::importWpp();
		}
		$result = null === $posts ? 'failed' : ( CounterStore::TOO_LATE === $posts ? 'late' : 'done' );
		wp_safe_redirect( add_query_arg( [ 'page' => 'precision-analytics', 'tab' => 'shortcodes', 'pa_views_import' => $result ], admin_url( 'admin.php' ) ) . '#pa-view-counts' );
		exit;
	}

	/**
	 * The builder's browser side (pure; tested in a browser): the shortcode
	 * from the fields — only the options that differ from the defaults —
	 * and a preview from the server a moment after each change (the newest
	 * answer wins). Links in the preview don't navigate away.
	 */
	public static function script(): string {
		return '(function(){var c=window.paShortcodeBuilder,f=function(id){return document.getElementById(id);};if(!c||!f("pa-sc-code"))return;'
			. 'var el={window:f("pa-sc-window"),published:f("pa-sc-published"),count:f("pa-sc-count"),offset:f("pa-sc-offset"),layout:f("pa-sc-layout"),images:f("pa-sc-images"),numbers:f("pa-sc-numbers"),author:f("pa-sc-author"),date:f("pa-sc-date"),views:f("pa-sc-views"),short:f("pa-sc-short"),size:f("pa-sc-size"),color:f("pa-sc-color"),title:f("pa-sc-title"),utm_source:f("pa-sc-utm")};'
			// What the plain layout ignores (one story, no images, numbers, authors, dates or counts, the theme's styles); its offset still counts.
			. 'var unplain=["count","images","numbers","author","date","views","short","size","color"];'
			. 'var out=f("pa-sc-code"),php=f("pa-sc-php"),prev=f("pa-sc-preview"),seq=0,timer=0;'
			. 'function vals(){var r={window:el.window.value,published:el.published.value,count:String(Math.max(1,Math.min(' . Render::MAX_COUNT . ',parseInt(el.count.value,10)||5))),offset:String(Math.max(0,Math.min(' . Render::MAX_OFFSET . ',parseInt(el.offset.value,10)||0))),layout:el.layout.value,'
			. 'images:el.images.checked?"yes":"no",numbers:el.numbers.checked?"yes":"no",author:el.author.checked?"yes":"no",date:el.date.checked?"yes":"no",views:el.views.value,short:el.views.value!=="no"&&el.short.checked?"yes":"no",size:el.size.value,color:el.color.value,'
			. 'title:el.title.value.replace(/["\\[\\]<>]/g,"").trim(),utm_source:el.utm_source.value.replace(/[^A-Za-z0-9_.-]/g,"").slice(0,60)};'
			. 'if(r.layout==="plain"){unplain.forEach(function(k){r[k]=c.defaults[k];});}return r;}'
			// The plain layout's heading defaults to "Trending:", the others' to "Trending Now".
			. 'function code(v){var p=[];for(var k in c.defaults){if(Object.prototype.hasOwnProperty.call(c.defaults,k)){var dv=k==="title"&&v.layout==="plain"?c.plainTitle:c.defaults[k];if(String(v[k])!==String(dv)){p.push(k+"=\\""+v[k]+"\\"");}}}return"[pa_trending"+(p.length?" "+p.join(" "):"")+"]";}'
			. 'function preview(v){var mine=++seq,b=new URLSearchParams(v);b.append("action",c.action);b.append("nonce",c.nonce);prev.setAttribute("aria-busy","true");'
			. 'fetch(c.url,{method:"POST",credentials:"same-origin",body:b}).then(function(r){return r.json();}).then(function(j){if(mine!==seq)return;prev.removeAttribute("aria-busy");'
			. 'if(j&&j.success&&j.data&&typeof j.data.html==="string"){prev.innerHTML=j.data.html;}else{prev.textContent=c.failed;}})'
			. '.catch(function(){if(mine!==seq)return;prev.removeAttribute("aria-busy");prev.textContent=c.failed;});}'
			. 'var said=f("pa-sc-copy-out");function say(t){said.textContent="";if(t){setTimeout(function(){said.textContent=t;},50);}}'
			. 'function update(){var v=vals(),s=code(v);out.value=s;say("");'
			. 'unplain.forEach(function(k){var row=el[k]&&el[k].closest?el[k].closest("tr"):null;if(row){row.hidden=v.layout==="plain";}});php.textContent="<?php echo do_shortcode( \'"+s.replace(/\\\\/g,"\\\\\\\\").replace(/\'/g,"\\\\\'")+"\' ); ?>";el.short.disabled=v.views==="no";'
			. 'clearTimeout(timer);timer=setTimeout(function(){preview(v);},250);}'
			// Switching to or from plain swaps a heading left at its default.
			. 'el.layout.addEventListener("change",function(){var t=el.title.value.trim();if(el.layout.value==="plain"&&t===c.defaults.title){el.title.value=c.plainTitle;}else if(el.layout.value!=="plain"&&t===c.plainTitle){el.title.value=c.defaults.title;}});'
			. 'for(var k in el){if(Object.prototype.hasOwnProperty.call(el,k)&&el[k]){el[k].addEventListener(el[k].type==="text"||el[k].type==="number"?"input":"change",update);}}'
			// Said afresh each time (so it is announced again); "Copied." only when it was.
			. 'f("pa-sc-copy").addEventListener("click",function(){say("");function byHand(){var ok=false;out.focus();out.select();try{ok=document.execCommand("copy");}catch(e){}say(ok?c.copied:c.manual);}'
			. 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(out.value).then(function(){say(c.copied);},byHand);}else{byHand();}});'
			. 'var widths=f("pa-sc-widths");if(widths){widths.addEventListener("click",function(e){var b=e.target&&e.target.closest?e.target.closest("button[data-w]"):null;if(!b)return;prev.style.maxWidth=b.getAttribute("data-w");'
			. 'Array.prototype.forEach.call(widths.querySelectorAll("button"),function(x){x.setAttribute("aria-pressed",x===b?"true":"false");});});}'
			. 'prev.addEventListener("click",function(e){if(e.target&&e.target.closest&&e.target.closest("a")){e.preventDefault();}});'
			. 'update();})();';
	}

	/** The preview (admin-ajax): the box as the shortcode would print it, with this site's stories. */
	public function handlePreview(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [], 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );
		$atts = [];
		foreach ( Reader::SHORTCODE_ATTS as $key ) {
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
				$atts[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		Render::reset();
		$html = Render::box(
			$atts + [
				'preview'           => true,
				'current'           => 0,
				'counts'            => $this->options->bool( 'reader.box_counts' ),
				'default_window'    => Render::DEFAULT_WINDOW,
				'default_published' => Render::DEFAULT_PUBLISHED,
			]
		);
		if ( '' === $html ) {
			$html = '<p class="description">' . esc_html__( 'Nothing to list for these choices yet: no story has enough counted views in that time.', 'precision-analytics' ) . '</p>';
		}
		wp_send_json_success( [ 'html' => $html ] );
	}
}
