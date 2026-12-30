<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Clicks\ReportPage as ClicksReport;
use OrchardGrove\PrecisionAnalytics\Reporting\AuthorViews;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\LiveTally;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Reporting\ReportsPage;
use OrchardGrove\PrecisionAnalytics\Reporting\TopPosts;
use OrchardGrove\PrecisionAnalytics\Reporting\Widget;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;
use WP_Post;
use WP_User;

/**
 * Who sees what on the Reports page, the dashboard widgets and the authors'
 * views; that text from GA4 — page titles, paths, referrer names, all of
 * which anyone can send to a GA4 property — is escaped wherever it is shown
 * and never becomes a link to another host; and how the page talks about
 * time, errors and turned-off reporting.
 */
final class ReportsUiTest extends TestCase {

	use FakeGoogle;

	/** @var string[] Capabilities the current user has. */
	private array $caps = [];

	/** @var array<int,WP_Post> */
	private array $posts = [];

	/** @var string[] Inline scripts printed. */
	private array $scripts = [];

	/** @var string[] Stylesheet handles enqueued. */
	private array $styles = [];

	/** @var int[] The posts "Your posts" finds published in its period, newest first. */
	private array $recentIds = [];

	/** @var array<int,array<string,mixed>> get_posts() arguments seen. */
	private array $postQueries = [];

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
		$this->caps  = [ 'edit_posts', 'edit_others_posts' ];
		$this->posts = [
			5 => new WP_Post( [ 'ID' => 5, 'post_author' => 7, 'post_status' => 'publish' ] ),
			6 => new WP_Post( [ 'ID' => 6, 'post_author' => 8, 'post_status' => 'publish' ] ),
			7 => new WP_Post( [ 'ID' => 7, 'post_author' => 7, 'post_status' => 'draft' ] ),
			9 => new WP_Post( [ 'ID' => 9, 'post_author' => 7, 'post_status' => 'publish' ] ),
		];
		$this->counterAuthors = [ 5 => 7, 6 => 8, 9 => 7 ];
		$this->recentIds      = [];
		$this->postQueries    = [];
		Functions\when( 'get_posts' )->alias(
			function ( $args ) {
				$this->postQueries[] = $args;
				if ( isset( $args['post__in'] ) ) {
					return array_values( array_filter( $args['post__in'], fn( $id ) => 'publish' === ( $this->posts[ (int) $id ]->post_status ?? '' ) && (int) $this->posts[ (int) $id ]->post_author === (int) $args['author'] ) );
				}
				return isset( $args['date_query'] ) ? $this->recentIds : [];
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( $cap, $id = null ) {
				if ( 'edit_post' === $cap ) {
					return in_array( 'edit_others_posts', $this->caps, true ) || 7 === ( $this->posts[ (int) $id ]->post_author ?? 0 );
				}
				return in_array( $cap, $this->caps, true );
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_post_status' )->alias( fn( $id ) => isset( $this->posts[ (int) $id ] ) ? $this->posts[ (int) $id ]->post_status : false );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ (int) $id ] ?? null );
		Functions\when( 'get_permalink' )->alias( static fn( $p ) => 'https://e.test/p' . ( is_object( $p ) ? $p->ID : $p ) . '/' );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://e.test' . ( '' === $path ? '' : $path ) );
		Functions\when( 'url_to_postid' )->alias( static fn( $url ) => preg_match( '#/p(\d+)/$#', $url, $m ) ? (int) $m[1] : 0 );
		Functions\when( 'get_the_title' )->alias( static fn( $p ) => 'Post ' . $p->ID );
		Functions\when( 'get_the_author_meta' )->justReturn( 'Jane' );
		Functions\when( 'get_the_date' )->justReturn( 'Oct 16' );
		Functions\when( 'get_edit_post_link' )->alias( static fn( $id ) => 'https://e.test/wp-admin/post.php?post=' . $id );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'wp_send_json_success' )->alias( static function ( $data = null ) {
			throw new RequestEnded( 'success', $data );
		} );
		Functions\when( 'wp_send_json_error' )->alias( static function ( $data = null, $status = null ) {
			throw new RequestEnded( 'error', $data, $status );
		} );
		Functions\when( 'wp_safe_redirect' )->alias( static function ( $url ) {
			throw new RequestEnded( 'redirect', $url );
		} );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_url' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( 'esc_html_e' )->alias( static function ( $s ) {
			echo htmlspecialchars( (string) $s, ENT_QUOTES );
		} );
		Functions\when( 'esc_attr_e' )->alias( static function ( $s ) {
			echo htmlspecialchars( (string) $s, ENT_QUOTES );
		} );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://e.test/wp-admin/' . $p );
		// Like core: values joined raw (urlencode_deep() is what encodes them).
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . implode( '&', array_map( static fn( $k, $v ) => $k . '=' . $v, array_keys( $args ), $args ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $s ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( (string) $format, null === $ts ? time() : (int) $ts ) );
		Functions\when( 'human_time_diff' )->alias( static fn( $from ) => (int) round( ( time() - (int) $from ) / 3600 ) . ' hours' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		$this->scripts = [];
		$this->styles  = [];
		Functions\when( 'wp_print_inline_script_tag' )->alias( function ( $js ) { $this->scripts[] = $js; } );
		Functions\when( 'wp_enqueue_style' )->alias( function ( $handle ) { $this->styles[] = $handle; } );
		Functions\when( 'wp_get_current_user' )->alias( static function () {
			$user               = new WP_User();
			$user->ID           = 7;
			$user->display_name = 'Jane';
			return $user;
		} );
		if ( ! defined( 'PRECISION_ANALYTICS_VERSION' ) ) {
			define( 'PRECISION_ANALYTICS_VERSION', 'test' );
		}
		if ( ! defined( 'PRECISION_ANALYTICS_URL' ) ) {
			define( 'PRECISION_ANALYTICS_URL', 'https://e.test/wp-content/plugins/precision-analytics/' );
		}
	}

	protected function tearDown(): void {
		unset( $_POST['ids'], $_POST['range'], $_POST['compact'], $_POST['action'], $_POST['post_type'], $_GET['tab'], $_GET['range'], $_GET['page'], $_GET['from'], $_GET['to'], $_GET['view'], $_GET['evil'], $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function page(): ReportsPage {
		$options = new Options();
		$reports = new Reports( $options );
		return new ReportsPage( $options, $reports, new Explorer( $options, $reports ), new ClicksReport( $options ) );
	}

	private function views(): AuthorViews {
		$options = new Options();
		$reports = new Reports( $options );
		return new AuthorViews( $options, $reports, new Explorer( $options, $reports ) );
	}

	private function widget(): Widget {
		$options = new Options();
		return new Widget( $options, new Reports( $options ) );
	}

	private function ended( callable $run ): RequestEnded {
		try {
			$run();
		} catch ( RequestEnded $e ) {
			return $e;
		}
		$this->fail( 'Expected the request to end.' );
	}

	private function html( callable $run ): string {
		ob_start();
		$run();
		return (string) ob_get_clean();
	}

	/** Top posts' two reports (titles; figures) from [path, title, views, users, seconds] rows. */
	private function topRows( array $rows ): void {
		$this->report = static function ( $request ) use ( $rows ) {
			$titles = 2 === count( $request['dimensions'] ?? [] );
			return [
				'rows' => array_map(
					static fn( $r ) => $titles
						? [ 'dimensionValues' => [ [ 'value' => $r[0] ], [ 'value' => $r[1] ] ], 'metricValues' => [ [ 'value' => (string) $r[2] ] ] ]
						: [ 'dimensionValues' => [ [ 'value' => $r[0] ] ], 'metricValues' => [ [ 'value' => (string) $r[2] ], [ 'value' => (string) $r[3] ], [ 'value' => (string) $r[4] ] ] ],
					$rows
				),
			];
		};
	}

	public function testReportsAreForEditorsByDefaultAndFilterable(): void {
		$this->assertSame( 'edit_others_posts', ReportsPage::capability() );
		$this->assertSame( 'edit_others_posts', ClicksReport::capability(), 'Outgoing clicks follows Reports.' );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/reports_capability' === $hook ? 'manage_options' : $value );
		$this->assertSame( 'manage_options', ClicksReport::capability() );
	}

	public function testOldClicksLinksLandOnTheTabWithValidFiltersOnly(): void {
		$_GET = [ 'page' => 'precision-analytics-clicks', 'range' => '30', 'from' => '2026-10-01', 'to' => 'a&page=precision-analytics&tab=reporting', 'view' => 'domain', 'evil' => 'x' ];
		$url  = $this->ended( fn() => $this->page()->redirectOldClicks() )->data;
		$this->assertSame( 'https://e.test/wp-admin/admin.php?page=precision-analytics-reports&tab=clicks&range=30&view=domain&from=2026-10-01', $url );
		$this->assertSame( 1, substr_count( $url, 'page=' ), 'A filter value can\'t add parameters.' );

		$_GET = [ 'page' => 'precision-analytics-clicks', 'range' => 'forever', 'from' => '2026-02-30', 'view' => 'x' ];
		$this->assertSame( 'https://e.test/wp-admin/admin.php?page=precision-analytics-reports&tab=clicks', $this->ended( fn() => $this->page()->redirectOldClicks() )->data, 'Invalid filters are dropped.' );

		$_GET['page'] = 'something-else';
		$this->page()->redirectOldClicks();
		$_GET['page'] = 'precision-analytics-clicks';
		$this->caps   = [ 'edit_posts' ];
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/clicks_capability' === $hook ? 'edit_posts' : $value );
		$this->page()->redirectOldClicks(); // Clicks capability but not Reports: the tab wouldn't open.
		$this->addToAssertionCount( 1 ); // None of these redirected.
	}

	public function testLiveRefreshNeedsTheReportsCapability(): void {
		$this->caps = [ 'edit_posts' ];
		$ended      = $this->ended( fn() => $this->page()->handleLive() );
		$this->assertSame( [ 'error', 403 ], [ $ended->kind, $ended->status ] );
		$this->assertSame( [], $this->calls );
	}

	public function testWatchingLiveKeepsTheViewsTopUpCurrent(): void {
		$this->report = static fn() => [ 'rows' => [] ];
		$this->ended( fn() => $this->page()->handleLive() );
		$tally = array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) && [ 'unifiedScreenName', 'minutesAgo' ] === array_column( $c['body']['dimensions'] ?? [], 'name' ) );
		$this->assertCount( 1, $tally, 'The minute refresh also polls the live tally (at most every five minutes).' );
	}

	public function testLiveStopsPollingWhenTurnedOff(): void {
		$this->options[ Options::OPTION ]['reporting']['enabled'] = false;
		$ended = $this->ended( fn() => $this->page()->handleLive() );
		$this->assertTrue( $ended->data['stop'] );
		$this->assertSame( [], $this->calls, 'Google isn\'t asked.' );

		$this->options[ Options::OPTION ]['reporting']['enabled']        = true;
		$this->options[ Options::OPTION ]['reporting']['widget_enabled'] = false;
		$_POST['compact'] = '1';
		$this->assertTrue( $this->ended( fn() => $this->page()->handleLive() )->data['stop'], 'The widget turned off.' );
		unset( $_POST['compact'] );
		$this->assertArrayNotHasKey( 'stop', $this->ended( fn() => $this->page()->handleLive() )->data, 'The Live tab still works.' );
	}

	public function testAuthorsDontGetTheReportsPage(): void {
		$this->caps = [ 'edit_posts' ];
		$this->assertSame( '', $this->html( fn() => $this->page()->render() ) );
	}

	public function testTopPostsListsOnlyPostsAndNeverLinksOffSite(): void {
		$_GET           = [ 'tab' => 'top', 'range' => 'today' ];
		$this->posts[3] = new WP_Post( [ 'ID' => 3, 'post_type' => 'page', 'post_status' => 'publish' ] );
		$this->topRows(
			[
				[ '/p3/', 'About us', 500, 400, 400 ],
				[ '/p5/', 'ignored', 90, 40, 400 ],
				[ '/category/news/', 'News archive', 80, 80, 80 ],
				[ '/spam/"><img src=x onerror=alert(1)>', '<script>alert(1)</script>', 9, 9, 9 ],
				[ '@evil.example/login', 'Your post was flagged', 8, 8, 8 ],
			]
		);
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'Post 5', $html, 'A matched path shows the post.' );
		$this->assertStringContainsString( '0:10', $html, 'Engagement per user.' );
		$this->assertSame( 1, substr_count( $html, '<td class="rank">' ), 'Only the post: not the page, the archive, or paths GA4 holds that aren\'t posts here.' );
		$this->assertStringNotContainsString( 'Post 3', $html );
		$this->assertStringNotContainsString( 'News archive', $html );
		$this->assertStringNotContainsString( 'alert(1)', $html );
		$this->assertStringNotContainsString( 'Your post was flagged', $html );
		preg_match_all( '/href="([^"]+)"/', $html, $m );
		foreach ( $m[1] as $href ) {
			$this->assertSame( 'e.test', parse_url( html_entity_decode( $href ), PHP_URL_HOST ), $href );
		}
		$this->assertStringContainsString( 'aria-current="true">Today<', $html, 'The range is marked.' );

		// A site can list other types too.
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/top_posts_post_types' === $hook ? [ 'post', 'page' ] : $value );
		preg_match_all( '#<a href="https://e.test/p(\d+)/"#', $this->html( fn() => $this->page()->render() ), $m );
		$this->assertSame( [ '3', '5' ], $m[1], 'Pages too, when the filter says so; still not the archive.' );
	}

