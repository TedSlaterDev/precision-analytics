<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;
use OrchardGrove\PrecisionAnalytics\Settings\ShortcodeBuilder;
use ReflectionMethod;

/**
 * The settings tabs after 0.8.7's move (Sampling and Consent into Advanced,
 * with the fine-tuning): every saved setting is still on exactly one tab —
 * a field on no tab could never be changed, and one on two would be saved
 * by whichever tab was saved last — and old tab links land on their section.
 */
final class SettingsTabsTest extends TestCase {

	/** @var array<string,mixed> */
	private array $stored = [];

	protected function setUp(): void {
		parent::setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => Options::OPTION === $name ? $this->stored : $default );
		Functions\when( 'checked' )->alias( static fn( $a, $b = true, $echo = true ) => (string) $a === (string) $b ? ' checked="checked"' : '' );
		Functions\when( 'selected' )->alias( static fn( $a, $b = true, $echo = true ) => (string) $a === (string) $b ? ' selected="selected"' : '' );
		Functions\when( 'get_editable_roles' )->justReturn( [ 'administrator' => [ 'name' => 'Administrator' ], 'editor' => [ 'name' => 'Editor' ] ] );
		Functions\when( 'translate_user_role' )->returnArg( 1 );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => number_format( (float) $n ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'rest_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_user_by' )->justReturn( false );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_print_inline_script_tag' )->justReturn( '' );
		Functions\when( 'wp_add_inline_script' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->justReturn( '' );
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) $s ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $s ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
		Functions\when( 'site_url' )->alias( static fn( $path = '' ) => 'https://example.test/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				throw new RequestEnded( 'redirect', $url );
			}
		);
	}

	protected function tearDown(): void {
		unset( $_GET['tab'] );
		parent::tearDown();
	}

	private function tab( string $tab ): string {
		$render = new ReflectionMethod( SettingsPage::class, 'renderTab' );
		$level  = ob_get_level();
		ob_start();
		try {
			$render->invoke( new SettingsPage( new Options() ), $tab );
		} finally {
			$html = '';
			while ( ob_get_level() > $level ) {
				$html = (string) ob_get_clean() . $html;
			}
		}
		return $html;
	}

	/** @return string[] Dotted paths of the option fields in $html. */
	private static function fields( string $html ): array {
		preg_match_all( '/name="precision_analytics\[([^"]+)\]"/', $html, $m );
		$paths = array_map( static fn( $name ) => str_replace( '][', '.', rtrim( $name, '[]' ) ), $m[1] );
		return array_values( array_unique( array_map( static fn( $path ) => rtrim( $path, '.' ), $paths ) ) );
	}

	public function testEverySettingIsOnExactlyOneTab(): void {
		$schema = ( new ReflectionMethod( SettingsPage::class, 'fieldSchema' ) )->invoke( new SettingsPage( new Options() ) );
		$tabs   = ( new ReflectionMethod( SettingsPage::class, 'tabs' ) )->invoke( new SettingsPage( new Options() ) );
		$this->assertSame( [ 'general', 'attributes', 'reporting', 'clicks', 'reader', 'shortcodes', 'advanced' ], array_keys( $tabs ) );

		$where = [];
		foreach ( array_keys( $tabs ) as $tab ) {
			foreach ( self::fields( $this->tab( $tab ) ) as $path ) {
				$where[ $path ][] = $tab;
			}
		}
		$expected = array_merge( array_keys( $schema ), [ 'sampling.exclude_roles', 'reporting.service_account_json' ] );
		foreach ( $expected as $path ) {
			if ( 'reporting.service_account_json' === $path || 'reporting.oauth_client_secret' === $path ) {
				continue; // Write-only; rendered by their own setup panels.
			}
			$this->assertCount( 1, $where[ $path ] ?? [], $path . ' is on: ' . implode( ', ', $where[ $path ] ?? [ 'no tab' ] ) );
		}
		$this->assertSame( [], array_diff( array_keys( $where ), $expected, [ 'reporting.oauth_client_secret', 'reporting.service_account_json', 'reporting.service_account_remove' ] ), 'Nothing rendered that isn\'t saved.' );
	}

	public function testTheEsotericSettingsAreOnAdvanced(): void {
		$advanced = self::fields( $this->tab( 'advanced' ) );
		foreach ( [ 'consent.enabled', 'consent.eea_only', 'general.debug_mode', 'reporting.sync_interval', 'events.enabled', 'advanced.delete_data_on_uninstall' ] as $path ) {
			$this->assertContains( $path, $advanced );
		}
		$general = self::fields( $this->tab( 'general' ) );
		foreach ( [ 'sampling.exclude_logged_in', 'sampling.exclude_roles', 'sampling.exclude_user_ids' ] as $path ) {
			$this->assertContains( $path, $general, 'Who isn\'t tracked is a standard setting.' );
		}
		// Each thing that collects data has its sampling where it is set up.
		foreach ( [ 'sampling.enabled', 'sampling.rate', 'sampling.rules' ] as $path ) {
			$this->assertContains( $path, $general, 'GA4 sampling is with GA4\'s settings.' );
		}
		$clicks = self::fields( $this->tab( 'clicks' ) );
		foreach ( [ 'clicks.view_sample', 'clicks.count_logged_in' ] as $path ) {
			$this->assertContains( $path, $clicks, 'Click tracking\'s view rate is with click tracking.' );
		}
		$reporting = self::fields( $this->tab( 'reporting' ) );
		$this->assertContains( 'counter.enabled', $reporting );
		$this->assertContains( 'counter.rate', $reporting, 'The counter\'s rate sits with its switch, apart from GA4 sampling.' );
		$this->assertNotContains( 'counter.rate', $advanced );
		$this->assertContains( 'reporting.ai_also', $reporting, 'AI readers\' lists sit with the reports.' );
		$this->assertContains( 'reporting.ai_never', $reporting );
		$this->assertStringContainsString( '<tr class="pa-section" id="pa-ai-sources">', $this->tab( 'reporting' ) );
		$this->assertMatchesRegularExpression( '/name="precision_analytics\[counter\]\[rate\]"[^>]*min="1" max="1000" step="1" required/', $this->tab( 'reporting' ), 'The browser flags a blank or out-of-range rate before saving.' );
		$this->assertMatchesRegularExpression( '/name="precision_analytics\[clicks\]\[view_sample\]"[^>]*min="0" max="1000"/', $this->tab( 'clicks' ), '0 turns click-tracking views off, so it stays allowed there.' );
	}

	public function testAdvancedHasAnIndexOfItsSections(): void {
		$html = $this->tab( 'advanced' );
		foreach ( [ 'pa-consent', 'pa-tuning', 'pa-events', 'pa-debug', 'pa-data' ] as $id ) {
			$this->assertStringContainsString( 'id="' . $id . '"', $html );
		}
		$this->assertStringNotContainsString( 'id="pa-sampling"', $html );
		$this->assertStringContainsString( 'id="pa-sampling"', $this->tab( 'general' ) );
		$intro = new ReflectionMethod( SettingsPage::class, 'tabIntro' );
		ob_start();
		$intro->invoke( new SettingsPage( new Options() ), 'advanced' );
		$toc = (string) ob_get_clean();
		$this->assertStringContainsString( '<a href="#pa-consent">Consent Mode (EEA/UK)</a>', $toc );
	}

	public function testSetupInstructionsAreOpenUntilConnectedAndTheAttributesCheckNeedsReporting(): void {
		$this->assertStringContainsString( '<details class="pa-setup-steps" open><summary>Setup instructions</summary>', $this->tab( 'reporting' ), 'Not connected yet: the steps are open.' );
		$attributes = $this->tab( 'attributes' );
		$this->assertStringContainsString( 'Register these in GA4', $attributes, 'Reporting not connected: the names to register by hand…' );
		$this->assertStringNotContainsString( 'id="pa-dimcheck"', $attributes, '…and no check with Google.' );
		$this->assertStringNotContainsString( '<td>Scroll depth</td>', $attributes, 'Scroll depth is off by default.' );
		$this->stored['events'] = [ 'scroll_depth' => true ];
		$this->assertStringContainsString( '<tr><td>Scroll depth</td><td><code>percentage</code></td><td>event</td></tr>', $this->tab( 'attributes' ), 'On: its percentage parameter is listed to register too.' );
	}

	/** A fake $wpdb for the View counts card: WP Popular Posts' table there or not, and the totals it reads. */
	private function viewsDb( bool $wpp, array $totals = [] ): void {
		$GLOBALS['wpdb'] = new class( $wpp, $totals ) {
			public string $prefix = 'wp_';
			public string $posts  = 'wp_posts';
			public function __construct( private bool $wpp, private array $totals ) {}
			public function prepare( string $sql, ...$args ): string {
				return vsprintf( str_replace( [ '%d', '%s' ], [ '%s', '%s' ], $sql ), is_array( $args[0] ?? null ) ? $args[0] : $args );
			}
			public function esc_like( string $text ): string {
				return $text;
			}
			public function get_var( string $sql ): ?string {
				return $this->wpp && str_contains( $sql, 'wp_popularpostsdata' ) ? 'wp_popularpostsdata' : null;
			}
			/** @return array<int,array<string,mixed>> */
			public function get_results( string $sql ): array {
				return array_map( static fn( $id, $n ) => [ 'post_id' => $id, 'views' => $n ], array_keys( $this->totals ), $this->totals );
			}
		};
	}

	public function testTheViewCountsCardShowsBothFormsAndWhereTheCountsStart(): void {
		Functions\when( 'wp_print_inline_script_tag' )->justReturn( '' );
		Functions\when( 'get_posts' )->justReturn( [ 5 ] );
		Functions\when( 'get_post' )->justReturn( new \WP_Post( [ 'ID' => 5, 'post_status' => 'publish', 'post_password' => '', 'post_type' => 'post' ] ) );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( 'M j', (int) $ts ) );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $decimals = 0 ) => number_format( (float) $n, (int) $decimals ) );
		$this->stored['counter'] = [ 'enabled' => true, 'rate' => 1 ];
		\OrchardGrove\PrecisionAnalytics\Counter\ViewCount::reset();
		$this->viewsDb( true, [ 5 => 2480 ] );
		ob_start();
		( new ShortcodeBuilder( new Options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<code>[pa_views]</code></td><td><span class="pa-views-count" data-pa-views-id="5">', $html, 'The byline form, with the newest post\'s count…' );
		$this->assertStringContainsString( '<span class="pa-views-count__n">2,480</span> <span class="pa-views-count__label">views</span>', $html );
		$this->assertStringContainsString( '<code>[pa_views short=&quot;yes&quot; label=&quot;no&quot;]</code>', $html, '…and the card form…' );
		$this->assertStringContainsString( 'data-pa-views-short><svg class="pa-views-count__icon"', $html );
		$this->assertStringContainsString( '<span class="pa-views-count__n">2.5k</span>', $html );
		$this->assertStringContainsString( 'name="action" value="precision_analytics_import_views"', $html, 'WP Popular Posts is here: offer to start from its counts.' );
		$this->assertStringContainsString( 'Start from WP Popular Posts&#039; counts', $html );

		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => Options::OPTION === $name ? $this->stored : ( 'precision_analytics_views_imported' === $name ? [ 'at' => 1_760_000_000, 'posts' => 1234 ] : $default ) );
		ob_start();
		( new ShortcodeBuilder( new Options() ) )->render();
		$after = (string) ob_get_clean();
		$this->assertStringContainsString( 'Counts start from WP Popular Posts&#039; all-time counts for 1,234 posts, copied', $after, 'Once copied, it says so…' );
		$this->assertStringContainsString( 'Copy WP Popular Posts&#039; counts again', $after, '…and can do it again.' );
		$this->assertStringNotContainsString( 'had stopped counting', $after, 'Copied while it was counting: nothing more to say.' );

		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => Options::OPTION === $name ? $this->stored : ( 'precision_analytics_views_imported' === $name ? [ 'at' => 1_760_000_000, 'posts' => 1234, 'from' => 1_760_000_000 - 9 * 86400 ] : $default ) );
		ob_start();
		( new ShortcodeBuilder( new Options() ) )->render();
		$this->assertStringContainsString( 'WP Popular Posts had stopped counting Sep 30; the views counted after that were kept.', (string) ob_get_clean(), 'Copied after it was turned off: when it stopped.' );

		$this->viewsDb( false );
		ob_start();
		( new ShortcodeBuilder( new Options() ) )->render();
		$this->assertStringNotContainsString( 'precision_analytics_import_views', (string) ob_get_clean(), 'No WP Popular Posts: nothing to copy.' );
		unset( $GLOBALS['wpdb'] );
	}

	public function testTheShortcodeBuilderSavesNothingAndSaysWhatItNeeds(): void {
		$this->viewsDb( false );
		Functions\when( 'get_posts' )->justReturn( [] );
		$scripts = [];
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( $js ) use ( &$scripts ) {
				$scripts[] = $js;
			}
		);
		ob_start();
		( new ShortcodeBuilder( new Options() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'name="', strstr( $html, '<div class="pa-sc-views">', true ), 'No builder field is a setting.' );
		$this->assertStringNotContainsString( 'options.php', $html, 'The View counts forms save on their own (admin-post), not with the settings.' );
		$this->assertStringContainsString( 'Reader features are off', $html );
		$this->assertStringContainsString( 'The site view counter is off', $html );
		foreach ( [ 'pa-sc-window', 'pa-sc-published', 'pa-sc-count', 'pa-sc-offset', 'pa-sc-layout', 'pa-sc-images', 'pa-sc-numbers', 'pa-sc-author', 'pa-sc-date', 'pa-sc-views', 'pa-sc-short', 'pa-sc-size', 'pa-sc-color', 'pa-sc-title', 'pa-sc-code', 'pa-sc-copy', 'pa-sc-preview' ] as $id ) {
			$this->assertStringContainsString( 'id="' . $id . '"', $html );
		}
		$this->assertStringContainsString( '<option value="3h" selected="selected">', $html, 'The last 3 hours…' );
		$this->assertStringContainsString( '<option value="7" selected="selected">', $html, '…published this week, by default.' );
		$this->assertStringContainsString( '"defaults":{"window":"3h","published":"7","count":"5","offset":"0","layout":"list","images":"yes","numbers":"yes","author":"no","date":"no","views":"no","short":"no","size":"","color":"text","title":"Trending Now","utm_source":""},"plainTitle":"Trending:"', $scripts[0] );
		$this->assertStringContainsString( '<option value="all">all time</option>', $html, 'All time, from the all-time counts.' );
		$this->assertStringContainsString( '<input type="checkbox" id="pa-sc-date" /> Dates (the day each story was published, in the site&#039;s date format)', $html, 'Off by default.' );
		$this->assertStringContainsString( 'date:el.date.checked?"yes":"no"', $scripts[0], 'Written as date="yes" when ticked (only then: its default is "no").' );
		$this->assertStringContainsString( 'id="pa-sc-count" min="1" max="25"', $html );
		$this->assertStringContainsString( 'id="pa-sc-offset" min="0" max="25"', $html );
		$this->assertStringContainsString( 'var unplain=["count","images","numbers","author","date","views","short","size","color"];', $scripts[0], 'The plain line has no author, but can start further down.' );
		$this->assertStringContainsString( '<option value="plain">Plain — one line (&quot;Trending: Headline&quot;)</option>', $html );
		$this->assertStringContainsString( 'id="pa-sc-utm"', $html, 'Link tracking, for any layout.' );
		$this->assertStringContainsString( 'var dv=k==="title"&&v.layout==="plain"?c.plainTitle:c.defaults[k];', $scripts[0], 'A plain line\'s heading is "Trending:" unless it says otherwise.' );
		$this->assertStringContainsString( 'if(r.layout==="plain"){unplain.forEach(function(k){r[k]=c.defaults[k];});}', $scripts[0], 'What plain ignores stays out of its shortcode.' );
		$this->assertStringContainsString( 'title:el.title.value.replace(/["\\[\\]<>]/g,"")', $scripts[0], 'No quote, bracket or angle bracket in a heading: WordPress would cut the shortcode short or drop the heading, unlike the preview.' );
		$this->assertStringContainsString( 'try{ok=document.execCommand("copy");}catch(e){}say(ok?c.copied:c.manual);', $scripts[0], '"Copied." only when it was; else how to copy by hand.' );
		$this->assertStringContainsString( 'out.value=s;say("");', $scripts[0], 'A changed shortcode clears "Copied."' );
		$this->stored = [ 'reader' => [ 'enabled' => true, 'box_counts' => true ], 'counter' => [ 'enabled' => true ] ];
		ob_start();
		( new ShortcodeBuilder( new Options() ) )->render();
		$this->assertStringNotContainsString( 'pa-inline-notice', (string) ob_get_clean() );
		$this->assertStringContainsString( '"views":"after"', $scripts[1], 'With view counts shown everywhere, a shortcode shows them unless it says not.' );
		$this->assertStringNotContainsString( '<form', $this->tab( 'shortcodes' ), 'Not a settings tab.' );
	}

	public function testOldTabLinksLandOnTheirSection(): void {
		foreach ( [ 'sampling' => 'general#pa-sampling', 'consent' => 'advanced#pa-consent' ] as $tab => $anchor ) {
			$_GET['tab'] = $tab;
			try {
				( new SettingsPage( new Options() ) )->redirectOldTabs();
				$this->fail( 'Expected a redirect for ' . $tab );
			} catch ( RequestEnded $e ) {
				$this->assertSame( 'https://example.test/wp-admin/admin.php?page=precision-analytics&tab=' . $anchor, $e->data );
			}
		}
		$_GET['tab'] = 'reporting';
		( new SettingsPage( new Options() ) )->redirectOldTabs();
		$this->addToAssertionCount( 1 ); // No redirect for a tab that still exists.
	}
}
