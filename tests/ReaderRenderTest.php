<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Reader\NowEndpoint;
use OrchardGrove\PrecisionAnalytics\Reader\Reader;
use OrchardGrove\PrecisionAnalytics\Reader\Reading;
use OrchardGrove\PrecisionAnalytics\Reader\Render;
use OrchardGrove\PrecisionAnalytics\Reader\SearchBoost;
use OrchardGrove\PrecisionAnalytics\Reader\Trending;
use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\ShortcodeBuilder;
use WP_Post;
use WP_Query;
use WP_REST_Request;

/**
 * The reader features' output: the badge and kicker, Trending Now boxes
 * (which stories, which ranks, the template the page script refreshes
 * from), the author's most read, the site-wide JSON, "reading now"
 * rounding and staleness, and trending matches first in search.
 */
final class ReaderRenderTest extends TestCase {

	/** @var array<string,mixed> */
	private array $stored = [];

	/** @var array<int,WP_Post> */
	private array $posts = [];

	/** @var array<string,mixed> Hooks added, by name. */
	private array $actions = [];

	/** @var array<string,mixed> */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		Trending::forget();
		Render::reset();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		$this->stored = [
			Options::OPTION   => [ 'counter' => [ 'enabled' => true ], 'reader' => [ 'enabled' => true ] ],
			Trending::OPTION  => [ 'at' => time() - 60, 'ranked' => [ [ 11, 900 ], [ 12, 800 ], [ 13, 700 ], [ 14, 600 ], [ 15, 500 ], [ 16, 400 ], [ 17, 300 ] ], 'trending' => [ 11, 12, 13 ], 'authors' => [ 3 => [ 12, 11, 15, 16 ] ] ],
		];
		foreach ( range( 11, 20 ) as $id ) {
			$this->posts[ $id ] = new WP_Post( [ 'ID' => $id, 'post_author' => 3, 'post_title' => "Story {$id} &#8217;s headline", 'post_status' => 18 === $id ? 'draft' : 'publish' ] );
		}
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->stored[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->stored[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ is_object( $id ) ? $id->ID : (int) $id ] ?? null );
		Functions\when( 'get_the_title' )->alias( static fn( $p ) => is_object( $p ) ? $p->post_title : '' );
		Functions\when( 'get_post_field' )->alias( fn( $field, $id ) => $this->posts[ (int) $id ]->$field ?? '' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		Functions\when( 'get_permalink' )->alias( static fn( $p ) => 'https://example.test/story-' . ( is_object( $p ) ? $p->ID : $p ) . '/' );
		Functions\when( 'get_post_thumbnail_id' )->alias( static fn( $id ) => 13 === (int) $id ? 0 : 500 + (int) $id );
		Functions\when( 'wp_get_attachment_image_src' )->alias( static fn( $tid, $size ) => [ "https://example.test/img/{$tid}-{$size}.jpg", 'thumbnail' === $size ? 180 : 768, 'thumbnail' === $size ? 94 : 403, true ] );
		Functions\when( 'wp_get_attachment_image_srcset' )->justReturn( false );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, (int) $d ) );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\when( 'get_the_date' )->justReturn( 'Oct 14, 2026' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_the_author_meta' )->justReturn( 'Alex Morgan' );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://example.test/wp-json/' . $p );
		Functions\when( 'sanitize_title' )->alias( static fn( $t ) => strtolower( trim( (string) $t ) ) );
		$this->transients = [];
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->transients[ $k ] );
				return true;
			}
		);
		Functions\when( 'add_action' )->alias(
			function ( $hook, $cb ) {
				$this->actions[ $hook ][] = $cb;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Trending::forget();
		Render::reset();
		parent::tearDown();
	}

	public function testTheBadgeIsAWordNotJustAnIcon(): void {
		$badge = Render::badge();
		$this->assertStringContainsString( '>Trending</span>', $badge );
		$this->assertStringContainsString( 'aria-hidden="true" focusable="false"', $badge, 'The icon is decoration.' );
		$this->assertDoesNotMatchRegularExpression( '/<p[\s>]/', $badge, 'A span, never a paragraph (dark mode recolours paragraphs).' );
		$this->assertStringContainsString( 'pa-badge pa-badge--card', Render::badge( 'card' ) );
	}

	public function testTheKickerKeepsASlotForReadingNowOnlyWhenItIsOn(): void {
		$this->assertStringContainsString( 'data-pa-reading="11" hidden', Render::kicker( 11, true ) );
		$this->assertTrue( Render::isDynamic(), 'The page needs its script to fill the slot.' );
		Render::reset();
		$this->assertStringNotContainsString( 'data-pa-reading', Render::kicker( 11, false ) );
		$this->assertTrue( Render::isDynamic(), 'The script still keeps the badge current.' );
		$this->assertStringContainsString( 'pa-kicker pa-kicker--off', Render::kicker( 11, false, false ) );
	}

	public function testBoxesSkipTheCurrentStoryAndALaterBoxShowsTheNextOnes(): void {
		$this->assertSame( [ 1 => 11, 2 => 12, 4 => 14 ], Render::pick( [ 11, 12, 13, 14, 15 ], 0, [ 13 ], 3 ), 'Ranks stay the stories\' places, even when one shown earlier is skipped.' );
		$this->assertSame( [ 1 => 11, 2 => 13 ], Render::pick( [ 11, 12, 13 ], 12, [], 5 ), 'The story on screen is never listed, and doesn\'t take a rank.' );

		$end  = Render::box( [ 'layout' => 'cards', 'count' => 4, 'current' => 12 ] );
		$side = Render::box( [ 'layout' => 'list', 'count' => 3, 'current' => 12, 'widget' => true, 'hide_small' => true ] );
		preg_match_all( '/data-pa-id="(\d+)"/', $end, $e );
		preg_match_all( '/data-pa-id="(\d+)"/', $side, $s );
		$this->assertSame( [ '11', '13', '14', '15', '0' ], $e[1], 'Four stories, then the template\'s blank item.' );
		$this->assertSame( [ '16', '17', '0' ], $s[1], 'The sidebar continues where the end-of-article box stopped.' );
		preg_match_all( '/data-pa-f="rank" aria-hidden="true">(\d+)</', $side, $r );
		$this->assertSame( [ '5', '6', '1' ], $r[1], 'Numbered 5 and 6 (the template keeps a placeholder 1).' );
		$this->assertStringContainsString( 'data-pa-box data-pa-layout="cards" data-pa-count="4" data-pa-current="12"', $end );
		$this->assertStringContainsString( '<template data-pa-tpl>', $end );
		$this->assertStringContainsString( 'pa-hide-small', $side );
		$this->assertStringContainsString( 'aria-label="Trending Now"', $side, 'The widget prints its own title.' );
		$this->assertStringContainsString( '<h2 class="pa-trending__title"', $end );
		$this->assertStringContainsString( 'Story 11 ’s headline', $end, 'Titles are decoded once and escaped once.' );
		$this->assertStringContainsString( 'img/511-medium_large.jpg', $end, 'Cards use the larger image…' );
		$this->assertStringContainsString( 'img/516-thumbnail.jpg', $side, '…rows the small one.' );
		$this->assertStringContainsString( '<img data-pa-f="img" alt="" sizes=', $end, 'Story 13 has no image: a hidden image the script can fill.' );
		$this->assertStringNotContainsString( 'views</span>', $end, 'View counts are off by default.' );
	}

	public function testNothingTrendingMeansNoBoxAtAll(): void {
		$this->stored[ Trending::OPTION ]['at'] = time() - Trending::STALE - 5;
		$this->assertSame( '', Render::box( [ 'layout' => 'list' ] ) );
		$this->assertFalse( Render::isDynamic() );
	}

	public function testViewCountsShowWhenAskedFor(): void {
		$this->assertStringContainsString( 'data-pa-f="views">900 views</span>', Render::box( [ 'layout' => 'list', 'count' => 1, 'counts' => true ] ) );
	}

	public function testShortcodeOptionsAreReadForgivinglyWithDefaults(): void {
		$o = Render::boxArgs( [ 'images' => 'no', 'numbers' => 'OFF', 'views' => 'before', 'short' => 'yes', 'size' => 'large', 'color' => 'link', 'count' => '50', 'title' => '', 'window' => 'Trending' ] );
		$this->assertSame( [ false, false, 'before', true, 'large', 'link', 25, '', 'trending' ], [ $o['images'], $o['numbers'], $o['views'], $o['short'], $o['size'], $o['color'], $o['count'], $o['heading'], $o['window'] ], 'At most 25; an empty title is no heading.' );
		$d = Render::boxArgs( [], false, Render::DEFAULT_WINDOW, Render::DEFAULT_PUBLISHED );
		$this->assertSame( [ 'list', 5, 0, 'Trending Now', '3h', 7, true, true, false, 'none', false, '', 'text' ], [ $d['layout'], $d['count'], $d['offset'], $d['heading'], $d['window'], $d['published'], $d['images'], $d['numbers'], $d['author'], $d['views'], $d['short'], $d['size'], $d['color'] ] );
		$this->assertSame( [ 25, true, 'all', 0 ], [ Render::boxArgs( [ 'offset' => '99', 'author' => 'yes', 'window' => 'ALL', 'published' => '0' ] )['offset'], Render::boxArgs( [ 'author' => 'yes' ] )['author'], Render::boxArgs( [ 'window' => 'ALL' ] )['window'], Render::boxArgs( [ 'offset' => '-3' ] )['offset'] ], 'Offset 0 to 25; authors on asking; window="all".' );
		$this->assertSame( [ 2, false ], [ Render::boxArgs( [ 'layout' => 'plain', 'offset' => '2', 'author' => 'yes' ] )['offset'], Render::boxArgs( [ 'layout' => 'plain', 'author' => 'yes' ] )['author'] ], 'The plain line can start further down, but has no author.' );
		$bad = Render::boxArgs( [ 'window' => '5h', 'published' => '2', 'layout' => 'grid', 'size' => 'huge', 'images' => 'maybe' ], false, '3h', 7 );
		$this->assertSame( [ '3h', 7, 'list', '', true ], [ $bad['window'], $bad['published'], $bad['layout'], $bad['size'], $bad['images'] ], 'Anything else: the defaults.' );
		$this->assertSame( 'after', Render::boxArgs( [ 'views' => 'yes' ] )['views'] );
		$this->assertSame( 'after', Render::boxArgs( [], true )['views'], 'Not said: the "show view counts" setting decides…' );
		$this->assertSame( 'none', Render::boxArgs( [ 'views' => 'no' ], true )['views'], '…unless the box says.' );
	}

	public function testTheOptionsShapeTheBoxAndTheTemplateItRefreshesFrom(): void {
		$html = Render::box( [ 'count' => 2, 'images' => 'no', 'numbers' => 'no', 'views' => 'before', 'short' => 'yes', 'size' => 'large', 'color' => 'link', 'title' => '' ] );
		$this->assertStringStartsWith( '<section class="pa-trending pa-trending--list pa-trending--noimg pa-trending--nonum pa-trending--large pa-trending--link" data-pa-box data-pa-layout="list" data-pa-count="2" data-pa-current="0" data-pa-views="before" data-pa-short aria-label="Trending Now">', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( 'pa-trending__rank', $html );
		$this->assertStringNotContainsString( '<h2', $html );
		$this->assertStringContainsString( '<span class="pa-trending__headline"><span class="pa-trending__views pa-trending__views--before" data-pa-f="views">900 views</span> <span data-pa-f="title">Story 11 ’s headline</span></span>', $html, 'Views before the headline, inside it; the script fills both.' );
		$this->assertStringContainsString( '<template data-pa-tpl><li class="pa-trending__item" data-pa-id="0"><a class="pa-trending__link" href="http://#" data-pa-f="link"><span class="pa-trending__text"><span class="pa-trending__headline"><span class="pa-trending__views pa-trending__views--before" data-pa-f="views"></span> <span data-pa-f="title"></span></span></span></a></li></template>', $html, 'The template has the same shape.' );

		Render::reset();
		$cards = Render::box( [ 'layout' => 'cards', 'images' => 'no', 'count' => 1, 'views' => 'after' ] );
		$this->assertStringContainsString( '<li class="pa-trending__item" data-pa-id="11"><span class="pa-trending__rank" data-pa-f="rank" aria-hidden="true">1</span><a ', $cards, 'Cards without images: the number leads the row.' );
		$this->assertStringContainsString( '<span data-pa-f="title">Story 11 ’s headline</span></span><span class="pa-trending__views" data-pa-f="views">900 views</span></span>', $cards, 'Views after the headline.' );
		Render::reset();
		$pictured = Render::box( [ 'layout' => 'cards', 'count' => 1 ] );
		$this->assertStringContainsString( '<span class="pa-trending__chip" data-pa-f="rank" aria-hidden="true">1</span></span>', $pictured, 'With images, the number sits on the image…' );
		$this->assertStringNotContainsString( 'pa-trending__rank', $pictured, '…not before the row.' );
		Render::reset();
		$this->assertStringNotContainsString( 'pa-trending__chip', Render::box( [ 'layout' => 'cards', 'count' => 1, 'numbers' => 'no' ] ) );
	}

	public function testShortNumbers(): void {
		$this->assertSame( [ '980', '1.2K', '12K', '159.3K', '100K', '1M', '1.3M' ], array_map( [ Render::class, 'short' ], [ 980, 1234, 12010, 159300, 99990, 999999, 1250000 ] ) );
	}

	/** Keep a window's list as if Trending::windowList() had just worked it out. */
	private function keepList( int $seconds, int $published, array $views ): void {
		$this->stored[ CounterStore::DB_VERSION_OPTION ] = CounterStore::DB_VERSION;
		$key = 'precision_analytics_list_' . md5( $seconds . '|' . $published . '|' . wp_json_encode( ( new Trending( new Options() ) )->settings() ) );
		$this->transients[ $key ] = [ 'at' => time(), 'views' => $views ];
	}

	public function testAWindowBoxListsTheMostReadAndNotesItsListForTheJson(): void {
		$this->keepList( 86400, 0, [ 19 => 159300, 20 => 120200, 11 => 900 ] );
		$html = Render::box( [ 'window' => '24h', 'published' => '0', 'views' => 'after', 'short' => 'yes', 'count' => 2 ] );
		preg_match_all( '/data-pa-id="(\d+)"/', $html, $m );
		$this->assertSame( [ '19', '20', '0' ], $m[1] );
		$this->assertStringContainsString( 'data-pa-src="24h.0"', $html );
		$this->assertStringContainsString( '159.3K views', $html );
		$this->assertArrayHasKey( '24h.0', $this->stored[ Trending::SOURCES_OPTION ], 'Pages show this list: the JSON may serve it.' );
		preg_match_all( '/data-pa-id="(\d+)"/', Render::box( [ 'window' => '24h', 'published' => '0', 'count' => 2 ] ), $m );
		$this->assertSame( [ '11', '0' ], $m[1], 'A second box of the same list goes on from the first…' );
		preg_match_all( '/data-pa-id="(\d+)"/', Render::box( [ 'count' => 2 ] ), $m );
		$this->assertSame( [ '11', '12', '0' ], $m[1], '…but another list is its own.' );

		Render::reset();
		unset( $this->stored[ Trending::SOURCES_OPTION ] );
		$this->keepList( 7 * 86400, 0, [ 19 => 5000 ] );
		$this->assertStringContainsString( 'data-pa-src="7d.0"', Render::box( [ 'window' => '7d', 'published' => '0', 'preview' => true ] ) );
		$this->assertArrayNotHasKey( Trending::SOURCES_OPTION, $this->stored, 'The builder\'s preview isn\'t a page showing it.' );
	}

	public function testTheShortcodeListsTheLastThreeHoursPublishedThisWeekUnlessItSays(): void {
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'shortcode_atts' )->alias( static fn( $pairs, $atts ) => array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) ) );
		$this->keepList( 3 * 3600, 7, [ 14 => 700 ] );
		$reader = new Reader( new Options() );
		$this->assertStringContainsString( 'data-pa-src="3h.7"', $reader->shortcodeTrending( '' ) );
		Render::reset();
		$this->keepList( 7 * 86400, 0, [ 15 => 7000 ] );
		$html = $reader->shortcodeTrending( [ 'window' => '7d', 'published' => '0', 'images' => 'no', 'title' => '' ] );
		$this->assertStringContainsString( 'data-pa-src="7d.0"', $html );
		$this->assertStringContainsString( 'data-pa-id="15"', $html );
		$this->assertStringContainsString( 'pa-trending--noimg', $html );
		$this->assertStringNotContainsString( 'data-pa-date', $html );

		Render::reset();
		Functions\when( 'get_post_timestamp' )->justReturn( 1795000000 );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts ) => gmdate( (string) $format, (int) $ts ) );
		$this->assertStringContainsString( '<time class="pa-trending__date" data-pa-f="date" datetime="2026-11-18T11:06:40+00:00">November 18, 2026</time>', $reader->shortcodeTrending( [ 'window' => '7d', 'published' => '0', 'date' => 'yes' ] ), 'date="yes" reaches the box (and the builder\'s preview, which takes the same attributes).' );
	}

	public function testTheJsonServesOnlyListsPagesShowAndCountsWhenABoxShowsThem(): void {
		$this->keepList( 86400, 0, [ 19 => 159300, 20 => 120200 ] );
		$this->stored[ Trending::SOURCES_OPTION ] = [ '24h.0' => time(), '7d.0' => time(), '2d.0' => time(), '3d.0' => time(), '14d.0' => time() ];
		$this->assertSame( [ '24h.0' ], NowEndpoint::sources( 'bogus,trending.0,24h.0,24h.0,30d.0,24h.0;x' ), 'Valid, shown on pages, once each; not the trending list (always there).' );
		$this->assertCount( NowEndpoint::MAX_LISTS, NowEndpoint::sources( '24h.0,7d.0,2d.0,3d.0,14d.0' ) );

		$endpoint = new NowEndpoint( new Options(), new Trending( new Options() ), $this->reading() );
		$request  = new WP_REST_Request();
		$request->set_param( 'w', '24h.0' );
		$request->set_param( 'c', '1' );
		$data = $endpoint->handle( $request )->data;
		$this->assertArrayNotHasKey( 'views', ( (array) $data['lists'] )['24h.0'][0], 'Asked for counts, but no page shows them: none.' );
		$this->stored[ Trending::SOURCES_OPTION ]['counts'] = time(); // A box with view counts was shown.
		$this->assertCount( NowEndpoint::MAX_LISTS, NowEndpoint::sources( '24h.0,7d.0,2d.0,3d.0,14d.0,counts' ), 'Not a list.' );
		$data = $endpoint->handle( $request )->data;
		$list = ( (array) $data['lists'] )['24h.0'];
		$this->assertSame( [ 19, 20 ], array_column( $list, 'id' ) );
		$this->assertSame( [ '159,300 views', '159.3K views' ], [ $list[0]['views'], $list[0]['views_short'] ] );
		$this->assertSame( '900 views', $data['items'][0]['views'], 'Counts for the trending list too, as a box shows them.' );
		$plain = $endpoint->handle( new WP_REST_Request() )->data;
		$this->assertSame( [], (array) $plain['lists'] );
		$this->assertArrayNotHasKey( 'views_short', $plain['items'][0], 'No counts unless a box shows them.' );
	}

	public function testTheBuilderPreviewsTheBoxForAdministrators(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'wp_send_json_success' )->alias( static function ( $data = null ) {
			throw new RequestEnded( 'success', $data );
		} );
		Functions\when( 'wp_send_json_error' )->alias( static function ( $data = null, $status = null ) {
			throw new RequestEnded( 'error', $data, $status );
		} );
		$preview = function (): RequestEnded {
			try {
				( new ShortcodeBuilder( new Options() ) )->handlePreview();
			} catch ( RequestEnded $e ) {
				return $e;
			}
			$this->fail( 'Expected the request to end.' );
		};
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( [ 'error', 403 ], [ $preview()->kind, $preview()->status ] );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->keepList( 7 * 86400, 0, [ 19 => 5000, 20 => 4000 ] );
		$_POST = [ 'window' => '7d', 'published' => '0', 'images' => 'no', 'views' => 'before', 'evil' => 'x' ];
		$html  = $preview()->data['html'];
		$_POST = [];
		$this->assertStringContainsString( 'pa-trending--noimg', $html );
		$this->assertStringContainsString( '5,000 views', $html );
		$this->assertArrayNotHasKey( Trending::SOURCES_OPTION, $this->stored, 'A preview isn\'t a page showing the list.' );
		$this->keepList( 30 * 86400, 0, [] );
		$_POST = [ 'window' => '30d', 'published' => '0' ];
		$this->assertStringContainsString( 'Nothing to list for these choices yet', $preview()->data['html'] );
		$_POST = [];
	}

	public function testTheAuthorsMostReadFallsBackToTheirLatestAndHidesForGuests(): void {
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/post_author_name' === $hook ? 'Real Byline' : $value );
		$html = Render::authorList( 11, 3 );
		$this->assertStringContainsString( 'More from Real Byline', $html, 'The byline readers see.' );
		$this->assertStringContainsString( '<div class="pa-author-reads__sub">Most read this week</div>', $html, 'Not a paragraph: dark-mode themes recolour those.' );
		preg_match_all( '/story-(\d+)\//', $html, $m );
		$this->assertSame( [ '12', '15', '16' ], $m[1], 'Most read first, without the story on screen.' );

		$this->stored[ Trending::OPTION ]['authors'] = [ 3 => [ 12 ] ];
		Trending::forget();
		Functions\when( 'get_posts' )->justReturn( [ 19, 20 ] );
		$this->assertStringContainsString( 'Latest stories', Render::authorList( 11, 3 ) );
		Functions\when( 'get_posts' )->justReturn( [ 19 ] );
		$this->assertSame( '', Render::authorList( 11, 3 ), 'Fewer than two: nothing.' );

		Functions\when( 'get_posts' )->justReturn( [ 19, 20, 17 ] );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => 19 === (int) $id && 'author' === $key ? 'Wire Service' : '' );
		preg_match_all( '/story-(\d+)\//', Render::authorList( 11, 3 ), $m );
		$this->assertSame( [ '20', '17' ], $m[1], 'Their latest, skipping wire copy they posted under another byline.' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_posts' )->justReturn( [ 19, 20 ] );
		$this->assertNotSame( '', Render::authorList( 11, 3 ) );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => 'author' === $key ? 'Guest Writer' : '' );
		$this->assertSame( '', Render::authorList( 11, 3 ), 'A guest byline\'s WordPress author isn\'t the writer.' );
	}

	private function reading(): Reading {
		$options = new Options();
		$reports = new Reports( $options );
		return new Reading( $options, $reports, new Explorer( $options, $reports ) ); // reading_enabled is off here: never asks Google.
	}

	public function testTheJsonIsCacheableForAMinuteAndRefreshesBehindWhenLate(): void {
		$endpoint = new NowEndpoint( new Options(), new Trending( new Options() ), $this->reading() );
		$response = $endpoint->handle( new WP_REST_Request() );
		$this->assertSame( 'public, max-age=60', $response->get_headers()['Cache-Control'] );
		$this->assertSame( '60', $response->get_headers()['X-Accel-Expires'] );
		$data = $response->data;
		$this->assertEqualsWithDelta( time(), $data['now'], 2, 'The server\'s clock, so pages judge ages without trusting the visitor\'s.' );
		$this->assertSame( [ 11, 12, 13 ], $data['trending'] );
		$this->assertSame( [ 11, 12, 13, 14, 15, 16, 17 ], array_column( $data['items'], 'id' ) );
		$this->assertSame( 'Story 11 ’s headline', $data['items'][0]['title'] );
		$this->assertSame( 'https://example.test/img/511-thumbnail.jpg', $data['items'][0]['thumb']['src'] );
		$this->assertArrayNotHasKey( 'views', $data['items'][0], 'No counts unless they are shown.' );
		$this->assertArrayNotHasKey( 'shutdown', $this->actions, 'Fresh: no refresh.' );

		$this->stored[ Trending::OPTION ]['at'] = time() - NowEndpoint::LATE - 1;
		Trending::forget();
		$endpoint->handle( new WP_REST_Request() );
		$this->assertCount( 1, $this->actions['shutdown'] ?? [], 'The cron is late: refreshed after the response.' );
	}

	/** @param array<int,string> $titles */
	private function results( array $titles ): array {
		return array_map( fn( $id ) => $this->posts[ $id ] = new WP_Post( [ 'ID' => $id, 'post_title' => $titles[ $id ], 'post_status' => 'publish' ] ), array_keys( $titles ) );
	}

	private function search( array $vars = [], bool $main = true ): WP_Query {
		$query         = new WP_Query( $vars + [ 's' => 'border', 'search_terms' => [ 'border' ], 'paged' => 0 ] );
		$query->search = true;
		$query->main   = $main;
		$GLOBALS['wp_the_query'] = $main ? $query : new WP_Query( [ 's' => 'border' ] );
		return $query;
	}

	public function testSearchMovesTrendingMatchesUpInsidePageOne(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		$posts = $this->results(
			[
				20 => 'Governors meet on border costs',
				12 => 'Border town sheriff testifies',
				19 => 'Wall section completed',
				11 => 'Senate border deal collapses',
				13 => 'Disorder in the court', // Trending, but "order" isn't the word "border".
			]
		);
		$ids = static fn( $list ) => array_map( static fn( $p ) => $p instanceof WP_Post ? $p->ID : $p, $list );
		$this->assertSame( [ 11, 12, 20, 19, 13 ], $ids( SearchBoost::apply( $posts, $this->search() ) ), 'Trending matches first, most viewed first; the rest keep their order.' );

		$this->assertSame( [ 20, 12, 19, 11, 13 ], $ids( SearchBoost::apply( $posts, $this->search( [ 'paged' => 2 ] ) ) ), 'Page 2 is untouched.' );
		$this->assertSame( [ 20, 12, 19, 11, 13 ], $ids( SearchBoost::apply( $posts, $this->search( [ 'orderby' => 'title' ] ) ) ), 'An order the visitor asked for stands.' );
		$this->assertSame( [ 11, 12, 20, 19, 13 ], $ids( SearchBoost::apply( $posts, $this->search( [], false ) ) ), 'A fallback query for the same words is ordered the same way.' );
		$other = $this->search( [], false );
		$GLOBALS['wp_the_query'] = new WP_Query( [ 's' => 'wall' ] );
		$this->assertSame( [ 20, 12, 19, 11, 13 ], $ids( SearchBoost::apply( $posts, $other ) ), 'Another search on the page is left alone.' );
		$this->assertSame( [ 11, 12, 20, 19, 13 ], $ids( SearchBoost::apply( [ 20, 12, 19, 11, 13 ], $this->search() ) ), 'Works on bare IDs too.' );
		$this->assertSame( [ 11, 20, 12, 19, 13 ], $ids( SearchBoost::apply( $posts, $this->search( [ 'search_terms' => [ 'border', 'deal', '-sheriff' ] ] ) ) ), 'Every word must match; an excluded word is ignored.' );

		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/search_boost_max' === $hook ? 1 : $value );
		$this->assertSame( [ 11, 20, 12, 19, 13 ], $ids( SearchBoost::apply( $posts, $this->search() ) ), 'At most the filtered number move.' );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/search_boost' === $hook ? false : $value );
		$this->assertSame( [ 20, 12, 19, 11, 13 ], $ids( SearchBoost::apply( $posts, $this->search() ) ) );
	}

	public function testTheTitleGuardMatchesWordStartsAcrossTypography(): void {
		$this->assertTrue( SearchBoost::titleMatches( 'Trump’s border plan', [ "trump's", 'border' ] ) );
		$this->assertTrue( SearchBoost::titleMatches( 'Borderline call', [ 'border' ] ), 'A word that starts with the term.' );
		$this->assertFalse( SearchBoost::titleMatches( 'Disorder', [ 'order' ] ), 'Not the middle of a word.' );
		$this->assertFalse( SearchBoost::titleMatches( 'Border', [ 'border', 'wall' ] ) );
	}

	public function testOnlyPagesReadersSeeNoteTheirBoxesAndAtMostSixteenAreKept(): void {
		$this->keepList( 86400, 0, [ 19 => 159300, 20 => 120200 ] );
		Functions\when( 'is_preview' )->justReturn( true );
		Render::box( [ 'window' => '24h', 'published' => '0' ] );
		$this->assertArrayNotHasKey( Trending::SOURCES_OPTION, $this->stored, 'A draft being previewed (a contributor\'s, say) notes nothing.' );
		Render::reset();
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object' )->justReturn( new WP_Post( [ 'ID' => 3, 'post_status' => 'private' ] ) );
		Render::box( [ 'window' => '24h', 'published' => '0' ] );
		$this->assertArrayNotHasKey( Trending::SOURCES_OPTION, $this->stored, 'Nor a private post.' );
		Render::reset();
		Functions\when( 'get_queried_object' )->justReturn( new WP_Post( [ 'ID' => 3, 'post_status' => 'publish' ] ) );
		Render::box( [ 'window' => '24h', 'published' => '0' ] );
		$this->assertSame( [ '24h.0' ], array_keys( $this->stored[ Trending::SOURCES_OPTION ] ), 'A published post: noted. No view counts shown, so none noted.' );
		$this->assertFalse( Trending::countsShown() );
		Render::reset();
		Render::box( [ 'views' => 'after' ] );
		$this->assertTrue( Trending::countsShown(), 'A box showing counts (the trending list\'s too) lets /now send them.' );
		$this->assertFalse( Trending::sourceInUse( 'trending.0' ), 'The trending list is always served: not a source.' );

		$now  = time();
		$seen = [];
		foreach ( Trending::WINDOWS as $i => $window ) {
			foreach ( [ 1, 2 ] as $days ) {
				$seen[ $window . '.' . $days ] = $now - 1000 * ( 2 * $i + $days ); // 20 sources, the first newest.
			}
		}
		$this->stored[ Trending::SOURCES_OPTION ] = $seen + [ 'counts' => $now ];
		Trending::noteSource( '30d.9', $now );
		$kept = $this->stored[ Trending::SOURCES_OPTION ];
		$this->assertCount( Trending::MAX_SOURCES + 1, $kept, 'Sixteen sources (and the counts note).' );
		$this->assertArrayHasKey( '30d.9', $kept, 'The one just shown…' );
		$this->assertArrayHasKey( '1h.1', $kept, '…and the most recently shown others.' );
		$this->assertArrayNotHasKey( '30d.2', $kept, 'The longest unseen go.' );
		$this->assertArrayHasKey( 'counts', $kept );
	}

	public function testTheJsonDoesntWaitForAListAnotherRequestIsBuilding(): void {
		$this->stored[ CounterStore::DB_VERSION_OPTION ] = CounterStore::DB_VERSION;
		$this->stored[ Trending::SOURCES_OPTION ]        = [ '7d.0' => time() ];
		$key                                             = 'precision_analytics_list_' . md5( 7 * 86400 . '|0|' . wp_json_encode( ( new Trending( new Options() ) )->settings() ) );
		$this->transients[ $key . '_lock' ]              = 1; // Being built for the first time, elsewhere.
		$request = new WP_REST_Request();
		$request->set_param( 'w', '7d.0' );
		$start = microtime( true );
		$data  = ( new NowEndpoint( new Options(), new Trending( new Options() ), $this->reading() ) )->handle( $request )->data;
		$this->assertSame( [], ( (array) $data['lists'] )['7d.0'], 'Not there yet: the boxes keep what they show.' );
		$this->assertLessThan( 1.0, microtime( true ) - $start, 'Answered at once (a page would wait a moment for it).' );
	}

	public function testThePlainLayoutIsTheTopStoryAsOneLineWithATrackedLink(): void {
		$this->keepList( 7 * 86400, 7, [ 19 => 5000, 20 => 4000 ] );
		$html = Render::box( [ 'window' => '7d', 'published' => '7', 'layout' => 'plain', 'count' => '5', 'images' => 'yes', 'numbers' => 'yes', 'views' => 'before', 'size' => 'large', 'color' => 'link', 'utm_source' => 'website_link_trending' ] );
		$this->assertSame(
			'<strong class="pa-trending-plain" data-pa-box data-pa-layout="plain" data-pa-count="1" data-pa-current="0" data-pa-src="7d.7" data-pa-utm="website_link_trending">'
			. 'Trending: <span data-pa-list><a class="mostpopular-19" href="https://example.test/story-19/?utm_source=website_link_trending1"><span class="mostpopular-title">Story 19 ’s headline</span></a></span>'
			. '<template data-pa-tpl><a class="mostpopular-0" href="' . esc_url( '#' ) . '"><span class="mostpopular-title"></span></a></template></strong>',
			$html,
			'"Trending:" and the top story only — no images, numbers, counts or box styles — its link tagged with its position.'
		);
		Render::reset();
		$this->assertStringContainsString( '<strong class="pa-trending-plain" data-pa-box data-pa-layout="plain" data-pa-count="1" data-pa-current="19" data-pa-src="7d.7">Hot: <span data-pa-list><a class="mostpopular-20" href="https://example.test/story-20/">', Render::box( [ 'window' => '7d', 'published' => '7', 'layout' => 'plain', 'title' => 'Hot:', 'current' => 19 ] ), 'Its own heading; on the top story\'s page, the next one; no tracking unless asked.' );
		Render::reset();
		$this->assertStringContainsString( '<strong class="pa-trending-plain" data-pa-box data-pa-layout="plain" data-pa-count="1" data-pa-current="0" data-pa-src="7d.7"><span data-pa-list>', Render::box( [ 'window' => '7d', 'published' => '7', 'layout' => 'plain', 'title' => '' ] ), 'No heading.' );

		Render::reset();
		$list = Render::box( [ 'window' => '7d', 'published' => '7', 'count' => '2', 'utm_source' => 'side"bar<x>' ] );
		$this->assertStringContainsString( 'data-pa-utm="sidebarx"', $list, 'Any layout can tag its links; only letters, numbers, _ . and -.' );
		$this->assertStringContainsString( 'href="https://example.test/story-20/?utm_source=sidebarx2"', $list, 'The second story: position 2.' );
		$this->assertSame( 'https://example.test/?p=5&utm_source=x1', Render::tracked( 'https://example.test/?p=5', 'x', 1 ), 'A link that has a query already.' );
	}

	public function testABoxRenderedForAnExcerptOrTheHeadPrintsNothingAndTakesNoStories(): void {
		// An ad plugin puts the shortcode in the_content, and an SEO plugin's description, its
		// social tags and its schema each run the_content again through get_the_excerpt().
		$this->keepList( 12 * 3600, 1, [ 19 => 5000, 20 => 4000, 17 => 3000, 16 => 2000 ] );
		$doing = '';
		Functions\when( 'doing_filter' )->alias(
			static function ( $hook = null ) use ( &$doing ) {
				return null === $hook ? '' !== $doing : $hook === $doing;
			}
		);
		$args = [ 'window' => '12h', 'published' => '1', 'layout' => 'plain', 'utm_source' => 'website_link_trending' ];
		foreach ( [ 'get_the_excerpt', 'get_the_excerpt', 'the_excerpt', 'wp_head' ] as $hook ) {
			$doing = $hook;
			$this->assertSame( '', Render::box( $args ), "Nothing while {$hook} runs." );
		}
		$this->assertFalse( Render::isDynamic(), 'Nothing for the page script to refresh yet.' );

		$doing = '';
		$this->assertStringContainsString( '<a class="mostpopular-19" href="https://example.test/story-19/?utm_source=website_link_trending1">', Render::box( $args ), 'The line readers see shows the top story, not the fifth.' );
		$this->assertTrue( Render::isDynamic() );
		$this->assertStringContainsString( '<a class="mostpopular-20" href="https://example.test/story-20/?utm_source=website_link_trending2">', Render::box( $args ), 'A second box on the page still goes on to the next story.' );
	}

	public function testAnOffsetStartsFurtherDownAndAuthorsShowUnderTheHeadlines(): void {
		$this->assertSame( [ 2 => 13, 3 => 14 ], Render::pick( [ 11, 12, 13, 14, 15 ], 12, [], 2, 1 ), 'From the second place: the story on screen takes none, so 13 is second.' );
		$this->assertSame( [ 2 => 12, 4 => 14, 5 => 15 ], Render::pick( [ 11, 12, 13, 14, 15 ], 0, [ 13 ], 3, 1 ), 'Past the offset, an earlier box\'s stories are still skipped.' );
		$this->assertSame( [], Render::pick( [ 11, 12 ], 0, [], 3, 2 ), 'Nothing past the offset: nothing.' );

		$this->keepList( 7 * 86400, 7, [ 19 => 5000, 20 => 4000, 17 => 3000, 16 => 2000 ] );
		$html = Render::box( [ 'window' => '7d', 'published' => '7', 'count' => '2', 'offset' => '1', 'author' => 'yes', 'images' => 'no', 'utm_source' => 'x' ] );
		preg_match_all( '/data-pa-id="(\d+)"/', $html, $ids );
		preg_match_all( '/data-pa-f="rank" aria-hidden="true">(\d+)</', $html, $ranks );
		$this->assertSame( [ '20', '17', '0' ], $ids[1], 'The second and third stories (and the template).' );
		$this->assertSame( [ '2', '3', '1' ], $ranks[1], 'Numbered by their places.' );
		$this->assertStringContainsString( 'href="https://example.test/story-20/?utm_source=x2"', $html, 'Tracked by their places too.' );
		$this->assertStringContainsString( ' data-pa-offset="1" data-pa-author ', $html, 'The page script refills it the same way.' );
		$this->assertStringContainsString( '<span data-pa-f="title">Story 20 ’s headline</span></span><span class="pa-trending__author" data-pa-f="author">by Alex Morgan</span>', $html, 'The byline readers see, under the headline.' );
		$this->assertStringContainsString( '<span class="pa-trending__author" data-pa-f="author"></span></span></a></li></template>', $html, 'The template keeps a place for it.' );

		Render::reset();
		$plain = Render::box( [ 'window' => '7d', 'published' => '7', 'layout' => 'plain', 'offset' => '1', 'author' => 'yes' ] );
		$this->assertStringContainsString( 'class="mostpopular-20"', $plain, 'A plain line can start at the second story…' );
		$this->assertStringNotContainsString( 'pa-trending__author', $plain, '…but has no byline.' );
		Render::reset();
		$this->assertStringNotContainsString( 'pa-trending__author', Render::box( [ 'window' => '7d', 'published' => '7' ] ), 'No authors unless asked.' );
		$this->assertStringNotContainsString( 'data-pa-offset', Render::box( [ 'window' => '7d', 'published' => '7' ] ) );
	}

	public function testDatesShowUnderTheHeadlinesAfterTheAuthorAndInTheJsonWhenAsked(): void {
		$day = static fn( int $id ): int => 1795000000 + $id * 86400; // 2026-11-18 11:06 UTC for story 0, a day later each.
		Functions\when( 'get_post_timestamp' )->alias( static fn( $p ) => 16 === ( is_object( $p ) ? $p->ID : (int) $p ) ? false : $day( is_object( $p ) ? $p->ID : (int) $p ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts ) => gmdate( (string) $format, (int) $ts ) );
		$this->stored['date_format'] = 'F j, Y';
		$this->keepList( 7 * 86400, 7, [ 19 => 5000, 20 => 4000, 16 => 3000 ] );

		$html = Render::box( [ 'window' => '7d', 'published' => '7', 'count' => '3', 'author' => 'yes', 'date' => 'yes', 'images' => 'no' ] );
		$this->assertStringContainsString( ' data-pa-author data-pa-date', $html, 'The page script asks the JSON for them.' );
		$this->assertStringContainsString( '<span class="pa-trending__author" data-pa-f="author">by Alex Morgan</span><time class="pa-trending__date" data-pa-f="date" datetime="' . gmdate( 'c', $day( 19 ) ) . '">' . gmdate( 'F j, Y', $day( 19 ) ) . '</time></span></a></li>', $html, 'On its own line, after the byline.' );
		$this->assertStringContainsString( '<time class="pa-trending__date" data-pa-f="date"></time>', $html, 'A story without a date: an empty place, hidden by the stylesheet.' );
		$this->assertStringContainsString( '<span class="pa-trending__author" data-pa-f="author"></span><time class="pa-trending__date" data-pa-f="date"></time></span></a></li></template>', $html, 'The template keeps a place for both.' );

		Render::reset();
		$html = Render::box( [ 'window' => '7d', 'published' => '7', 'date' => 'yes' ] );
		$this->assertStringContainsString( '</span></span><time class="pa-trending__date" data-pa-f="date" datetime="' . gmdate( 'c', $day( 20 ) ) . '">', $html, 'Without authors: straight after the headline.' );
		$this->assertStringNotContainsString( 'pa-trending__author', $html );

		Render::reset();
		$this->assertStringNotContainsString( 'pa-trending__date', Render::box( [ 'window' => '7d', 'published' => '7', 'layout' => 'plain', 'date' => 'yes' ] ), 'A plain line has no date.' );
		Render::reset();
		$none = Render::box( [ 'window' => '7d', 'published' => '7', 'author' => 'yes' ] );
		$this->assertStringNotContainsString( 'pa-trending__date', $none, 'No dates unless asked…' );
		$this->assertStringNotContainsString( 'data-pa-date', $none );
		$this->assertSame( [ false, true, false ], [ Render::boxArgs( [] )['date'], Render::boxArgs( [ 'date' => 'yes' ] )['date'], Render::boxArgs( [ 'date' => 'yes', 'layout' => 'plain' ] )['date'] ] );

		$endpoint = new NowEndpoint( new Options(), new Trending( new Options() ), $this->reading() );
		$request  = new WP_REST_Request();
		$request->set_param( 'w', '7d.7' );
		Trending::noteSource( '7d.7', null, false, 5 );
		$list = ( (array) $endpoint->handle( $request )->data['lists'] )['7d.7'] ?? [];
		$this->assertNotEmpty( $list );
		$this->assertArrayNotHasKey( 'date', $list[0], 'No dates unless asked.' );
		$request->set_param( 'd', '1' );
		$data = $endpoint->handle( $request )->data;
		$this->assertSame( [ gmdate( 'F j, Y', $day( 19 ) ), gmdate( 'c', $day( 19 ) ) ], [ ( (array) $data['lists'] )['7d.7'][0]['date'], ( (array) $data['lists'] )['7d.7'][0]['date_iso'] ] );
		$this->assertSame( '', ( (array) $data['lists'] )['7d.7'][2]['date'], 'No date: an empty one, so the page script empties the place.' );
		$this->assertArrayHasKey( 'date', $data['items'][0], 'The trending list\'s too.' );

		Render::reset();
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'precision_analytics/trending_date_format' === $hook ? 'Y-m-d' : $value );
		$this->assertStringContainsString( '>' . gmdate( 'Y-m-d', $day( 19 ) ) . '</time>', Render::box( [ 'window' => '7d', 'published' => '7', 'date' => 'yes' ] ), 'The format is filterable.' );
	}

	public function testABoxReachingDeepIntoItsListHasTheJsonSendThatFar(): void {
		$views = [];
		foreach ( range( 100, 139 ) as $i => $id ) {
			$this->posts[ $id ] = new WP_Post( [ 'ID' => $id, 'post_author' => 3, 'post_title' => "Story {$id}", 'post_status' => 'publish' ] );
			$views[ $id ]       = 9000 - $i;
		}
		$this->keepList( 7 * 86400, 0, $views );
		$writes = 0;
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( &$writes ) {
				++$writes;
				$this->stored[ $name ] = $value;
				return true;
			}
		);
		$html = Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '25', 'offset' => '10', 'images' => 'no' ] );
		preg_match_all( '/data-pa-id="(\d+)"/', $html, $ids );
		$this->assertCount( 26, $ids[1], 'Twenty-five stories (and the template)…' );
		$this->assertSame( '110', $ids[1][0], '…from the eleventh.' );
		$this->assertSame( 35, Trending::sourceDepth( '7d.0' ), 'Noted: pages need 35 of this list.' );
		$this->assertSame( 1, $writes );
		Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '3' ] );
		$this->assertSame( 35, Trending::sourceDepth( '7d.0' ), 'A shorter box doesn\'t shorten it…' );
		$this->assertSame( 1, $writes, '…or write.' );
		Render::reset();
		Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '5' ] );
		$this->assertSame( 1, $writes, 'An ordinary box needs no more than /now always sends: nothing noted.' );

		$endpoint = new NowEndpoint( new Options(), new Trending( new Options() ), $this->reading() );
		$request  = new WP_REST_Request();
		$request->set_param( 'w', '7d.0' );
		$list = ( (array) $endpoint->handle( $request )->data['lists'] )['7d.0'];
		$this->assertCount( 35, $list, 'The JSON sends as far as pages need.' );
		$this->assertArrayNotHasKey( 'author', $list[0], 'No authors unless asked.' );
		$request->set_param( 'a', '1' );
		$data = $endpoint->handle( $request )->data;
		$this->assertSame( 'by Alex Morgan', ( (array) $data['lists'] )['7d.0'][0]['author'] );
		$this->assertSame( 'by Alex Morgan', $data['items'][0]['author'], 'The trending list\'s too.' );
		$this->keepList( 86400, 0, $views );
		$this->assertCount( Trending::RANKED, ( (array) $endpoint->payload( [ '24h.0' ] )['lists'] )['24h.0'], 'A list no page needs more of: as many as before.' );
	}

	public function testAStoryThatCantBeShownTakesNoPlaceOnTheServerOrInTheJson(): void {
		$this->posts[17] = new WP_Post( [ 'ID' => 17, 'post_author' => 3, 'post_title' => '', 'post_status' => 'publish' ] );
		$this->keepList( 7 * 86400, 0, [ 19 => 5000, 18 => 4500, 17 => 4200, 20 => 4000, 16 => 3000 ] ); // 18 is a draft now; 17 has no headline.
		$this->assertSame( [ 19, 20, 16 ], array_keys( Render::views( '7d.0' ) ), 'Left out of the list itself…' );
		$html = Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '2', 'offset' => '1', 'utm_source' => 'x', 'images' => 'no' ] );
		preg_match_all( '/data-pa-id="(\d+)"/', $html, $ids );
		$this->assertSame( [ '20', '16', '0' ], $ids[1], '…so they take no place: the second and third showable stories.' );
		$this->assertStringContainsString( 'story-20/?utm_source=x2"', $html );
		$endpoint = new NowEndpoint( new Options(), new Trending( new Options() ), $this->reading() );
		$this->assertSame( [ 19, 20, 16 ], array_column( ( (array) $endpoint->payload( [ '7d.0' ] )['lists'] )['7d.0'], 'id' ), 'The JSON has the same list, so the page script picks the same places.' );
	}

	public function testALaterBoxOfAListSaysSoThePageScriptRefillsItInTheServersOrder(): void {
		$this->keepList( 7 * 86400, 0, [ 19 => 5000, 20 => 4000, 17 => 3000, 16 => 2000 ] );
		$this->keepList( 86400, 0, [ 16 => 200, 15 => 100 ] );
		$first  = Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '2' ] );
		$other  = Render::box( [ 'window' => '24h', 'published' => '0', 'count' => '2' ] );
		$second = Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '2' ] );
		$this->assertStringNotContainsString( 'data-pa-seq', $first, 'A list\'s first box: as before.' );
		$this->assertStringNotContainsString( 'data-pa-seq', $other, 'Another list\'s first box between them: its own first.' );
		$this->assertStringContainsString( ' data-pa-seq="1"', $second, 'The first list\'s second box, wherever it ends up on the page.' );
	}

	public function testBylinesAreTheNamesReadersSeePlainTextAndGuestsOwn(): void {
		Functions\when( 'get_the_author_meta' )->justReturn( 'Tom &amp; Jerry' ); // WordPress keeps display names entity-encoded.
		$this->assertSame( 'by Tom & Jerry', Render::item( 19, null, true )['author'], 'Plain text, for the page script\'s textContent too.' );
		$this->keepList( 7 * 86400, 0, [ 19 => 5000 ] );
		$this->assertStringContainsString( '<span class="pa-trending__author" data-pa-f="author">by Tom &amp; Jerry</span>', Render::box( [ 'window' => '7d', 'published' => '0', 'author' => 'yes' ] ), 'Escaped once where printed.' );

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '', $single = false ) => 19 === (int) $id && 'author' === $key ? 'Wire Service' : '' );
		$this->assertSame( 'by Wire Service', Render::item( 19, null, true )['author'], 'Wire or guest copy posted from a staff account: the guest byline, not the account.' );
		$this->assertSame( 'by Tom & Jerry', Render::item( 20, null, true )['author'] );
	}

	public function testABlockEditorDraftRenderNotesNothing(): void {
		$views = [];
		foreach ( range( 100, 139 ) as $i => $id ) {
			$this->posts[ $id ] = new WP_Post( [ 'ID' => $id, 'post_author' => 3, 'post_title' => "Story {$id}", 'post_status' => 'publish' ] );
			$views[ $id ]       = 9000 - $i;
		}
		$this->keepList( 7 * 86400, 0, $views );
		$draft = new WP_Post( [ 'ID' => 3, 'post_status' => 'draft' ] );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true ); // GET /wp/v2/posts/3?context=edit renders the content.
		Functions\when( 'get_post' )->alias( fn( $id = null ) => null === $id ? $draft : ( $this->posts[ is_object( $id ) ? $id->ID : (int) $id ] ?? null ) );
		$this->assertNotSame( '', Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '25', 'offset' => '25' ] ), 'The editor still shows the box…' );
		$this->assertArrayNotHasKey( Trending::SOURCES_OPTION, $this->stored, '…but a draft no reader sees notes no source and no depth.' );
		Render::reset();
		$draft->post_status = 'publish';
		Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '25', 'offset' => '25' ] );
		$this->assertSame( 50, Trending::sourceDepth( '7d.0' ), 'A published post\'s REST render counts as before.' );
	}

	public function testAListsPostsImagesAndAuthorsLoadInAFewQueries(): void {
		$primed = [];
		Functions\when( '_prime_post_caches' )->alias(
			function ( $ids, $terms = true, $meta = true ) use ( &$primed ) {
				$primed[] = [ $ids, $terms, $meta ];
			}
		);
		$users = [];
		Functions\when( 'cache_users' )->alias(
			function ( $ids ) use ( &$users ) {
				$users[] = $ids;
			}
		);
		$this->keepList( 7 * 86400, 0, [ 19 => 5000, 20 => 4000, 17 => 3000 ] );
		Render::box( [ 'window' => '7d', 'published' => '0', 'count' => '2', 'author' => 'yes' ] );
		$this->assertSame( [ [ [ 19, 20, 17 ], true, true ], [ [ 519, 520 ], false, true ] ], $primed, 'The list\'s posts with their terms and meta, then the shown stories\' images.' );
		$this->assertSame( [ [ 3 ] ], $users, 'Their authors, once.' );
	}
}