	public function testBylinesComeFromTheFilterEverywhere(): void {
		$_GET = [ 'tab' => 'top', 'range' => 'today' ];
		$this->topRows( [ [ '/p5/', 'ignored', 90, 40, 400 ] ] );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/post_author_name' === $hook ? 'Real Byline' : $value );
		$this->assertStringContainsString( 'Real Byline', $this->html( fn() => $this->page()->render() ), 'Top posts.' );
		$labels = new \ReflectionMethod( ClicksReport::class, 'postLabels' );
		$this->assertSame( 'Real Byline', $labels->invoke( null, 5 )[1], 'The Outgoing clicks CSV.' );

		// Nothing else shows the WordPress author name directly (the Clicks list, CSV and Top posts all go through
		// Explorer::authorName()). Dimensions.php sends it to GA4 — "Your posts" matches on it — so it stays.
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__ ) . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() && ! in_array( $file->getFilename(), [ 'Explorer.php', 'Dimensions.php' ], true ) ) {
				$this->assertStringNotContainsString( "get_the_author_meta( 'display_name'", (string) file_get_contents( $file->getPathname() ), $file->getFilename() );
			}
		}
	}

	public function testClicksGroupingIsTabsThatKeepTheDates(): void {
		$tabs = new \ReflectionMethod( ClicksReport::class, 'renderViewTabs' );
		$html = $this->html( fn() => $tabs->invoke( null, [ 'preset' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-07' ], 'domain' ) );
		preg_match_all( '/<a href="([^"]+)" class="([^"]+)"( aria-current="page")?>([^<]+)<\/a>/', $html, $m, PREG_SET_ORDER );
		$this->assertSame( [ 'By post', 'By destination' ], array_column( $m, 4 ) );
		$this->assertSame( [ '', ' aria-current="page"' ], array_column( $m, 3 ), 'The current grouping is marked.' );
		foreach ( $m as $link ) {
			$url = html_entity_decode( $link[1] );
			$this->assertStringContainsString( 'tab=clicks', $url );
			$this->assertStringContainsString( 'range=custom', $url );
			$this->assertStringContainsString( 'from=2026-10-01', $url, 'Custom dates come along.' );
			$this->assertStringContainsString( 'to=2026-10-07', $url );
		}
		$this->assertStringContainsString( 'view=post', html_entity_decode( $m[0][1] ) );
		$this->assertStringContainsString( 'view=domain', html_entity_decode( $m[1][1] ) );

		$preset = $this->html( fn() => $tabs->invoke( null, [ 'preset' => '30', 'from' => '2026-09-18', 'to' => '2026-10-17' ], 'post' ) );
		$this->assertStringNotContainsString( 'from=', $preset, 'A preset range is just the preset.' );
	}

	public function testSourcesEscapesReferrerNames(): void {
		$_GET         = [ 'tab' => 'sources', 'range' => 'today' ];
		$row          = [ 'dimensionValues' => [ [ 'value' => '<b>evil.example</b>' ], [ 'value' => 'referral' ] ], 'metricValues' => [ [ 'value' => '3' ], [ 'value' => '3' ], [ 'value' => '3' ] ] ];
		$this->report = static fn() => [ 'rows' => [ $row ] ];
		$html         = $this->html( fn() => $this->page()->render() );
		$this->assertStringNotContainsString( '<b>evil', $html );
		$this->assertStringContainsString( '&lt;b&gt;evil.example&lt;/b&gt; / referral', $html );
	}

	/**
	 * AI readers' four reports, told apart by their dimensions; $today is
	 * GA4's "YYYYMMDD". A request narrowed to one service's sources (its own
	 * page) gets only those sources' rows.
	 */
	private function aiReports( string $today, string $source = 'chatgpt.com' ): void {
		$yesterday    = gmdate( 'Ymd', strtotime( $today . ' -1 day' ) );
		$earlier      = gmdate( 'Ymd', strtotime( $today . ' -8 days' ) ); // Before a 7-day range: the comparison only.
		$this->report = static function ( $request ) use ( $today, $yesterday, $earlier, $source ) {
			$only = [];
			foreach ( $request['dimensionFilter']['andGroup']['expressions'] ?? [] as $e ) {
				$only = $e['filter']['inListFilter']['values'] ?? $only;
			}
			$keep = static fn( array $rows, int $at ) => array_values( array_filter( $rows, static fn( $r ) => ! $only || in_array( $r['dimensionValues'][ $at ]['value'], $only, true ) ) );
			return match ( implode( ',', array_column( $request['dimensions'] ?? [], 'name' ) ) ) {
				'date,sessionSource' => [ 'rows' => $keep( [ self::row( [ $earlier, $source ], [ 35 ] ), self::row( [ $yesterday, $source ], [ 70 ] ), self::row( [ $today, $source ], [ 10 ] ), self::row( [ $today, 'gemini' ], [ 20 ] ), self::row( [ $earlier, 'gemini' ], [ 4 ] ), self::row( [ $earlier, 'bard.google.com' ], [ 2 ] ) ], 1 ) ],
				'sessionSource'      => $only
					? [ 'rows' => $keep( [ self::row( [ 'gemini' ], [ 20, 19, 25 ] ) ], 0 ), 'totals' => [ self::row( [ 'RESERVED_TOTAL' ], [ 20, 19, 25 ] ) ] ]
					: [ 'rows' => [ self::row( [ $source ], [ 80, 75, 120 ] ), self::row( [ 'gemini' ], [ 20, 19, 25 ] ) ], 'totals' => [ self::row( [ 'RESERVED_TOTAL' ], [ 100, 94, 145 ] ) ] ],
				'date'               => [ 'rows' => [ self::row( [ $earlier ], [ 90000 ] ), self::row( [ $yesterday ], [ 100000 ] ), self::row( [ $today ], [ 60000 ] ) ] ],
				'landingPage'        => $only
					? [ 'rows' => [ self::row( [ '/p6/' ], [ 12, 14 ] ) ], 'totals' => [ self::row( [ 'RESERVED_TOTAL' ], [ 20, 25 ] ) ] ]
					: [ 'rows' => [ self::row( [ '/p5/' ], [ 40, 60 ] ), self::row( [ '/' ], [ 30, 40 ] ), self::row( [ '/p6/' ], [ 1, 1 ] ), self::row( [ '/category/news/' ], [ 2, 2 ] ) ], 'totals' => [ self::row( [ 'RESERVED_TOTAL' ], [ 100, 145 ] ) ] ],
				default              => [ 'rows' => [] ],
			};
		};
	}

	public function testAiReadersShowsTheShareTheDaysTheServicesAndThePosts(): void {
		$_GET = [ 'tab' => 'ai', 'range' => '7d' ];
		$this->aiReports( gmdate( 'Ymd' ) );
		$html = $this->html( fn() => $this->page()->render() );

		$this->assertStringContainsString( 'tab=ai" class="pa-tab is-active" aria-current="page"', $html );
		$this->assertStringContainsString( '<strong>100</strong> sessions from AI services · <strong>0.06%</strong> of all sessions · <strong>94</strong> users · <strong>145</strong> views · <strong title="The last 6 whole days (70 sessions) against the 6 days before them (41). Today, still under way, is left out of both.">+71%</strong> on the period before', $html );
		$this->assertStringContainsString( 'AI Overviews, AI Mode', $html, 'Says Google\'s own AI answers count as Organic Search.' );
		$this->assertStringContainsString( '<figcaption class="pa-trend__title">Sessions from AI services per day', $html );
		$this->assertSame( 7, substr_count( $html, '<g class="pa-trend__day">' ), 'Every day of the 7, five of them without AI sessions; the earlier day only in the comparison.' );
		$this->assertStringContainsString( "(so far)\n30 sessions from AI services\n0.05% of all sessions\nGemini: 20\nChatGPT: 10</title>", $html );
		$this->assertStringContainsString( 'pa-trend__sofar', $html );
		$this->assertStringContainsString( '<span class="pa-bar-label"><a href="https://e.test/wp-admin/admin.php?page=precision-analytics-reports&amp;tab=ai&amp;range=7d&amp;service=ChatGPT">ChatGPT</a></span><span class="pa-ai-sources">chatgpt.com</span>', $html );
		$this->assertStringContainsString( '<td class="num">80</td><td class="num" title="70 against 35">+100%</td><td class="num pa-hide-sm">120</td>', $html );
		$this->assertStringContainsString( '<td class="num">20</td><td class="num" title="0 against 6">−100%</td>', $html );
		$this->assertStringContainsString( '>Post 5</a>', $html );
		$this->assertStringContainsString( '<td class="num">40</td><td class="num pa-hide-sm">60</td>', $html );
		$this->assertStringNotContainsString( '/category/news/', $html, 'Pages that aren\'t posts are counted, not listed.' );
		$this->assertStringContainsString( 'These 2 posts: 41 sessions, 41% of them. The front page: 30. Pages that aren&#039;t posts: 2. Landing pages past Google&#039;s top 100: 27.', $html );

		$landing = $this->requestsFor( 'landingPage' );
		$this->assertCount( 1, $landing );
		$filter = (string) wp_json_encode( $landing[0]['dimensionFilter'] );
		$this->assertStringContainsString( 'AI Assistant', $filter );
		$this->assertStringContainsString( 'PARTIAL_REGEXP', $filter );
		$this->assertSame( [ [ 'startDate' => '6daysAgo', 'endDate' => 'today' ] ], $landing[0]['dateRanges'] );
		$this->assertSame( [ [ 'startDate' => '12daysAgo', 'endDate' => 'today' ] ], $this->requestsFor( 'date' )[0]['dateRanges'], 'Twice the range less today, for the comparison.' );
		$all = array_values( array_filter( $this->requestsFor( 'date' ), static fn( $r ) => 1 === count( $r['dimensions'] ) ) );
		$this->assertArrayNotHasKey( 'dimensionFilter', $all[0], 'Every session by day, for the share: no AI filter.' );
	}

	public function testOneServicesOwnPageNarrowsTheFiguresToItsSources(): void {
		$_GET = [ 'tab' => 'ai', 'range' => '7d', 'service' => 'Gemini' ];
		$this->aiReports( gmdate( 'Ymd' ) );
		$html = $this->html( fn() => $this->page()->render() );

		$this->assertStringContainsString( '<a href="https://e.test/wp-admin/admin.php?page=precision-analytics-reports&amp;tab=ai&amp;range=7d">← All AI services</a>', $html );
		$this->assertStringContainsString( '<strong>20</strong> sessions from Gemini · ', $html );
		$this->assertStringContainsString( '<figcaption class="pa-trend__title">Sessions from Gemini per day', $html );
		$this->assertStringContainsString( '<tr class="is-current"><td><span class="pa-bar-label"><a href="https://e.test/wp-admin/admin.php?page=precision-analytics-reports&amp;tab=ai&amp;range=7d&amp;service=Gemini" aria-current="page">Gemini</a>', $html );
		$this->assertStringContainsString( '<h3>Posts Gemini readers land on</h3>', $html );
		$this->assertStringContainsString( '>Post 6</a>', $html );
		$this->assertStringContainsString( 'range=30d&amp;service=Gemini" class=""', $html, 'The range links keep the service.' );

		$narrowed = array_values( array_filter( $this->requestsFor( 'landingPage' ), static fn( $r ) => isset( $r['dimensionFilter']['andGroup'] ) ) );
		$this->assertCount( 1, $narrowed, 'One more batch, for the service.' );
		$this->assertSame( [ 'values' => [ 'gemini', 'bard.google.com' ], 'caseSensitive' => true ], $narrowed[0]['dimensionFilter']['andGroup']['expressions'][1]['filter']['inListFilter'], 'Its sources in the range, and one it had only in the period before (for the comparison).' );
		$this->assertStringContainsString( '<strong title="The last 6 whole days (0 sessions) against the 6 days before them (6). Today, still under way, is left out of both.">−100%</strong>', $html, 'The same comparison as its row: 0 against 4 + 2.' );

		$_GET['service'] = 'Nope<script>';
		$this->calls     = [];
		$html            = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'sessions from AI services', $html, 'A service not in the range: every service.' );
		$this->assertStringNotContainsString( 'Nope', $html );
	}

	public function testTheOwnersSourceListsReachGoogleAndTheirOwnCopy(): void {
		$_GET = [ 'tab' => 'ai', 'range' => '7d' ];
		$this->aiReports( gmdate( 'Ymd' ) );
		$this->html( fn() => $this->page()->render() );
		$this->assertArrayHasKey( 'orGroup', $this->requestsFor( 'landingPage' )[0]['dimensionFilter'] );

		$this->options[ Options::OPTION ]['reporting']['ai_also']  = "you.com\npoe.com";
		$this->options[ Options::OPTION ]['reporting']['ai_never'] = 'copilot-newsletter';
		$this->calls = [];
		$this->html( fn() => $this->page()->render() );
		$landing = $this->requestsFor( 'landingPage' );
		$this->assertCount( 1, $landing, 'New lists, new copy: asked again at once.' );
		$filter = (string) wp_json_encode( $landing[0]['dimensionFilter'] );
		$this->assertStringContainsString( 'you\\\\.com|poe\\\\.com', $filter );
		$this->assertStringContainsString( 'notExpression', $filter );
	}

	public function testAiReadersEscapesSourcesAndKeepsNinetyDays(): void {
		$_GET = [ 'tab' => 'ai', 'range' => '90d' ];
		$this->aiReports( gmdate( 'Ymd' ), '<b>chatgpt.evil</b>' );
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringNotContainsString( '<b>chatgpt', $html );
		$this->assertStringContainsString( '&lt;b&gt;chatgpt.evil&lt;/b&gt;', $html );
		$this->assertSame( 90, substr_count( $html, '<g class="pa-trend__day">' ) );
		$this->assertSame( '89daysAgo', $this->requestsFor( 'landingPage' )[0]['dateRanges'][0]['startDate'] );
		$this->assertSame( '178daysAgo', $this->requestsFor( 'date' )[0]['dateRanges'][0]['startDate'] );
	}

	public function testAiReadersWithNoneSaysSo(): void {
		$_GET         = [ 'tab' => 'ai' ];
		$this->report = static fn() => [ 'rows' => [] ];
		$html         = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'range=30d" class="is-active"', $html, '30 days by default.' );
		$this->assertStringContainsString( 'No sessions from AI services in this range.', $html );
		$this->assertStringNotContainsString( 'pa-trend', $html );
	}

	public function testTheLiveTabIsNotOneBigLiveRegion(): void {
		$_GET = [ 'tab' => 'live' ];
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'id="pa-live"', $html );
		$this->assertStringNotContainsString( 'aria-live', $html, 'Screen readers would be read the whole panel every minute (the script\'s status line is role="status").' );		$this->assertStringContainsString( '<p id="pa-live-status" class="pa-live-status pa-warn" role="status"></p><div class="pa-card" id="pa-live">', $html, 'One empty status line, outside the refreshed box.' );
	}

	public function testTheEmptyStatusLineStaysInTheAccessibilityTree(): void {
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin/admin.css' );
		preg_match_all( '/[^{}]*\.pa-live-status[^{}]*\{([^}]*)\}/', $css, $rules );
		$this->assertNotEmpty( $rules[1] );
		foreach ( $rules[1] as $body ) {
			$this->assertDoesNotMatchRegularExpression( '/display\s*:\s*none|visibility\s*:\s*hidden/', $body, 'Hidden, it leaves the accessibility tree, and its first message comes as a new region (often not announced).' );
		}
	}

	public function testLiveEscapesAndLinksPageTitles(): void {
		$this->recentPosts = [ 5 => 'Linked <b>story</b>' ];
		$row               = static fn( $t ) => [ 'dimensionValues' => [ [ 'value' => $t ] ], 'metricValues' => [ [ 'value' => '1' ], [ 'value' => '2' ] ] ];
		$this->report      = static fn( $request ) => [ 'rows' => 'unifiedScreenName' === $request['dimensions'][0]['name'] ? [ $row( '<i>t</i>' ), $row( 'Linked <b>story</b> * Site' ) ] : [] ];
		$html              = $this->ended( fn() => $this->page()->handleLive() )->data['html'];
		$this->assertStringContainsString( '<tr><td>&lt;i&gt;t&lt;/i&gt;</td>', $html, 'No post: plain, escaped text.' );
		$this->assertStringNotContainsString( '<i>t</i>', $html );
		$this->assertStringContainsString( '<a href="https://e.test/p5/" target="_blank" rel="noopener">Linked &lt;b&gt;story&lt;/b&gt; * Site</a>', $html, 'A matched title links to its post, still escaped.' );
		$this->assertMatchesRegularExpression( '/data-fetched="\d+" data-now="\d+" data-fetched-label="[^"]+"/', $html, 'The script can tell how old the figures are, by the server\'s clock, and label them on the site\'s.' );
	}

	public function testANotConnectedSiteSaysSoAndOnlyAdminsGetTheLink(): void {
		$this->options[ Options::OPTION ]['reporting']['property_id'] = '';
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'connected yet', $html );
		$this->assertStringNotContainsString( 'tab=reporting', $html, 'Editors can\'t open Settings.' );
		$this->assertSame( [], $this->calls );
	}

	public function testEditorsGetAPlainErrorAdministratorsGetTheFix(): void {
		$_GET         = [ 'tab' => 'top', 'range' => 'today' ];
		$this->google = static fn() => [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'denied' ] ] ];
		$editor       = $this->html( fn() => $this->page()->render() );
		$this->assertStringNotContainsString( 'pa@p.iam.gserviceaccount.com', $editor );
		$this->assertStringNotContainsString( 'Viewer', $editor );
		$this->assertStringNotContainsString( 'analytics.google.com', $editor );
		$this->assertStringContainsString( 'An administrator can check it', $editor );

		$this->caps[] = 'manage_options';
		$admin        = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'pa@p.iam.gserviceaccount.com', $admin );
		$this->assertStringContainsString( 'analytics.google.com', $admin );
	}

	public function testTheSixHourCaptionNamesItsHoursAndWarnsWhenGoogleLags(): void {
		$_GET  = [ 'tab' => 'sources', 'range' => '6h' ];
		$fresh = gmdate( 'YmdH', time() - 2 * 3600 );
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $fresh ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [] ];
		$html  = $this->html( fn() => $this->page()->render() );
		$start = \DateTimeImmutable::createFromFormat( '!YmdH', $fresh, new \DateTimeZone( 'UTC' ) )->getTimestamp();
		$this->assertStringContainsString( gmdate( 'g:i a', $start - 5 * 3600 ) . ' – ' . gmdate( 'g:i a', $start + 3600 ), $html, 'Six real hours, on the site\'s clock.' );
		$this->assertStringContainsString( 'may still be filling in', $html );
		$this->assertStringNotContainsString( 'last full hour', $html );
		$this->assertStringNotContainsString( 'behind.', $html );

		$this->transients = [];
		$old              = gmdate( 'YmdH', time() - 30 * 3600 );
		$this->report     = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $old ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [] ];
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'hourly data is 29 hours behind', $html );
		$this->assertStringContainsString( gmdate( 'F j, Y', time() - 30 * 3600 ), $html, 'The date, when it isn\'t today.' );
	}

	public function testTheCaptionEndsNowWhileTheNewestHourIsStillGoing(): void {
		$_GET         = [ 'tab' => 'sources', 'range' => '6h' ];
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ gmdate( 'YmdH' ) ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [] ];
		$before = time();
		$html   = $this->html( fn() => $this->page()->render() );
		$ends   = array_unique( [ gmdate( 'g:i a', $before ), gmdate( 'g:i a' ) ] );
		$this->assertMatchesRegularExpression( '/– (' . implode( '|', array_map( 'preg_quote', $ends ) ) . ')\. /', $html, 'Not the end of an hour that hasn\'t happened yet.' );
	}

	public function testAWindowEndingOnTheDoubledDaylightSavingHourEndsAfterItsSecondHour(): void {
		$caption = new \ReflectionMethod( ReportsPage::class, 'hoursCaption' );
		$hours   = Explorer::hoursBack( '2025110201', 0, 6, 'America/New_York' );
		$html    = $this->html( fn() => $caption->invoke( $this->page(), [ 'anchor' => '2025110201', 'timezone' => 'America/New_York', 'hours' => $hours ] ) );
		// 2025-11-02 in New York: 01:00 EDT and 01:00 EST share a label. Six hours: 21:00 EDT to 02:00 EST = 01:00-07:00 UTC.
		$this->assertStringContainsString( 'November 2, 2025 1:00 am – November 2, 2025 7:00 am.', $html );
	}

	public function testTrafficSourcesCaptionsTheHoursItsTablesCover(): void {
		$_GET         = [ 'tab' => 'sources' ];
		$anchor       = gmdate( 'YmdH', time() - 2 * 3600 );
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $anchor ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [] ];
		$this->assertStringContainsString( '<div class="pa-grid pa-grid--two">', $this->html( fn() => $this->page()->render() ), 'Never more than two tables across.' ); // Tables stored for $anchor.
		$newer = gmdate( 'YmdH', time() - 3600 );
		foreach ( $this->transients as $key => $entry ) {
			if ( is_array( $entry ) && isset( $entry['data']['series'] ) ) {
				$this->transients[ $key ]['data']['anchor'] = $newer; // The hours moved on; the tables didn't.
			}
		}
		$html  = $this->html( fn() => $this->page()->render() );
		$start = \DateTimeImmutable::createFromFormat( '!YmdH', $anchor, new \DateTimeZone( 'UTC' ) )->getTimestamp();
		$this->assertStringContainsString( gmdate( 'g:i a', $start - 5 * 3600 ) . ' – ', $html, 'The caption names the tables\' hours.' );
	}

	public function testUpdatedTimesCarryTheDateWhenNotToday(): void {
		$this->assertSame( gmdate( 'g:i a' ), ReportsPage::when( time() ) );
		$this->assertSame( gmdate( 'F j, Y', time() - 2 * 86400 ) . ' ' . gmdate( 'g:i a', time() - 2 * 86400 ), ReportsPage::when( time() - 2 * 86400 ) );
		// TGP's date format already shows the time: don't print it twice.
		$this->options['date_format'] = 'M. j, Y g:i a';
		$this->assertSame( gmdate( 'M. j, Y g:i a', time() - 2 * 86400 ), ReportsPage::when( time() - 2 * 86400 ) );
		$this->options['date_format'] = 'F j, Y \\a\\t';
		$this->assertSame( 'F j, Y \\a\\t g:i a', ReportsPage::dateTimeFormat(), 'Escaped letters ("at") are text, not a time.' );
	}

	public function testTheCaptionDoesNotRepeatTheTimeAndHintsAtAStagingCopy(): void {
		$this->options['date_format'] = 'M. j, Y g:i a';
		$_GET         = [ 'tab' => 'sources', 'range' => '6h' ];
		$old          = gmdate( 'YmdH', time() - 30 * 3600 );
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $old ], [ 5000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [] ];
		$start = \DateTimeImmutable::createFromFormat( '!YmdH', $old, new \DateTimeZone( 'UTC' ) )->getTimestamp();
		$this->assertStringContainsString( gmdate( 'M. j, Y g:i a', $start + 3600 ) . '. Google', $this->html( fn() => $this->page()->render() ), 'The time once.' );

		// Top posts, Google up to date: a busy property with almost none of it on this hostname.
		$this->transients = [];
		$_GET             = [ 'tab' => 'top', 'range' => '6h' ];
		$recent           = gmdate( 'YmdH', time() - 2 * 3600 );
		$this->options[ Options::OPTION ]['reporting']['host_filter'] = true;
		$this->report = static fn( $request ) => match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
			'1dateHour' => [ 'rows' => [ self::row( [ $recent ], [ 5000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
			'1pagePath' => [ 'rows' => [], 'totals' => [ self::row( [], [ 3 ] ) ] ],
			default     => [ 'rows' => [] ],
		};
		$editor = $this->html( fn() => $this->page()->render() );
		$this->assertStringNotContainsString( 'staging copy', $editor, 'Settings advice is for administrators.' );
		$this->caps[] = 'manage_options';
		$this->assertStringContainsString( 'untick &quot;Only this site&#039;s hostname&quot;', $this->html( fn() => $this->page()->render() ) );
	}

	// --- Authors -------------------------------------------------------------

	public function testTheColumnOnlyShowsPostsTheUserMaySee(): void {
		$this->caps = [ 'edit_posts' ]; // An author (user 7).
		$views      = $this->views();
		$this->assertStringContainsString( 'data-pa-post="5"', $this->html( fn() => $views->cell( 'pa_views', 5 ) ) );
		$this->assertStringNotContainsString( 'data-pa-post', $this->html( fn() => $views->cell( 'pa_views', 6 ) ), 'Someone else\'s post.' );
		$this->assertStringNotContainsString( 'data-pa-post', $this->html( fn() => $views->cell( 'pa_views', 7 ) ), 'A draft has no views.' );
		$this->assertSame( '', $this->html( fn() => $views->cell( 'title', 5 ) ) );
	}

	public function testRestrictingReportsAlsoRestrictsEditorsColumn(): void {
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/reports_capability' === $hook ? 'manage_options' : $value );
		$this->assertFalse( AuthorViews::canSee( 6 ), 'An editor without the Reports capability: not another author\'s post.' );
		$this->assertTrue( AuthorViews::canSee( 5 ), 'Their own, yes.' );
	}

	public function testTheReportsCapabilitySeesEveryPostAndAuthorsTheirOwn(): void {
		$this->assertTrue( AuthorViews::canSee( 6 ), 'An editor (the default Reports capability): another author\'s post.' );

		// A contributor: edit_posts, but not their own published post (no edit_published_posts).
		$this->caps = [ 'edit_posts' ];
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => 'edit_post' !== $cap && in_array( $cap, $this->caps, true ) );
		$this->assertTrue( AuthorViews::canSee( 5 ), 'Their own published post, as in "Your posts".' );
		$this->assertFalse( AuthorViews::canSee( 6 ), '…but nobody else\'s.' );

		$this->caps = []; // Demoted to subscriber.
		$this->assertFalse( AuthorViews::canSee( 5 ), 'No longer an author: not even their old posts.' );
	}

	public function testColumnRequestsAskOnlyForAllowedPublishedPosts(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5,6,7,abc,5,999';
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/p5/' ], [ 1234 ] ) ] ];
		$ended        = $this->ended( fn() => $this->views()->handlePostViews() );
		$this->assertSame( [ '/p5/' ], $this->calls[0]['body']['dimensionFilter']['filter']['inListFilter']['values'] );
		$this->assertSame( [ '5' => '1,234' ], (array) $ended->data['views'] );
		$this->assertNull( $ended->data['error'] );
		$this->assertFalse( $ended->data['stale'] );

		$this->caps = [];
		$this->assertSame( 403, $this->ended( fn() => $this->views()->handlePostViews() )->status, 'Subscribers get nothing.' );
	}

	public function testOldFiguresAreMarkedAndSayWhy(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5';
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/p5/' ], [ 1234 ] ) ] ];
		$this->ended( fn() => $this->views()->handlePostViews() );
		foreach ( array_keys( $this->transients ) as $key ) {
			if ( str_starts_with( $key, 'precision_analytics_pv_' ) && is_array( $this->transients[ $key ] ) && isset( $this->transients[ $key ]['f'] ) ) {
				$this->transients[ $key ]['f'] -= 4000; // Past the hour it counts as fresh.
			}
		}
		$this->google = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'The service is currently unavailable.' ] ] ];
		$data         = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( [ '5' => '1,234' ], (array) $data['views'], 'The last figure is still shown…' );
		$this->assertTrue( $data['stale'], '…marked as old…' );
		$this->assertStringContainsString( 'Figures from', $data['title'] );
		$this->assertStringContainsString( (string) $data['error'], $data['title'], '…with the reason.' );
	}

	public function testPostsNewerThanGooglesFiguresAreMarkedNew(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5,9';
		$recent       = gmdate( 'YmdH', time() - 3 * 3600 );
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ gmdate( 'YmdH', time() - 4 * 3600 ) ], [ 900 ] ), self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [ self::row( [ '/p5/' ], [ 0 ] ), self::row( [ '/p9/' ], [ 4321 ] ) ] ];
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) $id ? time() - 3600 : time() - 3 * 86400 );
		( new Explorer( new Options(), new Reports( new Options() ) ) )->recentHours(); // Someone opened "Last 6 hours" just now.
		$hourly = count( array_filter( $this->calls, static fn( $c ) => 'dateHour' === ( $c['body']['dimensions'][0]['name'] ?? '' ) ) );
		$data   = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( $hourly, count( array_filter( $this->calls, static fn( $c ) => 'dateHour' === ( $c['body']['dimensions'][0]['name'] ?? '' ) ) ), 'Its fresh hours are reused: no second hourly request.' );
		$this->assertSame( [ '5' ], $data['fresh'], 'Published an hour ago; Google\'s figures end two hours ago.' );
		$this->assertStringContainsString( 'Published after Google\'s latest figures', $data['fresh_title'] );
		$this->assertSame( '4,321', ( (array) $data['views'] )['9'], 'Older posts keep their numbers.' );
	}

	public function testTheColumnAddsLiveViewsGoogleHasntProcessed(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5,9';
		$recent       = gmdate( 'YmdH', time() - 3 * 3600 );
		$through      = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [ self::row( [ '/p5/' ], [ 0 ] ), self::row( [ '/p9/' ], [ 4321 ] ) ] ];
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) $id ? time() - 3600 : time() - 3 * 86400 );
		$minute = intdiv( time(), 60 ) - 10;
		$this->options[ LiveTally::OPTION ] = [
			'polled'  => time(), // Just polled: the column doesn't ask Realtime again.
			'minutes' => [ $minute => [ 5 => 1200, 9 => 79 ] ],
			'hours'   => [ intdiv( $through - 3600, 3600 ) * 3600 => [ 9 => 500 ] ], // Before Google's data ends: already counted.
		];
		$data = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$views = (array) $data['views'];
		$this->assertSame( '1,200', $views['5'], 'A post Google hasn\'t processed yet: its live views, not "New".' );
		$this->assertSame( '4,400', $views['9'], '4,321 from Google + 79 live since its data ends (the earlier hour isn\'t counted twice).' );
		$this->assertSame( [], $data['fresh'] );
		$this->assertStringContainsString( 'Includes about 1,200 views since', ( (array) $data['tips'] )['5'] );
		$this->assertSame( 0, count( array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) ) ) );
	}

	public function testTheSiteCounterFillsTheHoursTheLiveReportWasntChecked(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '9';
		$recent       = gmdate( 'YmdH', time() - 3 * 3600 );
		$through      = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [ self::row( [ '/p9/' ], [ 4321 ] ) ] ];
		$this->options[ LiveTally::OPTION ] = [
			'polled'  => time(),
			'minutes' => [],
			'hours'   => [ $through => [ 9 => 300 ] ],
			'covered' => [ $through => 60 ], // Heard throughout; the next hour never.
		];
		$this->counterRows = [
			[ 9, $through - 3600, 5000 ], // Google's figure covers it.
			[ 9, $through, 999 ],         // The live report's 300 stand.
			[ 9, $through + 3600, 120 ],  // Never checked: the counter's.
		];

		$this->assertSame( '4,621', ( (array) $this->ended( fn() => $this->views()->handlePostViews() )->data['views'] )['9'], 'Counter off: Google + live only.' );

		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true ];
		$data = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( '4,741', ( (array) $data['views'] )['9'], '4,321 + 300 live + 120 counted.' );
		$this->assertStringContainsString( '420 views since', ( (array) $data['tips'] )['9'] );
		$this->assertStringContainsString( '300 from its live report and 120 from this site\'s own counter', ( (array) $data['tips'] )['9'] );
		$this->assertFalse( $data['stale'] );
	}

	public function testWhenGoogleCantAnswerTheCounterStandsIn(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5,9';
		$this->google = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ];
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 100 ];
		$this->counterRows = [ [ 9, time() - 5 * 86400, 700 ], [ 9, time() - 86400, 300 ] ];
		$data = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( [ '9' => '1,000' ], (array) $data['views'], 'Post 5 has no counts either: it stays "—".' );
		$this->assertStringContainsString( 'Google couldn\'t answer, so this is this site\'s own count since', ( (array) $data['tips'] )['9'] );
		$this->assertStringContainsString( '1 in 100 views', ( (array) $data['tips'] )['9'] );
		$this->assertSame( [ '9' ], $data['dim'], 'Dimmed, post by post: not Google\'s figure.' );
		$this->assertFalse( $data['stale'], 'Nothing else on the page is dimmed for it.' );
		$this->assertNotNull( $data['error'], 'Posts with no counts still say why.' );
	}

	public function testAPostPublishedDuringAnOutageShowsTheCounterNotNew(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5,9';
		$recent       = gmdate( 'YmdH', time() - 3 * 3600 );
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true ];
		// Google answered once (post 5's figure and the hourly series are cached)…
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [ self::row( [ '/p5/' ], [ 4321 ] ) ] ];
		$_POST['ids'] = '5';
		$this->ended( fn() => $this->views()->handlePostViews() );
		// …then fails; post 9 was published since and has only the counter's count.
		$this->google = static fn() => [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'denied' ] ] ];
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 9 === (int) $id ? time() - 600 : time() - 3 * 86400 );
		$this->counterRows = [ [ 9, intdiv( time(), 3600 ) * 3600, 3000 ] ];
		$_POST['ids'] = '5,9';
		$data = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( '3,000', ( (array) $data['views'] )['9'] );
		$this->assertNotContains( '9', $data['fresh'], 'Its stand-in number shows, not "New".' );
		$this->assertSame( [ '9' ], $data['dim'] );
	}

	public function testWithGa4SamplingOnTheCounterDoesNotTopUpGooglesFigures(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '9';
		$recent       = gmdate( 'YmdH', time() - 3 * 3600 );
		$through      = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [ self::row( [ '/p9/' ], [ 4321 ] ) ] ];
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [], 'hours' => [], 'covered' => [] ];
		$this->counterRows                  = [ [ 9, $through, 800 ] ];
		$this->options[ Options::OPTION ]['counter']  = [ 'enabled' => true ];
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 50 ];
		$data = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( '4,321', ( (array) $data['views'] )['9'], 'Google\'s figures cover half the readers; the counter counts all of them, so it isn\'t added.' );
		unset( $this->options[ Options::OPTION ]['sampling'] );
		$this->assertSame( '5,121', ( (array) $this->ended( fn() => $this->views()->handlePostViews() )->data['views'] )['9'], 'Sampling off: topped up.' );
	}

	public function testTheCounterDoesNotStandInWhenGoogleAnswered(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5,9';
		// Post 9's address is the homepage's (plain permalinks): Google has no per-post figure, but it did answer.
		Functions\when( 'get_permalink' )->alias( static fn( $p ) => 9 === (int) ( is_object( $p ) ? $p->ID : $p ) ? 'https://e.test/' : 'https://e.test/p5/' );
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/p5/' ], [ 1234 ] ) ] ];
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true ];
		$this->counterRows = [ [ 9, time() - 86400, 700 ] ];
		$data = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( [ 5 ], array_keys( (array) $data['views'] ), 'No "Google couldn\'t answer" stand-in when it did.' );
		$this->assertFalse( $data['stale'] );
	}

	public function testGooglesNotesDoNotDimFreshFigures(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5';
		$this->report = static fn() => [
			'rows'     => [ self::row( [ '/p5/' ], [ 1234 ] ) ],
			'metadata' => [ 'subjectToThresholding' => true ],
		];
		$data = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertFalse( $data['stale'], 'Fresh figures with a note from Google are not old figures.' );
		$this->assertStringContainsString( 'may withhold small numbers', $data['title'], 'The note is in the tooltip.' );
	}

	public function testColumnErrorsAreGenericForAuthorsAndOffMeansNoGoogle(): void {
		$this->caps   = [ 'edit_posts' ];
		$_POST['ids'] = '5';
		$this->google = static fn() => [ 403, [ 'error' => [ 'code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'denied' ] ] ];
		$error        = $this->ended( fn() => $this->views()->handlePostViews() )->data['error'];
		$this->assertStringNotContainsString( 'pa@p.iam.gserviceaccount.com', $error );
		$this->assertStringContainsString( 'An administrator can check it', $error );

		$this->options[ Options::OPTION ]['reporting']['enabled'] = false;
		$this->calls = [];
		$this->assertSame( 'Reporting is turned off.', $this->ended( fn() => $this->views()->handlePostViews() )->data['error'] );
		$this->assertStringContainsString( 'turned off', $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'] );
		$this->assertSame( [], $this->calls );
	}

	public function testYourPostsCountsOnlyTheirOwnPublishedPosts(): void {
		$this->caps         = [ 'edit_posts' ];
		$this->options['page_on_front'] = 9;
		$this->report       = static fn() => [
			'rows'     => [
				self::row( [ '/p9/', 'Home 2024' ], [ 10000000 ] ),    // Their static front page.
				self::row( [ '/p6/', 'Namesake\'s post' ], [ 50 ] ), // Another author, same display name.
				self::row( [ '/p5/', 'x' ], [ 20 ] ),
				self::row( [ '/gone/', '<em>Old</em>' ], [ 3 ] ),   // No published post to own.
			],
			'totals'   => [ [ 'metricValues' => [ [ 'value' => '10000073' ] ] ] ],
			'rowCount' => 4,
		];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>20</strong>', $html, 'Only their own published posts add up.' );
		$this->assertStringContainsString( 'Post 5', $html );
		$this->assertStringNotContainsString( 'Post 6', $html );
		$this->assertDoesNotMatchRegularExpression( '/\bOld\b/', $html, 'Not the unowned title (the "Older posts" heading shows early in a month).' );
		$this->assertStringNotContainsString( 'All reports', $html, 'Authors have no Reports link.' );

		$this->transients = [];
		$this->report     = static fn() => [ 'rows' => [ self::row( [ '/p5/', 'x' ], [ 20 ] ) ], 'rowCount' => 600, 'metadata' => [ 'subjectToThresholding' => true ] ];
		$html             = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>at least 20</strong>', $html, 'Google had more rows than it sent.' );
		$this->assertStringContainsString( 'may withhold', $html, 'Google\'s notes reach authors too.' );
	}

	public function testYourPostsSaysWhenItsFiguresAreOld(): void {
		$this->caps   = [ 'edit_posts' ];
		$this->report = static fn() => [ 'rows' => [ self::row( [ '/p5/', 'x' ], [ 20 ] ) ] ];
		$this->ended( fn() => $this->views()->handleMyPosts() );
		foreach ( $this->transients as $key => $entry ) {
			if ( is_array( $entry ) && isset( $entry['fetched'] ) && str_starts_with( $key, 'precision_analytics_x_' ) ) {
				$this->transients[ $key ]['fetched'] -= 7200;
			}
		}
		$this->google = static fn() => [ 500, [ 'error' => [ 'code' => 500, 'message' => 'Backend error' ] ] ];
		$html         = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>20</strong>', $html );
		$this->assertStringContainsString( 'these figures are from', $html );
	}

	/** Google's answer by request: hours, the Views column's figures (path only) or the author's period (path and title). */
	private function yourPostsGoogle( string $hour, array $author, array $column, string $tz = 'UTC' ): void {
		$this->report = static fn( $request ) => match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
			'1dateHour' => [ 'rows' => [ self::row( [ $hour ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
			'1pagePath' => [ 'rows' => array_map( static fn( $path, $views ) => self::row( [ $path ], [ $views ] ), array_keys( $column ), $column ) ],
			'2pagePath' => [ 'rows' => array_map( static fn( $path, $views ) => self::row( [ $path, 'GA title' ], [ $views ] ), array_keys( $author ), $author ), 'metadata' => [ 'timeZone' => $tz ] ],
			default     => [ 'rows' => [] ],
		};
	}

	public function testYourPostsListsThePeriodsPostsFirstWithTheViewsColumnsFigures(): void {
		$this->caps      = [ 'edit_posts' ];
		$_POST['range']  = '7d';
		$this->recentIds = [ 5 ];
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) ( is_object( $id ) ? $id->ID : $id ) ? time() - 86400 : time() - 40 * 86400 );
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [ '/p9/' => 300, '/p5/' => 20 ], [ '/p5/' => 1234 ] );
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];

		$this->assertStringContainsString( '<strong>1,534</strong> views of your published posts in the last 7 days', $html, 'This week\'s post since publication (1,234), plus the older one\'s week (300).' );
		$new   = strpos( $html, 'Published in the last 7 days' );
		$older = strpos( $html, 'Older posts still being read' );
		$this->assertNotFalse( $new );
		$this->assertGreaterThan( $new, $older, 'This period\'s posts come first.' );
		$this->assertStringContainsString( 'Post 5</a><span class="pa-views">1,234</span>', substr( $html, $new, $older - $new ), 'With the Views column\'s figure, not Google\'s author-report row (20).' );
		$this->assertStringContainsString( 'Post 9</a><span class="pa-views">300</span>', substr( $html, $older ) );
		$column = $this->requestsFor( 'pagePath' );
		$column = array_values( array_filter( $column, static fn( $r ) => 1 === count( $r['dimensions'] ) ) );
		$this->assertSame( [ '/p5/' ], $column[0]['dimensionFilter']['andGroup']['expressions'][0]['filter']['inListFilter']['values'] ?? $column[0]['dimensionFilter']['filter']['inListFilter']['values'], 'The Views column\'s figures, for this period\'s posts only.' );
		$query = $this->postQueries[0];
		$this->assertSame( [ 7, [ 'post' ], 'post_date_gmt' ], [ $query['author'], $query['post_type'], $query['date_query'][0]['column'] ] );
		$start = ( new \DateTimeImmutable( 'today', new \DateTimeZone( 'UTC' ) ) )->modify( '-6 days' )->getTimestamp();
		$this->assertSame( [ 'year' => (int) gmdate( 'Y', $start ), 'month' => (int) gmdate( 'n', $start ), 'day' => (int) gmdate( 'j', $start ), 'hour' => 0, 'minute' => 0, 'second' => 0 ], $query['date_query'][0]['after'], 'From the property\'s midnight 6 days ago, as UTC parts.' );
		unset( $_POST['range'] );
	}

	public function testYourPostsPeriodIsThePropertysDaysAndListsOnlyPostsWithViews(): void {
		$this->caps      = [ 'edit_posts' ];
		$_POST['range']  = '7d';
		$this->posts[11] = new WP_Post( [ 'ID' => 11, 'post_author' => 7, 'post_status' => 'publish' ] );
		$start           = Explorer::rangeStart( '7d', 'America/New_York', time() );
		$published       = [ 5 => $start + 3600, 9 => $start - 3600, 11 => $start - 86400 ];
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => $published[ (int) ( is_object( $id ) ? $id->ID : $id ) ] ?? time() );
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [ '/p5/' => 70, '/p9/' => 60, '/p11/' => 0 ], [ '/p5/' => 70 ], 'America/New_York' );
		$html  = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$older = (int) strpos( $html, 'Older posts still being read' );
		$this->assertGreaterThan( 0, $older );
		$this->assertStringContainsString( 'Post 5<', substr( $html, 0, $older ), 'An hour after midnight 6 days ago on the property\'s clock (New York): this period\'s…' );
		$this->assertStringContainsString( 'Post 9<', substr( $html, $older ), '…an hour before it: older, whatever the site\'s own zone.' );
		$this->assertStringNotContainsString( 'Post 11<', $html, 'An older post with no views in the period isn\'t listed.' );
		unset( $_POST['range'] );
	}

	public function testYourPostsListsThisPeriodsPostsBeyondTheNewest200(): void {
		$this->caps      = [ 'edit_posts' ];
		$this->posts[12] = new WP_Post( [ 'ID' => 12, 'post_author' => 7, 'post_status' => 'publish' ] );
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 12 === (int) ( is_object( $id ) ? $id->ID : $id ) ? time() - 86400 : time() - 40 * 86400 );
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [ '/p9/' => 300 ], [] );
		// Not among the newest the query returns, and no Google row yet: only live views.
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [ intdiv( time(), 60 ) - 5 => [ 12 => 15 ] ], 'hours' => [], 'covered' => [] ];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( 'Post 12</a><span class="pa-views">15</span>', substr( $html, 0, (int) strpos( $html, 'Older posts' ) ), 'Published in the period: listed with this period\'s posts.' );
	}

	public function testYourPostsTopsUpEachFigureFromWhereItEndsAndSaysWhenItIsOld(): void {
		$this->caps      = [ 'edit_posts' ];
		$this->recentIds = [ 5 ];
		$recent          = gmdate( 'YmdH', time() - 3 * 3600 );
		$through         = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) ( is_object( $id ) ? $id->ID : $id ) ? time() - 86400 : time() - 40 * 86400 );
		$this->yourPostsGoogle( $recent, [ '/p9/' => 300 ], [ '/p5/' => 1000 ] );
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [], 'hours' => [ $through - 3600 => [ 5 => 9, 9 => 4 ] ], 'covered' => [] ];
		$this->ended( fn() => $this->views()->handleMyPosts() );
		// Post 5's figure is from an hour earlier, when Google's figures ended an hour sooner — and Google can't be asked again now.
		foreach ( $this->transients as $key => $entry ) {
			if ( str_starts_with( $key, 'precision_analytics_pv_' ) && is_array( $entry ) && isset( $entry['f'] ) ) {
				$this->transients[ $key ]['t'] = $through - 3600;
				$this->transients[ $key ]['f'] -= 4000;
			}
		}
		$this->google = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ];
		$html         = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( 'Post 5</a><span class="pa-views">1,009</span>', $html, 'Its figure ends an hour sooner: that hour\'s live views are added to it…' );
		$this->assertStringContainsString( 'Post 9</a><span class="pa-views">300</span>', $html, '…but not to a figure that already counts that hour.' );
		$this->assertStringContainsString( '<strong>1,309</strong>', $html );
		$this->assertStringContainsString( 'Includes about 9 views since ' . htmlspecialchars( ReportsPage::when( $through - 3600 ), ENT_QUOTES ) . ' ', $html, 'From the earliest point a top-up counts from.' );
		$this->assertStringContainsString( 'these figures are from', $html, 'The Views column\'s copy is old: said so.' );
	}

	public function testYourPostsListsTenOfThisPeriodsPostsAndLinksToTheRest(): void {
		$this->caps      = [ 'edit_posts' ];
		$this->recentIds = range( 31, 20 ); // Newest first…
		$column          = [];
		foreach ( $this->recentIds as $id ) {
			$this->posts[ $id ]         = new WP_Post( [ 'ID' => $id, 'post_author' => 7, 'post_status' => 'publish' ] );
			$column[ '/p' . $id . '/' ] = 10 * ( 50 - $id ); // …the oldest most read.
		}
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [], $column );
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertSame( 10, substr_count( $html, '<li>' ) );
		$this->assertStringStartsWith( '<li><span class="pa-my-row"><a href="https://e.test/p20/">Post 20</a><span class="pa-views">300</span>', substr( $html, (int) strpos( $html, '<li>' ) ), 'Most read first.' );
		$this->assertStringNotContainsString( 'Post 31<', $html );
		$this->assertStringContainsString( '<a href="https://e.test/wp-admin/edit.php?author=7">2 more on the Posts screen →</a>', $html );

		// Google can't give this period's posts their figures (and has no row for them): a dash, not 0.
		$this->transients = [];
		$this->google     = fn( $url, $body ) => [ 'pagePath' ] === array_column( $body['dimensions'] ?? [], 'name' )
			? [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ]
			: [ 200, ( $this->report )( $body ) ];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertMatchesRegularExpression( '~Post 31</a><span class="pa-views" title="Couldn[^"]+">—</span>~', $html );
		$this->assertStringContainsString( '<strong>at least 0</strong>', $html, 'Not a flat "0 views".' );
		$this->assertStringContainsString( 'Google couldn', $html );
		$this->assertStringContainsString( 'shown as —', $html );
	}

	public function testYourPostsSaysWhenGoogleCouldntGiveAPostItsFigure(): void {
		$this->caps      = [ 'edit_posts' ];
		$this->recentIds = [ 5 ];
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) ( is_object( $id ) ? $id->ID : $id ) ? time() - 86400 : time() - 40 * 86400 );
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [ '/p9/' => 300 ], [] );
		$this->google = fn( $url, $body ) => [ 'pagePath' ] === array_column( $body['dimensions'] ?? [], 'name' )
			? [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ]
			: [ 200, ( $this->report )( $body ) ];
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [ intdiv( time(), 60 ) - 10 => [ 5 => 7 ] ], 'hours' => [], 'covered' => [] ];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertMatchesRegularExpression( '~Post 5</a><span class="pa-views" title="Couldn[^"]+">—</span>~', $html, 'Its 7 live views are only part of its figure: not shown as if they were all of it…' );
		$this->assertStringContainsString( '<strong>at least 307</strong>', $html, '…and the total is a floor.' );
		$this->assertStringContainsString( 'shown as —', $html );
	}

	public function testYourPostsTotalIsAFloorWhenTheAuthorDimensionIsMissingAndTheListIsFull(): void {
		$this->caps = [ 'edit_posts' ];
		$this->options[ Options::OPTION ]['attributes']['author'] = false; // Google is asked about the 50 newest by path.
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [], [] );
		$this->recentIds = range( 1000, 1198 );
		$html            = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>0</strong>', $html, '199 of the period\'s posts: all of them.' );
		$this->transients = [];
		$this->recentIds  = range( 1000, 1199 );
		$html             = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>at least 0</strong>', $html, '200: there may be more, which Google wasn\'t asked about.' );
		$this->assertStringContainsString( 'Counting your 50 newest posts', $html );
	}

	public function testYourPostsLooksUpOnlyGooglesRowsForOtherPosts(): void {
		$this->caps      = [ 'edit_posts' ];
		$this->recentIds = [ 5 ];
		$looked          = [];
		Functions\when( 'url_to_postid' )->alias(
			static function ( $url ) use ( &$looked ) {
				$looked[] = $url;
				return preg_match( '#/p(\d+)/$#', $url, $m ) ? (int) $m[1] : 0;
			}
		);
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) ( is_object( $id ) ? $id->ID : $id ) ? time() - 86400 : time() - 40 * 86400 );
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [ '/p9/' => 300, '/p5/' => 20 ], [ '/p5/' => 1234 ] );
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertSame( [ 'https://e.test/p9/' ], $looked, 'The period\'s newest posts are known by their addresses: no lookup for them.' );
		$this->assertStringContainsString( '<strong>1,534</strong>', $html );
	}

	public function testYourPostsLetsTheSamePeriodBeAskedAgainWhenNothingCouldBeShown(): void {
		$this->caps   = [ 'edit_posts' ];
		$this->google = static fn() => [ 503, [ 'error' => [ 'code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'down' ] ] ];
		$data         = $this->ended( fn() => $this->views()->handleMyPosts() )->data;
		$this->assertTrue( $data['retry'] );
		$this->assertStringContainsString( 'Couldn', $data['html'] );
		$this->google = fn( $url, $body ) => [ 200, ( $this->report )( $body ) ];
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [ '/p9/' => 300 ], [] );
		$this->transients = [];
		$this->assertFalse( $this->ended( fn() => $this->views()->handleMyPosts() )->data['retry'] );
	}

	public function testYourPostsCountsOneViewInTheSingular(): void {
		$this->caps = [ 'edit_posts' ];
		Functions\when( 'get_post_time' )->justReturn( time() - 40 * 86400 );
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [], [] );
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [ intdiv( time(), 60 ) - 10 => [ 9 => 1 ] ], 'hours' => [], 'covered' => [] ];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>1</strong> view of your published posts so far this month', $html, 'In the default period, this month so far.' );
		$this->assertStringContainsString( 'Includes about 1 view since', $html );
	}

	public function testYourPostsSwitchesBetween24Hours7DaysAnd30Days(): void {
		$this->caps = [ 'edit_posts' ];
		$this->yourPostsGoogle( gmdate( 'YmdH', time() - 3 * 3600 ), [ '/p9/' => 300 ], [] );
		Functions\when( 'get_post_time' )->justReturn( time() - 2 * 86400 );

		$_POST['range'] = '24h';
		$html           = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( 'views of your published posts in the last 24 hours', $html );
		$this->assertStringContainsString( 'Nothing published in the last 24 hours.', $html, 'Two days old: not this period\'s.' );
		$this->assertStringContainsString( 'Post 9</a><span class="pa-views">300</span>', $html );
		$author = array_values( array_filter( $this->requestsFor( 'pagePath' ), static fn( $r ) => 2 === count( $r['dimensions'] ) ) );
		$this->assertStringContainsString( '"fieldName":"dateHour"', json_encode( $author[0]['dimensionFilter'] ) );
		$find = static function ( array $expr ) use ( &$find ) {
			if ( 'dateHour' === ( $expr['filter']['fieldName'] ?? '' ) ) {
				return $expr['filter']['inListFilter']['values'];
			}
			foreach ( $expr['andGroup']['expressions'] ?? [] as $inner ) {
				$found = $find( $inner );
				if ( null !== $found ) {
					return $found;
				}
			}
			return null;
		};
		$this->assertSame( Reports::lastHours( 24 ), $find( $author[0]['dimensionFilter'] ), 'Filtered to the last 24 hours (GA4 dates have no hours).' );
		$this->assertStringContainsString( '"customEvent:post_author"', json_encode( $author[0]['dimensionFilter'] ), '…still by their name.' );

		$_POST['range'] = '30d';
		$html           = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( 'in the last 30 days', $html );
		$this->assertStringContainsString( 'Published in the last 30 days', $html );
		$author = array_values( array_filter( $this->requestsFor( 'pagePath' ), static fn( $r ) => 2 === count( $r['dimensions'] ) ) );
		$this->assertSame( [ 'startDate' => '29daysAgo', 'endDate' => 'today' ], $author[1]['dateRanges'][0], 'Each period is its own copy.' );

		$_POST['range'] = 'mtd';
		$html           = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( 'views of your published posts so far this month', $html );
		$this->assertStringContainsString( gmdate( 'Y-m', time() - 2 * 86400 ) === gmdate( 'Y-m' ) ? 'Published this month' : 'Nothing published this month yet.', $html, 'The two-day-old post is this month\'s unless the month began since.' );
		$author = array_values( array_filter( $this->requestsFor( 'pagePath' ), static fn( $r ) => 2 === count( $r['dimensions'] ) ) );
		$this->assertSame( [ 'startDate' => gmdate( 'Y-m-01' ), 'endDate' => 'today' ], end( $author )['dateRanges'][0], 'Month to date: from the 1st on the property\'s clock.' );

		$_POST['range'] = 'forever';
		$this->assertStringContainsString( 'so far this month', $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'], 'Anything else: month to date, the default.' );
		unset( $_POST['range'] );
	}

	public function testWhereGoogleGroupedRowsIntoOtherTheCounterStandsInWhereItsHigher(): void {
		$this->caps      = [ 'edit_posts' ];
		$this->recentIds = [ 5 ];
		$this->posts[11] = new WP_Post( [ 'ID' => 11, 'post_author' => 7, 'post_status' => 'publish' ] );
		$_POST['range']  = '7d';
		$recent          = gmdate( 'YmdH', time() - 3 * 3600 );
		$through         = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		$born            = time() - 86400;
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) ( is_object( $id ) ? $id->ID : $id ) ? $born : time() - 40 * 86400 );
		$grouped      = true;
		$this->report = static function ( $request ) use ( &$grouped, $recent ) {
			$meta = [ 'timeZone' => 'UTC', 'dataLossFromOtherRow' => $grouped ];
			return match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
				'1dateHour' => [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
				'1pagePath' => [ 'rows' => [ self::row( [ '/p5/' ], [ 20 ] ) ], 'metadata' => $meta ],          // The Views column's figure for this week's post.
				'2pagePath' => [ 'rows' => [ self::row( [ '/p9/', 'Nine' ], [ 300 ] ) ], 'metadata' => $meta ], // The author's week (11 went into "(other)").
				default     => [ 'rows' => [] ],
			};
		};
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true ];
		$this->counterAuthors = [ 5 => 7, 9 => 7, 11 => 7 ];
		$this->counterRows    = [
			[ 5, $through - 7200, 900 ],       // Since publication, before Google's figures end.
			[ 9, $through - 2 * 86400, 1600 ], // In the week: Google's 300 is under a fifth of it.
			[ 11, $through - 86400, 450 ],     // Google's report left it out.
			[ 9, $through - 30 * 86400, 5000 ], // Before the week: not this period's.
		];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>2,950</strong> views of your published posts in the last 7 days', $html, 'This site\'s counts where Google\'s came up short: 900 + 1,600, and 450 for the post it left out.' );
		$this->assertMatchesRegularExpression( '#Post 5</a><span class="pa-views pa-floor" title="[^"]*\(other\)[^"]*from [^"]+ to [^"]+">900</span>#', $html, 'Since publication, to where Google\'s figures end — saying so on the row, with when the count starts.' );
		$this->assertMatchesRegularExpression( '#Post 9</a><span class="pa-views pa-floor" title="[^"]+">1,600</span>#', $html, 'The week only.' );
		$this->assertMatchesRegularExpression( '#Post 11</a><span class="pa-views pa-floor" title="[^"]+">450</span>#', $html, 'Listed again.' );
		$this->assertStringContainsString( 'For 3 posts, Google&#039;s figures came up short, so this site&#039;s own count is used (it samples 1 in 100 views)', $html );

		// The counter at four times Google's figure is its usual lead on a busy site (visitors who block
		// GA4), not an "(other)" loss: Google's 300 stands. Only a gap past five times replaces it.
		$this->transients  = [];
		$this->counterRows = [ [ 5, $through - 7200, 900 ], [ 9, $through - 2 * 86400, 1200 ], [ 11, $through - 86400, 450 ] ];
		$html              = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertMatchesRegularExpression( '#Post 9</a><span class="pa-views">300</span>#', $html, 'Google\'s figure, not the counter\'s 1,200.' );
		$this->assertStringContainsString( '<strong>1,650</strong>', $html, '900 and 450 still stand in (Google had 20 and no row); 300 is Google\'s.' );
		$this->assertStringContainsString( 'For 2 posts, Google&#039;s figures came up short', $html );
		$this->counterRows = [ [ 5, $through - 7200, 900 ], [ 9, $through - 2 * 86400, 1600 ], [ 11, $through - 86400, 450 ] ];

		$_POST['ids'] = '5';
		$column       = $this->ended( fn() => $this->views()->handlePostViews() )->data;
		$this->assertSame( '900', ( (array) $column['views'] )['5'], 'The Views column the same way.' );
		$this->assertStringContainsString( 'grouped some less-visited pages into "(other)", so its figure came up short: this is this site\'s own count from ' . ReportsPage::when( $through - 7200 ) . ' to ' . ReportsPage::when( $through ), ( (array) $column['tips'] )['5'], 'From its first counted hour (the counter keeps 35 days) to where Google\'s figure ends.' );

		// Not every flagged answer is short: the counter's lead over a right figure (visitors who
		// block GA4, its 1-in-100 sampling) doesn't replace it.
		$this->transients  = [];
		$this->counterRows = [ [ 5, $through - 7200, 1100 ], [ 9, $through - 2 * 86400, 400 ], [ 11, $through - 86400, 300 ] ];
		$this->report      = static function ( $request ) use ( $recent ) {
			$meta = [ 'timeZone' => 'UTC', 'dataLossFromOtherRow' => true ];
			return match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
				'1dateHour' => [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
				'1pagePath' => [ 'rows' => [ self::row( [ '/p5/' ], [ 1000 ] ) ], 'metadata' => $meta ],
				'2pagePath' => [ 'rows' => [ self::row( [ '/p9/', 'Nine' ], [ 300 ] ) ], 'metadata' => $meta ],
				default     => [ 'rows' => [] ],
			};
		};
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>1,300</strong>', $html, 'Google\'s 1,000 and 300 stand against 1,100 and 400 (less than half as much again, within the counter\'s error), and 300 for a post Google left out is within it too.' );
		$this->assertStringNotContainsString( 'came up short', $html );
		$this->report = static function ( $request ) use ( &$grouped, $recent ) {
			$meta = [ 'timeZone' => 'UTC', 'dataLossFromOtherRow' => $grouped ];
			return match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
				'1dateHour' => [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
				'1pagePath' => [ 'rows' => [ self::row( [ '/p5/' ], [ 20 ] ) ], 'metadata' => $meta ],
				'2pagePath' => [ 'rows' => [ self::row( [ '/p9/', 'Nine' ], [ 300 ] ) ], 'metadata' => $meta ],
				default     => [ 'rows' => [] ],
			};
		};

		// The front page's views are nobody's own, even when its owner's report is flagged.
		$this->transients               = [];
		$this->posts[42]                = new WP_Post( [ 'ID' => 42, 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'page' ] );
		$this->options['page_on_front'] = 42;
		$this->counterAuthors[42]       = 7;
		$this->counterRows              = [ [ 42, $through - 86400, 99999 ] ];
		$this->assertStringNotContainsString( 'Post 42', $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'] );
		unset( $this->options['page_on_front'] );

		// Without the Author dimension Google is asked only about the newest posts: a post it wasn't asked about isn't "short".
		$this->transients                                     = [];
		$this->options[ Options::OPTION ]['attributes']['author'] = false;
		$this->counterRows                                    = [ [ 11, $through - 86400, 5000 ] ];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringNotContainsString( 'Post 11', $html );
		$this->assertStringNotContainsString( 'came up short', $html );
		unset( $this->options[ Options::OPTION ]['attributes']['author'] );
		$this->counterRows = [ [ 5, $through - 7200, 900 ], [ 9, $through - 2 * 86400, 1200 ], [ 11, $through - 86400, 450 ] ];

		$grouped          = false;
		$this->transients = [];
		$html             = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>320</strong>', $html, 'Google said nothing was grouped: its figures stand, as before.' );
		$this->assertStringNotContainsString( 'came up short', $html );

		$grouped          = true;
		$this->transients = [];
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 50 ];
		$this->assertStringContainsString( '<strong>320</strong>', $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'], 'GA4 sampling on: Google counts only some visitors, the counter everyone, so it doesn\'t stand in.' );
		unset( $_POST['range'], $_POST['ids'] );
	}

	public function testMonthToDateDoesntCountLastMonthWhileGooglesFiguresStillEndBeforeIt(): void {
		$this->caps     = [ 'edit_posts' ];
		$_POST['range'] = 'mtd';
		$start          = Explorer::rangeStart( 'mtd', 'UTC', time() );
		$this->yourPostsGoogle( gmdate( 'YmdH', $start - 3 * 3600 ), [], [] ); // Just after the 1st's midnight: Google's newest hour is last month's.
		Functions\when( 'get_post_time' )->justReturn( time() - 40 * 86400 );
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true ];
		$this->counterAuthors                       = [ 9 => 7 ];
		$this->counterRows                          = [ [ 9, $start - 3600, 5000 ] ]; // Last month's last hour.
		$this->options[ LiveTally::OPTION ]         = [ 'polled' => time(), 'minutes' => [], 'hours' => [ $start - 3600 => [ 9 => 40 ] ], 'covered' => [] ];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertStringContainsString( '<strong>0</strong> views of your published posts so far this month', $html, 'The top-ups count from the 1st, not from where Google\'s figures end in last month.' );
		unset( $_POST['range'] );
	}

	public function testYourPostsAddsTheViewsGoogleHasntProcessedYet(): void {
		$this->caps      = [ 'edit_posts' ];
		$this->posts[11] = new WP_Post( [ 'ID' => 11, 'post_author' => 7, 'post_status' => 'publish' ] );
		$this->recentIds = [ 5 ];
		$recent          = gmdate( 'YmdH', time() - 3 * 3600 );
		$through         = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		Functions\when( 'get_post_time' )->alias( static fn( $format, $gmt, $id ) => 5 === (int) ( is_object( $id ) ? $id->ID : $id ) ? time() - 3600 : time() - 40 * 86400 );
		$this->yourPostsGoogle( $recent, [ '/p9/' => 300 ], [] );
		$minute                             = intdiv( time(), 60 ) - 10;
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [ $minute => [ 5 => 40, 9 => 10, 11 => 25, 6 => 999 ] ], 'hours' => [], 'covered' => [] ];
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true ];
		$this->counterRows = [
			[ 9, $through - 3600, 5000 ], // Google's figure covers it.
			[ 9, $through, 120 ],         // Never checked live: the counter's.
			[ 6, $through, 777 ],         // Another author's.
		];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];

		$this->assertStringContainsString( '<strong>495</strong>', $html, '40 live (published after Google\'s figures end) + 300 + 10 live + 120 counted + 25 live for a post Google has no row for yet; never another author\'s.' );
		$this->assertStringContainsString( 'Post 5</a><span class="pa-views">40</span>', $html );
		$this->assertStringContainsString( 'Post 9</a><span class="pa-views">430</span>', $html );
		$this->assertStringContainsString( 'Post 11</a><span class="pa-views">25</span>', $html, 'An older post read only since Google\'s figures end is listed too.' );
		$this->assertStringNotContainsString( 'Post 6', $html );
		$this->assertStringContainsString( 'Includes about 195 views since', $html );
		$this->assertStringContainsString( '75 from its live report and 120 from this site&#039;s own counter', $html );
		$this->assertSame( 0, count( array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) ) ), 'Polled just now: Realtime isn\'t asked again.' );

		// No live views for it yet: "New", not 0.
		$this->options[ LiveTally::OPTION ]['minutes'] = [ $minute => [ 9 => 10 ] ];
		$html = $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'];
		$this->assertMatchesRegularExpression( '~Post 5</a><span class="pa-views pa-new" title="Published after Google&#039;s latest figures \(up to ' . preg_quote( htmlspecialchars( ReportsPage::when( $through ), ENT_QUOTES ), '~' ) . '\)[^"]*">New</span>~', $html, 'Saying where the figures it was judged by end.' );

		// With GA4 sampling on, Google covers only the visitors it keeps: the counter doesn't add to it.
		$this->options[ Options::OPTION ]['sampling'] = [ 'enabled' => true, 'rate' => 50 ];
		$this->assertStringContainsString( 'Post 9</a><span class="pa-views">310</span>', $this->ended( fn() => $this->views()->handleMyPosts() )->data['html'] );
	}

	public function testTopPostsRunUpToNowWithGooglesLiveReport(): void {
		$_GET    = [ 'tab' => 'top', 'range' => 'today' ];
		$recent  = gmdate( 'YmdH', time() - 3 * 3600 );
		$through = \DateTimeImmutable::createFromFormat( '!YmdH', $recent, new \DateTimeZone( 'UTC' ) )->getTimestamp() + 3600;
		$this->report = static fn( $request ) => match ( count( $request['dimensions'] ?? [] ) . ( $request['dimensions'][0]['name'] ?? '' ) ) {
			'1dateHour' => [ 'rows' => [ self::row( [ $recent ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ],
			'2pagePath' => [ 'rows' => [ self::row( [ '/p5/', 'Five' ], [ 100 ] ), self::row( [ '/p9/', 'Nine' ], [ 50 ] ) ] ],
			'1pagePath' => [ 'rows' => [ self::row( [ '/p5/' ], [ 100, 80, 1000 ] ), self::row( [ '/p9/' ], [ 50, 40, 500 ] ) ] ],
			default     => [ 'rows' => [] ],
		};
		$minute         = intdiv( time(), 60 ) - 10;
		$this->posts[3] = new WP_Post( [ 'ID' => 3, 'post_type' => 'page', 'post_status' => 'publish' ] );
		$this->options[ LiveTally::OPTION ] = [
			'polled'  => time(),
			'minutes' => [ $minute => [ 9 => 200, 6 => 30, 3 => 900 ] ], // 3 is a page: not listed, nor counted in the note.
			'hours'   => [ $through - 3600 => [ 5 => 999 ] ], // Before Google's figures end: they count it.
			'covered' => [],
		];
		$html = $this->html( fn() => $this->page()->render() );
		preg_match_all( '#<a href="https://e.test/p(\d+)/"#', $html, $m );
		$this->assertSame( [ '9', '5', '6' ], $m[1], 'Re-ranked with the live views: 9 (50 + 200), 5 (100), and 6, seen only live.' );
		$since = max( $through, (int) strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' ) ); // Before 3 am, Google's figures end yesterday: "today" runs from midnight.
		$this->assertStringContainsString( 'title="50 from Google&#039;s processed figures and 200 from its live report since ' . htmlspecialchars( ReportsPage::when( $since ), ENT_QUOTES ) . '">250<span class="pa-live-mark" aria-hidden="true">+</span>', $html );
		$this->assertStringContainsString( '<td class="num">100</td><td class="num">80</td>', $html, 'Post 5: Google\'s figures alone (its earlier hour isn\'t counted twice).' );
		$this->assertMatchesRegularExpression( '#>30<span class="pa-live-mark"[^<]*>\+</span>.*?</td><td class="num">—</td><td class="num pa-hide-sm">—</td>#', $html, 'Seen only live: no users or engagement to show.' );
		$this->assertStringContainsString( 'Views marked + include 230 views from Google&#039;s live report since', $html );
		$this->assertSame( 0, count( array_filter( $this->calls, static fn( $c ) => str_ends_with( $c['url'], ':runRealtimeReport' ) ) ), 'Polled just now: the live report isn\'t asked again.' );
		$this->assertStringNotContainsString( 'last checked', $html );

		$this->options[ LiveTally::OPTION ]['polled'] = time() - 3600;
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		$this->google = fn( $url, $body ) => str_ends_with( $url, ':runRealtimeReport' ) ? [ 503, [ 'error' => [ 'code' => 503, 'message' => 'down' ] ] ] : [ 200, ( $this->report )( $body ) ];
		$this->assertStringContainsString( 'Google&#039;s live report was last checked', $this->html( fn() => $this->page()->render() ), 'Not checked for an hour (cron stopped): said so.' );
	}

	public function testLastSixHoursComeFromTheLiveReportWhenGoogleIsFurtherBehind(): void {
		$_GET         = [ 'tab' => 'top', 'range' => '6h' ];
		$old          = gmdate( 'YmdH', time() - 9 * 3600 );
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ $old ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ]
			: [ 'rows' => [] ];
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [ intdiv( time(), 60 ) - 5 => [ 5 => 70 ] ], 'hours' => [], 'covered' => [] ];
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'until now. Google hasn&#039;t processed any of these hours yet', $html );
		$this->assertStringContainsString( '>70<span class="pa-live-mark"', $html );
		$this->assertSame( [], $this->requestsFor( 'pagePath' ), 'No hours of the window to ask Google about.' );
	}

	public function testTheSiteCounterIsASecondOpinionOverTheSameRanges(): void {
		$_GET = [ 'tab' => 'top', 'range' => '7d', 'source' => 'counter' ];
		$this->assertStringContainsString( 'The site view counter is off.', $this->html( fn() => $this->page()->render() ) );

		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 77 ];
		$hour              = intdiv( time(), 3600 ) * 3600;
		$this->posts[3]    = new WP_Post( [ 'ID' => 3, 'post_type' => 'page', 'post_status' => 'publish' ] );
		$this->counterRows = [ [ 5, $hour - 2 * 86400, 7700 ], [ 9, $hour - 3600, 154 ], [ 5, $hour - 10 * 86400, 99999 ], [ 6, $hour, 77 ], [ 3, $hour, 50000 ] ];
		$html              = $this->html( fn() => $this->page()->render() );
		preg_match_all( '#<a href="https://e.test/p(\d+)/"#', $html, $m );
		$this->assertSame( [ '5', '9', '6' ], $m[1], 'The week\'s counted views; the 10-day-old hour is outside it, and the page isn\'t listed.' );
		$this->assertStringContainsString( '<td class="num">7,700</td>', $html );
		$this->assertStringContainsString( 'Views (estimated)', $html );
		$this->assertStringNotContainsString( '>Users<', $html, 'The counter has views only.' );
		$this->assertStringContainsString( '1 in 77 views is counted and stands for that many, so these are estimates.', $html );
		$this->assertStringContainsString( 'range=today&amp;source=counter"', $html, 'The ranges keep the source.' );
		$this->assertStringContainsString( 'source=counter" class="is-active" aria-current="true">This site&#039;s counter</a>', $html );
		$this->assertSame( [], $this->calls, 'Google isn\'t asked.' );

		$this->transients  = [];
		$midnight          = intdiv( time(), 86400 ) * 86400; // The site's clock is UTC here.
		$this->counterRows = [ [ 6, $midnight - 12 * 3600, 500 ], [ 9, $midnight, 300 ], [ 5, $midnight - 36 * 3600, 900 ] ];
		$_GET['range']     = 'yesterday';
		preg_match_all( '#<a href="https://e.test/p(\d+)/"#', $this->html( fn() => $this->page()->render() ), $m );
		$this->assertSame( [ '6' ], $m[1], 'Yesterday only: from midnight to midnight.' );
	}

	public function testTheCounterRangesFollowGooglesDays(): void {
		$now = ( new \DateTimeImmutable( '2026-10-19 15:30:00', new \DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
		$at  = static fn( string $local ) => ( new \DateTimeImmutable( $local, new \DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
		$this->assertSame( [ $at( '2026-10-19 00:00' ), null ], TopPosts::counterRange( 'today', $now, 'America/New_York' ) );
		$this->assertSame( [ $at( '2026-10-18 00:00' ), $at( '2026-10-19 00:00' ) ], TopPosts::counterRange( 'yesterday', $now, 'America/New_York' ) );
		$this->assertSame( [ $at( '2026-10-13 00:00' ), null ], TopPosts::counterRange( '7d', $now, 'America/New_York' ) );
		$this->assertSame( [ $at( '2026-09-20 00:00' ), null ], TopPosts::counterRange( '30d', $now, 'America/New_York' ) );
		$this->assertSame( [ $at( '2026-10-19 10:00' ), null ], TopPosts::counterRange( '6h', $now, 'America/New_York' ), 'The last six hours as Google\'s source counts them: this hour and the five before it.' );
	}

	public function testTopPostsLinksToEachStoryButNotToItsEditScreen(): void {
		$_GET = [ 'tab' => 'top', 'range' => 'yesterday' ];
		$this->topRows( [ [ '/p5/', 'Post five', 100, 1, 1 ] ] );
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( '<a href="https://e.test/p5/" target="_blank" rel="noopener">Post 5</a>', $html );
		$this->assertStringNotContainsString( 'post.php?post=5', $html, 'No "Edit" link, though this user could edit it.' );
	}

	public function testTopPostsListsTheTopTwentyAndTrendingIsGone(): void {
		$_GET = [ 'tab' => 'top', 'range' => 'yesterday' ];
		foreach ( range( 11, 40 ) as $id ) {
			$this->posts[ $id ] = new WP_Post( [ 'ID' => $id, 'post_status' => 'publish' ] );
		}
		$this->topRows( array_map( static fn( $id ) => [ '/p' . $id . '/', 'Story ' . $id, 100 - $id, 1, 1 ], range( 11, 40 ) ) );
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertSame( 20, substr_count( $html, '<td class="rank">' ) );
		$this->assertStringContainsString( 'Post 30<', $html );
		$this->assertStringNotContainsString( 'Post 31<', $html );
		$this->assertStringNotContainsString( 'tab=trending', $html );
		$this->assertSame( 6, substr_count( $html, 'class="pa-tab ' ), 'Live, Top posts, Traffic sources, AI readers, Outgoing clicks, Ad blocking.' );

		$_GET['tab'] = 'trending';
		$this->assertStringContainsString( 'aria-current="page">' . "\n\t\t\t\t\t\t" . '<span class="dashicons dashicons-visibility"', $this->html( fn() => $this->page()->render() ), 'An old Trending link opens Live.' );
	}

	public function testAdBlockingNeedsNoGoogleConnection(): void {
		$this->options[ Options::OPTION ]['reporting']['enabled'] = false;
		$this->options[ Options::OPTION ]['counter']              = [ 'enabled' => true, 'adblock' => true ];
		$_GET = [ 'tab' => 'adblock' ];
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( 'tab=adblock" class="pa-tab is-active" aria-current="page"', $html );
		$this->assertStringContainsString( '<div class="pa-card pa-adblock">', $html );
		$this->assertStringNotContainsString( 'Google Analytics isn', $html );

		$_GET = [ 'tab' => 'live' ];
		$this->assertStringContainsString( 'Google Analytics isn', $this->html( fn() => $this->page()->render() ), 'The Google tabs still say so.' );
	}

	public function testTheDashboardWidgetIsTheCompactLivePanel(): void {
		$html = $this->html( fn() => $this->widget()->render() );
		$this->assertStringContainsString( 'id="pa-live-widget"', $html );
		$this->assertStringNotContainsString( 'aria-live', $html, 'Not a live region: screen readers would be read the whole panel every minute (only its status line is).' );
		$this->assertStringContainsString( '<p id="pa-live-widget-status" class="pa-live-status pa-warn" role="status"></p>', $html );
		$this->assertSame( [], $this->calls, 'The dashboard doesn\'t wait on Google…' );
		$this->assertStringContainsString( '"box":"pa-live-widget","compact":"1","now":true', $this->scripts[0], '…the widget loads itself, then every minute.' );

		$this->report     = static fn( $request ) => [ 'rows' => 'unifiedScreenName' === $request['dimensions'][0]['name'] ? array_map( static fn( $i ) => self::row( [ 'Story ' . $i ], [ 1, 1 ] ), range( 1, 14 ) ) : [] ];
		$_POST['compact'] = '1';
		$compact          = $this->ended( fn() => $this->page()->handleLive() )->data['html'];
		unset( $_POST['compact'] );
		$this->assertSame( 10, substr_count( $compact, '<tr><td>' ), 'Ten pages in the widget.' );
		$this->assertStringContainsString( 'All reports', $compact );
		$full = $this->ended( fn() => $this->page()->handleLive() )->data['html'];
		$this->assertSame( 14, substr_count( $full, '<tr><td>' ) );
		$this->assertStringNotContainsString( 'All reports', $full );

		$this->caps = [ 'edit_posts' ];
		Functions\when( 'wp_add_dashboard_widget' )->alias( function () { $this->fail( 'Authors get no Live widget.' ); } );
		$this->widget()->add();
	}

	public function testBeforeGa4IsConnectedOnlyAdministratorsSeeTheWidget(): void {
		$this->options[ Options::OPTION ]['reporting']['property_id'] = '';
		$added = 0;
		Functions\when( 'wp_add_dashboard_widget' )->alias( function () use ( &$added ) { ++$added; } );
		$this->widget()->add();
		$this->widget()->assets( 'index.php' );
		$this->assertSame( [ 0, [] ], [ $added, $this->styles ], 'Not an empty box for every editor.' );
		$this->caps[] = 'manage_options';
		$this->widget()->add();
		$this->assertSame( 1, $added, 'The administrator, who can connect it, gets the prompt.' );
	}

	public function testAuthorsWidgetIsStyled(): void {
		$this->caps = [ 'edit_posts' ];
		$this->views()->assets( 'edit.php' );
		$this->assertSame( [], $this->styles );
		$this->views()->assets( 'index.php' );
		$this->assertSame( [ 'precision-analytics-admin' ], $this->styles );
	}

	public function testQuickEditKeepsTheColumn(): void {
		$_POST = [ 'action' => 'inline-save', 'post_type' => 'post' ];
		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		$this->views()->maybeInlineColumn();
		$this->assertNotFalse( has_filter( 'manage_post_posts_columns' ) );
		$this->assertNotFalse( has_action( 'manage_post_posts_custom_column' ) );
	}

	public function testTodayIsToppedUpFromMidnightNotFromYesterdayEvening(): void {
		$_GET         = [ 'tab' => 'top', 'range' => 'today' ];
		$midnight     = intdiv( time(), 86400 ) * 86400; // The property's clock is UTC here.
		$this->report = static fn( $request ) => 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
			? [ 'rows' => [ self::row( [ gmdate( 'YmdH', $midnight - 4 * 3600 ) ], [ 1000 ] ) ], 'metadata' => [ 'timeZone' => 'UTC' ] ] // Google's figures end at 9 pm yesterday…
			: [ 'rows' => [] ];                                                                                                                // …so none for today yet.
		$this->options[ LiveTally::OPTION ] = [ 'polled' => time(), 'minutes' => [], 'hours' => [ $midnight - 2 * 3600 => [ 5 => 3000 ], $midnight => [ 5 => 100 ] ], 'covered' => [] ];
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( '>100<span class="pa-live-mark"', $html, 'Today\'s live views only, not yesterday evening\'s 3,000.' );
		$this->assertStringContainsString( 'from its live report since ' . htmlspecialchars( ReportsPage::when( $midnight ), ENT_QUOTES ), $html, 'Since midnight.' );
	}

	public function testADayRangeEndsWhereGoogleIsAfterItsRowsNotWhereAnOlderCopySaid(): void {
		$newest       = intdiv( time(), 3600 ) * 3600 - 5 * 3600;
		$hours        = [ $newest - 3600 ];
		$this->report = static function ( $request ) use ( &$hours ) {
			return 'dateHour' === ( $request['dimensions'][0]['name'] ?? '' )
				? [ 'rows' => array_map( static fn( $h ) => self::row( [ gmdate( 'YmdH', $h ) ], [ 1000 ] ), $hours ), 'metadata' => [ 'timeZone' => 'UTC' ] ]
				: [ 'rows' => [] ];
		};
		$this->assertSame( $newest, $this->explorer()->dataThrough(), 'A copy that says Google ends here (kept 15 minutes)…' );
		$hours[] = $newest; // …then Google processes another hour.
		$this->calls = [];
		$data        = $this->explorer()->topPosts( '7d' )['data'];
		$this->assertSame( $newest + 3600, $data['through'], 'The rows have that hour: so does where they end.' );
		$this->assertSame( [ ':batchRunReports', ':runReport' ], array_map( static fn( $c ) => substr( $c['url'], (int) strrpos( $c['url'], ':' ) ), $this->calls ), 'Asked after the rows: a newer hour is undercounted, never counted twice.' );
		$this->assertSame( intdiv( time(), 86400 ) * 86400 - 6 * 86400, $data['from'], 'The range starts at midnight six days ago.' );
	}

	public function testOnlyTheBusiestLiveOnlyPostsAreLookedUp(): void {
		$looked = 0;
		$linked = 0;
		$live   = [];
		foreach ( range( 100, 159 ) as $id ) {
			$this->posts[ $id ] = new WP_Post( [ 'ID' => $id, 'post_status' => 'publish' ] );
			$live[ $id ]        = 1000 - $id;
		}
		$this->posts[100]->post_type = 'page';
		Functions\when( 'get_post' )->alias(
			function ( $id ) use ( &$looked ) {
				++$looked;
				return $this->posts[ (int) $id ] ?? null;
			}
		);
		Functions\when( 'get_permalink' )->alias(
			static function ( $p ) use ( &$linked ) {
				++$linked;
				return 'https://e.test/p' . ( is_object( $p ) ? $p->ID : $p ) . '/';
			}
		);
		$rows = TopPosts::merge( [], $live, 20, [ 'post' ] );
		$this->assertSame( range( 101, 120 ), array_map( static fn( $r ) => $r['post']->ID, $rows ), 'The 20 busiest posts (not the page).' );
		$this->assertSame( 21, $looked, 'Looked up until 20 qualified, not all 60.' );
		$this->assertSame( 20, $linked, 'Links only for the rows shown.' );
	}

	public function testTheCounterSaysWhatItCountsAndWhoseDaysTheyAre(): void {
		$_GET = [ 'tab' => 'top', 'range' => '7d', 'source' => 'counter' ];
		$this->options[ Options::OPTION ]['counter'] = [ 'enabled' => true, 'rate' => 1 ];
		$this->counterRows                         = [ [ 5, intdiv( time(), 3600 ) * 3600, 70 ] ];
		$html = $this->html( fn() => $this->page()->render() );
		$this->assertStringContainsString( '>Views</th>', $html, 'Every view counted: not estimates.' );
		$this->assertStringContainsString( ' until now, from this site&#039;s own count of every view. Minutes old', $html );
		$this->assertStringNotContainsString( 'Days follow', $html, 'Same clock as the site: nothing to say.' );
		$this->options[ Reports::TIME_ZONE_OPTION ] = 'America/New_York';
		$this->transients                         = [];
		$this->assertStringContainsString( 'Days follow Google Analytics&#039; time zone (America/New_York).', $this->html( fn() => $this->page()->render() ), 'Its days are Google\'s, and it says so.' );
	}

	public function testACounterQueryThatFailsIsNotKept(): void {
		$GLOBALS['wpdb']->last_error = 'MySQL server has gone away';
		$this->counterRows           = [ [ 5, intdiv( time(), 3600 ) * 3600, 70 ] ];
		$this->assertSame( [], TopPosts::counter( time() - 3600, null ) );
		$this->assertSame( [], $this->transients, 'Nothing kept: the next load asks again.' );
		$GLOBALS['wpdb']->last_error = '';
		$this->assertSame( [ 5 => 70 ], TopPosts::counter( time() - 3600, null ) );
	}

	public function testTheMenuOpensReportsWithSettingsUnderIt(): void {
		$calls                       = [];
		$GLOBALS['admin_page_hooks'] = [];
		Functions\when( 'add_menu_page' )->alias(
			static function ( $page_title, $menu_title, $capability, $slug ) use ( &$calls ) {
				$GLOBALS['admin_page_hooks'][ $slug ] = 'precision-analytics';
				$calls[]                              = [ 'menu', $menu_title, $capability, $slug ];
				return 'toplevel_page_' . $slug;
			}
		);
		Functions\when( 'add_submenu_page' )->alias(
			static function ( $parent, $page_title, $menu_title, $capability, $slug ) use ( &$calls ) {
				$calls[] = [ 'sub', $parent, $menu_title, $capability, $slug ];
				return 'precision-analytics_page_' . $slug;
			}
		);
		$settings = new SettingsPage( new Options() );
		$this->page()->addMenu();
		$settings->addMenu();
		$this->assertSame(
			[
				[ 'menu', 'Precision Analytics', 'edit_others_posts', 'precision-analytics-reports' ],
				[ 'sub', 'precision-analytics-reports', 'Reports', 'edit_others_posts', 'precision-analytics-reports' ],
				[ 'sub', 'precision-analytics-reports', 'Settings', 'manage_options', 'precision-analytics' ],
			],
			$calls,
			'Precision Analytics opens Reports; Settings is under it, for administrators.'
		);
		$this->assertNotFalse( has_action( 'load-precision-analytics_page_precision-analytics', [ $settings, 'redirectOldTabs' ] ), 'Old Settings tab links still redirect.' );

		$calls                       = [];
		$GLOBALS['admin_page_hooks'] = [];
		$settings->addMenu();
		$this->assertSame( [ 'menu', 'Precision Analytics', 'manage_options', 'precision-analytics' ], $calls[0], 'Without Reports (a half-copied plugin folder), Settings is its own menu.' );
		unset( $GLOBALS['admin_page_hooks'] );

		$styles = [];
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle ) use ( &$styles ) {
				$styles[] = $handle;
			}
		);
		foreach ( [ 'precision-analytics_page_precision-analytics', 'toplevel_page_precision-analytics', 'toplevel_page_precision-analytics-reports', 'index.php' ] as $hook ) {
			$settings->assets( $hook );
		}
		$this->assertSame( [ 'precision-analytics-admin', 'precision-analytics-admin' ], $styles, 'Settings gets its styles under Reports or on its own, and nowhere else.' );
	}
}
