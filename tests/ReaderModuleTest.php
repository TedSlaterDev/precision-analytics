<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reader\NowEndpoint;
use OrchardGrove\PrecisionAnalytics\Reader\Reader;
use OrchardGrove\PrecisionAnalytics\Reader\Render;
use OrchardGrove\PrecisionAnalytics\Reader\SearchBoost;
use OrchardGrove\PrecisionAnalytics\Reader\Trending;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountKey;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

/**
 * Where the reader features go on a page — and that each one follows its
 * own switch, so any of them can be turned off alone.
 */
final class ReaderModuleTest extends TestCase {

	/** @var array<string,mixed> */
	private array $stored = [];

	/** @var array<string,mixed> */
	private array $page = [];

	/** @var array<string,int> Filters and actions added, by hook. */
	private array $hooks = [];

	protected function setUp(): void {
		parent::setUp();
		Trending::forget();
		Render::reset();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		$this->stored = [
			Options::OPTION  => [ 'counter' => [ 'enabled' => true ], 'reader' => [ 'enabled' => true ] ],
			Trending::OPTION => [ 'at' => time(), 'ranked' => [ [ 11, 900 ], [ 12, 800 ], [ 13, 700 ], [ 14, 600 ], [ 15, 500 ], [ 16, 400 ] ], 'trending' => [ 11, 12 ], 'authors' => [ 3 => [ 13, 14, 15 ] ] ],
		];
		$this->page   = [ 'singular' => true, 'loop' => true, 'main' => true, 'id' => 11, 'queried' => 11, 'search' => false, '404' => false ];
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->stored[ $name ] ?? $default );
		Functions\when( 'is_singular' )->alias( fn() => $this->page['singular'] );
		Functions\when( 'in_the_loop' )->alias( fn() => $this->page['loop'] );
		Functions\when( 'is_main_query' )->alias( fn() => $this->page['main'] );
		Functions\when( 'get_the_ID' )->alias( fn() => $this->page['id'] );
		Functions\when( 'get_queried_object_id' )->alias( fn() => $this->page['queried'] );
		Functions\when( 'is_search' )->alias( fn() => $this->page['search'] );
		Functions\when( 'is_404' )->alias( fn() => $this->page['404'] );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new WP_Post( [ 'ID' => is_object( $id ) ? $id->ID : (int) $id, 'post_author' => 3, 'post_title' => 'Story ' . ( is_object( $id ) ? $id->ID : (int) $id ) ] ) );
		Functions\when( 'get_the_title' )->alias( static fn( $p ) => $p->post_title );
		Functions\when( 'wp_strip_all_tags' )->returnArg( 1 );
		Functions\when( 'get_permalink' )->alias( static fn( $p ) => 'https://example.test/' . $p->ID . '/' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'get_the_date' )->justReturn( 'Oct 14, 2026' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_the_author_meta' )->justReturn( 'Alex Morgan' );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://example.test/wp-json/' . $p );
		foreach ( [ 'add_action', 'add_filter', 'add_shortcode' ] as $fn ) {
			Functions\when( $fn )->alias(
				function ( $hook ) {
					$this->hooks[ $hook ] = ( $this->hooks[ $hook ] ?? 0 ) + 1;
					return true;
				}
			);
		}
	}

	protected function tearDown(): void {
		Trending::forget();
		Render::reset();
		parent::tearDown();
	}

	private function reader( array $reader = [] ): Reader {
		$this->stored[ Options::OPTION ]['reader'] = $reader + [ 'enabled' => true ];
		return new Reader( new Options() );
	}

	private function out( callable $run ): string {
		ob_start();
		$run();
		return (string) ob_get_clean();
	}

	public function testAfterTheArticleComeTrendingNowThenTheAuthorsMostRead(): void {
		$html = $this->reader()->afterContent( '<p>Text</p>' );
		$this->assertStringStartsWith( '<p>Text</p><section class="pa-trending pa-trending--cards"', $html );
		$this->assertStringContainsString( 'data-pa-current="11"', $html, 'Never the story on screen.' );
		$this->assertGreaterThan( strpos( $html, 'pa-trending--cards' ), strpos( $html, 'pa-author-reads' ), 'The author\'s list follows the box.' );

		Render::reset();
		$this->assertStringNotContainsString( 'pa-trending', $this->reader( [ 'box_after_content' => false ] )->afterContent( 'x' ), 'Each has its own switch…' );
		Render::reset();
		$this->assertStringNotContainsString( 'pa-author-reads', $this->reader( [ 'author_enabled' => false ] )->afterContent( 'x' ), '…both of them.' );

		Render::reset();
		$reader = $this->reader();
		Functions\when( 'doing_filter' )->alias( static fn( $hook ) => 'get_the_excerpt' === $hook );
		$this->assertSame( 'x', $reader->afterContent( 'x' ), 'the_content run to make an excerpt adds nothing…' );
		Functions\when( 'doing_filter' )->justReturn( false );
		$this->assertStringContainsString( 'data-pa-id="12"', $reader->afterContent( 'x' ), '…and doesn\'t use up the first stories.' );
		$this->assertSame( 'x', $reader->afterContent( 'x' ), 'Once per page.' );

		$this->page['loop'] = false;
		$this->assertSame( 'x', $this->reader()->afterContent( 'x' ), 'Not an excerpt, a feed or a meta tag: only the article in the loop.' );
		$this->page = [ 'loop' => true, 'id' => 99 ] + $this->page;
		$this->assertSame( 'x', $this->reader()->afterContent( 'x' ), 'Not another post rendered on the page.' );
	}

	public function testTheKickerGoesAboveATrendingArticlesHeadlineOnly(): void {
		$this->assertStringContainsString( 'class="pa-kicker" data-pa-kicker="11"', $this->out( fn() => $this->reader()->beforeTitle() ) );
		$this->page = [ 'id' => 14, 'queried' => 14 ] + $this->page;
		$this->assertStringContainsString( 'class="pa-kicker pa-kicker--off" data-pa-kicker="14"', $this->out( fn() => $this->reader()->beforeTitle() ), 'Recent but not trending (yet): the row is there, its badge hidden, for the page script to show if it starts trending.' );
		Functions\when( 'get_post_time' )->justReturn( time() - 8 * 86400 );
		$this->assertSame( '', $this->out( fn() => $this->reader()->beforeTitle() ), 'Too old to trend: no row.' );
		Functions\when( 'get_post_time' )->justReturn( time() - 3600 );
		$this->page = [ 'id' => 11, 'queried' => 11 ] + $this->page;
		$this->assertSame( '', $this->out( fn() => $this->reader( [ 'badge_single' => false ] )->beforeTitle() ) );

		$this->page = [ 'singular' => false, 'search' => true, 'id' => 12 ] + $this->page;
		$this->assertStringContainsString( 'pa-badge', $this->out( fn() => $this->reader()->beforeTitle() ), 'Trending search results are badged.' );
		$this->assertSame( '', $this->out( fn() => $this->reader( [ 'badge_cards' => false ] )->beforeTitle() ) );
	}

	public function testWithoutTheRefreshOnCachedPagesNothingAsksForNow(): void {
		// "Reading now" on for real: it needs a Google connection as well as its switch.
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		$this->stored[ Options::OPTION ]['reporting'] = [ 'enabled' => true, 'auth_method' => 'service_account', 'property_id' => '123', 'service_account_json' => ServiceAccountKey::seal( (string) json_encode( [ 'client_email' => 'pa@p.iam.gserviceaccount.com', 'private_key' => 'k' ] ) ) ];
		$this->assertStringContainsString( 'data-pa-reading="11"', $this->out( fn() => $this->reader( [ 'reading_enabled' => true ] )->beforeTitle() ), 'On: a slot for the JSON to fill.' );

		$still = [ 'live_refresh' => false, 'reading_enabled' => true ];
		$html  = $this->out( fn() => $this->reader( $still )->beforeTitle() );
		$this->assertStringContainsString( 'class="pa-kicker" data-pa-kicker="11"', $html, 'A story trending when the page is made keeps its badge…' );
		$this->assertStringNotContainsString( 'data-pa-reading', $html, '…but no "reading now" (only the JSON fills it).' );
		$this->page = [ 'id' => 14, 'queried' => 14 ] + $this->page;
		$this->assertSame( '', $this->out( fn() => $this->reader( $still )->beforeTitle() ), 'Not trending: no row kept for a badge that could only show later.' );

		$this->assertStringContainsString( 'fetch(u,', Render::script( 'https://example.test/now' ), 'On: the page asks for the JSON…' );
		$off = Render::script( 'https://example.test/now', false );
		$this->assertStringNotContainsString( 'fetch(', $off, '…off: never.' );
		$this->assertStringContainsString( 'place();})();', $off, 'Boxes are still moved into place.' );
	}

	public function testWithReaderFeaturesOffNowStillAnswersWithNothing(): void {
		$this->assertSame( [ 'now', 'at', 'items', 'trending', 'reading', 'reading_at', 'lists' ], array_keys( NowEndpoint::nothing() ), 'The JSON\'s shape…' );
		$this->assertSame( [ 0, [], [], 0 ], [ NowEndpoint::nothing()['at'], NowEndpoint::nothing()['items'], NowEndpoint::nothing()['trending'], NowEndpoint::nothing()['reading_at'] ], '…with nothing in it: no fresh snapshot, no lists (tests/js/box-harness.cjs "nothing": the page changes nothing).' );
	}

	public function testEitherBoxCanBeMovedToAnElementBySelector(): void {
		$html = $this->reader( [ 'box_target' => '#comments', 'box_where' => 'after', 'author_target' => '.author-box', 'author_where' => 'after' ] )->afterContent( 'x' );
		$this->assertStringContainsString( 'data-pa-target="#comments" data-pa-where="after"', $html );
		$this->assertStringContainsString( '<section class="pa-author-reads" aria-labelledby="pa-author-reads-2" data-pa-target=".author-box" data-pa-where="after">', $html );
		Render::reset();
		$plain = $this->reader( [ 'box_where' => 'after' ] )->afterContent( 'x' );
		$this->assertStringNotContainsString( 'data-pa-target', $plain, 'A position without an element: it stays after the article.' );
		$script = Render::script( 'https://example.test/now' );
		$this->assertStringContainsString( 'place();function start()', $script, 'Moved at once, before the idle fetch picks stories in page order.' );
		$this->assertStringContainsString( 'try{t=d.querySelector(el.getAttribute("data-pa-target"));}catch(z){}', $script, 'A selector the browser rejects is skipped, not an error.' );
	}

	public function testThe404PageGetsSixAndTheScriptOnlyWhenSomethingNeedsIt(): void {
		$this->assertSame( '', $this->out( fn() => $this->reader()->printScript() ), 'Nothing refreshable on the page: no script.' );
		$this->page['404'] = true;
		$html              = $this->out( fn() => $this->reader()->after404() );
		$this->assertSame( 6, substr_count( $html, 'class="pa-trending__item"' ) - 1, 'Six (plus the template\'s blank).' );
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( $js, $attrs ) {
				echo '<script id="' . $attrs['id'] . '">' . $js . '</script>';
			}
		);
		$script = $this->out( fn() => $this->reader()->printScript() );
		$this->assertStringContainsString( 'id="precision-analytics-reader"', $script );
		$this->assertStringContainsString( 'precision-analytics\/v1\/now', $script );
		$this->assertStringContainsString( 'd.addEventListener("DOMContentLoaded",start', $script, 'Starts when the page\'s HTML is in…' );
		$this->assertStringContainsString( 'requestIdleCallback(go,{timeout:1500})', $script, '…and the browser is briefly idle (at most 1.5 s on)…' );
		$this->assertStringNotContainsString( 'addEventListener("load"', $script, '…not after every ad has loaded.' );
		$this->assertSame( '', $this->out( fn() => $this->reader( [ 'box_404' => false ] )->after404() ) );
	}

	public function testTheSidebarBoxHidesOnSmallScreensBesideTheArticleBox(): void {
		$this->stored[ Options::OPTION ]['reader'] = [ 'enabled' => true ];
		$this->assertStringNotContainsString( 'pa-hide-small', Reader::sidebarBox( new Options(), 5 ), 'No end-of-article box on this page (a Page, say): the sidebar box is the only one.' );
		Render::reset();
		$this->reader()->afterContent( 'x' );
		$this->assertStringContainsString( 'pa-hide-small', Reader::sidebarBox( new Options(), 5 ) );
		Render::reset();
		$this->page['singular'] = false;
		$this->assertStringNotContainsString( 'pa-hide-small', Reader::sidebarBox( new Options(), 5 ), 'Elsewhere it is the only box.' );
		Render::reset();
		$this->stored[ Options::OPTION ]['reader']['enabled'] = false;
		$this->assertSame( '', Reader::sidebarBox( new Options(), 5 ), 'Master switch off: an existing widget prints nothing.' );
	}

	public function testSearchIsReorderedOnlyWhenTurnedOn(): void {
		$this->reader()->register();
		$this->assertArrayNotHasKey( 'the_posts', $this->hooks );
		$this->reader( [ 'search_boost' => true ] )->register();
		$this->assertSame( 1, $this->hooks['the_posts'] ?? 0 );
		$this->assertSame( 100, SearchBoost::PRIORITY, 'Between SleekSearch\'s look-ahead trim (−1000) and its counts (1000).' );
	}
}
