<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Authors' own numbers: a "Your posts" dashboard widget and a "Views"
 * column on Posts → All Posts. Everyone sees figures for their own posts;
 * editors and up (the Reports capability) see every post's (filter:
 * precision_analytics/can_see_post_views).
 *
 * Both load after the page does (admin-ajax), so the dashboard and the posts
 * list never wait on Google. The column asks only about the posts on screen
 * (and only while the column is shown), each post's count is kept for an
 * hour, and uncached requests share a site-wide budget (see Explorer).
 */
final class AuthorViews implements ModuleInterface {

	private const NONCE = 'precision_analytics_author_views';

	/** Most posts one column request (or pa_post_views() call) may ask about. */
	public const MAX_POSTS = 200;

	/**
	 * Where Google grouped rows into "(other)", the counter stands in for a
	 * post only when Google's figure is under this share of the counter's
	 * (or Google has no row for it) — see cameUpShort().
	 */
	public const SHORT_SHARE = 0.2;

	public function __construct(
		private Options $options,
		private Reports $reports,
		private Explorer $explorer
	) {}

	public function register(): void {
		add_action( 'wp_dashboard_setup', [ $this, 'addWidget' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'current_screen', [ $this, 'maybeColumn' ] );
		add_action( 'admin_init', [ $this, 'maybeInlineColumn' ] );
		add_action( 'wp_ajax_precision_analytics_my_posts', [ $this, 'handleMyPosts' ] );
		add_action( 'wp_ajax_precision_analytics_post_views', [ $this, 'handlePostViews' ] );
	}

	/** @return string[] Post types that get the Views column. */
	public static function postTypes(): array {
		/**
		 * Post types whose list screen gets the "Views" column.
		 *
		 * @param string[] $types Default [ 'post' ].
		 */
		return array_values( array_filter( (array) apply_filters( 'precision_analytics/views_column_post_types', [ 'post' ] ), 'is_string' ) );
	}

	/** Whether the current user may see a post's numbers: their own, or any with the Reports capability. */
	public static function canSee( int $post_id ): bool {
		$post = get_post( $post_id );
		$own  = $post instanceof WP_Post && (int) $post->post_author === get_current_user_id() && current_user_can( 'edit_posts' );
		/**
		 * Whether the current user may see this post's views (Views column).
		 *
		 * @param bool $can     Default: the Reports capability, or the user's own post (if they can edit posts at all).
		 * @param int  $post_id
		 */
		return (bool) apply_filters( 'precision_analytics/can_see_post_views', current_user_can( ReportsPage::capability() ) || $own, $post_id );
	}

	public function assets( string $hook ): void {
		if ( 'index.php' === $hook && current_user_can( 'edit_posts' ) && $this->reports->isConfigured() ) {
			wp_enqueue_style( 'precision-analytics-admin', PRECISION_ANALYTICS_URL . 'assets/admin/admin.css', [], PRECISION_ANALYTICS_VERSION );
		}
	}

	// --- Dashboard widget -------------------------------------------------

	public function addWidget(): void {
		if ( ! current_user_can( 'edit_posts' ) || ! $this->reports->isConfigured() ) {
			return;
		}
		wp_add_dashboard_widget( 'precision_analytics_my_posts', __( 'Your posts', 'precision-analytics' ), [ $this, 'renderWidget' ] );
	}

	/** @return array<string,string> The widget's periods (Explorer::AUTHOR_RANGES) => labels. */
	private static function rangeLabels(): array {
		return [
			'mtd' => __( 'Month to date', 'precision-analytics' ),
			'24h' => __( '24 hours', 'precision-analytics' ),
			'7d'  => __( '7 days', 'precision-analytics' ),
			'30d' => __( '30 days', 'precision-analytics' ),
		];
	}

	public function renderWidget(): void {
		echo '<div class="pa-range pa-my-range" id="pa-my-posts-range" role="group" aria-label="' . esc_attr__( 'Period', 'precision-analytics' ) . '">';
		foreach ( self::rangeLabels() as $range => $label ) {
			echo '<button type="button" data-range="' . esc_attr( $range ) . '" aria-pressed="' . ( Explorer::AUTHOR_DEFAULT === $range ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
		}
		// Not a live region: the whole box is replaced on every pick. Only the status line is announced.
		echo '</div><p id="pa-my-posts-status" class="screen-reader-text" role="status"></p><div id="pa-my-posts"><p class="description">' . esc_html__( 'Loading…', 'precision-analytics' ) . '</p></div>';
		// Loads when the widget is on screen (a hidden or collapsed widget asks nothing). The period
		// picked is remembered in this browser (under a key new with "Month to date", so everyone
		// starts there once); only the newest request's answer is shown. A pick that fails keeps the
		// figures already shown (and marks their period again), with the reason above them; an
		// expired page asks for a reload.
		$this->script(
			'var box=document.getElementById("pa-my-posts"),nav=document.getElementById("pa-my-posts-range"),live=document.getElementById("pa-my-posts-status"),range=' . wp_json_encode( Explorer::AUTHOR_DEFAULT ) . ',shown="",displayed="",seq=0;if(!box)return;'
			. 'try{var saved=window.localStorage.getItem("pa_my_posts_period");if(' . wp_json_encode( Explorer::AUTHOR_RANGES ) . '.indexOf(saved)>=0){range=saved;}}catch(e){}'
			. 'function mark(){if(nav){Array.prototype.forEach.call(nav.querySelectorAll("button[data-range]"),function(b){b.setAttribute("aria-pressed",b.getAttribute("data-range")===range?"true":"false");});}}'
			. 'function say(t){if(live){live.textContent=t;}}'
			. 'function words(html){var d=document.createElement("div");d.innerHTML=html;return String(d.textContent||"").replace(/\\s+/g," ").trim();}'
			. 'function fail(msg,html){shown=displayed;if(displayed){range=displayed;mark();var p=document.getElementById("pa-my-posts-error");'
			. 'if(!p){p=document.createElement("p");p.id="pa-my-posts-error";p.className="pa-note";box.insertBefore(p,box.firstChild);}p.textContent=msg;}'
			. 'else if(html){box.innerHTML=html;}else{box.innerHTML="";var q=document.createElement("p");q.textContent=msg;box.appendChild(q);}say(msg);}'
			. 'function load(){if(shown===range||box.offsetParent===null)return;shown=range;var mine=++seq,want=range;box.setAttribute("aria-busy","true");'
			. 'send("precision_analytics_my_posts",{range:want}).then(function(j){if(mine!==seq)return;box.removeAttribute("aria-busy");'
			. 'var html=j&&j.success&&j.data&&typeof j.data.html==="string"?j.data.html:null;'
			. 'if(null!==html&&!j.data.retry){box.innerHTML=html;displayed=want;var big=box.querySelector(".pa-big");say(big?words(big.innerHTML):"");return;}'
			. 'fail(null!==html?words(html):(j&&j.expired?c.expired:c.failed),html);});}'
			. 'if(nav){nav.addEventListener("click",function(e){var b=e.target&&e.target.closest?e.target.closest("button[data-range]"):null;if(!b)return;range=b.getAttribute("data-range");'
			. 'try{window.localStorage.setItem("pa_my_posts_period",range);}catch(z){}mark();load();});}'
			. 'mark();load();if(window.jQuery){window.jQuery(document).on("postbox-toggled",load);}'
		);
	}

	public function handleMyPosts(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [], 403 );
		}
		check_ajax_referer( self::NONCE );
		if ( ! $this->reports->isConfigured() ) {
			wp_send_json_success( [ 'html' => '<p class="description">' . esc_html__( 'Reporting is turned off.', 'precision-analytics' ) . '</p>' ] );
		}
		$range = isset( $_POST['range'] ) && is_string( $_POST['range'] ) ? sanitize_key( wp_unslash( $_POST['range'] ) ) : Explorer::AUTHOR_DEFAULT;
		$range = in_array( $range, Explorer::AUTHOR_RANGES, true ) ? $range : Explorer::AUTHOR_DEFAULT;
		$user  = wp_get_current_user();
		( new LiveTally( $this->reports, $this->explorer ) )->maybePoll();
		$result = $this->explorer->authorPosts( $user, $range );
		ob_start();
		$this->renderMyPosts( $result, (int) $user->ID, $range );
		// retry: no figures to show (Google couldn't answer, or the minute's allowance is used up) — the page may ask again.
		wp_send_json_success( [ 'html' => (string) ob_get_clean(), 'retry' => null === $result['data'] ] );
	}

