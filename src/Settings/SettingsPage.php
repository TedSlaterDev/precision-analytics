<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Settings;

use OrchardGrove\PrecisionAnalytics\Brand;
use OrchardGrove\PrecisionAnalytics\Clicks\Endpoint;
use OrchardGrove\PrecisionAnalytics\Clicks\Scope;
use OrchardGrove\PrecisionAnalytics\Clicks\Store;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockStore;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Counter\Health;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\ModuleInterface;
use OrchardGrove\PrecisionAnalytics\Reader\Trending;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\OAuthAuth;
use OrchardGrove\PrecisionAnalytics\Reporting\AdminApiClient;
use OrchardGrove\PrecisionAnalytics\Reporting\AiSources;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountAuth;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountKey;
use OrchardGrove\PrecisionAnalytics\Reporting\Cache;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Reporting\Sync;
use OrchardGrove\PrecisionAnalytics\Tracking\Dimensions;
use OrchardGrove\PrecisionAnalytics\Tracking\Gtag;

defined( 'ABSPATH' ) || exit;

/**
 * Tabbed settings page. The whole option is saved through options.php with a
 * single sanitize callback that merges each submitted tab over stored values,
 * so other tabs are never clobbered.
 */
final class SettingsPage implements ModuleInterface {

	private const GROUP = 'precision_analytics_group';
	private const PAGE  = 'precision-analytics';

	/** The Reports page the menu opens (ReportsPage::SLUG, named here so this page doesn't need that class). */
	private const REPORTS = 'precision-analytics-reports';

	/** Tabs that became sections of other tabs in 0.8.7: old tab => [tab, section anchor]. */
	public const MOVED_TABS = [
		'sampling' => [ 'general', 'pa-sampling' ],
		'consent'  => [ 'advanced', 'pa-consent' ],
	];

	/** @var array<string,string>|null Built lazily — see tabs(). */
	private ?array $tabs = null;

	/**
	 * admin-post forms whose buttons sit inside the settings form: printed
	 * after it (a form inside a form is dropped by the browser, and its
	 * fields would then go to options.php — so Save would save nothing).
	 *
	 * @var array<string,string> form id => admin-post action
	 */
	private array $later_forms = [];

	public function __construct( private Options $options ) {}

