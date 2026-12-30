<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Brand;
use OrchardGrove\PrecisionAnalytics\Clicks\ReportPage as ClicksReport;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockReport;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Counter\Gap;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Support\LineChart;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Precision Analytics → Reports, for editors and up: Live, Top posts,
 * Traffic sources and AI readers (GA4, via Explorer), Outgoing clicks (this site's own
 * click data) and Ad blocking (the site view counter's checks). The Live tab and the dashboard widget refresh every minute
 * while visible; Explorer keeps Live for 60 seconds and lets one request at
 * a time refresh it, so viewers share three Realtime requests a minute.
 */
final class ReportsPage implements ModuleInterface {

	public const SLUG = 'precision-analytics-reports';

	private const LIVE_NONCE = 'precision_analytics_live';

	public function __construct(
		private Options $options,
		private Reports $reports,
		private Explorer $explorer,
		private ClicksReport $clicks
	) {}

	public static function capability(): string {
		/**
		 * Capability required to see Reports (Live, Top posts, Traffic
		 * sources) and the dashboard's Live widget. The Outgoing clicks tab
		 * also needs precision_analytics/clicks_capability (which can only
		 * narrow it). The Views column shows every post to users with
		 * this capability and other users only their own posts.
		 *
		 * @param string $capability Default 'edit_others_posts' (editors and administrators).
		 */
		return (string) apply_filters( 'precision_analytics/reports_capability', 'edit_others_posts' );
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'addMenu' ], 9 ); // Before Settings, which goes under it.
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'wp_ajax_precision_analytics_live', [ $this, 'handleLive' ] );
		add_action( 'admin_page_access_denied', [ $this, 'redirectOldClicks' ] );
		if ( class_exists( AdBlockReport::class ) && method_exists( AdBlockReport::class, 'handleCsv' ) ) { // Absent while an upload is still copying files.
			add_action( 'admin_post_' . AdBlockReport::CSV, [ new AdBlockReport( $this->options ), 'handleCsv' ] );
		}
		if ( class_exists( Gap::class ) ) {
			add_action( 'wp_ajax_' . Gap::ACTION, [ new Gap( $this->options ), 'handle' ] );
		}
	}

	/**
	 * The Precision Analytics menu opens Reports: Reports first, then
	 * Settings (administrators; SettingsPage puts it under this one).
	 */
	public function addMenu(): void {
		add_menu_page(
			__( 'Reports', 'precision-analytics' ),
			__( 'Precision Analytics', 'precision-analytics' ),
			self::capability(),
			self::SLUG,
			[ $this, 'render' ],
			Brand::menuIcon(),
			80
		);
		add_submenu_page(
			self::SLUG,
			__( 'Reports', 'precision-analytics' ),
			__( 'Reports', 'precision-analytics' ),
			self::capability(),
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public function assets( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'precision-analytics-admin', PRECISION_ANALYTICS_URL . 'assets/admin/admin.css', [], PRECISION_ANALYTICS_VERSION );
	}

	/** @return array<string,array{0:string,1:string}> slug => [label, dashicon] */
	private function tabs(): array {
		$tabs = [
			'live'    => [ __( 'Live', 'precision-analytics' ), 'visibility' ],
			'top'     => [ __( 'Top posts', 'precision-analytics' ), 'star-filled' ],
			'sources' => [ __( 'Traffic sources', 'precision-analytics' ), 'randomize' ],
			'ai'      => [ __( 'AI readers', 'precision-analytics' ), 'format-chat' ],
		];
		if ( current_user_can( ClicksReport::capability() ) ) {
			$tabs['clicks'] = [ __( 'Outgoing clicks', 'precision-analytics' ), 'external' ];
		}
		if ( class_exists( AdBlockReport::class ) ) {
			$tabs['adblock'] = [ __( 'Ad blocking', 'precision-analytics' ), 'shield' ];
		}
		return $tabs;
	}

	/** @param array<string,string> $args */
	public static function url( string $tab, array $args = [] ): string {
		return add_query_arg( urlencode_deep( [ 'page' => self::SLUG, 'tab' => $tab ] + $args ), admin_url( 'admin.php' ) );
	}

	public function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$tabs = $this->tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'live';
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'live';
		?>
		<div class="wrap pa-settings pa-reports">
			<?php Brand::header( __( 'Reports', 'precision-analytics' ), __( 'Google Analytics 4 and outgoing clicks — by Orchard Grove Media', 'precision-analytics' ) ); ?>

			<nav class="pa-tabs" aria-label="<?php esc_attr_e( 'Reports', 'precision-analytics' ); ?>">
				<?php foreach ( $tabs as $slug => [ $label, $icon ] ) : ?>
					<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="pa-tab <?php echo $slug === $tab ? 'is-active' : ''; ?>"<?php echo $slug === $tab ? ' aria-current="page"' : ''; ?>>
						<span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( 'clicks' === $tab ) {
				$this->clicks->render();
			} elseif ( 'adblock' === $tab ) {
				( new AdBlockReport( $this->options ) )->render();
			} elseif ( ! $this->reports->isConfigured() ) {
				$this->notConnected();
			} else {
				match ( $tab ) {
					'top'     => $this->renderTop(),
					'sources' => $this->renderSources(),
					'ai'      => $this->renderAi(),
					default   => $this->renderLiveTab(),
				};
			}
			?>
		</div>
		<?php
	}

	private function notConnected(): void {
		echo '<div class="pa-card"><p>' . esc_html__( 'Google Analytics isn\'t connected yet, so there is nothing to show here.', 'precision-analytics' ) . '</p>';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=precision-analytics&tab=reporting' ) ) . '">' . esc_html__( 'Connect GA4 in Settings → Reporting', 'precision-analytics' ) . '</a></p>';
		} else {
			echo '<p class="description">' . esc_html__( 'An administrator can connect it in Precision Analytics → Settings → Reporting.', 'precision-analytics' ) . '</p>';
		}
		echo '</div>';
	}

	// --- Live -------------------------------------------------------------

	private function renderLiveTab(): void {
		echo '<p id="pa-live-status" class="pa-live-status pa-warn" role="status"></p>'; // Outside the refreshed box: announced when its text changes.
		echo '<div class="pa-card" id="pa-live">';
		$this->renderLive( $this->explorer->live() );
		echo '</div>';
		self::liveScript( 'pa-live', false, false );
	}

	/**
	 * Keep a Live box current: every minute while it is on screen (a hidden
	 * or collapsed widget and a background tab don't poll), straight away on
	 * coming back after a minute, and never two requests at once. $now: load
	 * immediately (the dashboard widget starts empty so the dashboard never
	 * waits). A refresh that fails says so above the last figures; an expired
	 * session stops polling and asks for a reload; "stop" from the server
	 * (reporting turned off) ends polling. Times are on the site's clock and
	 * ages by the server's (the browser's clock may be off). Only the status
	 * line is a live region, so screen readers aren't read the whole panel
	 * every minute.
	 */
	public static function liveScript( string $box_id, bool $compact, bool $now ): void {
		$tz     = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : '';
		$config = [
			'url'     => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::LIVE_NONCE ),
			'box'     => $box_id,
			'compact' => $compact ? '1' : '',
			'now'     => $now,
			'tz'      => 1 === preg_match( '#^(UTC|[A-Za-z]+/[A-Za-z0-9_+/-]+)$#', $tz ) ? $tz : '',
			/* translators: %s: a time of day. */
			'failed'  => __( 'Couldn’t refresh at %s — showing the last figures.', 'precision-analytics' ),
			/* translators: %s: a time of day. */
			'first'   => __( 'Couldn’t load the live figures at %s — trying again every minute.', 'precision-analytics' ),
			'expired' => __( 'This page has expired, so the live figures have stopped updating.', 'precision-analytics' ),
			'reload'  => __( 'Reload to resume', 'precision-analytics' ),
			/* translators: %s: a time of day. */
			'old'     => __( 'These figures are from %s.', 'precision-analytics' ),
		];
		wp_print_inline_script_tag(
			'(function(){var c=' . wp_json_encode( $config ) . ',box=document.getElementById(c.box);if(!box||!window.fetch)return;'
			. 'var last=c.now?0:Date.now(),busy=false,stopped=false,loaded=!c.now,timer=null,rendered=Date.now();'
			// The status line: one live region, present (empty) before anything is said in it.
			. 'var st=document.getElementById(c.box+"-status");if(!st){st=document.createElement("p");st.id=c.box+"-status";st.className="pa-live-status pa-warn";st.setAttribute("role","status");box.parentNode.insertBefore(st,box);}'
			. 'function shown(){return document.visibilityState==="visible"&&box.offsetParent!==null;}'
			. 'function when(){var o={hour:"numeric",minute:"2-digit"};if(c.tz){o.timeZone=c.tz;}try{return new Date().toLocaleTimeString([],o);}catch(e){return new Date().toLocaleTimeString([],{hour:"numeric",minute:"2-digit"});}}'
			. 'function status(msg,reload){st.textContent=msg;'
			. 'if(reload){var a=document.createElement("a");a.href="#";a.textContent=c.reload;a.addEventListener("click",function(e){e.preventDefault();window.location.reload();});st.appendChild(document.createTextNode(" "));st.appendChild(a);}}'
			. 'function halt(){stopped=true;if(timer){clearInterval(timer);timer=null;}}'
			// "Showing the last figures" only when there are figures on screen.
			. 'function fail(){if(!loaded){box.textContent="";}status((box.querySelector("[data-fetched]")?c.failed:c.first).replace("%s",when()));}'
			. 'function load(){if(busy||stopped)return;busy=true;last=Date.now();'
			. 'var b=new URLSearchParams({action:"precision_analytics_live",_ajax_nonce:c.nonce,compact:c.compact});'
			. 'fetch(c.url,{method:"POST",credentials:"same-origin",body:b}).then(function(r){return r.text().then(function(t){return{status:r.status,text:t};});}).then(function(res){busy=false;var j=null;'
			. 'try{j=JSON.parse(res.text);}catch(e){j=null;}'
			. 'if(j&&j.success===true&&j.data&&typeof j.data.html==="string"){box.innerHTML=j.data.html;rendered=Date.now();loaded=true;var m=old();if(st.textContent!==m){st.textContent=m;}if(j.data.stop){halt();}return;}'
			. 'if(res.status===400||res.status===403||res.text==="-1"||res.text==="0"){if(!loaded){box.textContent="";}halt();status(c.expired,true);return;}'
			. 'fail();}).catch(function(){busy=false;fail();});}'
			// "These figures are from …" while the figures on screen are over five minutes old — by the server's
			// clock (its time when they were drawn plus the time since), so a fast or slow browser clock doesn't matter.
			. 'function old(){var f=box.querySelector("[data-fetched]");if(!f)return "";var now=Number(f.getAttribute("data-now"))+(Date.now()-rendered)/1000;'
			. 'return now-Number(f.getAttribute("data-fetched"))>300?c.old.replace("%s",f.getAttribute("data-fetched-label")||""):"";}'
			. 'function check(){if(st.textContent)return;var m=old();if(m){status(m);}}'
			. 'function tick(){if(stopped)return;if(shown()&&Date.now()-last>=55000){load();}check();}'
			. 'if(c.now&&shown()){load();}'
			. 'timer=setInterval(tick,60000);'
			. 'function wake(){if(!stopped&&shown()&&(!loaded||Date.now()-last>60000)){load();}}'
			. 'document.addEventListener("visibilitychange",wake);'
			. 'if(window.jQuery){window.jQuery(document).on("postbox-toggled",wake);}})();'
		);
	}

	public function handleLive(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_send_json_error( [], 403 );
		}
		check_ajax_referer( self::LIVE_NONCE );
		$compact = ! empty( $_POST['compact'] );
		// Turned off since the page loaded: answer without asking Google, and stop polling.
		if ( ! $this->reports->isConfigured() || ( $compact && ! $this->options->bool( 'reporting.widget_enabled' ) ) ) {
			wp_send_json_success(
				[
					'html' => '<p class="description">' . esc_html__( 'Live figures are turned off.', 'precision-analytics' ) . '</p>',
					'stop' => true,
				]
			);
		}
		ob_start();
		$this->renderLive( $this->explorer->live(), $compact );
		$html = (string) ob_get_clean();
		( new LiveTally( $this->reports, $this->explorer ) )->maybePoll(); // Someone is watching: keep the Views top-up current.
		wp_send_json_success( [ 'html' => $html ] );
	}

	/**
	 * The Live panel. $compact (the dashboard widget): ten pages and a link
	 * to the full report.
	 *
	 * @param array{data:mixed,notes:string[],fetched:int,error:?WP_Error,stale:bool} $result
	 */
	public function renderLive( array $result, bool $compact = false ): void {
		$this->problem( $result );
		$data = $result['data'];
		if ( ! is_array( $data ) ) {
			return;
		}
		$pages = array_slice( (array) $data['pages'], 0, $compact ? 10 : 15 );
		echo '<div class="pa-live-head"><p class="pa-big"><strong>' . esc_html( number_format_i18n( (int) $data['active'] ) ) . '</strong> '
			. esc_html__( 'active users in the last 30 minutes', 'precision-analytics' ) . '</p>';
		echo self::bars( array_reverse( array_map( 'intval', (array) $data['minutes'] ) ), __( 'Active users per minute, oldest on the left', 'precision-analytics' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from integers and esc_attr().
		echo '</div>';

		echo '<div class="pa-grid">';
		echo '<div><h3>' . esc_html__( 'Pages being read now', 'precision-analytics' ) . '</h3>';
		if ( ! $pages ) {
			echo '<p class="description">' . esc_html__( 'No articles being read right now.', 'precision-analytics' ) . '</p>';
		} else {
			echo '<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th scope="col">' . esc_html__( 'Page title', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Users', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Views', 'precision-analytics' ) . '</th></tr></thead><tbody>';
			foreach ( $pages as $page ) {
				$title = '' !== ( $page['url'] ?? '' ) ? '<a href="' . esc_url( $page['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $page['title'] ) . '</a>' : esc_html( $page['title'] );
				echo '<tr><td>' . $title . '</td><td class="num">' . esc_html( number_format_i18n( $page['users'] ) ) . '</td><td class="num">' . esc_html( number_format_i18n( $page['views'] ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $title is built with esc_url()/esc_html() above.
			}
			echo '</tbody></table></div>';
		}
		echo '</div><div>';
		echo '<h3>' . esc_html__( 'Devices', 'precision-analytics' ) . '</h3>';
		self::shares( (array) $data['devices'], (int) $data['active'] );
		echo '<h3>' . esc_html__( 'Countries', 'precision-analytics' ) . '</h3>';
		self::shares( (array) $data['countries'], (int) $data['active'] );
		echo '</div></div>';
		$this->foot( $result, $compact ? __( 'Refreshes every minute.', 'precision-analytics' ) : __( 'Refreshes every minute while this tab is open.', 'precision-analytics' ) );
		if ( $compact ) {
			echo '<p><a href="' . esc_url( self::url( 'live' ) ) . '">' . esc_html__( 'All reports →', 'precision-analytics' ) . '</a></p>';
		}
	}

	// --- Top posts --------------------------------------------------------

	private function renderTop(): void {
		$labels = [
			'6h'        => __( 'Last 6 hours', 'precision-analytics' ),
			'today'     => __( 'Today', 'precision-analytics' ),
			'yesterday' => __( 'Yesterday', 'precision-analytics' ),
			'7d'        => __( 'Last 7 days', 'precision-analytics' ),
			'30d'       => __( 'Last 30 days', 'precision-analytics' ),
		];
		$range  = self::rangeArg( Explorer::TOP_RANGES, '6h' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$source = isset( $_GET['source'] ) && 'counter' === sanitize_key( wp_unslash( $_GET['source'] ) ) ? 'counter' : 'google';

		echo '<div class="pa-card">';
		self::rangeNav( 'top', $labels, $range, 'counter' === $source ? [ 'source' => 'counter' ] : [] );
		$this->sourceNav( $range, $source );
		if ( 'counter' === $source ) {
			$this->renderTopCounter( $range );
			echo '</div>';
			return;
		}

		( new LiveTally( $this->reports, $this->explorer ) )->maybePoll(); // Usually done by cron every five minutes.
		$result = $this->explorer->topPosts( $range );
		$data   = is_array( $result['data'] ) ? $result['data'] : null;
		// Live views from where Google's figures end — but not from before the range starts ("Today" after midnight).
		$through = (int) ( $data['through'] ?? 0 );
		$since   = $through > 0 ? max( $through, (int) ( $data['from'] ?? 0 ) ) : 0;
		$this->problem( $result );
		if ( '6h' === $range ) {
			$this->recentCaption( $data );
		} else {
			$this->dayNotes( $range, $result );
		}
		$live  = null !== $data ? TopPosts::live( $since ) : [];
		$types = TopPosts::postTypes();
		$rows  = null !== $data ? TopPosts::merge( $this->explorer->withPosts( (array) $data['rows'], 100, $types ), $live, 20, $types ) : [];
		if ( ! $rows ) {
			echo null !== $data ? '<p>' . esc_html__( 'No views in this range yet.', 'precision-analytics' ) . '</p>' : '';
		} else {
			echo '<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th scope="col" class="rank">#</th><th scope="col">' . esc_html__( 'Post', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Views', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Users', 'precision-analytics' ) . '</th><th scope="col" class="num pa-hide-sm">' . esc_html__( 'Avg. engagement', 'precision-analytics' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $i => $row ) {
				$added = (int) ( $row['live'] ?? 0 );
				$tip   = $added > 0 ? sprintf(
					/* translators: 1: a number of views, 2: a number of views, 3: date and/or time. */
					__( '%1$s from Google\'s processed figures and %2$s from its live report since %3$s', 'precision-analytics' ),
					number_format_i18n( (int) $row['views'] - $added ),
					number_format_i18n( $added ),
					self::when( $since )
				) : '';
				echo '<tr><td class="rank">' . esc_html( (string) ( $i + 1 ) ) . '</td><td>';
				$this->pageCell( $row );
				echo '</td><td class="num"' . ( '' !== $tip ? ' title="' . esc_attr( $tip ) . '"' : '' ) . '>' . esc_html( number_format_i18n( (int) $row['views'] ) ) . ( $added > 0 ? '<span class="pa-live-mark" aria-hidden="true">+</span><span class="screen-reader-text"> (' . esc_html( $tip ) . ')</span>' : '' ) . '</td>'
					. ( empty( $row['google'] ) ? '<td class="num">—</td><td class="num pa-hide-sm">—</td>' : '<td class="num">' . esc_html( number_format_i18n( (int) $row['users'] ) ) . '</td><td class="num pa-hide-sm">' . esc_html( self::duration( (float) $row['engagement'] ) ) . '</td>' )
					. '</tr>';
			}
			echo '</tbody></table></div>';
		}
		$this->liveNote( (int) array_sum( array_column( $rows, 'live' ) ), $since );
		$this->foot( $result );
		echo '</div>';
	}

	/** "Google Analytics" (its figures, topped up from its live report) or "This site's counter". */
	private function sourceNav( string $range, string $source ): void {
		echo '<nav class="pa-source" aria-label="' . esc_attr__( 'Source', 'precision-analytics' ) . '"><span class="pa-source-label">' . esc_html__( 'Source:', 'precision-analytics' ) . '</span>';
		foreach ( [ 'google' => __( 'Google Analytics', 'precision-analytics' ), 'counter' => __( 'This site\'s counter', 'precision-analytics' ) ] as $value => $label ) {
			$args = [ 'range' => $range ] + ( 'counter' === $value ? [ 'source' => 'counter' ] : [] );
			echo '<a href="' . esc_url( self::url( 'top', $args ) ) . '" class="' . ( $value === $source ? 'is-active' : '' ) . '"' . ( $value === $source ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Under the table: how many views Google's live report added to the
	 * posts listed ($added), and from when; and a warning when the live
	 * report hasn't been checked lately (cron not running), so the newest
	 * views are missing. $since: where the top-up starts (0: none).
	 */
	private function liveNote( int $added, int $since ): void {
		if ( $since <= 0 ) {
			return;
		}
		if ( $added > 0 ) {
			echo '<p class="description pa-live-note">' . esc_html(
				sprintf(
					/* translators: 1: a number of views, 2: date and/or time. */
					_n( 'Views marked + include %1$s view from Google\'s live report since %2$s, which its processed figures don\'t include yet. Users and engagement are from the processed figures only.', 'Views marked + include %1$s views from Google\'s live report since %2$s, which its processed figures don\'t include yet. Users and engagement are from the processed figures only.', $added, 'precision-analytics' ),
					number_format_i18n( $added ),
					self::when( $since )
				)
			) . '</p>';
		}
		$polled = LiveTally::polled();
		if ( time() - $polled > 900 && $since < time() - 900 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				$polled > 0
					/* translators: %s: date and/or time. */
					? sprintf( __( 'Google\'s live report was last checked %s, so views since then are missing. It is checked every five minutes by WP-Cron.', 'precision-analytics' ), self::when( $polled ) )
					: __( 'Google\'s live report hasn\'t been checked yet, so views Google hasn\'t processed are missing. It is checked every five minutes by WP-Cron.', 'precision-analytics' )
			) . '</p></div>';
		}
	}

	/**
	 * The "Last 6 hours" caption: the window (up to now), and how much of it
	 * Google's processed figures cover — on a busy property they can be
	 * hours behind, and its live report covers the rest.
	 *
	 * @param array<string,mixed>|null $data recentTop() data.
	 */
	private function recentCaption( ?array $data ): void {
		if ( null === $data ) {
			return;
		}
		$from    = (int) $data['from'];
		$through = (int) $data['through'];
		$fmt     = wp_date( 'Y-m-d', $from ) === wp_date( 'Y-m-d' ) ? (string) get_option( 'time_format', 'g:i a' ) : self::dateTimeFormat();
		$tfmt    = wp_date( 'Y-m-d', $through ) === wp_date( 'Y-m-d' ) ? (string) get_option( 'time_format', 'g:i a' ) : self::dateTimeFormat();
		$text    = $data['hours']
			? sprintf(
				/* translators: 1: start time, 2: time. */
				__( '%1$s until now. Google\'s processed figures cover up to %2$s; the views since come from its live report.', 'precision-analytics' ),
				wp_date( $fmt, $from ),
				wp_date( $tfmt, $through )
			)
			: sprintf(
				/* translators: 1: start time, 2: time. */
				__( '%1$s until now. Google hasn\'t processed any of these hours yet (its figures end at %2$s), so these views come from its live report.', 'precision-analytics' ),
				wp_date( $fmt, $from ),
				wp_date( $tfmt, (int) ( $this->explorer->dataThrough() ?? $from ) )
			);
		echo '<p class="pa-hours">' . esc_html( $text ) . '</p>';
		$this->hostShareNotice( $data );
	}

	/**
	 * Top posts from the site view counter: views only (estimates from its
	 * sampling), minutes old, over the same ranges.
	 */
	private function renderTopCounter( string $range ): void {
		if ( ! $this->options->bool( 'counter.enabled' ) || ! class_exists( \OrchardGrove\PrecisionAnalytics\Counter\Store::class ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The site view counter is off. Turn it on under Settings → Reporting to see its count here.', 'precision-analytics' ) . '</p></div>';
			return;
		}
		$now        = time();
		[ $from, $to ] = TopPosts::counterRange( $range, $now, (string) get_option( Reports::TIME_ZONE_OPTION, '' ) );
		$views      = TopPosts::counter( $from, $to );
		$rate       = Counter::rate( $this->options );
		$fmt        = static fn( int $t ): string => wp_date( wp_date( 'Y-m-d', $t ) === wp_date( 'Y-m-d', $now ) ? (string) get_option( 'time_format', 'g:i a' ) : self::dateTimeFormat(), $t );
		$when = null === $to
			/* translators: %s: start time. */
			? sprintf( __( '%s until now', 'precision-analytics' ), $fmt( $from ) )
			/* translators: 1: start time, 2: end time. */
			: sprintf( __( '%1$s – %2$s', 'precision-analytics' ), $fmt( $from ), $fmt( $to ) );
		$text = $rate > 1
			? sprintf(
				/* translators: 1: a time span ("9:00 am until now"), 2: a number (1 in N views). */
				__( '%1$s, from this site\'s own count: 1 in %2$s views is counted and stands for that many, so these are estimates. Minutes old, and it counts readers Google doesn\'t see (those blocking its tag, for example).', 'precision-analytics' ),
				$when,
				number_format_i18n( $rate )
			)
			: sprintf(
				/* translators: %s: a time span ("9:00 am until now"). */
				__( '%s, from this site\'s own count of every view. Minutes old, and it counts readers Google doesn\'t see (those blocking its tag, for example).', 'precision-analytics' ),
				$when
			);
		echo '<p class="pa-hours">' . esc_html( $text ) . '</p>';
		if ( '6h' !== $range ) {
			$this->dayNotes( $range, [ 'tz' => (string) get_option( Reports::TIME_ZONE_OPTION, '' ) ] ); // Its days are Google's, so the two sources line up.
		}
		$rows  = [];
		$types = TopPosts::postTypes();
		foreach ( $views as $id => $count ) {
			$post = Explorer::publicPost( (int) $id );
			if ( null !== $post && in_array( $post->post_type, $types, true ) ) {
				$rows[] = [ 'post' => $post, 'views' => (int) $count, 'url' => (string) get_permalink( $post ), 'title' => '', 'path' => '' ];
			}
			if ( count( $rows ) >= 20 ) {
				break;
			}
		}
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No views counted in this range yet.', 'precision-analytics' ) . '</p>';
			return;
		}
		echo '<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th scope="col" class="rank">#</th><th scope="col">' . esc_html__( 'Post', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html( $rate > 1 ? __( 'Views (estimated)', 'precision-analytics' ) : __( 'Views', 'precision-analytics' ) ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $i => $row ) {
			echo '<tr><td class="rank">' . esc_html( (string) ( $i + 1 ) ) . '</td><td>';
			$this->pageCell( $row );
			echo '</td><td class="num">' . esc_html( number_format_i18n( $row['views'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	// --- Traffic sources --------------------------------------------------

	private function renderSources(): void {
		$labels = [
			'6h'        => __( 'Last 6 hours', 'precision-analytics' ),
			'today'     => __( 'Today', 'precision-analytics' ),
			'yesterday' => __( 'Yesterday', 'precision-analytics' ),
			'7d'        => __( 'Last 7 days', 'precision-analytics' ),
			'30d'       => __( 'Last 30 days', 'precision-analytics' ),
		];
		$range  = self::rangeArg( Explorer::SOURCE_RANGES, '6h' );
		$result = $this->explorer->sources( $range );
		$data   = is_array( $result['data'] ) ? $result['data'] : null;

		echo '<div class="pa-card">';
		self::rangeNav( 'sources', $labels, $range );
		$this->problem( $result );
		if ( '6h' === $range ) {
			$this->hoursCaption( $data ); // The hours these tables were fetched for.
		} else {
			$this->dayNotes( $range, $result );
		}
		if ( null !== $data ) {
			echo '<div class="pa-grid pa-grid--two">';
			foreach (
				[
					'channels'  => __( 'Channels', 'precision-analytics' ),
					'referrers' => __( 'Sources / medium', 'precision-analytics' ),
					'devices'   => __( 'Devices', 'precision-analytics' ),
					'countries' => __( 'Countries', 'precision-analytics' ),
				] as $key => $title
			) {
				echo '<div><h3>' . esc_html( $title ) . '</h3>';
				$this->breakdown( (array) ( $data[ $key ]['rows'] ?? [] ) );
				echo '</div>';
			}
			echo '</div>';
		}
		$this->foot( $result );
		echo '</div>';
	}

	/** @param array<int,array{name:string,sessions:int,users:int,views:int,share:float}> $rows */
	private function breakdown( array $rows ): void {
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'No sessions in this range.', 'precision-analytics' ) . '</p>';
			return;
		}
		echo '<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Name', 'precision-analytics' ) . '</span></th><th scope="col" class="num">' . esc_html__( 'Sessions', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Users', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Views', 'precision-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$pct = round( $row['share'] * 100, 1 );
			echo '<tr><td><span class="pa-bar-label">' . esc_html( '' !== $row['name'] ? $row['name'] : __( '(not set)', 'precision-analytics' ) ) . '</span>'
				. '<span class="pa-bar" title="' . esc_attr( number_format_i18n( $pct, 1 ) . '%' ) . '"><span style="width:' . esc_attr( (string) min( 100, $pct ) ) . '%"></span></span></td>'
				. '<td class="num">' . esc_html( number_format_i18n( $row['sessions'] ) ) . '</td><td class="num">' . esc_html( number_format_i18n( $row['users'] ) ) . '</td><td class="num">' . esc_html( number_format_i18n( $row['views'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	// --- AI readers -------------------------------------------------------

	/**
	 * Readers sent by AI services (see AiSources): how many and what share,
	 * day by day, against the period before, by service, and the posts they
	 * land on. ?service= narrows the figures to one service (its own page).
	 */
	private function renderAi(): void {
		$labels  = [
			'7d'  => __( 'Last 7 days', 'precision-analytics' ),
			'30d' => __( 'Last 30 days', 'precision-analytics' ),
			'90d' => __( 'Last 90 days', 'precision-analytics' ),
		];
		$range   = self::rangeArg( Explorer::AI_RANGES, '30d' );
		$result  = $this->explorer->aiReaders( $range );
		$data    = is_array( $result['data'] ) ? $result['data'] : null;
		$service = null !== $data ? self::aiService( $data ) : null;
		$shown   = $result;

		echo '<div class="pa-card">';
		self::rangeNav( 'ai', $labels, $range, null !== $service ? [ 'service' => (string) $service['name'] ] : [] );
		$this->problem( $result );
		$this->dayNotes( $range, $result );
		if ( null !== $data ) {
			$one = null;
			if ( null !== $service ) {
				// Every source it had in either period, so its own comparison matches its row's.
				$shown = $this->explorer->aiReaders( $range, (array) ( $service['every'] ?? $service['sources'] ), (string) $service['name'] );
				$this->problem( $shown );
				$one = is_array( $shown['data'] ) ? $shown['data'] : null;
			}
			$this->aiBody( $data, $one, null !== $service ? (string) $service['name'] : '', $range );
		}
		$this->foot( $shown );
		echo '</div>';
	}

	/**
	 * The service ?service= names, if it is one of this range's.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>|null
	 */
	private static function aiService( array $data ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$name = isset( $_GET['service'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['service'] ) ) : '';
		if ( '' === $name ) {
			return null;
		}
		foreach ( (array) ( $data['services'] ?? [] ) as $row ) {
			if ( $name === (string) $row['name'] && ! empty( $row['sources'] ) ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed>      $all     AiSources::summarize() for every AI service.
	 * @param array<string,mixed>|null $one     The same for $service alone (null: not asked, or Google couldn't answer).
	 * @param string                   $service '' for every service.
	 */
	private function aiBody( array $all, ?array $one, string $service, string $range ): void {
		$data = '' !== $service ? $one : $all;
		if ( '' !== $service ) {
			echo '<p class="pa-ai-crumb"><a href="' . esc_url( self::url( 'ai', [ 'range' => $range ] ) ) . '">' . esc_html__( '← All AI services', 'precision-analytics' ) . '</a></p>';
		}
		if ( null !== $data ) {
			$this->aiFigures( $data, $service );
		}

		echo '<div class="pa-grid pa-grid--two"><div><h3>' . esc_html__( 'By service', 'precision-analytics' ) . '</h3>';
		$this->aiServices( $all, $service, $range );
		echo '</div><div>';
		if ( null !== $data && (int) $data['sessions'] > 0 ) {
			$this->aiPosts( $data, $service );
		}
		echo '</div></div>';
	}

	/**
	 * The headline, what is counted, and the chart.
	 *
	 * @param array<string,mixed> $data
	 */
	private function aiFigures( array $data, string $service ): void {
		$sessions = (int) $data['sessions'];
		$users    = (int) $data['users'];
		echo '<p class="pa-click-total"><strong>' . esc_html( number_format_i18n( $sessions ) ) . '</strong> ' . esc_html(
			'' !== $service
				/* translators: %s: an AI service, e.g. ChatGPT. */
				? sprintf( _n( 'session from %s', 'sessions from %s', $sessions, 'precision-analytics' ), $service )
				: _n( 'session from AI services', 'sessions from AI services', $sessions, 'precision-analytics' )
		);
		if ( $sessions > 0 ) {
			echo ' · <strong>' . esc_html( AiSources::percent( (int) $data['in_days'], (int) $data['all'] ) ) . '</strong> ' . esc_html__( 'of all sessions', 'precision-analytics' );
			if ( $users > 0 ) {
				echo ' · <strong>' . esc_html( number_format_i18n( $users ) ) . '</strong> ' . esc_html( _n( 'user', 'users', $users, 'precision-analytics' ) );
			}
			echo ' · <strong>' . esc_html( number_format_i18n( (int) $data['views'] ) ) . '</strong> ' . esc_html( _n( 'view', 'views', (int) $data['views'], 'precision-analytics' ) );
		}
		$change = AiSources::change( (int) $data['before']['sessions'], (int) $data['now']['sessions'] );
		if ( '' !== $change ) {
			$days = (int) $data['compare_days'];
			$tip  = sprintf(
				/* translators: 1: a number of days, 2: sessions in them, 3: sessions in as many days before them. */
				_n( 'The last whole day (%2$s sessions) against the day before it (%3$s). Today, still under way, is left out of both.', 'The last %1$s whole days (%2$s sessions) against the %1$s days before them (%3$s). Today, still under way, is left out of both.', $days, 'precision-analytics' ),
				number_format_i18n( $days ),
				number_format_i18n( (int) $data['now']['sessions'] ),
				number_format_i18n( (int) $data['before']['sessions'] )
			);
			echo ' · <strong title="' . esc_attr( $tip ) . '">' . esc_html( $change ) . '</strong> ' . esc_html__( 'on the period before', 'precision-analytics' ) . '<span class="screen-reader-text"> (' . esc_html( $tip ) . ')</span>';
		}
		echo '</p>';
		if ( '' === $service ) {
			echo '<p class="description">' . esc_html__( 'Visits that began with a click in an answer from ChatGPT, Copilot, Gemini, Perplexity and other AI services: Google Analytics\' "AI Assistant" channel, plus AI services it files under Referral (adjust the list under Settings → Reporting). A visit from an AI app that passes on no link counts as Direct, and a click from Google\'s own AI answers (AI Overviews, AI Mode) as Organic Search, so neither is here: these are the visits Google can attribute to an AI service.', 'precision-analytics' ) . '</p>';
		}
		if ( $sessions <= 0 ) {
			echo '<p>' . esc_html( '' !== $service ? __( 'No sessions from this service in this range.', 'precision-analytics' ) : __( 'No sessions from AI services in this range.', 'precision-analytics' ) ) . '</p>';
			return;
		}

		$today  = (string) $data['today'];
		$values = [];
		$tips   = [];
		$rows   = [];
		foreach ( (array) $data['days'] as $day => $d ) {
			$day            = (string) $day;
			$n              = (int) $d['sessions'];
			$values[ $day ] = $n;
			$lines          = [
				LineChart::dayName( $day, $today ),
				'' !== $service
					/* translators: 1: a number of sessions, 2: an AI service. */
					? sprintf( _n( '%1$s session from %2$s', '%1$s sessions from %2$s', $n, 'precision-analytics' ), number_format_i18n( $n ), $service )
					/* translators: %s: a number of sessions. */
					: sprintf( _n( '%s session from AI services', '%s sessions from AI services', $n, 'precision-analytics' ), number_format_i18n( $n ) ),
				/* translators: %s: a percentage. */
				sprintf( __( '%s of all sessions', 'precision-analytics' ), AiSources::percent( $n, (int) $d['all'] ) ),
			];
			// The split: by service, or (on a service's page) by its sources when it has more than one.
			$split = '' !== $service ? (array) $d['sources'] : (array) $d['services'];
			if ( '' === $service || count( (array) ( $data['services'][0]['sources'] ?? [] ) ) > 1 ) {
				$shown = 0;
				$rest  = 0;
				foreach ( $split as $name => $count ) {
					if ( $shown < 5 ) {
						/* translators: 1: an AI service or source, 2: a number of sessions. */
						$lines[] = sprintf( __( '%1$s: %2$s', 'precision-analytics' ), (string) $name, number_format_i18n( (int) $count ) );
						++$shown;
					} else {
						$rest += (int) $count;
					}
				}
				if ( $rest > 0 ) {
					/* translators: %s: a number of sessions. */
					$lines[] = sprintf( __( 'Others: %s', 'precision-analytics' ), number_format_i18n( $rest ) );
				}
			}
			$tips[ $day ] = implode( "\n", $lines );
			$rows[ $day ] = [ number_format_i18n( $n ), number_format_i18n( (int) $d['all'] ), AiSources::percent( $n, (int) $d['all'] ) ];
		}
		echo LineChart::render( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes.
			'' !== $service
				/* translators: %s: an AI service. */
				? sprintf( __( 'Sessions from %s per day', 'precision-analytics' ), $service )
				: __( 'Sessions from AI services per day', 'precision-analytics' ),
			$values,
			$tips,
			$today,
			__( 'Google can take a day or two to finish a day\'s figures, so the latest days may still rise.', 'precision-analytics' ),
			[ __( 'Day', 'precision-analytics' ), '' !== $service ? $service : __( 'From AI services', 'precision-analytics' ), __( 'All sessions', 'precision-analytics' ), __( 'Share', 'precision-analytics' ) ],
			$rows
		);
	}

	/**
	 * Every service in the range, each a link to its own figures, with its
	 * change on the period before.
	 *
	 * @param array<string,mixed> $all
	 */
	private function aiServices( array $all, string $current, string $range ): void {
		$services = (array) $all['services'];
		if ( ! $services ) {
			echo '<p class="description">' . esc_html__( 'None in this range.', 'precision-analytics' ) . '</p>';
			return;
		}
		echo '<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th scope="col">' . esc_html__( 'Service', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Sessions', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Change', 'precision-analytics' ) . '</th><th scope="col" class="num pa-hide-sm">' . esc_html__( 'Views', 'precision-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $services as $row ) {
			$name   = (string) $row['name'];
			$on     = $name === $current;
			$pct    = round( (float) $row['share'] * 100, 1 );
			$change = AiSources::change( (int) $row['before'], (int) $row['now'] );
			$link   = '<a href="' . esc_url( self::url( 'ai', [ 'range' => $range, 'service' => $name ] ) ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $name ) . '</a>';
			echo '<tr' . ( $on ? ' class="is-current"' : '' ) . '><td><span class="pa-bar-label">' . $link . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link is escaped above.
				. '<span class="pa-ai-sources">' . esc_html( implode( ', ', (array) $row['sources'] ) ) . '</span>'
				. '<span class="pa-bar" title="' . esc_attr( number_format_i18n( $pct, 1 ) . '%' ) . '"><span style="width:' . esc_attr( (string) min( 100, $pct ) ) . '%"></span></span></td>'
				. '<td class="num">' . esc_html( number_format_i18n( (int) $row['sessions'] ) ) . '</td>'
				. '<td class="num"' . ( '' !== $change ? ' title="' . esc_attr(
					sprintf(
						/* translators: 1: sessions in the last whole days, 2: sessions in as many days before. */
						__( '%1$s against %2$s', 'precision-analytics' ),
						number_format_i18n( (int) $row['now'] ),
						number_format_i18n( (int) $row['before'] )
					)
				) . '"' : '' ) . '>' . esc_html( '' !== $change ? $change : '—' ) . '</td>'
				. '<td class="num pa-hide-sm">' . esc_html( number_format_i18n( (int) $row['views'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="description">' . esc_html__( 'Change: the range\'s whole days against as many days before them. Pick a service for its own figures and posts.', 'precision-analytics' ) . '</p>';
	}

	/**
	 * The posts these readers landed on, and what share of their sessions
	 * the list covers.
	 *
	 * @param array<string,mixed> $data
	 */
	private function aiPosts( array $data, string $service ): void {
		echo '<h3>' . esc_html(
			'' !== $service
				/* translators: %s: an AI service. */
				? sprintf( __( 'Posts %s readers land on', 'precision-analytics' ), $service )
				: __( 'Posts they land on', 'precision-analytics' )
		) . '</h3>';
		$landing = $this->explorer->landingPosts( (array) $data['pages'], '' !== $service ? 50 : 15 );
		$posts   = $landing['posts'];
		if ( $posts ) {
			echo '<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th scope="col" class="rank">#</th><th scope="col">' . esc_html__( 'Post', 'precision-analytics' ) . '</th><th scope="col" class="num">' . esc_html__( 'Sessions', 'precision-analytics' ) . '</th><th scope="col" class="num pa-hide-sm">' . esc_html__( 'Views', 'precision-analytics' ) . '</th></tr></thead><tbody>';
			foreach ( $posts as $i => $row ) {
				echo '<tr><td class="rank">' . esc_html( (string) ( $i + 1 ) ) . '</td><td>';
				$this->pageCell( $row );
				echo '</td><td class="num">' . esc_html( number_format_i18n( (int) $row['sessions'] ) ) . '</td><td class="num pa-hide-sm">' . esc_html( number_format_i18n( (int) $row['views'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		// Where the rest began: the list never reads as the whole story.
		$total  = (int) $data['landing_total'];
		$beyond = max( 0, $total - (int) array_sum( array_column( (array) $data['pages'], 'sessions' ) ) );
		$parts  = [];
		if ( $posts ) {
			$parts[] = sprintf(
				/* translators: 1: number of posts listed, 2: their sessions, 3: share of these readers' sessions. */
				_n( 'This post: %2$s sessions, %3$s of them.', 'These %1$s posts: %2$s sessions, %3$s of them.', count( $posts ), 'precision-analytics' ),
				number_format_i18n( count( $posts ) ),
				number_format_i18n( $landing['shown'] ),
				$total > 0 && $landing['shown'] * 100 < $total ? '<1%' : number_format_i18n( (int) round( 100 * $landing['shown'] / max( 1, $total ) ) ) . '%'
			);
		}
		foreach (
			[
				/* translators: %s: a number of sessions. */
				[ $landing['more'], __( 'Other posts: %s.', 'precision-analytics' ) ],
				/* translators: %s: a number of sessions. */
				[ $landing['front'], __( 'The front page: %s.', 'precision-analytics' ) ],
				/* translators: %s: a number of sessions. */
				[ $landing['other'], __( 'Pages that aren\'t posts: %s.', 'precision-analytics' ) ],
				/* translators: %s: a number of sessions. */
				[ $beyond, __( 'Landing pages past Google\'s top 100: %s.', 'precision-analytics' ) ],
			] as [ $n, $text ]
		) {
			if ( (int) $n > 0 ) {
				$parts[] = sprintf( $text, number_format_i18n( (int) $n ) );
			}
		}
		if ( $parts ) {
			echo '<p class="description pa-ai-cover">' . esc_html( implode( ' ', $parts ) ) . '</p>';
		}
	}

	// --- Shared pieces ----------------------------------------------------

	/** @param array<string,mixed> $row A withPosts() row. */
	private function pageCell( array $row ): void {
		$post  = $row['post'];
		$title = $post ? get_the_title( $post ) : (string) $row['title'];
		$title = '' !== $title ? $title : (string) $row['path'];
		$url   = (string) ( $row['url'] ?? '' );
		echo '' !== $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $title ) . '</a>' : esc_html( $title );
		if ( $post ) {
			$meta = Explorer::authorName( $post ) . ' · ' . get_the_date( '', $post );
			echo ' <span class="pa-click-meta">' . esc_html( $meta ) . '</span>';
		} else {
			echo ' <span class="pa-click-meta">' . esc_html( (string) $row['path'] ) . '</span>';
		}
	}

	/**
	 * The "Last 6 hours" window, on the site's clock (like "Updated"): the
	 * real hours GA4's labels cover, with the date when it isn't today, and a
	 * warning when Google's hourly data has fallen far behind.
	 *
	 * @param array<string,mixed>|null $data A copy with 'anchor', 'timezone' (and 'hours').
	 */
	private function hoursCaption( ?array $data ): void {
		if ( null === $data || empty( $data['anchor'] ) ) {
			return;
		}
		$tz     = (string) ( $data['timezone'] ?? '' );
		$anchor = (string) $data['anchor'];
		$hours  = is_array( $data['hours'] ?? null ) && $data['hours'] ? array_values( $data['hours'] ) : Explorer::hoursBack( $anchor, 0, Explorer::RECENT_HOURS, $tz );
		$from   = Explorer::hourStart( (string) $hours[ count( $hours ) - 1 ], $tz );
		$to     = Explorer::hourStart( $anchor, $tz );
		if ( null === $from || null === $to ) {
			return;
		}
		$to += Explorer::isRepeatedHour( $anchor, $tz ) ? 7200 : 3600; // A fall-back label holds two hours.
		$now = time();
		$end = min( $to, $now );
		$fmt = wp_date( 'Y-m-d', $end ) === wp_date( 'Y-m-d', $now ) ? (string) get_option( 'time_format', 'g:i a' ) : self::dateTimeFormat();
		echo '<p class="pa-hours">' . esc_html(
			sprintf(
				/* translators: 1: start time, 2: end time. */
				__( '%1$s – %2$s. Google\'s hourly figures run a little behind; the newest hour may still be filling in.', 'precision-analytics' ),
				wp_date( $fmt, $from ),
				wp_date( $fmt, $end )
			)
		) . '</p>';
		$behind = (int) floor( ( $now - $to ) / 3600 );
		if ( $behind >= 8 ) {
			/* translators: %d: hours. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( _n( 'Google\'s hourly data is %d hour behind.', 'Google\'s hourly data is %d hours behind.', $behind, 'precision-analytics' ), $behind ) ) . '</p></div>';
		}
		$this->hostShareNotice( $data );
	}

	/**
	 * The property is busy but almost none of it is on this site's hostname:
	 * a staging copy sharing the live property, most likely (administrators only).
	 *
	 * @param array<string,mixed>|null $data A recentHours() copy.
	 */
	private function hostShareNotice( ?array $data ): void {
		$share = is_array( $data ) ? ( $data['host_share'] ?? null ) : null;
		if ( is_numeric( $share ) && (float) $share < 0.01 && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: this site's hostname. */
					__( 'Almost none of this GA4 property\'s traffic in these hours was on %s, so these figures are tiny. If this is a staging copy that shares the live site\'s property, untick "Only this site\'s hostname" in Settings → Reporting.', 'precision-analytics' ),
					(string) wp_parse_url( (string) home_url(), PHP_URL_HOST )
				)
			) . '</p></div>';
		}
	}

	/**
	 * Notes for day ranges: when the GA4 property's days don't follow the
	 * site's clock. (An unfinished "Yesterday" says so in its own notes.)
	 *
	 * @param array{tz?:string} $result
	 */
	private function dayNotes( string $range, array $result ): void {
		$tz = (string) ( $result['tz'] ?? '' );
		if ( '' !== $tz && function_exists( 'wp_timezone' ) ) {
			$at = new \DateTimeImmutable( '@' . time() );
			if ( Explorer::zone( $tz )->getOffset( $at ) !== wp_timezone()->getOffset( $at ) ) {
				/* translators: %s: time zone name. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Days follow Google Analytics\' time zone (%s).', 'precision-analytics' ), $tz ) ) . '</p>';
			}
		}
	}

	/**
	 * What a user may read of a Google error: administrators get the full
	 * fix; everyone else gets the retry-type messages, or a plain line
	 * (service-account emails, project and property IDs and setup steps
	 * are for administrators).
	 */
	public static function publicMessage( WP_Error $error ): string {
		if ( current_user_can( 'manage_options' ) ) {
			return $error->get_error_message();
		}
		return match ( $error->get_error_code() ) {
			'precision_analytics_quota', 'precision_analytics_busy', 'precision_analytics_backoff' => $error->get_error_message(),
			'http_request_failed' => __( 'Google Analytics didn\'t answer in time; try again shortly.', 'precision-analytics' ),
			default               => __( 'Google Analytics isn\'t accepting this site\'s connection right now. An administrator can check it in Precision Analytics → Settings → Reporting.', 'precision-analytics' ),
		};
	}

	/** @param array{data:mixed,notes:string[],fetched:int,error:?WP_Error,stale:bool} $result */
	private function problem( array $result ): void {
		$error = $result['error'];
		if ( ! $error instanceof WP_Error ) {
			return;
		}
		$data = $error->get_error_data();
		$link = is_array( $data ) && is_string( $data['link'] ?? null ) && current_user_can( 'manage_options' )
			? ' <a href="' . esc_url( $data['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) ( $data['link_text'] ?? $data['link'] ) ) . '</a>'
			: '';
		$lead = $result['stale']
			? __( 'Couldn\'t refresh from Google, so this is the last copy:', 'precision-analytics' )
			: __( 'Couldn\'t load this from Google:', 'precision-analytics' );
		$tail = in_array( $error->get_error_code(), [ 'precision_analytics_quota', 'precision_analytics_busy' ], true )
			? ' ' . __( 'This report tries again automatically.', 'precision-analytics' )
			: '';
		echo '<div class="notice notice-' . ( $result['stale'] ? 'warning' : 'error' ) . ' inline"><p>' . esc_html( $lead . ' ' . self::publicMessage( $error ) . $tail ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link is built with esc_url()/esc_html().
	}

	/** @param array{data:mixed,notes:string[],fetched:int,error:?WP_Error,stale:bool} $result */
	private function foot( array $result, string $extra = '' ): void {
		$notes = (array) $result['notes'];
		$note  = $this->explorer->samplingNote();
		if ( '' !== $note ) {
			$notes[] = $note;
		}
		foreach ( $notes as $text ) {
			echo '<p class="pa-note">' . esc_html( (string) $text ) . '</p>';
		}
		if ( $result['fetched'] > 0 ) {
			$age = $result['stale']
				/* translators: %s: how long ago, e.g. "2 hours". */
				? ' ' . sprintf( __( '(%s ago)', 'precision-analytics' ), human_time_diff( $result['fetched'] ) )
				: '';
			echo '<p class="pa-widget-foot description" data-fetched="' . esc_attr( (string) (int) $result['fetched'] ) . '" data-now="' . esc_attr( (string) time() ) . '" data-fetched-label="' . esc_attr( self::when( (int) $result['fetched'] ) ) . '">' . esc_html(
				sprintf(
					/* translators: %s: date and/or time. */
					__( 'Updated %s.', 'precision-analytics' ),
					self::when( (int) $result['fetched'] )
				) . $age . ( '' !== $extra ? ' ' . $extra : '' )
			) . '</p>';
		}
	}

	/** A time on the site's clock, with the date when it isn't today. */
	public static function when( int $timestamp ): string {
		return (string) wp_date( wp_date( 'Y-m-d', $timestamp ) === wp_date( 'Y-m-d' ) ? (string) get_option( 'time_format', 'g:i a' ) : self::dateTimeFormat(), $timestamp );
	}

	/**
	 * The site's date format with its time format — unless the date format
	 * already shows the time (as "M. j, Y g:i a" does), which would print
	 * the time twice.
	 */
	public static function dateTimeFormat(): string {
		$date = (string) get_option( 'date_format', 'F j, Y' );
		$bare = (string) preg_replace( '/\\\\./', '', $date ); // Escaped characters are literal text.
		return 1 === preg_match( '/[aABgGhHisuv]/', $bare ) ? $date : $date . ' ' . (string) get_option( 'time_format', 'g:i a' );
	}

	/**
	 * @param string[] $allowed
	 */
	private static function rangeArg( array $allowed, string $default ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$range = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : $default;
		return in_array( $range, $allowed, true ) ? $range : $default;
	}

	/**
	 * @param array<string,string> $labels
	 * @param array<string,string> $keep   Other query args the links keep (Top posts' source).
	 */
	private static function rangeNav( string $tab, array $labels, string $current, array $keep = [] ): void {
		echo '<nav class="pa-range" aria-label="' . esc_attr__( 'Date range', 'precision-analytics' ) . '">';
		foreach ( $labels as $value => $label ) {
			echo '<a href="' . esc_url( self::url( $tab, [ 'range' => $value ] + $keep ) ) . '" class="' . ( $value === $current ? 'is-active' : '' ) . '"' . ( $value === $current ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * A row of bars (an SVG) for a series of counts, with an accessible label.
	 *
	 * @param int[] $values
	 */
	public static function bars( array $values, string $label ): string {
		$n = count( $values );
		if ( 0 === $n ) {
			return '';
		}
		$max = max( 1, max( $values ) );
		$w   = 6;
		$gap = 2;
		$h   = 40;
		$svg = '<svg class="pa-bars" role="img" aria-label="' . esc_attr( $label ) . '" viewBox="0 0 ' . ( $n * ( $w + $gap ) ) . ' ' . $h . '" preserveAspectRatio="none">';
		foreach ( array_values( $values ) as $i => $v ) {
			$bh   = $v > 0 ? max( 1, (int) round( $v / $max * $h ) ) : 0;
			$svg .= '<rect x="' . ( $i * ( $w + $gap ) ) . '" y="' . ( $h - $bh ) . '" width="' . $w . '" height="' . $bh . '"><title>' . esc_html( number_format_i18n( $v ) ) . '</title></rect>';
		}
		return $svg . '</svg>';
	}

	/** @param array<string,int> $counts */
	private static function shares( array $counts, int $total ): void {
		if ( ! $counts ) {
			echo '<p class="description">—</p>';
			return;
		}
		echo '<ul class="pa-shares">';
		foreach ( $counts as $name => $count ) {
			$pct = $total > 0 ? round( $count / $total * 100 ) : 0;
			echo '<li><span class="pa-bar-label">' . esc_html( '' !== (string) $name ? (string) $name : __( '(not set)', 'precision-analytics' ) ) . '</span> <span class="num">' . esc_html( number_format_i18n( $count ) ) . '</span>'
				. '<span class="pa-bar"><span style="width:' . esc_attr( (string) min( 100, $pct ) ) . '%"></span></span></li>';
		}
		echo '</ul>';
	}

	/** Seconds as m:ss (or h:mm:ss). */
	public static function duration( float $seconds ): string {
		$s = (int) round( max( 0.0, $seconds ) );
		return $s >= 3600 ? sprintf( '%d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ) : sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
	}

	/**
	 * The Clicks report lived at its own page before 0.8.0; WordPress refuses
	 * that slug now, so send the visitor (and their valid filters) to the tab
	 * — only someone who can open that tab.
	 */
	public function redirectOldClicks(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a redirect of read-only filters.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ClicksReport::SLUG !== $page || ! current_user_can( self::capability() ) || ! current_user_can( ClicksReport::capability() ) ) {
			return;
		}
		$get  = static fn( string $key ): string => isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		$args = [];
		if ( in_array( $get( 'range' ), ClicksReport::PRESETS, true ) ) {
			$args['range'] = $get( 'range' );
		}
		if ( in_array( $get( 'view' ), [ 'post', 'domain' ], true ) ) {
			$args['view'] = $get( 'view' );
		}
		foreach ( [ 'from', 'to' ] as $key ) {
			$value = $get( $key );
			if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				$args[ $key ] = $value;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		wp_safe_redirect( self::url( 'clicks', $args ) );
		exit;
	}
}
