<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\Store;
use OrchardGrove\PrecisionAnalytics\Counter\ViewCount;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;
use WP_REST_Request;

/**
 * [pa_views] / pa_views(): a post's all-time count (WP Popular Posts' when
 * imported, plus the counter's since), as "624 views" or an eye and
 * "2.5k"; the /views endpoint the page refreshes them from (only posts
 * anyone may see); and the totals the counter keeps.
 */
final class ViewCountTest extends TestCase {

	/** @var array<string,mixed> */
	private array $stored = [];

	/** @var array<int,WP_Post> */
	private array $posts = [];

	/** @var array<int,int> post ID => all-time views in the fake totals table. */
	private array $totals = [];

	private object $db;

	protected function setUp(): void {
		parent::setUp();
		ViewCount::reset();
		$this->stored = [ Options::OPTION => [ 'counter' => [ 'enabled' => true, 'rate' => 1 ] ], Store::DB_VERSION_OPTION => '3' ];
		$this->posts  = [
			5 => new WP_Post( [ 'ID' => 5, 'post_status' => 'publish' ] ),
			6 => new WP_Post( [ 'ID' => 6, 'post_status' => 'draft' ] ),
			7 => new WP_Post( [ 'ID' => 7, 'post_status' => 'publish', 'post_password' => 'x' ] ),
			8 => new WP_Post( [ 'ID' => 8, 'post_status' => 'publish', 'post_type' => 'page' ] ),
			9 => new WP_Post( [ 'ID' => 9, 'post_status' => 'publish' ] ),
		];
		$this->totals = [ 5 => 2480, 6 => 50, 7 => 70, 9 => 1 ];
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->stored[ $name ] ?? $default );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ (int) $id ] ?? null );
		Functions\when( 'get_the_ID' )->justReturn( 9 );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $decimals = 0 ) => number_format( (float) $n, (int) $decimals ) );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
		Functions\stubEscapeFunctions();
		Functions\when( 'shortcode_atts' )->alias( static fn( $pairs, $atts ) => array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) ) );
		$test     = $this;
		$this->db = new class( $test ) {
			public string $prefix = 'wp_';
			public string $posts  = 'wp_posts';
			/** @var array<int,array{0:string,1:array<int,mixed>}> */
			public array $calls = [];
			public function __construct( private object $test ) {}
			public function prepare( string $sql, ...$args ): string {
				$this->calls[] = [ $sql, is_array( $args[0] ?? null ) ? $args[0] : $args ];
				return $sql;
			}
			/** @return array<int,array<string,mixed>> */
			public function get_results( string $sql ): array {
				return $this->test->answer( $sql, end( $this->calls )[1] );
			}
			public function query( string $sql ): int {
				$this->calls[] = [ $sql, [] ];
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * The totals table, as Store::allTime() asks it (the public form joins posts and keeps published ones without a password).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function answer( string $sql, array $ids ): array {
		$public = str_contains( $sql, "p.post_status = 'publish' AND p.post_password = ''" );
		$out    = [];
		foreach ( $ids as $id ) {
			$post = $this->posts[ (int) $id ] ?? null;
			if ( isset( $this->totals[ (int) $id ] ) && ( ! $public || ( $post && 'publish' === $post->post_status && '' === $post->post_password ) ) ) {
				$out[] = [ 'post_id' => (string) $id, 'views' => (string) $this->totals[ (int) $id ] ];
			}
		}
		return $out;
	}

	private function totalsQueries(): int {
		return count( array_filter( $this->db->calls, static fn( $c ) => str_contains( $c[0], 'FROM wp_pa_view_totals' ) ) );
	}

	public function testABylineAndACardShowTheAllTimeCount(): void {
		$options = new Options();
		$this->assertSame(
			'<span class="pa-views-count" data-pa-views-id="5"><svg class="pa-views-count__icon" width="1.1em" height="1.1em" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false" style="vertical-align:-0.15em"><path d="M12 5C6.5 5 2.2 8.6 1 12c1.2 3.4 5.5 7 11 7s9.8-3.6 11-7c-1.2-3.4-5.5-7-11-7Zm0 11.5a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9Zm0-7a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5Z"/></svg> <span class="pa-views-count__n">2,480</span> <span class="pa-views-count__label">views</span></span>',
			ViewCount::html( 5, [], $options ),
			'A byline: the eye, "2,480 views".'
		);
		$card = ViewCount::html( 5, [ 'short' => 'yes', 'label' => 'no' ], $options );
		$this->assertStringContainsString( 'data-pa-views-id="5" data-pa-views-short><svg', $card );
		$this->assertStringContainsString( '<span class="pa-views-count__n">2.5k</span> <span class="pa-views-count__label" style="position:absolute;width:1px;height:1px;', $card, 'A card: "2.5k", the word kept for screen readers only.' );
		$this->assertStringNotContainsString( '<svg', ViewCount::html( 5, [ 'icon' => 'no' ], $options ) );
		$this->assertStringContainsString( '<span class="pa-views-count__n">1</span> <span class="pa-views-count__label">view</span>', ViewCount::html( 0, [], $options ), 'The current post (9) by default; "1 view".' );

		foreach ( [ 6 => 'a draft', 7 => 'a password-protected post', 8 => 'a page (not a counted type)', 404 => 'no post' ] as $id => $what ) {
			$this->assertSame( '', ViewCount::html( $id, [], $options ), $what );
		}
		$this->stored[ Options::OPTION ]['counter']['enabled'] = false;
		$this->assertSame( '', ViewCount::html( 5, [], new Options() ), 'The counter off: nothing (the shortcode never prints as text).' );
		$this->assertSame( '', ( new ViewCount( new Options() ) )->shortcode( [ 'id' => '5' ] ) );
	}

	public function testTheShortcodeTakesItsOptions(): void {
		$html = ( new ViewCount( new Options() ) )->shortcode( [ 'id' => '5', 'short' => 'yes', 'icon' => 'no', 'label' => 'no' ] );
		$this->assertStringStartsWith( '<span class="pa-views-count" data-pa-views-id="5" data-pa-views-short><span class="pa-views-count__n">2.5k</span>', $html );
		$this->assertStringContainsString( 'data-pa-views-id="9"', ( new ViewCount( new Options() ) )->shortcode( '' ), 'No attributes: the current post.' );
	}

	public function testNumbersAreShortenedAsCardsShowThem(): void {
		$this->assertSame( [ '980', '1k', '2.5k', '12k', '999.9k', '1m', '1.3m' ], array_map( [ ViewCount::class, 'short' ], [ 980, 1000, 2480, 12010, 999949, 999950, 1250000 ] ) );
		$this->assertSame( [ 'views', 'view', 'views' ], array_map( [ ViewCount::class, 'word' ], [ 0, 1, 2 ] ) );
	}

	public function testAPageOfCardsLooksUpItsCountsTogether(): void {
		ViewCount::collect( [ $this->posts[5], $this->posts[9], new \stdClass() ] );
		$this->assertSame( 2480, ViewCount::count( 5 ) );
		$this->assertSame( 1, ViewCount::count( 9 ) );
		$this->assertSame( 0, ViewCount::count( 8 ), 'None counted: 0.' );
		$this->assertSame( 2, $this->totalsQueries(), 'One query for the posts the page\'s query returned, one for the page asked about later.' );
		$this->assertSame( [ 5, 9 ], array_values( $this->db->calls[0][1] ) );
	}

	public function testTheEndpointAnswersOnlyForPostsAnyoneMaySee(): void {
		$request = new WP_REST_Request();
		$request->set_param( 'ids', '5,6,7,8,9,10,abc,5' );
		$response = ( new ViewCount( new Options() ) )->handle( $request );
		$this->assertSame(
			[
				5 => [ 'full' => '2,480', 'short' => '2.5k', 'label' => 'views' ],
				9 => [ 'full' => '1', 'short' => '1', 'label' => 'view' ],
			],
			(array) $response->data['views'],
			'Published posts only: not the draft, the password-protected post, a page or a post that isn\'t there.'
		);
		$this->assertSame( 'public, max-age=60', $response->get_headers()['Cache-Control'] ?? '', 'Kept a minute by the page cache.' );

		$request->set_param( 'ids', implode( ',', range( 1, 150 ) ) );
		( new ViewCount( new Options() ) )->handle( $request );
		$this->assertCount( ViewCount::MAX_IDS, end( $this->db->calls )[1], 'At most 100 posts a request.' );

		$this->totals[9] = 0;
		unset( $this->totals[9] );
		$request->set_param( 'ids', '9' );
		$this->assertSame( [ 9 => [ 'full' => '0', 'short' => '0', 'label' => 'views' ] ], (array) ( new ViewCount( new Options() ) )->handle( $request )->data['views'], 'A published post with nothing counted yet: 0.' );

		$this->stored[ Options::OPTION ]['counter']['enabled'] = false;
		$this->assertSame( [], (array) ( new ViewCount( new Options() ) )->handle( $request )->data['views'], 'The counter off: nothing.' );
	}

	public function testTheCounterAddsEachViewToTheAllTimeTotal(): void {
		$totals = fn() => array_values( array_filter( $this->db->calls, static fn( $c ) => str_contains( $c[0], 'wp_pa_view_totals' ) && [] !== $c[1] ) );
		Store::add( 1_760_000_000, 5, 77, true );
		$this->assertSame( 'INSERT INTO wp_pa_view_totals (post_id, views) VALUES (%d, %d) ON DUPLICATE KEY UPDATE views = views + %d', $totals()[0][0] ?? '' );
		$this->assertSame( [ 5, 77, 77 ], $totals()[0][1], 'Worth the sampling rate, like the hour.' );
		$this->db->calls                          = [];
		$this->stored[ Store::DB_VERSION_OPTION ] = '2';
		Store::add( 1_760_000_000, 5, 77, true );
		$this->assertSame( [], $totals(), 'Before the update has made the totals table: the hour only.' );
	}

	public function testThePageScriptPutsTheCurrentCountsInPlace(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$file = tempnam( sys_get_temp_dir(), 'pa-views-' );
		file_put_contents( $file, ViewCount::script( 'https://example.test/wp-json/precision-analytics/v1/views' ) );
		$run = static function ( string $mode ) use ( $node, $file ): array {
			$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/views-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . $mode . ' 2>&1' );
			return (array) json_decode( (string) $json, true );
		};
		$ok     = $run( 'ok' );
		$failed = $run( 'failed' );
		unlink( $file );
		$this->assertMatchesRegularExpression( '#/views\?ids=5,9&v=\d+$#', $ok['asked'], 'One request, each post once, in order (one address for the page cache), a new one each minute.' );
		$this->assertSame( [ '1 view', '2.5k views', '1 view' ], $ok['shown'], 'Each count as it was printed: in full, or short.' );
		$this->assertSame( [ '600 views', '2.4k views', '600 views' ], $failed['shown'], 'No answer: the printed counts stay.' );
	}

	public function testNewPostsShownCountsCanStartFromAFixedExtraInARange(): void {
		$since                                = 1_760_000_000;
		$this->posts[5]->post_date_gmt        = gmdate( 'Y-m-d H:i:s', $since - 86400 ); // Published the day before it was turned on.
		$this->posts[9]->post_date_gmt        = gmdate( 'Y-m-d H:i:s', $since + 3600 );  // An hour after.
		$this->assertSame( 0, ViewCount::extra( $this->posts[9] ), 'Off by default.' );

		$this->stored[ ViewCount::EXTRA_OPTION ] = [ 'min' => 63, 'max' => 99, 'since' => $since ];
		$extra                                   = ViewCount::extra( $this->posts[9] );
		$this->assertGreaterThanOrEqual( 63, $extra );
		$this->assertLessThanOrEqual( 99, $extra );
		$this->assertSame( $extra, ViewCount::extra( $this->posts[9] ), 'The same number every time: not drawn anew.' );
		$this->assertSame( 0, ViewCount::extra( $this->posts[5] ), 'Not for a post published before it was turned on (its WP Popular Posts count has the theme\'s already).' );
		$spread = [];
		foreach ( range( 100, 400 ) as $id ) {
			$spread[] = ViewCount::extra( new WP_Post( [ 'ID' => $id, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $since + 60 ) ] ) );
		}
		$this->assertSame( [ 63, 99 ], [ min( $spread ), max( $spread ) ], 'Spread across the whole range.' );

		$this->assertStringContainsString( '<span class="pa-views-count__n">' . ( 1 + $extra ) . '</span>', ViewCount::html( 9, [], new Options() ), 'Shown: its 1 view plus its extra.' );
		$request = new WP_REST_Request();
		$request->set_param( 'ids', '9' );
		$this->assertSame( (string) ( 1 + $extra ), ( (array) ( new ViewCount( new Options() ) )->handle( $request )->data['views'] )[9]['full'], 'The refresh agrees.' );
		$this->assertSame( [ 9 => 1 ], Store::allTime( [ 9 ] ), 'The counter\'s own total (what reports and trending use) is untouched.' );

		$this->stored[ ViewCount::EXTRA_OPTION ] = [ 'min' => 80, 'max' => 80, 'since' => $since ];
		$this->assertSame( 80, ViewCount::extra( $this->posts[9] ), 'A single number.' );
		$this->stored[ ViewCount::EXTRA_OPTION ] = [ 'min' => 0, 'max' => 0, 'since' => $since ];
		$this->assertSame( 0, ViewCount::extra( $this->posts[9] ), '0 and 0: off.' );
	}

	public function testSavingTheExtraStartsItFromNowAndKeepsThatDate(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://example.test/wp-admin/' . $p );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_safe_redirect' )->alias( static function ( $url ) {
			throw new RequestEnded( 'redirect', $url );
		} );
		Functions\when( 'update_option' )->alias( function ( $name, $value ) {
			$this->stored[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( function ( $name ) {
			unset( $this->stored[ $name ] );
			return true;
		} );
		$save = function ( $min, $max ): void {
			$_POST = [ 'pa_extra_min' => (string) $min, 'pa_extra_max' => (string) $max ];
			try {
				( new \OrchardGrove\PrecisionAnalytics\Settings\ShortcodeBuilder( new Options() ) )->handleExtra();
			} catch ( RequestEnded $e ) {
				$this->assertStringEndsWith( 'tab=shortcodes#pa-view-counts', (string) $e->data );
			}
			$_POST = [];
		};
		$save( 99, 63 );
		$saved = $this->stored[ ViewCount::EXTRA_OPTION ];
		$this->assertSame( [ 63, 99 ], [ $saved['min'], $saved['max'] ], 'Either way round.' );
		$this->assertEqualsWithDelta( time(), $saved['since'], 5, 'On from now: for posts published from here on.' );
		$this->stored[ ViewCount::EXTRA_OPTION ]['since'] = 1_700_000_000;
		$save( 50, 5000 );
		$this->assertSame( [ 'min' => 50, 'max' => 1000, 'since' => 1_700_000_000 ], $this->stored[ ViewCount::EXTRA_OPTION ], 'A new range keeps the date it was turned on (at most 1,000).' );
		$save( 0, 0 );
		$this->assertArrayNotHasKey( ViewCount::EXTRA_OPTION, $this->stored, 'Off: gone (turning it on again starts afresh).' );
	}
}