	/**
	 * Tab labels, translated on first use at render time. This class is
	 * constructed on `plugins_loaded`; translating in the constructor would
	 * trigger WordPress 6.7+'s "_load_textdomain_just_in_time was called
	 * incorrectly" notice on every admin request, because translation
	 * functions must not run before `init`.
	 *
	 * @return array<string,string>
	 */
	private function tabs(): array {
		return $this->tabs ??= [
			'general'    => __( 'General', 'precision-analytics' ),
			'attributes' => __( 'Attributes', 'precision-analytics' ),
			'reporting'  => __( 'Reporting', 'precision-analytics' ),
			'clicks'     => __( 'Clicks', 'precision-analytics' ),
			'reader'     => __( 'Reader features', 'precision-analytics' ),
			'shortcodes' => __( 'Shortcode builder', 'precision-analytics' ),
			'advanced'   => __( 'Advanced', 'precision-analytics' ),
		];
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'addMenu' ] );
		add_action( 'admin_init', [ $this, 'registerSetting' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'admin_post_precision_analytics_sync_now', [ $this, 'handleSyncNow' ] );
		add_action( 'admin_post_precision_analytics_test', [ $this, 'handleTest' ] );
		add_action( 'admin_post_precision_analytics_oauth_connect', [ $this, 'handleOauthConnect' ] );
		add_action( 'admin_post_precision_analytics_oauth_callback', [ $this, 'handleOauthCallback' ] );
		add_action( 'admin_post_precision_analytics_oauth_disconnect', [ $this, 'handleOauthDisconnect' ] );
		add_action( 'wp_ajax_precision_analytics_sa_properties', [ $this, 'handleFindProperties' ] );
		add_action( 'wp_ajax_' . DimensionCheck::ACTION, [ $this, 'handleDimensionCheck' ] );
		if ( class_exists( Health::class ) ) { // Absent while an upload is still copying files.
			add_action( 'wp_ajax_' . Health::ACTION, [ $this, 'handleCounterHealth' ] );
		}
		add_action( 'wp_ajax_' . ShortcodeBuilder::ACTION, [ new ShortcodeBuilder( $this->options ), 'handlePreview' ] );
		add_action( 'admin_post_' . ShortcodeBuilder::IMPORT_ACTION, [ new ShortcodeBuilder( $this->options ), 'handleImport' ] );
		add_action( 'admin_post_' . ShortcodeBuilder::EXTRA_ACTION, [ new ShortcodeBuilder( $this->options ), 'handleExtra' ] );
		add_filter( 'plugin_action_links_' . PRECISION_ANALYTICS_BASENAME, [ $this, 'actionLinks' ] );
	}

	/**
	 * Settings, under Reports — the menu opens Reports (ReportsPage, which
	 * registers first). Without Reports (a half-copied plugin folder skips
	 * it), Settings is the menu of its own, as before.
	 */
	public function addMenu(): void {
		if ( ! empty( $GLOBALS['admin_page_hooks'][ self::REPORTS ] ) ) {
			$hook = add_submenu_page( self::REPORTS, __( 'Precision Analytics', 'precision-analytics' ), __( 'Settings', 'precision-analytics' ), 'manage_options', self::PAGE, [ $this, 'renderPage' ] );
		} else {
			$hook = add_menu_page( __( 'Precision Analytics', 'precision-analytics' ), __( 'Precision Analytics', 'precision-analytics' ), 'manage_options', self::PAGE, [ $this, 'renderPage' ], Brand::menuIcon(), 80 );
			add_submenu_page( self::PAGE, __( 'Precision Analytics', 'precision-analytics' ), __( 'Settings', 'precision-analytics' ), 'manage_options', self::PAGE, [ $this, 'renderPage' ] );
		}
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, [ $this, 'redirectOldTabs' ] );
		}
	}

	public function registerSetting(): void {
		register_setting(
			self::GROUP,
			Options::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize' ],
				'default'           => [],
			]
		);
	}

	public function assets( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::PAGE ) ) { // toplevel_page_… on its own, precision-analytics_page_… under Reports.
			return;
		}
		wp_enqueue_style( 'precision-analytics-admin', PRECISION_ANALYTICS_URL . 'assets/admin/admin.css', [], PRECISION_ANALYTICS_VERSION );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab is showing.
		if ( isset( $_GET['tab'] ) && 'shortcodes' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) {
			wp_enqueue_style( 'precision-analytics-reader', PRECISION_ANALYTICS_URL . 'assets/front/reader.css', [], PRECISION_ANALYTICS_VERSION ); // The builder's preview.
		}
	}

	/**
	 * @param string[] $links
	 * @return string[]
	 */
	public function actionLinks( array $links ): array {
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'precision-analytics' ) . '</a>' );
		return $links;
	}

	/**
	 * Sampling and Consent were tabs until 0.8.7; they are sections of
	 * Advanced now. Old links and bookmarks land on the section.
	 */
	public function redirectOldTabs(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a redirect of a display-only value.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( isset( self::MOVED_TABS[ $tab ] ) && current_user_can( 'manage_options' ) ) {
			[ $to, $anchor ] = self::MOVED_TABS[ $tab ];
			wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'tab' => $to ], admin_url( 'admin.php' ) ) . '#' . $anchor );
			exit;
		}
	}

	public function renderPage(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab is display-only.
		$current = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		if ( isset( self::MOVED_TABS[ $current ] ) ) {
			$current = self::MOVED_TABS[ $current ][0];
		} elseif ( ! isset( $this->tabs()[ $current ] ) ) {
			$current = 'general';
		}

		$icons = [
			'general'    => 'admin-settings',
			'attributes' => 'tag',
			'reporting'  => 'chart-bar',
			'clicks'     => 'external',
			'reader'     => 'star-filled',
			'shortcodes' => 'shortcode',
			'advanced'   => 'admin-generic',
		];
		?>
		<div class="wrap pa-settings">
			<?php Brand::header( __( 'Settings', 'precision-analytics' ), __( 'Precise Google Analytics 4 — by Orchard Grove Media', 'precision-analytics' ) ); ?>

			<?php
			$this->maybeNotice();
			// "Settings saved." and messages from sanitize() (e.g. a key file
			// that was rejected). WordPress only prints these by itself on
			// pages under the Settings menu.
			settings_errors();
			?>

			<nav class="pa-tabs" aria-label="<?php esc_attr_e( 'Precision Analytics settings', 'precision-analytics' ); ?>">
				<?php foreach ( $this->tabs() as $slug => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => $slug ], admin_url( 'admin.php' ) ) ); ?>"
						class="pa-tab <?php echo $slug === $current ? 'is-active' : ''; ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>>
						<span class="dashicons dashicons-<?php echo esc_attr( $icons[ $slug ] ?? 'admin-generic' ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="pa-layout">
				<div class="pa-main">
					<div class="pa-card">
						<?php $this->tabIntro( $current ); ?>
						<?php if ( 'shortcodes' === $current ) : // A tool, not settings: nothing to save. ?>
							<?php ( new ShortcodeBuilder( $this->options ) )->render(); ?>
						<?php else : ?>
						<form method="post" action="options.php">
							<?php
							settings_fields( self::GROUP );
							echo '<table class="form-table" role="presentation">';
							$this->renderTab( $current );
							echo '</table>';
							submit_button();
							?>
						</form>
						<?php endif; ?>
						<?php
						$this->renderLaterForms();
						if ( 'reporting' === $current ) {
							$this->renderReportingActions();
						}
						?>
					</div>
				</div>
				<aside class="pa-sidebar">
					<?php $this->renderSidebar(); ?>
				</aside>
			</div>
		</div>
		<?php
	}

	private function tabIntro( string $tab ): void {
		$intros = [
			'general'    => __( 'Your GA4 Measurement ID, how the tag is delivered — directly via gtag.js, or pushed to the GTM dataLayer — who is never tracked, and optional GA4 sampling.', 'precision-analytics' ),
			'attributes' => __( 'Choose which post and visitor facts to send as GA4 custom dimensions. Register the listed parameter names in GA4 to report on them.', 'precision-analytics' ),
			'reporting'  => __( 'Read data back into WordPress with your own Google credentials: Precision Analytics → Reports and the Live dashboard widget (fetched when someone looks), authors\' own numbers, and a scheduled sync for [pa_popular_posts], the block and the template tags.', 'precision-analytics' ),
			'clicks'     => __( 'Count clicks on outbound links inside selected posts — for example affiliate links in sponsored posts — and see them under Precision Analytics → Reports → Outgoing clicks. Stored on your site; no Google setup needed.', 'precision-analytics' ),
			'reader'     => __( 'Show readers what’s popular right now: a Trending badge, Trending Now boxes, the author’s most read, trending matches first in search, and the newsletter’s most read list. Counts come from this site’s own view counter, so they are minutes old, not hours like Google’s processed figures. Each feature has its own switch.', 'precision-analytics' ),
			'shortcodes' => __( 'Build a [pa_trending] box — the most read stories over the time you choose, with or without images, position numbers and view counts — see it with your own stories, and copy the shortcode into a widget, a post or a template. Nothing here is saved: the shortcode carries every choice.', 'precision-analytics' ),
			'advanced'   => __( 'Settings most sites never change. The defaults suit a US site: every visitor tracked, no consent banner needed.', 'precision-analytics' ),
		];
		if ( isset( $intros[ $tab ] ) ) {
			echo '<p class="pa-intro">' . esc_html( $intros[ $tab ] ) . '</p>';
		}
		if ( 'advanced' === $tab ) {
			$links = [];
			foreach ( $this->advancedSections() as $id => $title ) {
				$links[] = '<a href="#' . esc_attr( $id ) . '">' . esc_html( $title ) . '</a>';
			}
			echo '<p class="pa-toc">' . implode( ' · ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		}
	}

	private function renderSidebar(): void {
		$reports    = new Reports( $this->options );
		$configured = $reports->isConfigured();
		$last       = $reports->lastSync();
		?>
		<div class="pa-card pa-aside">
			<h2><?php esc_html_e( 'Status', 'precision-analytics' ); ?></h2>
			<ul class="pa-status">
				<li>
					<span class="dashicons dashicons-<?php echo '' !== trim( $this->trackingId() ) ? 'yes-alt' : 'marker'; ?>" aria-hidden="true"></span>
					<?php echo '' !== trim( $this->trackingId() ) ? esc_html__( 'Tracking active', 'precision-analytics' ) : esc_html__( 'No tracking ID set', 'precision-analytics' ); ?>
				</li>
				<li>
					<span class="dashicons dashicons-<?php echo $configured ? 'yes-alt' : 'marker'; ?>" aria-hidden="true"></span>
					<?php echo $configured ? esc_html__( 'Reporting connected', 'precision-analytics' ) : esc_html__( 'Reporting not connected', 'precision-analytics' ); ?>
				</li>
				<?php if ( $last > 0 ) : ?>
					<li>
						<span class="dashicons dashicons-clock" aria-hidden="true"></span>
						<?php
						/* translators: %s: human-readable time difference. */
						printf( esc_html__( 'Synced %s ago', 'precision-analytics' ), esc_html( human_time_diff( $last ) ) );
						?>
					</li>
				<?php endif; ?>
			</ul>
			<p class="pa-aside-foot">
				<?php
				/* translators: %s: version number. */
				printf( esc_html__( 'Precision Analytics v%s', 'precision-analytics' ), esc_html( PRECISION_ANALYTICS_VERSION ) );
				?><br />
				<?php esc_html_e( 'by Orchard Grove Media, LLC', 'precision-analytics' ); ?>
			</p>
		</div>
		<?php
	}

	private function renderTab( string $tab ): void {
		switch ( $tab ) {
			case 'general':
				$this->inputRow( __( 'GA4 Measurement ID', 'precision-analytics' ), 'general.measurement_id', 'text', 'G-XXXXXXXXXX' );
				$this->selectRow( __( 'Transport', 'precision-analytics' ), 'general.transport', [
					'gtag' => __( 'gtag.js (direct)', 'precision-analytics' ),
					'gtm'  => __( 'Google Tag Manager (dataLayer)', 'precision-analytics' ),
				] );
				$this->inputRow( __( 'GTM container ID', 'precision-analytics' ), 'general.gtm_id', 'text', 'GTM-XXXXXXX', __( 'Used only when Transport is Google Tag Manager.', 'precision-analytics' ) );
				$this->tagGatewayRows();
				$this->section( 'pa-exclusions', __( 'Who isn\'t tracked', 'precision-analytics' ), __( 'These visitors are never sent to GA4, and the site view counter skips them too.', 'precision-analytics' ) );
				$this->checkboxRow( __( 'Logged-in users', 'precision-analytics' ), 'sampling.exclude_logged_in', __( 'Never track logged-in users', 'precision-analytics' ) );
				$this->rolesRow();
				$this->inputRow( __( 'Exclude user IDs', 'precision-analytics' ), 'sampling.exclude_user_ids', 'text', '1, 5, 12', __( 'Comma-separated user IDs to never track.', 'precision-analytics' ) );
				$this->section( 'pa-sampling', __( 'Sampling', 'precision-analytics' ), __( 'Send GA4 data for only a share of visitors, to cut GA4 volume. Unrelated to the sampling Google applies to its own reports, and separate from the site view counter\'s rate (Reporting tab) and the Outgoing clicks view rate (Clicks tab). Off (every visitor tracked) is right for almost every site.', 'precision-analytics' ) );
				echo '<tr><td colspan="2"><div class="pa-inline-notice pa-callout"><strong>' . esc_html__( 'Before you sample:', 'precision-analytics' ) . '</strong> '
					. esc_html__( 'the decision is made when a page is built, so behind a full-page cache (most busy sites) a whole cached copy is tracked or not, for every visitor it serves, rather than each visitor. Reports, authors\' numbers and anything else reading this GA4 property (other plugins included) see only the sampled share. Leave sampling off unless you need to cut GA4 volume.', 'precision-analytics' )
					. '</div></td></tr>';
				$this->checkboxRow( __( 'Enable sampling', 'precision-analytics' ), 'sampling.enabled', __( 'Off = track every visitor. The exclusions above always apply.', 'precision-analytics' ) );
				$this->inputRow( __( 'Global send-rate (%)', 'precision-analytics' ), 'sampling.rate', 'number', '100', __( 'Percentage of visitors that send data when sampling is on.', 'precision-analytics' ) );
				$this->textareaRow(
					__( 'Per-segment rules', 'precision-analytics' ),
					'sampling.rules',
					__( 'One per line: attribute:value:rate. Attributes: post_type, post_id, page_type, author, category, tag, logged_in, user_role. Example: post_type:product:100', 'precision-analytics' ),
					5
				);
				break;

			case 'attributes':
				foreach ( Dimensions::REGISTRY as $key => $meta ) {
					$this->attributeRow( $key, $meta );
				}
				echo '<tr><td colspan="2"><div class="pa-inline-notice pa-callout"><strong>'
					. esc_html__( 'Switching from MonsterInsights?', 'precision-analytics' ) . '</strong> '
					. esc_html__( 'Leave a name blank to use the default shown, or type the name an existing GA4 dimension already uses so its history continues without a gap. MonsterInsights registered:', 'precision-analytics' )
					. ' <code>' . implode( '</code>, <code>', array_map( 'esc_html', Dimensions::MONSTERINSIGHTS_NAMES ) ) . '</code>.'
					. '</div></td></tr>';
				$this->registerHelper();
				break;

			case 'reporting':
				$this->checkboxRow( __( 'Enable reporting', 'precision-analytics' ), 'reporting.enabled', __( 'Read GA4 data back into WordPress: Reports, the Live dashboard widget, authors\' "Your posts" and the Views column, and the synced [pa_popular_posts] / block data. Off turns all of them off.', 'precision-analytics' ) );
				$this->selectRow( __( 'Authentication', 'precision-analytics' ), 'reporting.auth_method', [
					'service_account' => __( 'Service account (JSON key)', 'precision-analytics' ),
					'oauth'           => __( 'Sign in with Google (OAuth)', 'precision-analytics' ),
				] );
				// One panel per sign-in method; the select shows the chosen one.
				echo '</tbody><tbody class="pa-auth-panel" data-auth="service_account">';
				$this->serviceAccountSetup();
				echo '</tbody><tbody class="pa-auth-panel" data-auth="oauth">';
				$this->oauthRows();
				echo '</tbody><tbody>';
				$this->inputRow( __( 'GA4 property ID', 'precision-analytics' ), 'reporting.property_id', 'text', '123456789', __( 'The numeric Property ID (Admin → Property settings), not the G- Measurement ID. With a service account, "Find my properties" above fills this in.', 'precision-analytics' ) );
				$this->checkboxRow( __( 'Dashboard widget', 'precision-analytics' ), 'reporting.widget_enabled', __( 'Show the Live widget (active users and pages being read now) on the WordPress dashboard', 'precision-analytics' ) );
				$this->checkboxRow(
					__( 'Only this site\'s hostname', 'precision-analytics' ),
					'reporting.host_filter',
					sprintf(
						/* translators: %s: this site's hostname. */
						__( 'Count only hits on %s (and its www / Google Translate variants) in reports, leaving out other hosts that send to this GA4 property, such as a staging copy. Live can\'t be filtered by host. On a staging site that shares the live property, turn this off to see the live figures.', 'precision-analytics' ),
						(string) wp_parse_url( (string) home_url(), PHP_URL_HOST )
					)
				);
				$this->section(
					'pa-ai-sources',
					__( 'AI readers', 'precision-analytics' ),
					__( 'Reports → AI readers counts Google Analytics\' "AI Assistant" channel plus the AI services it files elsewhere (ChatGPT, Copilot, Gemini, Perplexity, Claude, Meta AI, Grok, DeepSeek, Mistral, Duck.ai). Adjust it here: one source a line, as Google Analytics shows it under Session source (for example you.com). A line also covers its subdomains (www.you.com), and is matched as plain text.', 'precision-analytics' )
				);
				$this->textareaRow( __( 'Also count these sources', 'precision-analytics' ), 'reporting.ai_also', __( 'AI services Google Analytics doesn\'t recognise yet, such as a new assistant. At most 50 lines.', 'precision-analytics' ), 3 );
				$this->textareaRow( __( 'Never count these sources', 'precision-analytics' ), 'reporting.ai_never', __( 'Sources counted by mistake, such as one of your own campaigns whose name contains "copilot". These win over everything above, Google\'s channel included.', 'precision-analytics' ), 3 );
				$this->section( 'pa-counter', __( 'Site view counter', 'precision-analytics' ), __( 'This site\'s own count of post views, kept alongside Google\'s — like WordPress Popular Posts\' view counting. The Views column on All Posts uses it for the hours Google hasn\'t processed yet and its live report wasn\'t checked, and when Google can\'t answer at all.', 'precision-analytics' ) );
				$this->checkboxRow(
					__( 'Count views on this site', 'precision-analytics' ),
					'counter.enabled',
					__( 'Sample post views on this site, at the rate below. Visitors GA4 doesn\'t track (General → Who isn\'t tracked) aren\'t counted. The counts are kept 35 days and show in the Views column on All Posts, which needs reporting connected (above).', 'precision-analytics' )
				);
				$this->inputRow(
					__( 'Count 1 in N views', 'precision-analytics' ),
					'counter.rate',
					'number',
					'',
					__( 'Each counted view sends one tiny request to this site and stands for N views. Separate from GA4 sampling (General tab), which this never changes, and from the Outgoing clicks view rate (Clicks tab). 100 suits a busy site; on one with under 100,000 views a day, 10 gives steadier hourly figures; 1 counts every view. From 1 to 1,000.', 'precision-analytics' )
				);
				echo '<tr><td colspan="2"><div class="pa-inline-notice">'
					. esc_html__( 'Each counted view is one request to WordPress. At 1 in 100, a site with a million views a day gets about 10,000 a day — one every nine seconds. Purge the page cache after turning the counter on or changing N: cached pages keep the counter (and rate) they were built with until then.', 'precision-analytics' )
					. '</div></td></tr>';
				$this->counterEndpointCheck();
				$this->counterHealth();
				$this->help( __( 'Ad blocking', 'precision-analytics' ) );
				$this->checkboxRow(
					__( 'Measure ad blocking', 'precision-analytics' ),
					'counter.adblock',
					__( 'Each view the counter samples also checks, in the reader\'s browser, whether ads are blocked: whether a bait element is hidden, whether a request to Google\'s ad server is refused, whether the browser is Brave, and whether Google\'s tag loaded. The shares show under Reports → Ad blocking (kept 400 days). Needs the counter on. It adds up to two small requests to Google per sampled view (none while “Load Google’s tag only after consent” is on: then only the bait element shows ad blocking), and the counter\'s request waits up to 2.5 seconds for the checks (it goes at once if the reader leaves sooner). Purge the page cache after turning it on.', 'precision-analytics' )
				);
				$this->inputRow(
					__( 'Compare readers with this cookie', 'precision-analytics' ),
					'counter.adblock_cookie',
					'text',
					'member=1',
					__( 'Optional: the start of a cookie — its name, or name=value — such as a members\' or subscribers\' cookie, so the report can compare those readers with everyone else. Only whether the reader has it is recorded, never the cookie. Cookies scripts can\'t read (HttpOnly, like WordPress\'s login cookie) never match.', 'precision-analytics' )
				);
				break;

			case 'clicks':
				$this->checkboxRow( __( 'Enable click tracking', 'precision-analytics' ), 'clicks.enabled', __( 'Record outbound-link clicks in the posts selected below', 'precision-analytics' ) );
				$this->help( __( 'Which posts — a post is tracked if it matches ANY rule. With no rules, nothing is tracked.', 'precision-analytics' ) );
				$this->inputRow( __( 'Authors', 'precision-analytics' ), 'clicks.authors', 'text', 'promotedpost', __( 'Usernames, author slugs or user IDs, comma-separated.', 'precision-analytics' ) );
				$this->inputRow( __( 'Categories', 'precision-analytics' ), 'clicks.categories', 'text', 'sponsored', __( 'Category slugs, comma-separated.', 'precision-analytics' ) );
				$this->inputRow( __( 'Tags', 'precision-analytics' ), 'clicks.tags', 'text', 'affiliate', __( 'Tag slugs, comma-separated.', 'precision-analytics' ) );
				$this->clicksScopeSummary();
				$this->help( __( 'Which links', 'precision-analytics' ) );
				echo '<tr><td colspan="2"><div class="pa-inline-notice pa-callout">'
					. esc_html__( 'Only links written into the post itself are counted — share buttons, related-post widgets and ads added by other plugins never are. Links to this site are never counted.', 'precision-analytics' )
					. '</div></td></tr>';
				$this->textareaRow( __( 'Ignore domains', 'precision-analytics' ), 'clicks.ignore_domains', __( 'One per line. Links to these domains (and their subdomains) are never counted, even inside the post.', 'precision-analytics' ), 6 );
				$this->checkboxRow( __( 'Count logged-in users', 'precision-analytics' ), 'clicks.count_logged_in', __( 'Off by default, so staff checking links don’t inflate the numbers.', 'precision-analytics' ) );
				$this->help( __( 'Views & click-through rate', 'precision-analytics' ) );
				$this->inputRow( __( 'Count 1 in N views', 'precision-analytics' ), 'clicks.view_sample', 'number', '10', __( 'For click-through rate, tracked posts count their page views by sampling: 1 in N views sends a tiny request and counts as N. 10 keeps server load negligible on busy sites; 1 counts every view (fine for low-traffic posts); 0 turns views off. Separate from GA4 sampling (General tab) and the site view counter\'s rate (Reporting tab).', 'precision-analytics' ) );
				echo '<tr><td colspan="2"><div class="pa-inline-notice">'
					. esc_html__( 'Cached pages keep the Clicks settings they were built with — which posts are tracked, and the view rate — until your page cache refreshes them. Purge the page cache after changing these settings for them to apply everywhere at once.', 'precision-analytics' )
					. '</div></td></tr>';
				if ( ! wp_using_ext_object_cache() ) {
					echo '<tr><td colspan="2"><div class="pa-inline-notice">'
						. esc_html__( 'No persistent object cache (such as Redis or Memcached) was detected, so the duplicate-click and rate limits are kept as short-lived rows in the options table. That is fine for most sites; on a busy site, a persistent object cache is lighter.', 'precision-analytics' )
						. '</div></td></tr>';
				}
				$this->clicksEndpointCheck();
				break;

			case 'reader':
				$this->readerTab();
				break;

			case 'advanced':
				$sections = $this->advancedSections();

				$this->section( 'pa-consent', $sections['pa-consent'], __( 'Google Consent Mode v2 — a GDPR feature for EEA/UK/Swiss visitors.', 'precision-analytics' ) );
				echo '<tr><td colspan="2"><div class="pa-inline-notice pa-callout"><strong>' . esc_html__( 'US sites: leave this OFF.', 'precision-analytics' ) . '</strong> ' . esc_html__( 'Consent Mode is a GDPR feature for EEA/UK/Swiss visitors and only helps alongside a cookie-consent banner. With it off, GA4 collects from everyone — the right setup for a US audience, and the default. Turn it on only if you serve EEA visitors and have a banner that grants consent.', 'precision-analytics' ) . '</div></td></tr>';
				$this->checkboxRow( __( 'Enable Consent Mode v2', 'precision-analytics' ), 'consent.enabled', __( 'Leave OFF for a US audience. When ON, analytics/cookies are withheld until consent is granted — for EEA/UK/CH visitors only, as long as “EEA only” below stays checked.', 'precision-analytics' ) );
				$this->help( __( 'The settings below take effect only when Consent Mode is enabled.', 'precision-analytics' ) );
				$this->selectRow( __( 'Analytics storage default', 'precision-analytics' ), 'consent.analytics_default', $this->grantedDeniedChoices() );
				$this->selectRow( __( 'Ads storage default', 'precision-analytics' ), 'consent.ad_default', $this->grantedDeniedChoices() );
				$this->checkboxRow( __( 'EEA only (recommended)', 'precision-analytics' ), 'consent.eea_only', __( 'Keep this checked. Grants consent worldwide (including the US) and applies the denied defaults to EEA/UK/CH visitors only. Unchecking it denies everyone — including your US audience — until a banner grants consent.', 'precision-analytics' ) );
				$this->checkboxRow( __( 'Load Google’s tag only after consent', 'precision-analytics' ), 'consent.until_granted', __( 'Off: Google’s tag loads on every page. While consent is denied it sets no cookies, but it still sends Google cookieless signals (Google’s “advanced” mode). On: the tag isn’t loaded at all until the visitor accepts analytics, so nothing reaches Google before that, or ever if they decline (“basic” mode, the stricter reading of EU rules). It then applies to every visitor and “EEA only” is ignored: a visitor’s region isn’t known before Google’s tag loads, so your banner decides whom to ask. Needs “Analytics storage default” set to Denied. With Tag Manager, the whole container waits.', 'precision-analytics' ) );
				$this->checkboxRow( __( 'URL passthrough', 'precision-analytics' ), 'consent.url_passthrough', __( 'Preserve ad-click info across pages while consent is denied. Harmless to leave on.', 'precision-analytics' ) );
				$this->inputRow( __( 'Wait for update (ms)', 'precision-analytics' ), 'consent.wait_for_update', 'number', '500', __( 'How long the tag waits for a consent decision before proceeding. 500 is typical.', 'precision-analytics' ) );
				echo '<tr><td colspan="2"><div class="pa-inline-notice">'
					. esc_html__( 'Only relevant when Consent Mode is on: your cookie banner must call window.precisionAnalytics.updateConsent({analytics_storage:"granted", ad_storage:"granted"}) after the visitor accepts (or send Google’s own gtag("consent","update", …), as most consent plugins do) — otherwise the visitors it asks are never counted.', 'precision-analytics' )
					. '</div></td></tr>';

				$this->section( 'pa-tuning', $sections['pa-tuning'], __( 'The defaults suit most sites, busy ones included.', 'precision-analytics' ) );
				$this->inputRow( __( 'Sync interval (seconds)', 'precision-analytics' ), 'reporting.sync_interval', 'number', '900', __( 'How often the popular-posts data ([pa_popular_posts], the block and the template tags) is refreshed from Google. Minimum 300. Lower = fresher data, more API calls.', 'precision-analytics' ) );

				$this->section( 'pa-events', $sections['pa-events'], __( 'Sent with gtag (not with Google Tag Manager, where triggers do this).', 'precision-analytics' ) );
				$this->checkboxRow( __( 'Enable link events', 'precision-analytics' ), 'events.enabled', __( 'Send the outbound-link and download events below. GA4 Enhanced Measurement may already track these: turn them on here only if you have turned them off there, to avoid double counting.', 'precision-analytics' ) );
				$this->checkboxRow( __( 'Outbound links', 'precision-analytics' ), 'events.outbound_links', __( 'Track clicks to external domains', 'precision-analytics' ) );
				$this->checkboxRow( __( 'File downloads', 'precision-analytics' ), 'events.file_downloads', __( 'Track downloads of the extensions below', 'precision-analytics' ) );
				$this->inputRow( __( 'Download extensions', 'precision-analytics' ), 'events.download_exts', 'text', 'pdf,doc,zip' );
				$this->checkboxRow( __( 'Scroll depth', 'precision-analytics' ), 'events.scroll_depth', __( 'Send a scroll_depth event as a reader reaches 25%, 50%, 75% and 100% of a page, with percentage "25%"… — as MonsterInsights\' scroll tracking did, so its "Percentage" custom dimension carries on (on other sites, register percentage as an event-scoped custom dimension). GA4\'s own scroll event marks only 90%. Up to four events a page view; works without "Enable link events".', 'precision-analytics' ) );

				$this->section( 'pa-debug', $sections['pa-debug'], '' );
				$this->checkboxRow( __( 'Debug mode', 'precision-analytics' ), 'general.debug_mode', __( 'Send debug_mode so hits show in GA4 DebugView. Turn it off again when done.', 'precision-analytics' ) );

				$this->section( 'pa-data', $sections['pa-data'], '' );
				$this->checkboxRow( __( 'Uninstall', 'precision-analytics' ), 'advanced.delete_data_on_uninstall', __( 'Delete all plugin data when the plugin is deleted', 'precision-analytics' ) );
				break;
		}
	}

	/** Show what the click-scope rules resolve to, flagging unknown authors. */
	private function clicksScopeSummary(): void {
		$scope   = new Scope( $this->options );
		$parts   = [];
		$unknown = [];

		foreach ( Scope::tokens( $this->options->str( 'clicks.authors' ) ) as $token ) {
			$user = ctype_digit( $token ) ? get_user_by( 'id', (int) $token ) : ( get_user_by( 'login', $token ) ?: get_user_by( 'slug', $token ) );
			if ( $user ) {
				/* translators: 1: author display name, 2: user ID. */
				$parts[] = sprintf( __( 'posts by %1$s (ID %2$d)', 'precision-analytics' ), $user->display_name, $user->ID );
			} else {
				$unknown[] = $token;
			}
		}
		if ( $scope->categorySlugs() ) {
			/* translators: %s: comma-separated category slugs. */
			$parts[] = sprintf( __( 'posts in %s', 'precision-analytics' ), implode( ', ', $scope->categorySlugs() ) );
		}
		if ( $scope->tagSlugs() ) {
			/* translators: %s: comma-separated tag slugs. */
			$parts[] = sprintf( __( 'posts tagged %s', 'precision-analytics' ), implode( ', ', $scope->tagSlugs() ) );
		}

		echo '<tr><th scope="row">' . esc_html__( 'Currently tracking', 'precision-analytics' ) . '</th><td>';
		echo $parts
			? '<p>' . esc_html( implode( '; or ', $parts ) ) . '.</p>'
			: '<p class="description">' . esc_html__( 'Nothing yet — add at least one author, category or tag.', 'precision-analytics' ) . '</p>';
		if ( $unknown ) {
			/* translators: %s: comma-separated unrecognised author entries. */
			echo '<p class="pa-warn">' . esc_html( sprintf( __( 'Not found, ignored: %s', 'precision-analytics' ), implode( ', ', $unknown ) ) ) . '</p>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . ReportsPage::SLUG . '&tab=clicks' ) ) . '">' . esc_html__( 'Open the Outgoing clicks report →', 'precision-analytics' ) . '</a></p>';
		echo '</td></tr>';
	}

	/**
	 * A button that probes the click endpoint from the admin's browser
	 * without cookies — the way a visitor's beacon arrives — so a host or
	 * CDN rule that blocks or caches it is visible before data goes missing.
	 *
	 * Sent with no Referer, too: a visitor's beacon comes from an article,
	 * and some managed hosts' front layers answer 403 to any cookie-less
	 * request that names a /wp-admin/ page as its referrer — which would make
	 * this check fail where real clicks work.
	 */
	private function clicksEndpointCheck(): void {
		$this->endpointCheck(
			'pa-click-probe',
			$this->options->bool( 'clicks.enabled' ),
			__( 'Enable click tracking and save, then check that visitors’ clicks can reach your site.', 'precision-analytics' ),
			__( '✓ Reachable — clicks will be recorded.', 'precision-analytics' ),
			__( '✗ Not answering as expected — clicks may be blocked or cached. Status:', 'precision-analytics' )
		);
	}

	private function counterEndpointCheck(): void {
		$this->endpointCheck(
			'pa-counter-probe',
			$this->options->bool( 'counter.enabled' ),
			__( 'Turn the counter on and save, then check that visitors’ views can reach your site.', 'precision-analytics' ),
			__( '✓ Reachable — views will be counted.', 'precision-analytics' ),
			__( '✗ Not answering as expected — views may be blocked (a plugin or host limiting the REST API for visitors) or cached. Status:', 'precision-analytics' )
		);
	}

	/**
	 * The counter's health (see Health): its own signs at once; the
	 * comparison with Google loaded after the page, so the tab never waits
	 * on Google.
	 */
	private function counterHealth(): void {
		if ( ! $this->options->bool( 'counter.enabled' ) || ! class_exists( Health::class ) || ! CounterStore::exists() ) {
			return;
		}
		echo '<tr><th scope="row">' . esc_html__( 'Counter health', 'precision-analytics' ) . '</th><td>';
		foreach ( Health::lines( Health::local( $this->options, time() ), time() ) as [ $text, $warn ] ) {
			echo '<p class="' . ( $warn ? 'pa-warn' : 'description' ) . '">' . esc_html( $text ) . '</p>';
		}
		if ( ! ( new Reports( $this->options ) )->isConfigured() ) {
			echo '<p class="description">' . esc_html__( 'Connect reporting to compare the counter with Google\'s figures.', 'precision-analytics' ) . '</p></td></tr>';
			return;
		}
		echo '<p id="pa-health-google" class="description" role="status">' . esc_html__( 'Comparing yesterday\'s figures with Google\'s…', 'precision-analytics' ) . '</p></td></tr>';
		$config = [
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => Health::ACTION,
			'nonce'  => wp_create_nonce( Health::ACTION ),
			'failed' => __( 'Couldn\'t reach this site to ask Google. Reload the page to try again.', 'precision-analytics' ),
		];
		wp_print_inline_script_tag(
			'(function(){var c=' . wp_json_encode( $config ) . ',p=document.getElementById("pa-health-google");if(!p||!window.fetch)return;'
			. 'function put(t,w){p.textContent=t;p.className=w?"pa-warn":"description";}'
			. 'fetch(c.url,{method:"POST",credentials:"same-origin",body:new URLSearchParams({action:c.action,nonce:c.nonce})}).then(function(r){return r.json();})'
			. '.then(function(j){if(j&&j.success&&j.data&&typeof j.data.text==="string"){put(j.data.text,!!j.data.warn);}else{put(c.failed,true);}})'
			. '.catch(function(){put(c.failed,true);});})();',
			[ 'id' => 'precision-analytics-counter-health' ]
		);
	}

	/** The counter health card's comparison with Google (admin-ajax). */
	public function handleCounterHealth(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [], 403 );
		}
		check_ajax_referer( Health::ACTION, 'nonce' );
		[ $text, $warn ] = Health::google( $this->options );
		wp_send_json_success(
			[
				'text' => $text,
				'warn' => $warn,
			]
		);
	}

	/**
	 * A "Check endpoint" button that POSTs a probe to the beacon endpoint as
	 * a logged-out visitor would (no cookies), for the Clicks tab and the
	 * site view counter. $id prefixes the elements' IDs.
	 */
	private function endpointCheck( string $id, bool $on, string $off, string $ok, string $bad ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Endpoint check', 'precision-analytics' ) . '</th><td>';
		if ( ! $on ) {
			echo '<p class="description">' . esc_html( $off ) . '</p></td></tr>';
			return;
		}
		echo '<button type="button" class="button" id="' . esc_attr( $id ) . '">' . esc_html__( 'Check endpoint', 'precision-analytics' ) . '</button> ';
		echo '<span id="' . esc_attr( $id ) . '-out" class="description" role="status"></span>';
		echo '<p id="' . esc_attr( $id ) . '-note" class="pa-warn" hidden></p>';
		echo '<p class="description">' . esc_html( Endpoint::url() ) . '</p>';
		$strings = [
			'id'       => $id,
			'url'      => Endpoint::url(),
			'checking' => __( 'Checking…', 'precision-analytics' ),
			'ok'       => $ok,
			'bad'      => $bad,
			'fail'     => __( '✗ Request failed:', 'precision-analytics' ),
			'mixed'    => __( '✗ Can’t check from here: the endpoint uses http while this page uses https, and browsers block that. Visitors on http still reach it; set both addresses to https in Settings → General to fix it for everyone.', 'precision-analytics' ),
			'shared'   => __( 'Note: this server sees visitors as a private, reserved or Cloudflare address, so it can’t tell them apart by network. Clicks are still counted, with the repeat-click checks applied per visitor instead. To fix it, ask your host to pass the visitor’s real IP to WordPress, or provide it with the precision_analytics/client_ip filter.', 'precision-analytics' ),
		];
		wp_print_inline_script_tag(
			'(function(){var c=' . wp_json_encode( $strings ) . ',b=document.getElementById(c.id),o=document.getElementById(c.id+"-out"),w=document.getElementById(c.id+"-note");if(!b)return;'
			. 'b.addEventListener("click",function(){w.hidden=true;if(window.location.protocol==="https:"&&/^http:/i.test(c.url)){o.textContent=c.mixed;return;}o.textContent=c.checking;fetch(c.url,{method:"POST",credentials:"omit",referrerPolicy:"no-referrer",cache:"no-store",headers:{"Content-Type":"text/plain"},body:JSON.stringify({probe:1,n:Date.now()})})'
			. '.then(function(r){var h=r.headers.get("X-PA-Click"),ok=r.ok&&h==="probe";if(ok&&r.headers.get("X-PA-Client")==="shared"){w.textContent=c.shared;w.hidden=false;}o.textContent=ok?c.ok:(c.bad+" HTTP "+r.status+(h?" ("+h+")":""));})'
			. '.catch(function(e){o.textContent=c.fail+" "+e;});});})();'
		);
		echo '</td></tr>';
	}

	/**
	 * Below the attributes: with reporting connected, the check with Google
	 * Analytics (loaded after the page, so the tab never waits on Google);
	 * otherwise the names and scopes to register by hand.
	 */
	private function registerHelper(): void {
		if ( ( new Reports( $this->options ) )->isConfigured() ) {
			echo '<tr><td colspan="2"><div class="pa-register-helper">';
			echo '<p class="description"><strong>' . esc_html__( 'Check with Google Analytics', 'precision-analytics' ) . '</strong> — '
				. esc_html__( 'whether each attribute that is on (and scroll depth\'s percentage, when it is on) has a custom dimension in your GA4 property, registered with the name and scope it is sent with, and whether values are arriving.', 'precision-analytics' ) . '</p>';
			echo '<div id="pa-dimcheck"><p class="description">' . esc_html__( 'Asking Google Analytics…', 'precision-analytics' ) . '</p></div>';
			// Only a short line is announced, not the whole table.
			echo '<p id="pa-dimcheck-status" class="screen-reader-text" role="status"></p>';
			echo '</div></td></tr>';
			$config = [
				'url'      => admin_url( 'admin-ajax.php' ),
				'action'   => DimensionCheck::ACTION,
				'nonce'    => wp_create_nonce( DimensionCheck::ACTION ),
				'checking' => __( 'Asking Google Analytics…', 'precision-analytics' ),
				'done'     => __( 'Check with Google Analytics finished.', 'precision-analytics' ),
				'failed'   => __( 'Couldn\'t reach this site to ask Google Analytics. Reload the page to try again.', 'precision-analytics' ),
			];
			wp_print_inline_script_tag(
				'(function(){var c=' . wp_json_encode( $config ) . ',box=document.getElementById("pa-dimcheck"),st=document.getElementById("pa-dimcheck-status");if(!box||!window.fetch)return;'
				. 'function say(t,cls){box.textContent="";var p=document.createElement("p");p.className=cls;p.textContent=t;box.appendChild(p);}'
				. 'function tell(t){if(st){st.textContent="";setTimeout(function(){st.textContent=t;},50);}}'
				// After "Check again", focus goes back to the new "Check again" (the old one is gone).
				. 'function run(fresh){var b=new URLSearchParams({action:c.action,nonce:c.nonce});if(fresh){b.append("fresh","1");}box.setAttribute("aria-busy","true");'
				. 'fetch(c.url,{method:"POST",credentials:"same-origin",body:b}).then(function(r){return r.json();}).then(function(j){box.removeAttribute("aria-busy");'
				. 'if(j&&j.success&&j.data&&typeof j.data.html==="string"){box.innerHTML=j.data.html;tell(c.done);var a=document.getElementById("pa-dimcheck-again");if(fresh&&a){a.focus();}}else{say(c.failed,"pa-warn");tell(c.failed);}})'
				. '.catch(function(){box.removeAttribute("aria-busy");say(c.failed,"pa-warn");tell(c.failed);});}'
				. 'box.addEventListener("click",function(e){if(e.target&&e.target.id==="pa-dimcheck-again"){e.preventDefault();say(c.checking,"description");run(true);}});'
				. 'run(false);})();',
				[ 'id' => 'precision-analytics-dimcheck' ]
			);
			return;
		}
		echo '<tr><td colspan="2"><div class="pa-register-helper">';
		echo '<p class="description"><strong>' . esc_html__( 'Register these in GA4', 'precision-analytics' ) . '</strong> — '
			. esc_html__( 'Admin → Custom definitions → Create custom dimension, using the parameter name and scope below. Once reporting is connected (Reporting tab), this table checks them with Google Analytics for you.', 'precision-analytics' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Attribute', 'precision-analytics' ) . '</th><th>'
			. esc_html__( 'Parameter name', 'precision-analytics' ) . '</th><th>' . esc_html__( 'Scope', 'precision-analytics' ) . '</th></tr></thead><tbody>';
		$dimensions = new Dimensions( $this->options );
		foreach ( Dimensions::REGISTRY as $key => $meta ) {
			if ( ! $this->options->bool( "attributes.$key" ) ) {
				continue;
			}
			echo '<tr><td>' . esc_html( $meta['label'] ) . '</td><td><code>' . esc_html( $dimensions->paramName( $key ) ) . '</code></td><td>' . esc_html( $meta['scope'] ) . '</td></tr>';
		}
		if ( $this->options->bool( 'events.scroll_depth' ) && 'gtag' === $this->options->str( 'general.transport', 'gtag' ) ) {
			// Scroll depth (Advanced): its scroll_depth events carry percentage.
			echo '<tr><td>' . esc_html__( 'Scroll depth', 'precision-analytics' ) . '</td><td><code>percentage</code></td><td>event</td></tr>';
		}
		echo '</tbody></table></div></td></tr>';
	}

	/**
	 * One attribute: its on/off checkbox plus an optional GA4 parameter-name
	 * override (blank = the registry default, shown as the placeholder).
	 *
	 * @param array{param:string,scope:string,label:string} $meta
	 */
	private function attributeRow( string $key, array $meta ): void {
		$path   = "attributes.$key";
		$id     = $this->id( $path );
		$name   = $this->name( $path );
		$p_path = "attributes.params.$key";
		$scope  = 'user' === $meta['scope']
			? __( 'user property', 'precision-analytics' )
			: __( 'event parameter', 'precision-analytics' );

		echo '<tr><th scope="row">' . esc_html( $meta['label'] ) . '</th><td>';
		echo '<label for="' . esc_attr( $id ) . '">';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />';
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( $this->options->bool( $path ), true, false ) . ' /> ';
		echo esc_html__( 'Send as', 'precision-analytics' ) . '</label> ';
		echo '<input type="text" id="' . esc_attr( $this->id( $p_path ) ) . '" name="' . esc_attr( $this->name( $p_path ) ) . '" value="' . esc_attr( $this->options->str( $p_path ) ) . '" placeholder="' . esc_attr( $meta['param'] ) . '" class="code pa-param" maxlength="40" pattern="[A-Za-z][A-Za-z0-9_]{0,39}" aria-label="'
			/* translators: %s: attribute label. */
			. esc_attr( sprintf( __( 'GA4 parameter name for %s', 'precision-analytics' ), $meta['label'] ) ) . '" /> ';
		echo '<span class="description">(' . esc_html( $scope ) . ')</span>';
		echo '</td></tr>';
	}

	private function rolesRow(): void {
		$selected = $this->options->arr( 'sampling.exclude_roles' );
		$name     = Options::OPTION . '[sampling][exclude_roles][]';
		$roles    = function_exists( 'get_editable_roles' ) ? get_editable_roles() : [];

		echo '<tr><th scope="row">' . esc_html__( 'Exclude roles', 'precision-analytics' ) . '</th><td>';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="__none__" />';
		echo '<div class="pa-roles">';
		foreach ( $roles as $slug => $role ) {
			$id = 'pa_role_' . $slug;
			echo '<label for="' . esc_attr( $id ) . '" class="pa-role">';
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $slug ) . '" '
				. checked( in_array( $slug, $selected, true ), true, false ) . ' /> ';
			echo esc_html( translate_user_role( $role['name'] ?? $slug ) );
			echo '</label>';
		}
		echo '</div></td></tr>';
	}

	/**
	 * The guided service-account setup: four steps with live status — create
	 * the account (direct Google Cloud links), add the key file (validated in
	 * the browser and again on save; never shown back), grant it access in
	 * GA4 (email + Copy), and find the property (Admin API, auto-matched to
	 * this site's Measurement ID).
	 */
	private function serviceAccountSetup(): void {
		$auth     = new ServiceAccountAuth( $this->options );
		$source   = $auth->source();
		$summary  = $auth->summary();
		$email    = $summary['email'] ?? '';
		$project  = $summary['project'] ?? '';
		$property = trim( $this->options->str( 'reporting.property_id' ) );
		$reports  = new Reports( $this->options );
		$synced   = $reports->lastSync() > 0;
		$has_key  = null !== $summary;
		$ready    = $has_key && '' !== $property && $this->options->bool( 'reporting.enabled' );
		// Access counts as proven only by a success (Test or sync) for THIS
		// key and property — old cached data from before a change doesn't.
		$proven   = $has_key && $reports->isVerified();
		$link     = static fn( string $url, string $text ): string => '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a>';
		$step     = static fn( bool $done ): string => $done ? ' is-done' : '';

		echo '<tr><td colspan="2"><div class="pa-setup" id="pa-sa-setup">';

		if ( $ready && $proven ) {
			echo '<p class="pa-setup-status is-ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> '
				. esc_html( $synced ? __( 'Connected — reports are syncing.', 'precision-analytics' ) : __( 'Connected — the test succeeded. Reports fill in at the next sync (or click "Sync now").', 'precision-analytics' ) )
				. '</p>';
		} elseif ( $ready ) {
			echo '<p class="pa-setup-status"><span class="dashicons dashicons-info" aria-hidden="true"></span> ' . esc_html__( 'Set up. Click "Test connection" below to check it.', 'precision-analytics' ) . '</p>';
		} else {
			echo '<p class="pa-setup-status">' . esc_html__( 'Four steps — about ten minutes the first time, and two minutes for each site after that (the same key works for all your sites).', 'precision-analytics' ) . '</p>';
		}

		// The steps fold away once the connection is proven; until then they're open.
		echo '<details class="pa-setup-steps"' . ( $ready && $proven ? '' : ' open' ) . '><summary>' . esc_html__( 'Setup instructions', 'precision-analytics' ) . '</summary>';
		echo '<ol class="pa-steps">';

		// 1 — Create the service account.
		echo '<li class="pa-step' . esc_attr( $step( $has_key ) ) . '"><details' . ( $has_key ? '' : ' open' ) . '><summary><strong>' . esc_html__( 'Create a Google service account', 'precision-analytics' ) . '</strong> <span class="pa-step-note">' . esc_html__( 'one time — reusable on all your sites', 'precision-analytics' ) . '</span></summary>';
		echo '<ol class="pa-substeps">';
		echo '<li>' . $link( 'https://console.cloud.google.com/projectcreate', __( 'Create a Google Cloud project', 'precision-analytics' ) ) . ' ' . esc_html__( '(or use one you already have).', 'precision-analytics' ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link escapes.
		echo '<li>' . $link( 'https://console.cloud.google.com/flows/enableapi?apiid=analyticsdata.googleapis.com,analyticsadmin.googleapis.com', __( 'Turn on the two Google Analytics APIs', 'precision-analytics' ) ) . ' ' . esc_html__( '— pick your project when asked, then click Enable.', 'precision-analytics' ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link escapes.
		echo '<li>' . $link( 'https://console.cloud.google.com/iam-admin/serviceaccounts/create', __( 'Create a service account', 'precision-analytics' ) ) . ' ' . esc_html__( '— any name, such as "precision-analytics". Skip the optional permission steps and click Done.', 'precision-analytics' ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link escapes.
		echo '<li>' . esc_html__( 'Click the new service account, open the Keys tab, then Add key → Create new key → JSON → Create. A .json file downloads — you\'ll use it in step 2.', 'precision-analytics' ) . '</li>';
		echo '</ol>';
		echo '<p class="description">' . esc_html__( 'Google says key creation is disabled? Your Google organization blocks service-account keys (the iam.disableServiceAccountKeyCreation policy). An organization admin can allow it for this project, or create the project outside the organization.', 'precision-analytics' ) . '</p>';
		echo '</details></li>';

		// 2 — Add the key file.
		echo '<li class="pa-step' . esc_attr( $step( $has_key ) ) . '"><strong>' . esc_html__( 'Add the key file', 'precision-analytics' ) . '</strong>';
		if ( 'constant' === $source ) {
			echo '<p>' . esc_html( $this->keyLine( __( 'Using the key in wp-config.php (PA_GA4_SERVICE_ACCOUNT_JSON):', 'precision-analytics' ), $summary ) ) . '</p>';
		} else {
			if ( 'option' === $source && $has_key ) {
				echo '<p class="pa-key-saved">' . esc_html( $this->keyLine( __( 'Key saved:', 'precision-analytics' ), $summary ) ) . '</p>';
				echo '<p><label><input type="checkbox" name="' . esc_attr( Options::OPTION ) . '[reporting][service_account_remove]" value="1" /> ' . esc_html__( 'Remove this key when I save', 'precision-analytics' ) . '</label></p>';
			} elseif ( 'unreadable' === $source ) {
				echo '<p class="pa-warn">' . esc_html__( 'The saved key can\'t be read on this site any more — the site\'s security keys (salts in wp-config.php) changed since it was saved. Add the key file again.', 'precision-analytics' ) . '</p>';
			}
			echo '<p><label class="button" for="pa-sa-file">' . esc_html( $has_key ? __( 'Choose a new key file…', 'precision-analytics' ) : __( 'Choose the .json key file…', 'precision-analytics' ) ) . '</label> ';
			echo '<input type="file" id="pa-sa-file" accept=".json,application/json" class="screen-reader-text" /> ';
			echo '<span id="pa-sa-file-out" role="status"></span></p>';
			echo '<details class="pa-paste"><summary>' . esc_html__( 'or paste the key instead', 'precision-analytics' ) . '</summary>';
			echo '<textarea id="pa_reporting_service_account_json" name="' . esc_attr( Options::OPTION ) . '[reporting][service_account_json]" rows="4" class="large-text code" autocomplete="off" spellcheck="false" placeholder=\'{ "type": "service_account", ... }\'></textarea></details>';
			echo '<p class="description">' . esc_html__( 'The key is stored encrypted with this site\'s security keys and is never shown again. (To keep it out of the database entirely, define PA_GA4_SERVICE_ACCOUNT_JSON in wp-config.php instead.)', 'precision-analytics' ) . '</p>';
			if ( ! ServiceAccountKey::saltsInConfig() ) {
				echo '<p class="pa-warn">' . esc_html__( 'This site\'s security keys (AUTH_KEY and AUTH_SALT) aren\'t set in wp-config.php, so WordPress keeps generated ones in the database — next to the encrypted key. Add real salts to wp-config.php (from https://api.wordpress.org/secret-key/1.1/salt/), or define PA_GA4_SERVICE_ACCOUNT_JSON there instead.', 'precision-analytics' ) . '</p>';
			}
		}
		echo '</li>';

		// 3 — Give it access in GA4.
		echo '<li class="pa-step' . esc_attr( $step( $proven ) ) . '"><strong>' . esc_html__( 'Give it access to your GA4 property', 'precision-analytics' ) . '</strong>';
		echo '<p class="pa-copy-row"><code id="pa-sa-email">' . esc_html( '' !== $email ? $email : __( '(add the key file in step 2 first)', 'precision-analytics' ) ) . '</code> ';
		echo '<button type="button" class="button button-small" id="pa-sa-copy"' . ( '' === $email ? ' disabled' : '' ) . '>' . esc_html__( 'Copy', 'precision-analytics' ) . '</button> <span id="pa-sa-copy-out" role="status"></span></p>';
		echo '<p>' . sprintf(
			/* translators: %s: link to Google Analytics Admin. */
			esc_html__( 'In %s, open Property access management (under Property), click + → Add users, paste the email, choose the Viewer role and click Add. On each of your sites, add the same email to that site\'s property.', 'precision-analytics' ),
			$link( 'https://analytics.google.com/analytics/web/#/admin', __( 'Google Analytics → Admin', 'precision-analytics' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link escapes.
		) . '</p>';
		echo '</li>';

		// 4 — Find the property.
		echo '<li class="pa-step' . esc_attr( $step( '' !== $property ) ) . '"><strong>' . esc_html__( 'Choose your GA4 property', 'precision-analytics' ) . '</strong>';
		echo '<p><button type="button" class="button" id="pa-sa-find"' . ( $has_key ? '' : ' disabled' ) . '>' . esc_html__( 'Find my properties', 'precision-analytics' ) . '</button> ';
		echo '<select id="pa-sa-props" hidden></select></p>';
		echo '<p id="pa-sa-find-out" role="status">' . ( '' !== $property ? esc_html(
			sprintf(
				/* translators: %s: GA4 property id. */
				__( 'Property %s is selected.', 'precision-analytics' ),
				$property
			)
		) : '' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Lists the properties the service account can see and picks the one that receives this site\'s Measurement ID. Then click Save Changes, and Test connection.', 'precision-analytics' ) . '</p>';
		echo '</li>';

		echo '</ol></details></div></td></tr>';

		$this->serviceAccountScript( $email, $project );
	}

	/** "Key saved: name@project.iam.gserviceaccount.com (project p, key 1a2b3c4d)". */
	private function keyLine( string $prefix, ?array $summary ): string {
		if ( null === $summary ) {
			return $prefix . ' ' . __( '(unreadable)', 'precision-analytics' );
		}
		$details = array_filter(
			[
				'' !== $summary['project'] ? sprintf( /* translators: %s: Google Cloud project id. */ __( 'project %s', 'precision-analytics' ), $summary['project'] ) : '',
				'' !== $summary['key_id'] ? sprintf( /* translators: %s: first characters of the key id. */ __( 'key %s', 'precision-analytics' ), $summary['key_id'] ) : '',
			]
		);
		return trim( $prefix . ' ' . $summary['email'] . ( $details ? ' (' . implode( ', ', $details ) . ')' : '' ) );
	}

	/**
	 * Browser side of the setup: read the chosen key file (checked here first,
	 * and again on save), show/hide the panel for the chosen sign-in method,
	 * copy the email, and fill the property from "Find my properties".
	 */
	private function serviceAccountScript( string $email, string $project ): void {
		$config = [
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'precision_analytics_sa_properties' ),
			'email'    => $email,
			'project'  => $project,
			'property' => 'pa_reporting_property_id',
			'enabled'  => 'pa_reporting_enabled',
			'method'   => 'pa_reporting_auth_method',
			'key'      => 'pa_reporting_service_account_json',
			'i18n'     => [
				'notJson'     => __( 'That isn\'t a JSON key file. Use the .json file from the service account\'s Keys tab.', 'precision-analytics' ),
				'oauthClient' => __( 'That file is an OAuth client, not a service-account key. Use the JSON key from the service account\'s Keys tab instead.', 'precision-analytics' ),
				'notKey'      => __( 'That JSON file isn\'t a service-account key. Download a JSON key from the service account\'s Keys tab.', 'precision-analytics' ),
				'cutShort'    => __( 'That key\'s private key looks cut short or edited. Download a fresh JSON key and use the file as it is.', 'precision-analytics' ),
				/* translators: %s: service-account email. */
				'picked'      => __( 'Key for %s — click Save Changes to store it.', 'precision-analytics' ),
				'copied'      => __( 'Copied.', 'precision-analytics' ),
				'searching'   => __( 'Asking Google…', 'precision-analytics' ),
				'choose'      => __( 'Choose a property…', 'precision-analytics' ),
				/* translators: %s: GA4 Measurement ID (G-…). */
				'matched'     => __( 'Found the property that receives %s and selected it. Click Save Changes.', 'precision-analytics' ),
				/* translators: %s: GA4 property ID. */
				'selected'    => __( 'Selected property %s. Click Save Changes.', 'precision-analytics' ),
				/* translators: %d: number of GA4 properties. */
				'pick'        => __( 'Found %d properties — pick this site\'s, then click Save Changes.', 'precision-analytics' ),
				'failed'      => __( 'Couldn\'t reach Google:', 'precision-analytics' ),
			],
		];
		wp_print_inline_script_tag( 'window.paSaSetup=' . wp_json_encode( $config ) . ';' . self::serviceAccountJs(), [ 'id' => 'precision-analytics-sa-setup' ] );
	}

	/** The setup script (static text; its configuration is window.paSaSetup). */
	private static function serviceAccountJs(): string {
		// Runs once the page is parsed: the script sits inside the first panel,
		// before the OAuth panel and the property field exist.
		return <<<'JS'
(function (init) {
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})(function () {
	var c = window.paSaSetup, t = c.i18n, $ = function (id) { return document.getElementById(id); };
	var fmt = function (s, v) { return s.replace(/%[sd]/, v); };
	var keyBox = $(c.key), email = c.email;

	// Show only the panel for the chosen sign-in method.
	var method = $(c.method);
	var panels = function () {
		document.querySelectorAll('.pa-auth-panel').forEach(function (p) { p.hidden = method && p.getAttribute('data-auth') !== method.value; });
	};
	if (method) { method.addEventListener('change', panels); panels(); }

	var setEmail = function (value) {
		email = value;
		if ($('pa-sa-email')) { $('pa-sa-email').textContent = value; }
		if ($('pa-sa-copy')) { $('pa-sa-copy').disabled = !value; }
		if ($('pa-sa-find')) { $('pa-sa-find').disabled = !value; }
	};

	// Step 2: read the chosen key file in the browser (it is checked again on save).
	var check = function (text) {
		var data;
		try { data = JSON.parse(text); } catch (e) { return { error: t.notJson }; }
		if (!data || typeof data !== 'object') { return { error: t.notJson }; }
		if (data.installed || data.web) { return { error: t.oauthClient }; }
		if (data.type !== 'service_account' || !data.client_email || !data.private_key) { return { error: t.notKey }; }
		// A whole PEM key: both markers, and about 1,700 characters for Google's 2048-bit keys.
		var pem = String(data.private_key);
		if (!/-----BEGIN (RSA )?PRIVATE KEY-----/.test(pem) || !/-----END (RSA )?PRIVATE KEY-----/.test(pem) || pem.length < 800) { return { error: t.cutShort }; }
		return { email: String(data.client_email) };
	};
	// typed: pasted into the box. A wrong paste stays there so Save gives the
	// server's reason (and keeps the saved key); a wrong file is never queued.
	var useKey = function (text, typed) {
		var out = $('pa-sa-file-out'), r = check(text);
		out.className = r.error ? 'pa-warn' : 'pa-ok';
		if (r.error) { out.textContent = r.error; if (keyBox && !typed) { keyBox.value = ''; } return; }
		if (keyBox && !typed) { keyBox.value = text; }
		out.textContent = fmt(t.picked, r.email);
		setEmail(r.email);
	};
	var file = $('pa-sa-file');
	if (file) {
		file.addEventListener('change', function () {
			var f = file.files && file.files[0];
			if (!f) { return; }
			var reader = new FileReader();
			reader.onload = function () { useKey(String(reader.result || '')); };
			reader.readAsText(f);
		});
	}
	// Checked as it is pasted, not on "change": that fires as Save is pressed,
	// and the message it adds moves the button out from under the click.
	if (keyBox) {
		keyBox.addEventListener('input', function () {
			if (keyBox.value.trim()) { useKey(keyBox.value.trim(), true); } else { $('pa-sa-file-out').textContent = ''; }
		});
	}

	// Step 3: copy the email.
	if ($('pa-sa-copy')) {
		$('pa-sa-copy').addEventListener('click', function () {
			var done = function () { $('pa-sa-copy-out').textContent = t.copied; };
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(email).then(done);
			} else {
				var r = document.createRange(); r.selectNodeContents($('pa-sa-email'));
				var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
				document.execCommand('copy'); done();
			}
		});
	}

	// Step 4: list the properties and fill in the property ID.
	var select = $('pa-sa-props'), out = $('pa-sa-find-out');
	var choose = function (id, message) {
		var field = $(c.property);
		if (field) { field.value = id; }
		var enabled = $(c.enabled);
		if (enabled) { enabled.checked = true; }
		out.className = 'pa-ok';
		out.textContent = message;
	};
	if ($('pa-sa-find')) {
		$('pa-sa-find').addEventListener('click', function () {
			out.className = ''; out.textContent = t.searching;
			var body = new URLSearchParams({ action: 'precision_analytics_sa_properties', nonce: c.nonce, key: keyBox ? keyBox.value : '' });
			fetch(c.ajax, { method: 'POST', credentials: 'same-origin', body: body })
				.then(function (r) { return r.json(); })
				.then(function (r) {
					var d = r && r.data ? r.data : {};
					if (!r || !r.success) {
						out.className = 'pa-warn'; out.textContent = d.message || t.failed;
						if (d.link) {
							var a = document.createElement('a');
							a.href = d.link; a.target = '_blank'; a.rel = 'noopener noreferrer';
							a.textContent = d.link_text || d.link;
							out.appendChild(document.createTextNode(' ')); out.appendChild(a);
						}
						return;
					}
					select.innerHTML = '';
					var first = document.createElement('option'); first.value = ''; first.textContent = t.choose; select.appendChild(first);
					d.properties.forEach(function (p) {
						var o = document.createElement('option');
						o.value = p.id;
						o.textContent = (p.account ? p.account + ' › ' : '') + p.name + ' (' + p.id + ')';
						select.appendChild(o);
					});
					select.hidden = false;
					if (d.match) {
						select.value = d.match;
						choose(d.match, fmt(t.matched, d.measurement_id));
					} else if (d.properties.length === 1) {
						select.value = d.properties[0].id;
						choose(d.properties[0].id, fmt(t.selected, d.properties[0].id));
					} else {
						out.className = ''; out.textContent = fmt(t.pick, d.properties.length);
					}
				})
				.catch(function (e) { out.className = 'pa-warn'; out.textContent = t.failed + ' ' + e; });
		});
		select.addEventListener('change', function () { if (select.value) { choose(select.value, fmt(t.selected, select.value)); } });
	}
});
JS;
	}

	private function renderReportingActions(): void {
		$post = admin_url( 'admin-post.php' );
		?>
		<hr />
		<h2><?php esc_html_e( 'Actions', 'precision-analytics' ); ?></h2>
		<p>
			<form method="post" action="<?php echo esc_url( $post ); ?>" style="display:inline">
				<?php wp_nonce_field( 'precision_analytics_test' ); ?>
				<input type="hidden" name="action" value="precision_analytics_test" />
				<?php submit_button( __( 'Test connection', 'precision-analytics' ), 'secondary', 'submit', false ); ?>
			</form>
			&nbsp;
			<form method="post" action="<?php echo esc_url( $post ); ?>" style="display:inline">
				<?php wp_nonce_field( 'precision_analytics_sync_now' ); ?>
				<input type="hidden" name="action" value="precision_analytics_sync_now" />
				<?php submit_button( __( 'Sync now', 'precision-analytics' ), 'secondary', 'submit', false ); ?>
			</form>
		</p>
		<p class="description"><?php esc_html_e( 'Test verifies your credentials. Sync now refreshes the cached reports immediately.', 'precision-analytics' ); ?></p>
		<?php
	}

	// --- Save -------------------------------------------------------------

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$current = get_option( Options::OPTION, [] );
		$current = is_array( $current ) ? $current : [];
		$input   = is_array( $input ) ? $input : [];

		$clean = [];
		foreach ( $this->fieldSchema() as $path => $type ) {
			if ( ! $this->hasNested( $input, $path ) ) {
				continue;
			}
			$this->setNested( $clean, $path, $this->sanitizeValue( $this->getNested( $input, $path ), $type ) );
		}

		// The counter's rate: a blank or out-of-range entry keeps the stored
		// rate rather than clamping to 1 (every view — the costliest setting).
		if ( $this->hasNested( $input, 'counter.rate' ) ) {
			$raw = $this->getNested( $input, 'counter.rate' );
			if ( ! is_scalar( $raw ) || ! preg_match( '/^\s*\d+\s*$/', (string) $raw ) || (int) $raw < 1 || (int) $raw > Counter::MAX_RATE ) {
				$kept = max( 1, min( Counter::MAX_RATE, (int) ( $current['counter']['rate'] ?? 100 ) ) );
				$this->setNested( $clean, 'counter.rate', $kept );
				/* translators: %s: a number. */
				self::settingsMessage( 'pa_counter_rate', sprintf( __( 'The view counter\'s rate must be a whole number from 1 to 1,000, so it was kept at 1 in %s.', 'precision-analytics' ), number_format_i18n( $kept ) ), 'error' );
			}
		}

		// The Google tag gateway path: one that isn't usable — not one word, or
		// one WordPress answers on — keeps the stored path and says why.
		if ( $this->hasNested( $input, 'general.tag_path' ) ) {
			$raw  = $this->getNested( $input, 'general.tag_path' );
			$raw  = is_scalar( $raw ) ? trim( (string) $raw ) : '';
			$path = Gtag::path( $raw );
			if ( ( '' !== $raw && '' === $path ) || ( '' !== $path && self::pathTaken( $path ) ) ) {
				$this->setNested( $clean, 'general.tag_path', (string) ( $current['general']['tag_path'] ?? '' ) );
				self::settingsMessage( 'pa_tag_path', __( 'The Google tag gateway path wasn\'t saved: use one word that nothing on this site uses, such as /metrics.', 'precision-analytics' ), 'error' );
			}
		}

		// Exclude-roles checkbox group — validate against real roles.
		if ( isset( $input['sampling']['exclude_roles'] ) && is_array( $input['sampling']['exclude_roles'] ) ) {
			$valid  = array_keys( function_exists( 'get_editable_roles' ) ? get_editable_roles() : [] );
			$picked = array_map( 'sanitize_key', $input['sampling']['exclude_roles'] );
			$this->setNested( $clean, 'sampling.exclude_roles', array_values( array_intersect( $picked, $valid ) ) );
		}

		// A blank secret means "unchanged" — never wipe it on an ordinary save.
		// Must run BEFORE the merge (0.5.0–0.5.2 unset it afterwards, so every
		// save of the Reporting tab erased a stored client secret).
		if ( isset( $clean['reporting']['oauth_client_secret'] ) && '' === $clean['reporting']['oauth_client_secret'] ) {
			unset( $clean['reporting']['oauth_client_secret'] );
		}

		// The service-account key is write-only too: blank keeps the stored
		// key; a new one is validated and stored sealed; "Remove" clears it.
		// A file that isn't a usable key keeps the old one and says why.
		$this->sanitizeServiceAccountKey( $input, $clean );

		$merged = $this->mergeDeep( $current, $clean );

		// Turning click tracking on creates its table if it isn't there yet.
		if ( ! empty( $merged['clicks']['enabled'] ) ) {
			Store::maybeInstall();
		}
		// Reader features: work out what's trending as soon as they are saved on, not at the next cron.
		if ( ! empty( $merged['reader']['enabled'] ) ) {
			add_action( 'shutdown', [ self::class, 'refreshTrending' ] );
		}

		// …and the site view counter its own, and the ad-block tally its.
		if ( ! empty( $merged['counter']['enabled'] ) ) {
			CounterStore::maybeInstall();
			if ( ! empty( $merged['counter']['adblock'] ) && class_exists( AdBlockStore::class ) ) {
				AdBlockStore::maybeInstall();
			}
		}

		// React to credential / interval changes.
		$key_changed = ( $current['reporting']['service_account_json'] ?? '' ) !== ( $merged['reporting']['service_account_json'] ?? '' );
		if ( $key_changed ) {
			ServiceAccountAuth::forgetToken();
		}
		$client_changed = ( $current['reporting']['oauth_client_id'] ?? '' ) !== ( $merged['reporting']['oauth_client_id'] ?? '' )
			|| ( $current['reporting']['oauth_client_secret'] ?? '' ) !== ( $merged['reporting']['oauth_client_secret'] ?? '' );
		if ( $client_changed ) {
			OAuthAuth::forgetToken();
		}
		if ( ( $current['reporting']['sync_interval'] ?? 0 ) !== ( $merged['reporting']['sync_interval'] ?? 0 ) ) {
			Sync::reschedule();
		}
		// Cached reports belong to the property/account they came from.
		$source_changed = $key_changed
			|| ( $current['reporting']['property_id'] ?? '' ) !== ( $merged['reporting']['property_id'] ?? '' )
			|| ( $current['reporting']['auth_method'] ?? '' ) !== ( $merged['reporting']['auth_method'] ?? '' )
			|| (bool) ( $current['reporting']['host_filter'] ?? true ) !== (bool) ( $merged['reporting']['host_filter'] ?? true );
		if ( $source_changed ) {
			Cache::clear();
			delete_option( Reports::TIME_ZONE_OPTION ); // Another property may keep another clock.
		}

		return $merged;
	}

	/** @return array<string,string> dotted path => type spec. */
	private function fieldSchema(): array {
		$schema = [
			'general.measurement_id'           => 'text',
			'general.transport'                => 'enum:gtag,gtm',
			'general.gtm_id'                   => 'text',
			'general.debug_mode'               => 'bool',
			'general.tag_path'                 => 'tagpath',
			'sampling.enabled'                 => 'bool',
			'sampling.rate'                    => 'intrange:0:100',
			'sampling.exclude_logged_in'       => 'bool',
			'sampling.exclude_user_ids'        => 'text',
			'sampling.rules'                   => 'textarea',
			'consent.enabled'                  => 'bool',
			'consent.analytics_default'        => 'enum:granted,denied',
			'consent.ad_default'               => 'enum:granted,denied',
			'consent.eea_only'                 => 'bool',
			'consent.until_granted'            => 'bool',
			'consent.url_passthrough'          => 'bool',
			'consent.wait_for_update'          => 'intrange:0:10000',
			'reporting.enabled'                => 'bool',
			'reporting.property_id'            => 'text',
			'reporting.auth_method'            => 'enum:service_account,oauth',
			'reporting.oauth_client_id'        => 'text',
			'reporting.oauth_client_secret'    => 'text',
			'reporting.sync_interval'          => 'intrange:300:86400',
			'reporting.widget_enabled'         => 'bool',
			'reporting.host_filter'            => 'bool',
			'reporting.ai_also'                => 'sources',
			'reporting.ai_never'               => 'sources',
			'clicks.enabled'                   => 'bool',
			'clicks.authors'                   => 'text',
			'clicks.categories'                => 'text',
			'clicks.tags'                      => 'text',
			'clicks.ignore_domains'            => 'textarea',
			'clicks.count_logged_in'           => 'bool',
			'clicks.view_sample'               => 'intrange:0:1000',
			'counter.enabled'                  => 'bool',
			'counter.rate'                     => 'intrange:1:1000',
			'counter.adblock'                  => 'bool',
			'counter.adblock_cookie'           => 'text',
			'events.enabled'                   => 'bool',
			'events.outbound_links'            => 'bool',
			'events.file_downloads'            => 'bool',
			'events.download_exts'             => 'text',
			'events.scroll_depth'              => 'bool',
			'advanced.delete_data_on_uninstall' => 'bool',
			'reader.enabled'                   => 'bool',
			'reader.window_hours'              => 'enum:3,1,6,24',
			'reader.count'                     => 'intrange:1:20',
			'reader.floor_pct'                 => 'intrange:0:100',
			'reader.max_age_days'              => 'intrange:1:90',
			'reader.exclude_authors'           => 'text',
			'reader.exclude_categories'        => 'text',
			'reader.badge_single'              => 'bool',
			'reader.badge_cards'               => 'bool',
			'reader.box_after_content'         => 'bool',
			'reader.box_where'                 => 'enum:,before,prepend,append,after',
			'reader.box_target'                => 'selector',
			'reader.box_404'                   => 'bool',
			'reader.box_counts'                => 'bool',
			'reader.reading_enabled'           => 'bool',
			'reader.reading_min'               => 'intrange:10:100000',
			'reader.author_enabled'            => 'bool',
			'reader.author_where'              => 'enum:,before,prepend,append,after',
			'reader.author_target'             => 'selector',
			'reader.search_boost'              => 'bool',
			'reader.live_refresh'              => 'bool',
		];

		foreach ( array_keys( Dimensions::REGISTRY ) as $key ) {
			$schema[ "attributes.$key" ]        = 'bool';
			$schema[ "attributes.params.$key" ] = 'param';
		}

		return $schema;
	}

	/** @param mixed $raw */
	private function sanitizeValue( $raw, string $type ): mixed {
		if ( str_starts_with( $type, 'enum:' ) ) {
			$allowed = explode( ',', substr( $type, 5 ) );
			$value   = is_string( $raw ) ? $raw : '';
			return in_array( $value, $allowed, true ) ? $value : $allowed[0];
		}
		if ( str_starts_with( $type, 'intrange:' ) ) {
			[ , $min, $max ] = explode( ':', $type );
			return max( (int) $min, min( (int) $max, (int) $raw ) );
		}
		return match ( $type ) {
			'textarea' => sanitize_textarea_field( (string) $raw ),
			'selector' => self::sanitizeSelector( (string) $raw ),
			'param'    => Dimensions::sanitizeParam( (string) $raw ), // '' = use the default name.
			'tagpath'  => Gtag::path( (string) $raw ),
			'sources'  => AiSources::clean( (string) $raw ),
			'bool'     => (bool) $raw,
			'int'      => (int) $raw,
			default    => sanitize_text_field( (string) $raw ),
		};
	}

	/**
	 * Apply a submitted service-account key to $clean (see sanitize()).
	 * Messages go through add_settings_error(), shown by settings_errors().
	 *
	 * @param array<string,mixed> $input Raw submitted option.
	 * @param array<string,mixed> $clean Sanitized values so far.
	 */
	private function sanitizeServiceAccountKey( array $input, array &$clean ): void {
		unset( $clean['reporting']['service_account_json'] );
		$reporting = is_array( $input['reporting'] ?? null ) ? $input['reporting'] : [];

		if ( ! empty( $reporting['service_account_remove'] ) ) {
			$clean['reporting']['service_account_json'] = '';
			self::settingsMessage( 'pa_key_removed', __( 'Service-account key removed.', 'precision-analytics' ), 'success' );
			return;
		}

		$raw = is_string( $reporting['service_account_json'] ?? null ) ? trim( $reporting['service_account_json'] ) : '';
		if ( '' === $raw ) {
			return; // Unchanged.
		}
		// Our own sealed value (update_option() runs this on every write —
		// e.g. the upgrade sealing a legacy key): keep it if it opens here.
		if ( str_starts_with( $raw, ServiceAccountKey::SEALED_PREFIX ) ) {
			if ( null !== ServiceAccountKey::open( $raw ) ) {
				$clean['reporting']['service_account_json'] = $raw;
			}
			return;
		}

		$key = ServiceAccountKey::parse( $raw );
		if ( is_wp_error( $key ) ) {
			self::settingsMessage( 'pa_key_invalid', __( 'The key wasn\'t saved:', 'precision-analytics' ) . ' ' . $key->get_error_message(), 'error' );
			return; // The previously saved key (if any) stays.
		}

		$clean['reporting']['service_account_json'] = ServiceAccountKey::seal( $key['json'] );
		self::settingsMessage(
			'pa_key_saved',
			sprintf(
				/* translators: %s: service-account email. */
				__( 'Service-account key saved for %s.', 'precision-analytics' ),
				$key['email']
			),
			'success'
		);
	}

	private static function settingsMessage( string $code, string $message, string $type ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			// settings_errors() prints messages as raw HTML, and these carry
			// text from an uploaded file (the key's email): escape here.
			add_settings_error( Options::OPTION, $code, esc_html( $message ), $type );
		}
	}

	// --- Action handlers --------------------------------------------------

	public function handleSyncNow(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '-1' );
		}
		check_admin_referer( 'precision_analytics_sync_now' );

		$reports = new Reports( $this->options );
		if ( ! $reports->isConfigured() ) {
			$this->redirect( 'not_configured' );
		}
		$reports->syncAll();
		$this->redirect( 'synced' );
	}

	public function handleTest(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '-1' );
		}
		check_admin_referer( 'precision_analytics_test' );

		$reports = new Reports( $this->options );
		$result  = $reports->testConnection();

		if ( true === $result ) {
			$this->redirect( 'test_ok' ); // Reports::testConnection() recorded the proof.
		}

		$detail = is_wp_error( $result ) ? $result->get_error_message() : __( 'Unknown error.', 'precision-analytics' );
		$data   = is_wp_error( $result ) ? $result->get_error_data() : null;
		set_transient(
			'precision_analytics_notice',
			[
				'message'   => sprintf(
					/* translators: %s: what went wrong and how to fix it. */
					__( 'Connection failed: %s', 'precision-analytics' ),
					$detail
				),
				'link'      => is_array( $data ) && is_string( $data['link'] ?? null ) ? $data['link'] : '',
				'link_text' => is_array( $data ) && is_string( $data['link_text'] ?? null ) ? $data['link_text'] : '',
			],
			60
		);
		$this->redirect( 'test_fail' );
	}

	/**
	 * "Find my properties" (admin-ajax): the GA4 properties the service
	 * account can see, plus the one whose web stream has this site's
	 * Measurement ID. Uses the key just picked on the page if one was sent
	 * (so it works before Save), otherwise the saved key.
	 */
	public function handleFindProperties(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do that.', 'precision-analytics' ) ], 403 );
		}
		check_ajax_referer( 'precision_analytics_sa_properties', 'nonce' );

		// A key file's contents; validated by ServiceAccountKey::parse(), never stored here.
		$raw = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? trim( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$key = null;
		if ( '' !== $raw ) {
			$parsed = ServiceAccountKey::parse( $raw );
			if ( is_wp_error( $parsed ) ) {
				wp_send_json_error( self::errorPayload( $parsed ) );
			}
			$key = $parsed['json'];
		}

		$auth    = new ServiceAccountAuth( $this->options, $key );
		$summary = $auth->summary();
		if ( null === $summary ) {
			wp_send_json_error( [ 'message' => __( 'Add the key file in step 2 first.', 'precision-analytics' ) ] );
		}

		$client     = new AdminApiClient( $auth, [ 'project' => $summary['project'], 'email' => $summary['email'] ] );
		$properties = $client->properties();
		if ( is_wp_error( $properties ) ) {
			wp_send_json_error( self::errorPayload( $properties ) );
		}
		if ( [] === $properties ) {
			wp_send_json_error(
				[
					'message'   => sprintf(
						/* translators: %s: service-account email. */
						__( 'The service account %s can\'t see any GA4 properties yet. Finish step 3 (add it as a Viewer) — it can take a minute to apply — then try again.', 'precision-analytics' ),
						$summary['email']
					),
					'link'      => 'https://analytics.google.com/analytics/web/#/admin',
					'link_text' => __( 'Open Google Analytics Admin', 'precision-analytics' ),
				]
			);
		}

		$measurement_id = strtoupper( trim( $this->options->str( 'general.measurement_id' ) ) );
		wp_send_json_success(
			[
				'properties'     => $properties,
				'match'          => '' !== $measurement_id ? $client->findByMeasurementId( $properties, $measurement_id ) : null,
				'measurement_id' => $measurement_id,
			]
		);
	}

	/**
	 * The Attributes tab's check with Google Analytics (admin-ajax): from the
	 * copy kept ten minutes, or afresh for "Check again".
	 */
	public function handleDimensionCheck(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [], 403 );
		}
		check_ajax_referer( DimensionCheck::ACTION, 'nonce' );
		$reports = new Reports( $this->options );
		if ( ! $reports->isConfigured() ) {
			wp_send_json_success( [ 'html' => '<p class="description">' . esc_html__( 'Connect reporting on the Reporting tab first.', 'precision-analytics' ) . '</p>' ] );
		}
		$fresh = ! empty( $_POST['fresh'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		wp_send_json_success( [ 'html' => DimensionCheck::render( ( new DimensionCheck( $this->options, $reports ) )->run( $fresh ) ) ] );
	}

	/** @return array{message:string,link:string,link_text:string} */
	private static function errorPayload( \WP_Error $error ): array {
		$data = $error->get_error_data();
		return [
			'message'   => $error->get_error_message(),
			'link'      => is_array( $data ) && is_string( $data['link'] ?? null ) ? $data['link'] : '',
			'link_text' => is_array( $data ) && is_string( $data['link_text'] ?? null ) ? $data['link_text'] : '',
		];
	}

	private function redirect( string $notice ): void {
		wp_safe_redirect(
			add_query_arg(
				[ 'page' => self::PAGE, 'tab' => 'reporting', 'pa_notice' => $notice ],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private function maybeNotice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only.
		if ( ! isset( $_GET['pa_notice'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice  = sanitize_key( wp_unslash( $_GET['pa_notice'] ) );
		$stored  = get_transient( 'precision_analytics_notice' );
		$is_error = in_array( $notice, [ 'not_configured', 'test_fail', 'oauth_failed', 'oauth_no_client' ], true );
		// A stored notice may carry a fix link: [message, link, link_text].
		$link = '';
		if ( is_array( $stored ) ) {
			if ( is_string( $stored['link'] ?? null ) && '' !== $stored['link'] ) {
				$link = ' <a href="' . esc_url( $stored['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) ( $stored['link_text'] ?? $stored['link'] ) ) . '</a>';
			}
			$stored = (string) ( $stored['message'] ?? '' ); // Deleted below, like a plain one.
		}

		$message = match ( $notice ) {
			'synced'         => __( 'Reports synced.', 'precision-analytics' ),
			'test_ok'        => __( 'Connection succeeded — data is flowing.', 'precision-analytics' ),
			'not_configured' => __( 'Reporting is not configured yet — set a property ID and credentials.', 'precision-analytics' ),
			'test_fail'      => is_string( $stored ) && '' !== $stored ? $stored : __( 'Connection failed.', 'precision-analytics' ),
			'oauth_connected'    => __( 'Google connected — reporting can now read your GA4 data.', 'precision-analytics' ),
			'oauth_disconnected' => __( 'Google disconnected.', 'precision-analytics' ),
			'oauth_no_client'    => __( 'Add an OAuth client ID and secret first.', 'precision-analytics' ),
			'oauth_failed'       => is_string( $stored ) && '' !== $stored ? $stored : __( 'Google sign-in failed.', 'precision-analytics' ),
			default          => '',
		};
		if ( is_string( $stored ) ) {
			delete_transient( 'precision_analytics_notice' );
		}
		if ( '' === $message ) {
			return;
		}
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s%s</p></div>',
			$is_error ? 'error' : 'success',
			esc_html( $message ),
			$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above with esc_url()/esc_html().
		);
	}

	/**
	 * OAuth client fields + the Connect/Disconnect control. Shown always (the
	 * Authentication select governs which credentials are actually used), with
	 * live status so it is obvious whether Google is connected.
	 */
	private function oauthRows(): void {
		$auth      = new OAuthAuth( $this->options );
		$const_id  = defined( 'PA_GA4_OAUTH_CLIENT_ID' );
		$const_sec = defined( 'PA_GA4_OAUTH_CLIENT_SECRET' );

		$this->help( __( 'Sign in with Google (OAuth)', 'precision-analytics' ) );

		echo '<tr><td colspan="2"><details class="pa-setup-steps"' . ( $auth->isConnected() ? '' : ' open' ) . '><summary>' . esc_html__( 'Setup instructions', 'precision-analytics' ) . '</summary><div class="pa-inline-notice pa-callout">'
			. esc_html__( 'One-time setup: in Google Cloud Console create an OAuth client (Application type: Web application), enable the Google Analytics Data API, and add this exact redirect URI:', 'precision-analytics' )
			. ' <code>' . esc_html( OAuthAuth::redirectUri() ) . '</code>. '
			. esc_html__( 'Then paste the client ID and secret below and click Connect. The account you sign in with must have access to the GA4 property.', 'precision-analytics' )
			. '</div></details></td></tr>';

		if ( $const_id ) {
			echo '<tr><th scope="row">' . esc_html__( 'OAuth client ID', 'precision-analytics' ) . '</th><td><p class="description">'
				. esc_html__( 'Loaded from the PA_GA4_OAUTH_CLIENT_ID constant in wp-config.php.', 'precision-analytics' ) . '</p></td></tr>';
		} else {
			$this->inputRow( __( 'OAuth client ID', 'precision-analytics' ), 'reporting.oauth_client_id', 'text', '1234567890-abc.apps.googleusercontent.com' );
		}

		if ( $const_sec ) {
			echo '<tr><th scope="row">' . esc_html__( 'OAuth client secret', 'precision-analytics' ) . '</th><td><p class="description">'
				. esc_html__( 'Loaded from the PA_GA4_OAUTH_CLIENT_SECRET constant in wp-config.php.', 'precision-analytics' ) . '</p></td></tr>';
		} else {
			$this->secretRow(
				__( 'OAuth client secret', 'precision-analytics' ),
				'reporting.oauth_client_secret',
				__( 'Stored in the database. For better security, define PA_GA4_OAUTH_CLIENT_SECRET in wp-config.php instead.', 'precision-analytics' )
			);
		}

		echo '<tr><th scope="row">' . esc_html__( 'Google connection', 'precision-analytics' ) . '</th><td>';
		if ( $auth->isConnected() ) {
			$when = $auth->connectedAt();
			echo '<p><span class="dashicons dashicons-yes-alt" style="color:#38624A" aria-hidden="true"></span> <strong>' . esc_html__( 'Connected', 'precision-analytics' ) . '</strong>';
			if ( $when > 0 ) {
				echo ' <span class="description">';
				/* translators: %s: human-readable time difference. */
				printf( esc_html__( '(authorized %s ago)', 'precision-analytics' ), esc_html( human_time_diff( $when ) ) );
				echo '</span>';
			}
			echo '</p>';
			$this->postButton( 'precision_analytics_oauth_disconnect', __( 'Disconnect Google', 'precision-analytics' ) );
		} elseif ( $auth->hasClient() ) {
			$this->postButton( 'precision_analytics_oauth_connect', __( 'Connect Google Analytics', 'precision-analytics' ), 'primary' );
		} else {
			echo '<p class="description">' . esc_html__( 'Save a client ID and secret above, then a Connect button appears here.', 'precision-analytics' ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * A write-only secret field: the stored value is never echoed into the
	 * page. Submitting it empty keeps whatever is already saved (see sanitize).
	 */
	private function secretRow( string $label, string $path, string $help = '' ): void {
		$id    = $this->id( $path );
		$saved = '' !== trim( $this->options->str( $path ) );

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="password" id="' . esc_attr( $id ) . '" name="' . esc_attr( $this->name( $path ) ) . '" value="" autocomplete="new-password" class="regular-text" placeholder="'
			. esc_attr( $saved ? __( '•••••••• (saved — leave blank to keep)', 'precision-analytics' ) : '' ) . '" />';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** A small self-contained admin-post form button. */
	/** A button for an admin-post action, inside the settings form; its own form follows that one (see $later_forms). */
	private function postButton( string $action, string $label, string $type = 'secondary' ): void {
		$id                       = 'pa-form-' . sanitize_html_class( $action );
		$this->later_forms[ $id ] = $action;
		echo '<button type="submit" form="' . esc_attr( $id ) . '" class="button button-' . esc_attr( $type ) . '">' . esc_html( $label ) . '</button>';
	}

	private function renderLaterForms(): void {
		foreach ( $this->later_forms as $id => $action ) {
			echo '<form id="' . esc_attr( $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" hidden>';
			wp_nonce_field( $action );
			echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" /></form>';
		}
		$this->later_forms = [];
	}

	// --- OAuth handlers ---------------------------------------------------

	public function handleOauthConnect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '-1' );
		}
		check_admin_referer( 'precision_analytics_oauth_connect' );

		$auth = new OAuthAuth( $this->options );
		if ( ! $auth->hasClient() ) {
			$this->redirect( 'oauth_no_client' );
		}
		// Off-site to Google's consent screen — not wp_safe_redirect.
		wp_redirect( $auth->beginAuthorization() ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	/** Google redirects back here with ?code&state (or ?error). */
	public function handleOauthCallback(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '-1' );
		}

		$auth = new OAuthAuth( $this->options );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- state is the CSRF token here.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $auth->verifyState( $state ) ) {
			$this->failNotice( __( 'The Google sign-in could not be verified (expired or mismatched state). Please try again.', 'precision-analytics' ) );
		}
		if ( '' !== $error || '' === $code ) {
			$this->failNotice(
				'' !== $error
					/* translators: %s: error code returned by Google. */
					? sprintf( __( 'Google returned an error: %s', 'precision-analytics' ), $error )
					: __( 'Google did not return an authorization code.', 'precision-analytics' )
			);
		}

		$result = $auth->exchangeCode( $code );
		if ( is_wp_error( $result ) ) {
			$this->failNotice( $result->get_error_message() );
		}
		$this->redirect( 'oauth_connected' );
	}

	public function handleOauthDisconnect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '-1' );
		}
		check_admin_referer( 'precision_analytics_oauth_disconnect' );

		( new OAuthAuth( $this->options ) )->disconnect();
		$this->redirect( 'oauth_disconnected' );
	}

	/** Stash a message for the next screen and bounce back to Reporting. */
	private function failNotice( string $message ): void {
		set_transient( 'precision_analytics_notice', $message, 60 );
		$this->redirect( 'oauth_failed' );
	}

	// --- Field renderers --------------------------------------------------

	/**
	 * Google tag gateway: the path Google's tag loads through on this site,
	 * and a button that asks that path for the tag as a visitor's browser
	 * would, so a gateway that isn't on yet is caught before it's saved.
	 */
	private function tagGatewayRows(): void {
		$this->section(
			'pa-gateway',
			__( 'Google tag gateway', 'precision-analytics' ),
			__( 'Load Google\'s tag through a path on this site instead of googletagmanager.com, so blockers that stop Google\'s own address no longer keep those readers out of GA4. Turn the gateway on first, in Google\'s tag settings with your CDN (Cloudflare\'s is free), with the same path. Then test the path here and save.', 'precision-analytics' )
		);
		echo '<tr><td colspan="2"><div class="pa-inline-notice pa-callout"><strong>' . esc_html__( 'Before you turn it on:', 'precision-analytics' ) . '</strong> '
			. esc_html__( 'GA4\'s figures rise from that day, as readers whose blockers stopped googletagmanager.com are counted again, and more on some posts than others. Reports, authors\' numbers and anything else reading this GA4 property (other plugins included) see the rise. Start it at the beginning of a reporting or payment period. And if anything reading this property should count only views with ads not blocked (pay per view, a share of ad revenue), leave it off: most of the readers it adds block ads.', 'precision-analytics' )
			. '</div></td></tr>';
		$this->inputRow(
			__( 'Gateway path', 'precision-analytics' ),
			'general.tag_path',
			'text',
			'/metrics',
			__( 'One word, the same as the gateway\'s, such as /metrics. Blank: Google\'s tag loads from googletagmanager.com. If the path stops answering with Google\'s tag, pages load it from googletagmanager.com instead, so GA4 keeps counting.', 'precision-analytics' )
		);
		echo '<tr><th scope="row">' . esc_html__( 'Test the path', 'precision-analytics' ) . '</th><td>';
		echo '<button type="button" class="button" id="pa-gateway-test">' . esc_html__( 'Test', 'precision-analytics' ) . '</button> ';
		echo '<span id="pa-gateway-out" class="description" role="status"></span>';
		echo '<p class="description">' . esc_html__( 'Asks the path in the box for Google\'s tag, as a reader\'s browser would. Nothing is saved or sent to GA4.', 'precision-analytics' ) . '</p></td></tr>';
		$strings = [
			'path'      => $this->id( 'general.tag_path' ),
			'mid'       => $this->id( 'general.measurement_id' ),
			'gtm'       => $this->id( 'general.gtm_id' ),
			'transport' => $this->id( 'general.transport' ),
			'checking'  => __( 'Asking the path…', 'precision-analytics' ),
			'ok'        => __( '✓ Google\'s tag answers at this path. Save to use it.', 'precision-analytics' ),
			'none'      => __( '✗ Google\'s tag doesn\'t answer at this path yet. Is the gateway on, with this path?', 'precision-analytics' ),
			'other'     => __( '✗ Something answers at this path, but not Google\'s tag. Is the gateway on, with this path?', 'precision-analytics' ),
			'bad'       => __( 'Enter one word, such as /metrics.', 'precision-analytics' ),
			'noid'      => __( 'Enter the Measurement ID (or, with Tag Manager, the container ID) first.', 'precision-analytics' ),
			'fail'      => __( '✗ The request failed. A blocker in this browser can do that: try a private window without extensions.', 'precision-analytics' ),
		];
		wp_print_inline_script_tag(
			'(function(){var c=' . wp_json_encode( $strings ) . ',b=document.getElementById("pa-gateway-test"),o=document.getElementById("pa-gateway-out");if(!b||!o||!window.fetch)return;'
			. 'function v(i){var e=document.getElementById(i);return e?String(e.value).trim():"";}'
			. 'b.addEventListener("click",function(){var p=v(c.path).replace(/^https?:\/\/[^\/?#]+/i,"").replace(/^\/+|\/+$/g,"");'
			. 'if(!/^[A-Za-z0-9_-]{1,100}$/.test(p)){o.textContent=c.bad;return;}'
			. 'var g=v(c.transport)==="gtm",id=g?v(c.gtm):v(c.mid);if(!id){o.textContent=c.noid;return;}'
			. 'o.textContent=c.checking;'
			// A redirect (WordPress guessing a post for an unknown address) is not the gateway answering.
			. 'fetch("/"+p+(g?"/gtm.js?id=":"/gtag/js?id=")+encodeURIComponent(id),{credentials:"omit",cache:"no-store",redirect:"manual"})'
			. '.then(function(r){if(!r.ok){o.textContent=c.none+(r.status?" (HTTP "+r.status+")":"");return;}'
			. 'return r.text().then(function(t){o.textContent=/google_tag_(manager|data)/.test(t)?c.ok:c.other;});})'
			. '.catch(function(){o.textContent=c.fail;});});})();',
			[ 'id' => 'precision-analytics-gateway-test' ]
		);
	}

	/**
	 * Whether something on this site answers on $path ("/metrics"): a page,
	 * or a post type's or taxonomy's archive. A gateway would take it over.
	 */
	private static function pathTaken( string $path ): bool {
		$slug = strtolower( substr( $path, 1 ) );
		if ( function_exists( 'get_page_by_path' ) && null !== get_page_by_path( $slug, 'OBJECT', 'page' ) ) {
			return true;
		}
		$bases = [];
		foreach ( function_exists( 'get_post_types' ) ? get_post_types( [ 'public' => true ], 'objects' ) : [] as $type ) {
			$bases[] = is_array( $type->rewrite ?? null ) ? (string) ( $type->rewrite['slug'] ?? '' ) : '';
			$bases[] = is_string( $type->has_archive ?? null ) ? $type->has_archive : '';
		}
		foreach ( function_exists( 'get_taxonomies' ) ? get_taxonomies( [ 'public' => true ], 'objects' ) : [] as $tax ) {
			$bases[] = is_array( $tax->rewrite ?? null ) ? (string) ( $tax->rewrite['slug'] ?? '' ) : '';
		}
		foreach ( $bases as $base ) {
			if ( '' !== $base && strtolower( strtok( trim( $base, '/' ), '/' ) ?: '' ) === $slug ) {
				return true;
			}
		}
		return false;
	}

	private function inputRow( string $label, string $path, string $type = 'text', string $placeholder = '', string $help = '' ): void {
		$id = $this->id( $path );
		// Number fields get the range sanitize() accepts, so the browser flags a typo before saving.
		$range = '';
		if ( 'number' === $type && preg_match( '/^intrange:(-?\d+):(-?\d+)$/', $this->fieldSchema()[ $path ] ?? '', $m ) ) {
			$range = ' min="' . esc_attr( $m[1] ) . '" max="' . esc_attr( $m[2] ) . '" step="1"' . ( 'counter.rate' === $path ? ' required' : '' );
		}
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="%3$s" id="%1$s" name="%4$s" value="%5$s" class="regular-text" placeholder="%6$s"' . $range . ' />%7$s</td></tr>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $range is built from escaped parts.
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $this->name( $path ) ),
			esc_attr( (string) $this->options->get( $path, '' ) ),
			esc_attr( $placeholder ),
			'' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	private function textareaRow( string $label, string $path, string $help = '', int $rows = 5 ): void {
		$id = $this->id( $path );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $this->name( $path ) ) . '" rows="' . absint( $rows ) . '" class="large-text code">'
			. esc_textarea( (string) $this->options->get( $path, '' ) ) . '</textarea>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** @param array<string,string> $choices */
	private function selectRow( string $label, string $path, array $choices ): void {
		$id      = $this->id( $path );
		$current = (string) $this->options->get( $path, '' );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $this->name( $path ) ) . '">';
		foreach ( $choices as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></td></tr>';
	}

	private function checkboxRow( string $label, string $path, string $help = '' ): void {
		$id   = $this->id( $path );
		$name = $this->name( $path );
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label for="' . esc_attr( $id ) . '">';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />';
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( $this->options->bool( $path ), true, false ) . ' /> ';
		echo esc_html( $help );
		echo '</label></td></tr>';
	}

	/**
	 * Where a box goes, by CSS selector: before the element, at its start or
	 * end, or after it. Moved by the page script as soon as the page's HTML
	 * is in; with no match (or no JavaScript) the box stays after the article.
	 */
	private function placementRows( string $box ): void {
		$this->selectRow(
			__( 'Place it', 'precision-analytics' ),
			"reader.{$box}_where",
			[
				''        => __( 'After the article text (default)', 'precision-analytics' ),
				'before'  => __( 'Before the element below', 'precision-analytics' ),
				'prepend' => __( 'Inside the element below, at its start', 'precision-analytics' ),
				'append'  => __( 'Inside the element below, at its end', 'precision-analytics' ),
				'after'   => __( 'After the element below', 'precision-analytics' ),
			]
		);
		$this->inputRow(
			__( 'Element (CSS selector)', 'precision-analytics' ),
			"reader.{$box}_target",
			'text',
			'author' === $box ? '.author-box' : '#comments',
			__( 'A class (.author-box), an ID (#comments) or any CSS selector; the first match on the page is used. The box is moved there as soon as that part of the page has loaded, before readers reach it. Where nothing matches, it stays after the article text. Purge the page cache after changing this.', 'precision-analytics' )
		);
	}

	/** A CSS selector, kept to the characters selectors use (it ends up in an HTML attribute and document.querySelector()). */
	private static function sanitizeSelector( string $raw ): string {
		$clean = preg_replace( '/[^A-Za-z0-9_\-#.:\[\]="\' >+~*(),^$|]/', '', wp_strip_all_tags( $raw ) );
		return substr( trim( (string) $clean ), 0, 200 );
	}

	/** After a save with reader features on: what's trending, now (the next request sees it). */
	public static function refreshTrending(): void {
		if ( class_exists( Trending::class ) ) {
			( new Trending( new Options() ) )->refresh( null, true ); // The authors' week too: it may be empty from before.
		}
	}

	/** The Reader features tab: one switch per feature, grouped as the features are numbered. */
	private function readerTab(): void {
		$code = static fn( string $text ): string => '<code>' . esc_html( $text ) . '</code>';
		$note = static function ( string $html, bool $warn = false ): void {
			echo '<tr><td colspan="2"><div class="pa-inline-notice' . ( $warn ? '' : ' pa-callout' ) . '">' . $html . '</div></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		};

		if ( $this->options->bool( 'counter.enabled' ) ) {
			/* translators: %s: a number (1 in N views). */
			$note( esc_html( sprintf( __( 'Site view counter: on, counting 1 in %s views (Reporting tab).', 'precision-analytics' ), number_format_i18n( Counter::rate( $this->options ) ) ) ) );
		} else {
			$note( esc_html__( 'The site view counter is off. Reader features use its counts: turn it on under Reporting → Site view counter first.', 'precision-analytics' ), true );
		}
		$this->checkboxRow( __( 'Reader features', 'precision-analytics' ), 'reader.enabled', __( 'Turn on reader features (each one below has its own switch too)', 'precision-analytics' ) );
		$this->checkboxRow( __( 'Keep cached pages current', 'precision-analytics' ), 'reader.live_refresh', __( 'Each page view asks the site once for what\'s trending now (/wp-json/precision-analytics/v1/now, which caches keep for a minute), so the badge, the boxes and "reading now" stay current on cached pages. Off: pages show what was trending when they were made, and nothing is asked — no requests to /now (the badge then shows only on stories trending when the page was made, and "reading now" doesn\'t show). Pages already cached keep asking until they are made again, so clear the page cache (and your CDN\'s, if you use one) after turning this off. Turning reader features off altogether still answers the requests pages cached before send, with an empty reply caches keep.', 'precision-analytics' ) );

		$this->section( 'pa-trending-def', __( 'What counts as trending', 'precision-analytics' ), __( 'One definition, used by the badge, the Trending Now boxes and search.', 'precision-analytics' ) );
		$this->selectRow(
			__( 'Window', 'precision-analytics' ),
			'reader.window_hours',
			[
				'1'  => __( 'Most views in the last hour', 'precision-analytics' ),
				'3'  => __( 'Most views in the last 3 hours', 'precision-analytics' ),
				'6'  => __( 'Most views in the last 6 hours', 'precision-analytics' ),
				'24' => __( 'Most views in the last 24 hours', 'precision-analytics' ),
			]
		);
		$this->inputRow( __( 'How many stories trend', 'precision-analytics' ), 'reader.count', 'number', '5', __( 'At most. The badge goes on these; the boxes list the next ones too.', 'precision-analytics' ) );
		$this->inputRow( __( 'Only if at least (%)', 'precision-analytics' ), 'reader.floor_pct', 'number', '25', __( 'Of the top story’s views, so a quiet night doesn’t badge weak stories. A story also needs a few counted views at least.', 'precision-analytics' ) );
		$this->inputRow( __( 'Published within (days)', 'precision-analytics' ), 'reader.max_age_days', 'number', '7' );
		$this->inputRow( __( 'Never include authors', 'precision-analytics' ), 'reader.exclude_authors', 'text', 'promotedpost', __( 'Usernames, author slugs or user IDs, comma-separated (for example sponsored posts).', 'precision-analytics' ) );
		$this->inputRow( __( 'Never include categories', 'precision-analytics' ), 'reader.exclude_categories', 'text', 'sponsored', __( 'Category slugs, comma-separated.', 'precision-analytics' ) );

		$this->section( 'pa-reader-badge', __( '1 · Trending badge', 'precision-analytics' ), '' );
		$this->checkboxRow( __( 'On articles', 'precision-analytics' ), 'reader.badge_single', __( 'Show TRENDING above the headline of a trending story (GeneratePress). Recent articles keep a slim row for it, so the badge can appear on cached pages within a minute without moving anything.', 'precision-analytics' ) );
		$this->checkboxRow( __( 'On cards and search results', 'precision-analytics' ), 'reader.badge_cards', __( 'Show it on trending stories in search results (GeneratePress) and wherever a template calls pa_trending_badge()', 'precision-analytics' ) );
		$note( esc_html__( 'Homepage cards need one line in the template, inside the element that holds each card’s image (give it position: relative):', 'precision-analytics' ) . ' ' . $code( "<?php if ( function_exists( 'pa_trending_badge' ) ) { pa_trending_badge(); } ?>" ) );

		$this->section( 'pa-reader-box', __( '2 · Trending Now box', 'precision-analytics' ), '' );
		$note(
			sprintf(
				/* translators: 1: a link to the Shortcode builder tab, 2: a line of template code. */
				esc_html__( 'Sidebar: add the “Trending Now (Precision Analytics)” widget under Appearance → Widgets. It can replace a popular-posts widget and keep its title. Anywhere else — or for a box of your own, with or without images, numbers, authors and view counts, over any time from an hour to 30 days or of all time — make a [pa_trending] shortcode on the %1$s tab, or, in a template, %2$s', 'precision-analytics' ),
				'<a href="' . esc_url( add_query_arg( [ 'page' => self::PAGE, 'tab' => 'shortcodes' ], admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Shortcode builder', 'precision-analytics' ) . '</a>',
				$code( "<?php if ( function_exists( 'pa_trending_box' ) ) { pa_trending_box( [ 'layout' => 'strip', 'count' => 4 ] ); } ?>" )
			)
		);
		$this->checkboxRow( __( 'End of articles', 'precision-analytics' ), 'reader.box_after_content', __( 'Show four stories with images after the article text. A sidebar box on the same page then shows the next ones, and hides on small screens.', 'precision-analytics' ) );
		$this->placementRows( 'box' );
		$this->checkboxRow( __( '404 page', 'precision-analytics' ), 'reader.box_404', __( 'Show six trending stories on the “page not found” page (GeneratePress)', 'precision-analytics' ) );
		$this->checkboxRow( __( 'View counts', 'precision-analytics' ), 'reader.box_counts', __( 'Show each story’s view count in the boxes (off: ranks only)', 'precision-analytics' ) );

		$this->section( 'pa-reader-reading', __( '3 · Reading now', 'precision-analytics' ), '' );
		$this->checkboxRow( __( 'Reader count', 'precision-analytics' ), 'reader.reading_enabled', __( 'Show “1,200+ reading now” beside the badge on trending stories — from Google’s live report: readers in the last 5 minutes, always rounded down, shown once per page view, hidden when the figure is over 3 minutes old. Needs reporting connected; off while GA4 sampling is on.', 'precision-analytics' ) );
		$this->inputRow( __( 'Only when at least', 'precision-analytics' ), 'reader.reading_min', 'number', '100', __( 'Readers (10 or more, so a count rounded down is never 0).', 'precision-analytics' ) );

		$this->section( 'pa-reader-author', __( '4 · More from the author', 'precision-analytics' ), '' );
		$this->checkboxRow( __( 'After the article', 'precision-analytics' ), 'reader.author_enabled', __( 'Show the author’s 3 most read stories this week (their latest when fewer were read; hidden for guest and syndicated bylines)', 'precision-analytics' ) );
		$this->placementRows( 'author' );
		$note( esc_html__( 'Or place it yourself: turn it off here and put', 'precision-analytics' ) . ' ' . $code( '[pa_author_most_read]' ) . ' ' . esc_html__( 'in a widget, a GeneratePress Element or a template.', 'precision-analytics' ) );

		$this->section( 'pa-reader-search', __( '5 · Search', 'precision-analytics' ), '' );
		$this->checkboxRow( __( 'Trending first', 'precision-analytics' ), 'reader.search_boost', __( 'On page 1 of search results, move up to 3 trending stories whose headline contains every search word to the top. The other results and pages keep their order.', 'precision-analytics' ) );

		$this->section( 'pa-reader-newsletter', __( '6 · Newsletter and templates', 'precision-analytics' ), __( 'For a newsletter’s “Most read” list, or any template: post IDs, most read first, from the same counter (needs only the counter, not the switch above).', 'precision-analytics' ) );
		echo '<tr><td colspan="2"><pre class="pa-code">' . esc_html( "\$ids = function_exists( 'pa_popular_post_ids' ) ? pa_popular_post_ids( [ 'window' => '3h', 'count' => 25, 'exclude_authors' => [ 90 ] ] ) : [];" ) . '</pre></td></tr>';
	}

	/** @return array<string,string> Advanced tab sections: anchor => title. */
	private function advancedSections(): array {
		return [
			'pa-consent'  => __( 'Consent Mode (EEA/UK)', 'precision-analytics' ),
			'pa-tuning'   => __( 'Fine-tuning', 'precision-analytics' ),
			'pa-events'   => __( 'Client-side events', 'precision-analytics' ),
			'pa-debug'    => __( 'Troubleshooting', 'precision-analytics' ),
			'pa-data'     => __( 'Data', 'precision-analytics' ),
		];
	}

	/** A section heading row; $id is its anchor. */
	private function section( string $id, string $title, string $intro ): void {
		echo '<tr class="pa-section" id="' . esc_attr( $id ) . '"><td colspan="2"><h2>' . esc_html( $title ) . '</h2>'
			. ( '' !== $intro ? '<p class="description">' . esc_html( $intro ) . '</p>' : '' )
			. '</td></tr>';
	}

	private function help( string $text ): void {
		echo '<tr><td colspan="2"><p class="description"><strong>' . esc_html( $text ) . '</strong></p></td></tr>';
	}

	/** @return array<string,string> */
	private function grantedDeniedChoices(): array {
		return [
			'denied'  => __( 'Denied', 'precision-analytics' ),
			'granted' => __( 'Granted', 'precision-analytics' ),
		];
	}

	private function trackingId(): string {
		return 'gtm' === $this->options->str( 'general.transport', 'gtag' )
			? $this->options->str( 'general.gtm_id' )
			: $this->options->str( 'general.measurement_id' );
	}

	// --- Path helpers -----------------------------------------------------

	private function name( string $path ): string {
		return Options::OPTION . '[' . implode( '][', explode( '.', $path ) ) . ']';
	}

	private function id( string $path ): string {
		return 'pa_' . str_replace( '.', '_', $path );
	}

	/** @param array<string,mixed> $array */
	private function hasNested( array $array, string $path ): bool {
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $array ) || ! array_key_exists( $segment, $array ) ) {
				return false;
			}
			$array = $array[ $segment ];
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $array
	 * @return mixed
	 */
	private function getNested( array $array, string $path ): mixed {
		foreach ( explode( '.', $path ) as $segment ) {
			$array = $array[ $segment ];
		}
		return $array;
	}

	/**
	 * @param array<string,mixed> $array
	 * @param mixed               $value
	 */
	private function setNested( array &$array, string $path, $value ): void {
		$segments = explode( '.', $path );
		$ref      = &$array;
		foreach ( $segments as $i => $segment ) {
			if ( $i === count( $segments ) - 1 ) {
				$ref[ $segment ] = $value;
			} else {
				if ( ! isset( $ref[ $segment ] ) || ! is_array( $ref[ $segment ] ) ) {
					$ref[ $segment ] = [];
				}
				$ref = &$ref[ $segment ];
			}
		}
	}

	/**
	 * @param array<string,mixed> $base
	 * @param array<string,mixed> $over
	 * @return array<string,mixed>
	 */
	private function mergeDeep( array $base, array $over ): array {
		foreach ( $over as $key => $value ) {
			if ( is_array( $value ) && ! array_is_list( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) ) {
				$base[ $key ] = $this->mergeDeep( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}
}