	/**
	 * The headline counts only rows that map to this user's own published
	 * posts — never GA4's total for the display name, which another author
	 * can share or copy, and which includes the homepage for whoever owns it.
	 *
	 * Posts published in the period come first, with their views since
	 * publication: the Views column's figures (for a post that young, its
	 * views in the period). Then their older posts most read in the period.
	 * Both are topped up with the views Google hasn't processed yet, as the
	 * Views column is: from its live report, and from the site view counter
	 * for the time that wasn't checked.
	 *
	 * @param array{data:mixed,notes:string[],fetched:int,error:?\WP_Error,stale:bool} $result
	 */
	private function renderMyPosts( array $result, int $user_id, string $range ): void {
		$data = is_array( $result['data'] ) ? $result['data'] : null;
		if ( null === $data ) {
			echo '<p>' . esc_html__( 'Couldn\'t load your numbers from Google right now. Try again in a few minutes.', 'precision-analytics' ) . '</p>';
			if ( $result['error'] instanceof \WP_Error ) {
				echo '<p class="description">' . esc_html( ReportsPage::publicMessage( $result['error'] ) ) . '</p>';
			}
			return;
		}
		$copy    = self::copy( $range );
		$start   = (int) ( $data['start'] ?? 0 );
		$through = (int) ( $data['through'] ?? 0 );
		// Just after the 1st's midnight Google's figures can still end last month: the top-ups count
		// from the period's start, not from before it (as Top posts' "Today").
		$through = $through > 0 && $start > 0 ? max( $through, $start ) : $through;
		$pages   = (array) ( $data['pages'] ?? [] );

		// The period's newest posts (as many as the Views column asks about at once). Google's rows
		// for their addresses are theirs outright; only the other rows need looking up.
		$listed = $start > 0 ? $this->publishedSince( $user_id, $start ) : [];
		$home   = Explorer::pathOf( (string) home_url( '/' ) );
		$paths  = []; // Path => post ID.
		foreach ( $listed as $id ) {
			$path = Explorer::pathOf( (string) get_permalink( $id ) );
			if ( ! Explorer::isSkippedPath( $path ) && $path !== $home ) {
				$paths[ $path ] = $id;
			}
		}
		$owned = []; // Post ID => Google's views in the period.
		$other = [];
		foreach ( $pages as $page ) {
			$id = $paths[ (string) ( $page['path'] ?? '' ) ] ?? 0;
			if ( $id > 0 ) {
				$owned[ $id ] = ( $owned[ $id ] ?? 0 ) + (int) ( $page['views'] ?? 0 );
			} else {
				$other[] = $page;
			}
		}
		foreach ( $other ? $this->explorer->withPosts( $other, count( $other ) ) : [] as $row ) {
			if ( $row['post'] instanceof WP_Post && (int) $row['post']->post_author === $user_id ) {
				$id           = (int) $row['post']->ID;
				$owned[ $id ] = ( $owned[ $id ] ?? 0 ) + (int) $row['views'];
			}
		}
		// Without the author dimension Google is asked only about the 50 newest posts, so a full
		// newest-posts list may leave out posts with views: the total is a floor.
		$capped = 'paths' === ( $data['by'] ?? '' ) && count( $listed ) >= self::MAX_POSTS;

		// …and any others of the period that Google lists.
		$recent = $listed;
		foreach ( array_keys( $owned ) as $id ) {
			if ( ! in_array( $id, $recent, true ) && self::publishedAt( $id ) >= $start ) {
				$recent[] = $id;
			}
		}
		$asked  = array_slice( $recent, 0, self::MAX_POSTS );
		$column = $asked ? $this->explorer->postViews( $asked ) : null;
		$base   = []; // Post ID => Google's figure (null: none).
		$since  = []; // Post ID => where that figure ends.
		$failed = []; // Post ID => true: asked about, but Google couldn't answer.
		$column_figure = []; // Post ID => true: its figure is the Views column's (since publication).
		foreach ( $recent as $id ) {
			$known        = null !== $column && isset( $column['views'][ $id ] );
			if ( $known ) {
				$column_figure[ $id ] = true;
			}
			$base[ $id ]  = $known ? (int) $column['views'][ $id ] : ( $owned[ $id ] ?? null );
			$since[ $id ] = $known && (int) ( $column['through'][ $id ] ?? 0 ) > 0 ? (int) $column['through'][ $id ] : $through;
			if ( ! $known && null !== $column && null !== $column['error'] && in_array( $id, $asked, true ) ) {
				$failed[ $id ] = true;
			}
		}
		foreach ( $owned as $id => $views ) {
			if ( ! array_key_exists( $id, $base ) ) {
				$base[ $id ]  = $views;
				$since[ $id ] = $through;
			}
		}
		// Where Google grouped rows into "(other)", its figures can be short or a post left out: the
		// counter's count for the same time stands in where it shows Google's came up short — since
		// publication for the Views column's figures, the period for the others (and for a post
		// Google's report left out, if Google was asked about it at all).
		$floors = []; // Post ID => [the counter's count, its first counted hour].
		if ( null !== $column && ! empty( $column['grouped'] ) ) {
			$figures = array_intersect_key( $base, array_intersect_key( array_flip( (array) $column['grouped'] ), $column_figure ) );
			$born    = [];
			foreach ( array_keys( $figures ) as $id ) {
				$born[ $id ] = self::publishedAt( (int) $id );
			}
			$floors = $this->counterFloor( $figures, $born, array_intersect_key( $since, $figures ) );
		}
		if ( ! empty( $data['grouped'] ) && $start > 0 && $through > $start && $this->counterStandsIn() ) {
			$by_paths = 'paths' === ( $data['by'] ?? '' ); // Google was asked only about the newest posts.
			$spans    = array_diff_key( CounterStore::authorSpan( $user_id, $start, $through, Counter::rate( $this->options ) ), array_flip( self::homeIds() ) );
			foreach ( $spans as $id => $span ) {
				if ( ! isset( $column_figure[ $id ] ) && ( ! $by_paths || array_key_exists( $id, $base ) ) && $this->cameUpShort( (int) ( $base[ $id ] ?? 0 ), $span['views'] ) ) {
					$floors[ $id ]  = $span;
					$since[ $id ] ??= $through;
				}
			}
		}
		foreach ( $floors as $id => $span ) {
			$base[ $id ] = $span['views'];
		}
		$extra = $this->unprocessed( $user_id, $since, $through );
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_keys( $base + $extra ), false, false ); // One query for their dates, not one each.
		}

		$lists = [ 'recent' => [], 'older' => [] ];
		$live  = 0;
		$own   = 0;
		$from  = 0; // The earliest point a top-up counts from.
		$total = 0;
		foreach ( $base + array_fill_keys( array_keys( $extra ), null ) as $id => $views ) {
			$add_live  = (int) ( $extra[ $id ]['live'] ?? 0 );
			$add_own   = (int) ( $extra[ $id ]['counter'] ?? 0 );
			$count     = (int) $views + $add_live + $add_own;
			$published = self::publishedAt( $id );
			$ends      = (int) ( $since[ $id ] ?? $through );
			$total    += $count;
			if ( $add_live + $add_own > 0 ) {
				$live += $add_live;
				$own  += $add_own;
				$from  = 0 === $from ? $ends : min( $from, $ends );
			}
			$row = [
				'id'        => $id,
				'views'     => $count,
				'published' => $published,
				// Published after Google's figures end, nothing counted yet: "New", not a misleading 0.
				'new'       => 0 === $count && $ends > 0 && $published >= $ends,
				'ends'      => $ends,
				// Live views alone are its figure only if Google wasn't asked and failed: then they're just part of it.
				'known'     => null !== $views || ( $add_live + $add_own > 0 && ! isset( $failed[ $id ] ) ),
				// The counter's count stood in for Google's: when its count starts (it says so on the row).
				'floor'     => (int) ( $floors[ $id ]['first'] ?? 0 ),
			];
			if ( in_array( $id, $recent, true ) || ( ! array_key_exists( $id, $owned ) && $published >= $start ) ) {
				$lists['recent'][] = $row;
			} elseif ( $count > 0 ) {
				$lists['older'][] = $row;
			}
		}
		foreach ( $lists as &$list ) {
			usort( $list, static fn( $a, $b ) => [ $b['views'], $b['published'], $b['id'] ] <=> [ $a['views'], $a['published'], $a['id'] ] );
		}
		unset( $list );

		// Rows Google couldn't give a figure (shown "—"): the total is a floor too.
		$unknown = array_filter( $lists['recent'], static fn( $row ) => ! $row['known'] && ! $row['new'] );
		$shown   = number_format_i18n( $total );
		if ( ! empty( $data['truncated'] ) || $unknown || $capped ) {
			/* translators: %s: a number. */
			$shown = sprintf( __( 'at least %s', 'precision-analytics' ), $shown );
		}
		echo '<p class="pa-big">' . sprintf( esc_html( self::headline( $range, $total ) ), '<strong>' . esc_html( $shown ) . '</strong>' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both parts escaped.
		if ( $live + $own > 0 ) {
			echo '<p class="description pa-my-fresh">' . esc_html( self::topUpTip( $live, $own, $from ) ) . '</p>';
		}

		echo '<h3 class="pa-my-head">' . esc_html( $copy['published'] ) . '</h3>';
		if ( ! $lists['recent'] ) {
			echo '<p class="description">' . esc_html( $copy['none'] ) . '</p>';
		} else {
			$this->myList( array_slice( $lists['recent'], 0, 10 ) );
			$more = count( $lists['recent'] ) - 10;
			if ( $more > 0 ) {
				/* translators: %s: a number of posts. */
				echo '<p class="pa-my-more"><a href="' . esc_url( add_query_arg( [ 'author' => $user_id ], admin_url( 'edit.php' ) ) ) . '">' . esc_html( sprintf( _n( '%s more on the Posts screen →', '%s more on the Posts screen →', $more, 'precision-analytics' ), number_format_i18n( $more ) ) ) . '</a></p>';
			}
		}
		if ( $lists['older'] ) {
			echo '<h3 class="pa-my-head">' . esc_html__( 'Older posts still being read', 'precision-analytics' ) . '</h3>';
			$this->myList( array_slice( $lists['older'], 0, 5 ) );
		}

		$notes = array_values( array_unique( array_merge( (array) $result['notes'], (array) ( $column['notes'] ?? [] ) ) ) );
		$note  = $this->explorer->samplingNote();
		if ( '' !== $note ) {
			$notes[] = $note;
		}
		foreach ( $notes as $text ) {
			echo '<p class="pa-note">' . esc_html( (string) $text ) . '</p>';
		}
		if ( $floors ) {
			echo '<p class="description pa-my-floor">' . esc_html(
				sprintf(
					/* translators: 1: a number of posts, 2: a number (1 in N views). */
					_n( 'For %1$s post, Google\'s figure came up short, so this site\'s own count is used (it samples 1 in %2$s views).', 'For %1$s posts, Google\'s figures came up short, so this site\'s own count is used (it samples 1 in %2$s views).', count( $floors ), 'precision-analytics' ),
					number_format_i18n( count( $floors ) ),
					number_format_i18n( Counter::rate( $this->options ) )
				)
			) . '</p>';
		}
		if ( 'paths' === ( $data['by'] ?? '' ) ) {
			echo '<p class="description">' . esc_html__( 'Counting your 50 newest posts. To count all of them, an administrator can register the Author parameter as a custom dimension in GA4.', 'precision-analytics' ) . '</p>';
		}
		$old = array_filter(
			[
				$result['stale'] ? (int) $result['fetched'] : 0,
				null !== $column && $column['stale'] ? (int) $column['fetched'] : 0,
			]
		);
		if ( $old ) {
			/* translators: %s: date and/or time. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Google didn\'t answer just now; these figures are from %s.', 'precision-analytics' ), ReportsPage::when( min( $old ) ) ) ) . '</p>';
		}
		if ( $unknown ) {
			echo '<p class="description">' . esc_html__( 'Google couldn\'t give some of your posts their figures just now (shown as —). Try again in a few minutes.', 'precision-analytics' ) . '</p>';
		}
		if ( current_user_can( ReportsPage::capability() ) ) {
			echo '<p><a href="' . esc_url( ReportsPage::url( 'top' ) ) . '">' . esc_html__( 'All reports →', 'precision-analytics' ) . '</a></p>';
		}
	}

	/**
	 * One of the widget's lists.
	 *
	 * @param array<int,array{id:int,views:int,new:bool,ends:int,known:bool}> $rows
	 */
	private function myList( array $rows ): void {
		echo '<ol class="pa-my-list">';
		foreach ( $rows as $row ) {
			$post = get_post( $row['id'] );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( $row['new'] ) {
				/* translators: %s: date and/or time. */
				$count = '<span class="pa-views pa-new" title="' . esc_attr( sprintf( __( 'Published after Google\'s latest figures (up to %s). Its views show once Google has processed them, usually within a few hours.', 'precision-analytics' ), ReportsPage::when( $row['ends'] ) ) ) . '">' . esc_html__( 'New', 'precision-analytics' ) . '</span>';
			} elseif ( ! $row['known'] ) {
				$count = '<span class="pa-views" title="' . esc_attr__( 'Couldn\'t load views right now.', 'precision-analytics' ) . '">—</span>';
			} elseif ( ! empty( $row['floor'] ) ) {
				$count = '<span class="pa-views pa-floor" title="' . esc_attr( $this->floorTip( (int) $row['floor'], (int) $row['ends'] ) ) . '">' . esc_html( number_format_i18n( $row['views'] ) ) . '</span>';
			} else {
				$count = '<span class="pa-views">' . esc_html( number_format_i18n( $row['views'] ) ) . '</span>';
			}
			echo '<li><span class="pa-my-row"><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>' . $count . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $count is escaped above.
		}
		echo '</ol>';
	}

	/**
	 * The headline for a period, %s standing for the number (in bold).
	 */
	private static function headline( string $range, int $total ): string {
		return match ( $range ) {
			/* translators: %s: a number of views, in bold; perhaps "at least 1,234". */
			'mtd'   => _n( '%s view of your published posts so far this month', '%s views of your published posts so far this month', $total, 'precision-analytics' ),
			/* translators: %s: a number of views, in bold; perhaps "at least 1,234". */
			'24h'   => _n( '%s view of your published posts in the last 24 hours', '%s views of your published posts in the last 24 hours', $total, 'precision-analytics' ),
			/* translators: %s: a number of views, in bold; perhaps "at least 1,234". */
			'30d'   => _n( '%s view of your published posts in the last 30 days', '%s views of your published posts in the last 30 days', $total, 'precision-analytics' ),
			/* translators: %s: a number of views, in bold; perhaps "at least 1,234". */
			default => _n( '%s view of your published posts in the last 7 days', '%s views of your published posts in the last 7 days', $total, 'precision-analytics' ),
		};
	}

	/** @return array{published:string,none:string} The widget's wording for a period. */
	private static function copy( string $range ): array {
		return match ( $range ) {
			'mtd'   => [
				'published' => __( 'Published this month', 'precision-analytics' ),
				'none'      => __( 'Nothing published this month yet.', 'precision-analytics' ),
			],
			'24h'   => [
				'published' => __( 'Published in the last 24 hours', 'precision-analytics' ),
				'none'      => __( 'Nothing published in the last 24 hours.', 'precision-analytics' ),
			],
			'30d'   => [
				'published' => __( 'Published in the last 30 days', 'precision-analytics' ),
				'none'      => __( 'Nothing published in the last 30 days.', 'precision-analytics' ),
			],
			default => [
				'published' => __( 'Published in the last 7 days', 'precision-analytics' ),
				'none'      => __( 'Nothing published in the last 7 days.', 'precision-analytics' ),
			],
		};
	}

	/**
	 * This user's published posts (of the Views column's types) since
	 * $start, newest first: at most MAX_POSTS.
	 *
	 * @return int[]
	 */
	private function publishedSince( int $user_id, int $start ): array {
		$types = self::postTypes();
		if ( ! $types ) {
			return [];
		}
		$ids = get_posts(
			[
				'author'         => $user_id,
				'post_type'      => $types,
				'post_status'    => 'publish',
				// UTC parts: a date string would be read in the site's time zone, even against post_date_gmt.
				'date_query'     => [
					[
						'column'    => 'post_date_gmt',
						'inclusive' => true,
						'after'     => [
							'year'   => (int) gmdate( 'Y', $start ),
							'month'  => (int) gmdate( 'n', $start ),
							'day'    => (int) gmdate( 'j', $start ),
							'hour'   => (int) gmdate( 'G', $start ),
							'minute' => (int) gmdate( 'i', $start ),
							'second' => (int) gmdate( 's', $start ),
						],
					],
				],
				'orderby'        => 'date',
				'order'          => 'DESC',
				'posts_per_page' => self::MAX_POSTS,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			]
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}

	/**
	 * Where Google grouped rows into "(other)", a post's figure can be short:
	 * the site view counter's count since publication, in the whole hours up
	 * to where Google's figure ends ($to; the top-ups go on from there), for
	 * the posts where it shows Google's came up short (cameUpShort()): post
	 * ID => [the counter's count, its first counted hour]. Not with GA4
	 * sampling on: Google then counts only the visitors it keeps, the
	 * counter everyone.
	 *
	 * @param array<int,int> $figures post ID => Google's figure.
	 * @param array<int,int> $from    post ID => when it was published.
	 * @param array<int,int> $to      post ID => where Google's figure ends.
	 * @return array<int,array{views:int,first:int}>
	 */
	private function counterFloor( array $figures, array $from, array $to ): array {
		$to = array_filter( $to );
		if ( ! $to || ! $this->counterStandsIn() ) {
			return [];
		}
		$bounds = [];
		foreach ( $to as $id => $end ) {
			// From the publication hour (it has no views from before), to the last hour that ends by $end.
			$bounds[ $id ] = [ CounterStore::hourOf( (int) ( $from[ $id ] ?? 0 ) ), (int) $end - 3600 ];
		}
		$out = [];
		foreach ( CounterStore::spans( $bounds, Counter::rate( $this->options ) ) as $id => $span ) {
			if ( $this->cameUpShort( (int) ( $figures[ $id ] ?? 0 ), $span['views'] ) ) {
				$out[ $id ] = $span;
			}
		}
		return $out;
	}

	/**
	 * Whether the counter's count shows Google's figure for the same time
	 * came up short, not just its own lead or noise: Google had no row for
	 * the post, or one under SHORT_SHARE of the counter's count, and the
	 * count is more than twice its sampling error above it (each counted
	 * view stands for 1 in N). The counter also counts visitors who block
	 * GA4, so on a busy site it can run at two or three times Google's figure
	 * for every post; only a gap far wider than that is an "(other)" loss — a
	 * handful where there were thousands.
	 */
	private function cameUpShort( int $google, int $counter ): bool {
		$rate = max( 1, Counter::rate( $this->options ) );
		return $google < self::SHORT_SHARE * $counter && $counter - $google > 2 * max( $rate, sqrt( $counter * $rate ) );
	}

	/** Whether the site view counter may stand in for Google's figures: on, and Google not sampling visitors. */
	private function counterStandsIn(): bool {
		return $this->options->bool( 'counter.enabled' ) && class_exists( CounterStore::class ) && '' === $this->explorer->samplingNote();
	}

	/** The tip for a figure that is this site's count because Google grouped rows into "(other)": the time it counts. */
	private function floorTip( int $from, int $to ): string {
		return sprintf(
			/* translators: 1: date and/or time, 2: date and/or time, 3: a number (1 in N views). */
			__( 'Google grouped some less-visited pages into "(other)", so its figure came up short: this is this site\'s own count from %1$s to %2$s (it samples 1 in %3$s views, and keeps 35 days).', 'precision-analytics' ),
			ReportsPage::when( $from ),
			ReportsPage::when( $to ),
			number_format_i18n( Counter::rate( $this->options ) )
		);
	}

	/** @return int[] The front page and the posts page: never anyone's own figures. */
	private static function homeIds(): array {
		return array_values( array_filter( [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ] ) );
	}

	/**
	 * Views Google hasn't processed yet, as the Views column counts them:
	 * for each post from where its figure ends ($since), and for the user's
	 * other posts read since $through (Google's figures end there too).
	 *
	 * @param array<int,int> $since Post ID => timestamp.
	 * @return array<int,array{live:int,counter:int}> Only posts with some.
	 */
	private function unprocessed( int $user_id, array $since, int $through ): array {
		$since = array_filter( $since );
		$ends  = array_values( $since );
		if ( $through > 0 ) {
			$ends[] = $through;
		}
		if ( ! $ends ) {
			return [];
		}
		// With GA4 sampling on, Google's figures cover only the visitors it keeps
		// while the counter counts everyone, so the counter doesn't top them up.
		$counting = $this->options->bool( 'counter.enabled' ) && class_exists( CounterStore::class ) && '' === $this->explorer->samplingNote();
		$counted  = $counting ? array_diff_key( CounterStore::authorHourly( $user_id, min( $ends ) ), array_flip( self::homeIds() ) ) : [];
		if ( $through > 0 ) {
			$others = array_diff( LiveTally::postIds( $through ), array_keys( $since ), array_keys( $counted ) );
			foreach ( array_merge( array_keys( $counted ), $others ? $this->ownPosts( $user_id, $others ) : [] ) as $id ) {
				$since[ (int) $id ] ??= $through;
			}
		}
		return LiveTally::blend( $since, $counted, null, time() );
	}

	/**
	 * Which of these posts are this user's, published.
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	private function ownPosts( int $user_id, array $ids ): array {
		$own = get_posts(
			[
				'post__in'       => array_values( $ids ),
				'author'         => $user_id,
				'post_type'      => 'any',
				'post_status'    => 'publish',
				'posts_per_page' => count( $ids ),
				'orderby'        => 'none',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			]
		);
		return array_map( 'intval', is_array( $own ) ? $own : [] );
	}

	private static function publishedAt( int $id ): int {
		$time = get_post_time( 'U', true, $id );
		return is_numeric( $time ) ? (int) $time : 0;
	}

	// --- Posts list column ------------------------------------------------

	public function maybeColumn( WP_Screen $screen ): void {
		if ( 'edit' !== $screen->base || ! in_array( $screen->post_type, self::postTypes(), true ) || ! current_user_can( 'edit_posts' ) || ! $this->reports->isConfigured() ) {
			return;
		}
		$this->addColumnHooks( $screen->post_type );
		add_action( 'admin_footer', [ $this, 'columnScript' ] );
		add_action(
			'admin_head',
			static function (): void {
				echo '<style>.fixed .column-pa_views{width:6.5em}.column-pa_views{text-align:right;font-variant-numeric:tabular-nums}.pa-views-cell.pa-stale{opacity:.6}</style>';
			}
		);
	}

	/**
	 * Quick Edit's save (admin-ajax inline-save) never fires current_screen,
	 * so register the column for it too; the page's script fills the new
	 * row's cell from the counts it already has.
	 */
	public function maybeInlineColumn(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- reads the action name only; core checks the nonce.
		$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$type = isset( $_POST['post_type'] ) && is_string( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : 'post';
		if ( 'inline-save' === $action && wp_doing_ajax() && in_array( $type, self::postTypes(), true ) && $this->reports->isConfigured() ) {
			$this->addColumnHooks( $type );
		}
	}

	private function addColumnHooks( string $type ): void {
		add_filter( "manage_{$type}_posts_columns", [ $this, 'addColumn' ] );
		add_action( "manage_{$type}_posts_custom_column", [ $this, 'cell' ], 10, 2 );
	}

	/**
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function addColumn( array $columns ): array {
		$columns['pa_views'] = __( 'Views', 'precision-analytics' );
		return $columns;
	}

	public function cell( string $column, int $post_id ): void {
		if ( 'pa_views' !== $column ) {
			return;
		}
		if ( 'publish' !== get_post_status( $post_id ) || ! self::canSee( $post_id ) ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}
		echo '<span class="pa-views-cell" data-pa-post="' . esc_attr( (string) $post_id ) . '">…</span>';
	}

	public function columnScript(): void {
		$this->script(
			// info: per post, what the reply said (stale, tooltip, error); answered: a reply (or failure) came back.
			'var views={},info={},asked={},answered={},queue=[],busy=false,has=function(o,k){return Object.prototype.hasOwnProperty.call(o,k);};'
			. 'function cells(){return Array.prototype.slice.call(document.querySelectorAll("[data-pa-post]"));}'
			. 'function shown(el){var td=el.closest?el.closest("td"):null;return !(td&&td.classList.contains("hidden"));}'
			// Writes only what changed: each write is a mutation the Quick Edit observer below sees.
			. 'function put(el,t){if(el.textContent!==t){el.textContent=t;}}'
			. 'function paint(){cells().forEach(function(el){var id=el.getAttribute("data-pa-post"),m=info[id]||{};'
			. 'if(has(views,id)&&m.fresh){put(el,c.fresh);el.classList.remove("pa-stale");el.title=m.freshTitle||"";}'
			. 'else if(has(views,id)){put(el,String(views[id]));if(m.stale){el.classList.add("pa-stale");}else{el.classList.remove("pa-stale");}if(m.title){el.title=m.title;}}'
			. 'else if(answered[id]){put(el,"—");if(m.error){el.title=m.error;}}});}'
			// One request at a time, at most c.max posts each (the server reads no more).
			. 'function next(){if(busy||!queue.length)return;busy=true;var ids=queue.splice(0,c.max);'
			. 'send("precision_analytics_post_views",{ids:ids.join(",")}).then(function(j){busy=false;var m={error:c.failed};'
			. 'var fresh=[],tips={},dim=[];if(j&&j.success&&j.data){var v=j.data.views||{};for(var k in v){if(has(v,k)){views[k]=v[k];}}fresh=j.data.fresh||[];tips=j.data.tips||{};dim=j.data.dim||[];m={stale:!!j.data.stale,title:j.data.title||"",error:j.data.error||"",freshTitle:j.data.fresh_title||""};}'
			// A post's own note (live views included) leads its tooltip.
			. 'ids.forEach(function(id){answered[id]=true;info[id]={stale:m.stale||dim.indexOf(id)>=0,title:has(tips,id)?(tips[id]+(m.title?" "+m.title:"")):m.title,error:m.error,freshTitle:m.freshTitle,fresh:fresh.indexOf(id)>=0};});paint();next();});}'
			. 'function ask(){cells().forEach(function(el){var id=el.getAttribute("data-pa-post");if(shown(el)&&!asked[id]){asked[id]=true;queue.push(id);}});next();paint();}'
			. 'ask();'
			. 'var toggle=document.getElementById("pa_views-hide");if(toggle){toggle.addEventListener("change",function(){if(toggle.checked){setTimeout(ask,0);}});}'
			// A Quick-Edited row comes back as a new element (perhaps newly published: ask() fetches posts not yet asked); a cell's own new text is only a text node.
			. 'var list=document.getElementById("the-list");if(list&&window.MutationObserver){new window.MutationObserver(function(rs){for(var i=0;i<rs.length;i++){for(var j=0;j<rs[i].addedNodes.length;j++){if(rs[i].addedNodes[j].nodeType===1){ask();return;}}}}).observe(list,{childList:true,subtree:true});}'
		);
	}

	public function handlePostViews(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [], 403 );
		}
		check_ajax_referer( self::NONCE );
		if ( ! $this->reports->isConfigured() ) {
			wp_send_json_success(
				[
					'views' => (object) [],
					'error' => __( 'Reporting is turned off.', 'precision-analytics' ),
				]
			);
		}
		$raw = isset( $_POST['ids'] ) && is_string( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
		$ids = [];
		foreach ( array_slice( array_unique( array_map( 'intval', explode( ',', $raw ) ) ), 0, self::MAX_POSTS ) as $id ) {
			if ( $id > 0 && 'publish' === get_post_status( $id ) && self::canSee( $id ) ) {
				$ids[] = $id;
			}
		}
		$figures = $this->figures( $ids );
		wp_send_json_success(
			[
				'views'       => (object) array_map( 'number_format_i18n', $figures['views'] ),
				'tips'        => (object) $figures['tips'],
				'fresh'       => $figures['fresh'],
				'fresh_title' => null === $figures['through'] ? '' : sprintf(
					/* translators: %s: date and/or time. */
					__( 'Published after Google\'s latest figures (up to %s). Its views show once Google has processed them, usually within a few hours.', 'precision-analytics' ),
					ReportsPage::when( $figures['through'] )
				),
				'stale'       => $figures['stale'], // Dims old figures; Google's notes only add to the tooltip.
				'dim'         => $figures['dim'],   // The counter's stand-ins for Google: dimmed, post by post.
				'title' => $figures['title'],
				'error' => $figures['error'] ? ReportsPage::publicMessage( $figures['error'] ) : null,
			]
		);
	}

	/**
	 * pa_post_views() and pa_post_views_between(): the published posts
	 * among these (up to MAX_POSTS) and their figures, post ID => views; []
	 * while Reporting isn't connected. A post Google couldn't answer for
	 * just now (with no copy kept) is left out, unless the counter's kept
	 * hours cover its whole life (or the whole period).
	 *
	 * @param int[]                                               $post_ids
	 * @param array{start:string,end:string,from:int,to:int}|null $period   See period(); null: since publication.
	 * @return array<int,int>
	 */
	public static function forTemplate( Options $options, array $post_ids, ?array $period = null ): array {
		return self::report( $options, array_slice( array_values( array_unique( array_map( 'intval', $post_ids ) ) ), 0, self::MAX_POSTS ), $period )['views'];
	}

	/**
	 * pa_post_views_report(): forTemplate()'s figures for any number of
	 * posts (asked about MAX_POSTS at a time), with what a template needs to
	 * say how far they can be trusted:
	 *   • 'views'     post ID => views, the posts that have a figure;
	 *   • 'total'     their sum;
	 *   • 'missing'   published posts with no figure on this load (Google
	 *                 couldn't answer just now, or the counter's count would
	 *                 be only part of the post's views): not 0, not known yet;
	 *   • 'estimated' posts whose figure is the site view counter's count,
	 *                 not Google's (Google grouped rows into "(other)" and came
	 *                 up short, or couldn't answer);
	 *   • 'stale'     some figures are a copy kept from an earlier load,
	 *                 because Google didn't answer just now;
	 *   • 'as_of'     where Google's figures end (a timestamp; null if unknown);
	 *   • 'message'   one plain sentence or more saying the above, '' when
	 *                 every figure is Google's, current and present.
	 * Unpublished posts are left out of every list.
	 *
	 * @param int[]                                               $post_ids
	 * @param array{start:string,end:string,from:int,to:int}|null $period   See period(); null: since publication.
	 * @return array{views:array<int,int>,total:int,missing:int[],estimated:int[],stale:bool,as_of:?int,message:string}
	 */
	public static function report( Options $options, array $post_ids, ?array $period = null ): array {
		$out = [ 'views' => [], 'total' => 0, 'missing' => [], 'estimated' => [], 'stale' => false, 'as_of' => null, 'message' => '' ];
		$ids = [];
		foreach ( array_values( array_unique( array_map( 'intval', $post_ids ) ) ) as $id ) {
			if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
				$ids[] = $id;
			}
		}
		if ( ! $ids ) {
			return $out;
		}
		$reports = new Reports( $options );
		if ( ! $reports->isConfigured() ) {
			$out['missing'] = $ids;
			$out['message'] = __( 'Reporting isn\'t connected, so there are no figures yet.', 'precision-analytics' );
			return $out;
		}
		$self = new self( $options, $reports, new Explorer( $options, $reports ) );
		// Where Google couldn't answer and had no copy, the counter's count stands in — but it keeps only
		// KEEP_DAYS of hours, so for a post (or period) reaching back further it is a part passed off as the
		// whole: such a post is left out instead (the template's next load asks Google again).
		$kept   = CounterStore::hourOf( time() ) - CounterStore::KEEP_DAYS * 86400;
		$failed = false;
		$copy   = '';
		foreach ( array_chunk( $ids, self::MAX_POSTS ) as $chunk ) {
			$figures = $self->figures( $chunk, $period );
			$counted = array_flip( array_merge( $figures['dim'], $figures['floored'] ) );
			foreach ( $figures['views'] as $id => $views ) {
				$id = (int) $id;
				if ( in_array( (string) $id, $figures['dim'], true ) && max( self::publishedAt( $id ), (int) ( $period['from'] ?? 0 ) ) < $kept ) {
					continue;
				}
				$out['views'][ $id ] = (int) $views;
				if ( isset( $counted[ (string) $id ] ) ) {
					$out['estimated'][] = $id;
				}
			}
			if ( null !== $figures['through'] ) {
				$out['as_of'] = null === $out['as_of'] ? $figures['through'] : min( $out['as_of'], $figures['through'] );
			}
			$failed = $failed || null !== $figures['error'];
			if ( $figures['stale'] && ! $out['stale'] ) {
				$out['stale'] = true;
				$copy         = $figures['copied'];
			}
		}
		$out['missing'] = array_values( array_diff( $ids, array_keys( $out['views'] ) ) );
		$out['total']   = (int) array_sum( $out['views'] );
		$out['message'] = self::reportMessage( $out, $failed, $copy, Counter::rate( $options ) );
		return $out;
	}

	/**
	 * report()'s plain message: what is missing, estimated or old ('' when
	 * nothing is).
	 *
	 * @param array{missing:int[],estimated:int[],stale:bool} $report
	 */
	private static function reportMessage( array $report, bool $failed, string $copy, int $rate ): string {
		$say = [];
		if ( $report['missing'] ) {
			$n     = count( $report['missing'] );
			$say[] = $failed
				/* translators: %s: a number of posts. */
				? sprintf( _n( 'Google couldn\'t answer for %s post just now, so its views aren\'t included: reload in a minute or two.', 'Google couldn\'t answer for %s posts just now, so their views aren\'t included: reload in a minute or two.', $n, 'precision-analytics' ), number_format_i18n( $n ) )
				/* translators: %s: a number of posts. */
				: sprintf( _n( '%s post has no figure yet, so its views aren\'t included.', '%s posts have no figure yet, so their views aren\'t included.', $n, 'precision-analytics' ), number_format_i18n( $n ) );
		}
		if ( $report['estimated'] ) {
			$n     = count( $report['estimated'] );
			$say[] = sprintf(
				/* translators: 1: a number of posts, 2: a number (1 in N views). */
				_n( 'For %1$s post the figure is this site\'s own count (it samples 1 in %2$s views), not Google\'s.', 'For %1$s posts the figure is this site\'s own count (it samples 1 in %2$s views), not Google\'s.', $n, 'precision-analytics' ),
				number_format_i18n( $n ),
				number_format_i18n( $rate )
			);
		}
		if ( $report['stale'] && '' !== $copy ) {
			$say[] = $copy;
		}
		return implode( ' ', $say );
	}

	/**
	 * A period for figures(): $from to $to (Y-m-d, both days included) on
	 * Google's calendar, ending today at the latest; null if either isn't a
	 * date or it hasn't begun yet. 'from' and 'to': when its first day
	 * starts and when the day after its last does.
	 *
	 * @return array{start:string,end:string,from:int,to:int}|null
	 */
	public static function period( string $from, string $to ): ?array {
		$zone  = Explorer::zone( Reports::hoursZone() );
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $zone );
		$end   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $zone );
		if ( ! $start || ! $end || $start->format( 'Y-m-d' ) !== $from || $end->format( 'Y-m-d' ) !== $to ) {
			return null;
		}
		$start = max( $start, new \DateTimeImmutable( '2015-08-14', $zone ) ); // The earliest date Google's Data API takes.
		$end   = min( $end, ( new \DateTimeImmutable( 'now', $zone ) )->setTime( 0, 0 ) );
		if ( $start > $end ) {
			return null;
		}
		return [
			'start' => $start->format( 'Y-m-d' ),
			'end'   => $end->format( 'Y-m-d' ),
			'from'  => $start->getTimestamp(),
			'to'    => $end->modify( '+1 day' )->getTimestamp(),
		];
	}

	/**
	 * The Views column's figures for these published posts (the caller has
	 * decided who may see them; also forTemplate()) — or, with a $period,
	 * the same over that period only. 'views': post ID => views; 'tips',
	 * 'dim' and 'fresh' (post IDs as strings) say how each figure was made;
	 * 'floored' (post IDs as strings): the counter's count where Google's
	 * came up short; 'through': where Google's figures end (null if
	 * unknown); 'copied': the stale note alone, without Google's error.
	 *
	 * @param int[]                                               $ids
	 * @param array{start:string,end:string,from:int,to:int}|null $period See period(); null: since publication.
	 * @return array{views:array<string,int>,tips:array<string,string>,dim:string[],fresh:string[],through:?int,stale:bool,title:string,error:?\WP_Error,floored:string[],copied:string}
	 */
	public function figures( array $ids, ?array $period = null ): array {
		$result = null === $period ? $this->explorer->postViews( $ids ) : $this->explorer->rangeViews( $ids, $period['start'], $period['end'] );

		// Views since publication from Google, plus the views it hasn't
		// processed yet, counted from where each Google figure ends: from its
		// live report where that was checked, and from the site view counter
		// (if on) for the time it wasn't.
		// With GA4 sampling on, Google's figures cover only the visitors it
		// keeps while the counter counts everyone, so the counter doesn't top
		// them up (it still stands in when Google can't answer, saying so).
		( new LiveTally( $this->reports, $this->explorer ) )->maybePoll();
		$counting = $this->options->bool( 'counter.enabled' ) && class_exists( CounterStore::class );
		$topping  = $counting && '' === $this->explorer->samplingNote();
		$through  = $result['views'] ? $this->explorer->dataThrough() : null;
		$since    = [];
		foreach ( array_keys( $result['views'] ) as $id ) {
			// A period that ended before today: Google's figures cover it, nothing to top up. One running
			// today is topped up from where Google's figures end, but never from before its first day
			// (early in the day Google's newest hour can still be yesterday's).
			$ends_at      = (int) ( $result['through'][ $id ] ?? 0 );
			$since[ $id ] = $ends_at > 0 ? max( $ends_at, (int) ( $period['from'] ?? 0 ) ) : ( null === $period ? (int) $through : 0 );
		}
		$since   = array_filter( $since );
		// Figures from an answer where Google grouped rows into "(other)" can be short: the counter's
		// count since publication (or the period's start) up to where the figure ends (or the
		// period does), where it shows Google's came up short.
		$grouped = array_intersect_key( $result['views'], array_flip( (array) ( $result['grouped'] ?? [] ) ) );
		$born    = [];
		$ends    = [];
		foreach ( array_keys( $grouped ) as $id ) {
			$born[ $id ] = max( self::publishedAt( (int) $id ), (int) ( $period['from'] ?? 0 ) );
			$ends[ $id ] = (int) ( $since[ $id ] ?? ( $period['to'] ?? 0 ) );
		}
		$floors = $grouped ? $this->counterFloor( $grouped, $born, $ends ) : [];
		foreach ( $floors as $id => $span ) {
			$result['views'][ $id ] = $span['views'];
		}
		$counted = $topping && $since ? CounterStore::hourly( array_keys( $since ), min( $since ) ) : [];
		$extra   = method_exists( LiveTally::class, 'blend' ) // Absent while an upload is still copying files.
			? LiveTally::blend( $since, $counted, null, time() )
			: array_map( static fn( $views ) => [ 'live' => (int) $views, 'counter' => 0 ], LiveTally::topUp( $since ) );
		$views   = [];
		$tips    = [];
		foreach ( $result['views'] as $id => $count ) {
			$live                  = (int) ( $extra[ $id ]['live'] ?? 0 );
			$own                   = (int) ( $extra[ $id ]['counter'] ?? 0 );
			$views[ (string) $id ] = $count + $live + $own;
			$tip                   = trim( ( isset( $floors[ $id ] ) ? $this->floorTip( $floors[ $id ]['first'], $ends[ $id ] ) : '' ) . ( $live + $own > 0 ? ' ' . self::topUpTip( $live, $own, $since[ $id ] ) : '' ) );
			if ( '' !== $tip ) {
				$tips[ (string) $id ] = $tip;
			}
		}

		// Google couldn't answer and had no copy of a post's figure: the
		// counter's own total (over the period's hours, for a period), if it
		// has one, rather than nothing.
		$dim     = [];
		$missing = $counting && $result['error'] ? array_diff( $ids, array_keys( $result['views'] ) ) : [];
		if ( $missing && null !== $period ) {
			$bounds = [];
			foreach ( $missing as $id ) {
				$bounds[ $id ] = [ CounterStore::hourOf( max( self::publishedAt( (int) $id ), $period['from'] ) ), min( CounterStore::hourOf( time() ), $period['to'] - 3600 ) ];
			}
			$stand_ins = CounterStore::spans( $bounds );
		} else {
			$stand_ins = $missing ? CounterStore::totals( $missing ) : [];
		}
		foreach ( $stand_ins as $id => $total ) {
			$dim[]                 = (string) $id;
			$views[ (string) $id ] = (int) $total['views'];
			$tips[ (string) $id ]  = sprintf(
				/* translators: 1: date and/or time, 2: a number (1 in N views). */
				__( 'Google couldn\'t answer, so this is this site\'s own count since %1$s (it samples 1 in %2$s views), not Google\'s figure.', 'precision-analytics' ),
				ReportsPage::when( $total['first'] ),
				number_format_i18n( Counter::rate( $this->options ) )
			);
		}
		$stale  = $result['stale'] && $result['fetched'] > 0;
		$copied = $stale
			/* translators: %s: date and/or time. */
			? sprintf( __( 'Figures from %s — Google didn\'t answer just now.', 'precision-analytics' ), ReportsPage::when( (int) $result['fetched'] ) )
			: '';
		$title  = $copied;
		if ( $stale && $result['error'] ) {
			$title .= ' ' . ReportsPage::publicMessage( $result['error'] );
		}
		$notes = $result['notes'];
		$note  = $this->explorer->samplingNote();
		if ( '' !== $note ) {
			$notes[] = $note;
		}
		if ( $notes ) {
			$title = trim( $title . ' ' . implode( ' ', $notes ) );
		}
		// Posts published after Google's figures end, with no live views counted
		// yet: "New", not a misleading 0 (but a counter stand-in shows its number).
		$fresh = [];
		foreach ( null === $through ? [] : $ids as $id ) {
			$published = get_post_time( 'U', true, $id );
			if ( is_numeric( $published ) && (int) $published >= $through && ! in_array( (string) $id, $dim, true ) && 0 === (int) ( $result['views'][ $id ] ?? 0 ) + (int) ( $extra[ $id ]['live'] ?? 0 ) + (int) ( $extra[ $id ]['counter'] ?? 0 ) ) {
				$fresh[] = (string) $id;
			}
		}
		return [
			'views'   => $views,
			'tips'    => $tips,
			'dim'     => $dim,
			'fresh'   => $fresh,
			'through' => null === $through ? null : (int) $through,
			'stale'   => $stale,
			'title'   => $title,
			'error'   => $result['error'] ?: null,
			'floored' => array_map( 'strval', array_keys( $floors ) ),
			'copied'  => $copied,
		];
	}

	/** The tooltip for a figure topped up with $live views from Google's live report and $own from the site view counter. */
	private static function topUpTip( int $live, int $own, int $since ): string {
		if ( $live > 0 && $own > 0 ) {
			return sprintf(
				/* translators: 1: a number of views, 2: date and/or time, 3: a number of views, 4: a number of views. */
				_n( 'Includes about %1$s view since %2$s that Google\'s processed figures don\'t include yet: %3$s from its live report and %4$s from this site\'s own counter, for the time the live report wasn\'t checked.', 'Includes about %1$s views since %2$s that Google\'s processed figures don\'t include yet: %3$s from its live report and %4$s from this site\'s own counter, for the time the live report wasn\'t checked.', $live + $own, 'precision-analytics' ),
				number_format_i18n( $live + $own ),
				ReportsPage::when( $since ),
				number_format_i18n( $live ),
				number_format_i18n( $own )
			);
		}
		if ( $own > 0 ) {
			return sprintf(
				/* translators: 1: a number of views, 2: date and/or time. */
				_n( 'Includes about %1$s view since %2$s from this site\'s own counter, which Google\'s processed figures don\'t include yet.', 'Includes about %1$s views since %2$s from this site\'s own counter, which Google\'s processed figures don\'t include yet.', $own, 'precision-analytics' ),
				number_format_i18n( $own ),
				ReportsPage::when( $since )
			);
		}
		return sprintf(
			/* translators: 1: a number of views, 2: date and/or time. */
			_n( 'Includes about %1$s view since %2$s from Google\'s live report, which its processed figures don\'t include yet.', 'Includes about %1$s views since %2$s from Google\'s live report, which its processed figures don\'t include yet.', $live, 'precision-analytics' ),
			number_format_i18n( $live ),
			ReportsPage::when( $since )
		);
	}

	/** Print $body inside a closure that has c (config) and send(action, fields). */
	private function script( string $body ): void {
		$config = [
			'url'    => admin_url( 'admin-ajax.php' ),
			'nonce'  => wp_create_nonce( self::NONCE ),
			'failed'  => __( 'Couldn\'t load views right now.', 'precision-analytics' ),
			'expired' => __( 'This page has been open a while. Reload it to see your numbers.', 'precision-analytics' ),
			'fresh'   => __( 'New', 'precision-analytics' ),
			'max'     => self::MAX_POSTS,
		];
		wp_print_inline_script_tag(
			'(function(){var c=' . wp_json_encode( $config ) . ';if(!window.fetch)return;'
			// The reply as JSON, plus its status; "expired": WordPress turned the request away (an old nonce answers 403 "-1"). null: no reply at all.
			. 'function send(a,f){var b=new URLSearchParams(f);b.append("action",a);b.append("_ajax_nonce",c.nonce);'
			. 'return fetch(c.url,{method:"POST",credentials:"same-origin",body:b}).then(function(r){return r.text().then(function(t){var j=null;try{j=JSON.parse(t);}catch(e){}'
			. 'if(!j||typeof j!=="object"){j={success:false};}j.status=r.status;j.expired=r.status===400||r.status===403||t==="-1"||t==="0";return j;});}).catch(function(){return null;});}'
			. $body . '})();'
		);
	}
}
