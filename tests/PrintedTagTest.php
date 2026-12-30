<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Context;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Tracking\Events;
use OrchardGrove\PrecisionAnalytics\Tracking\Tracking;
use WP_Post;
use WP_Term;

/**
 * The Google tag readers get, frozen byte for byte.
 *
 * What the tag prints decides what Google Analytics counts, and on some
 * sites what authors are paid. So each settings profile below renders the
 * whole tag path for a post (wp_head, the Tag Manager noscript and the
 * optional events script in the footer) and compares it with
 * tests/fixtures/printed-tag/<profile>.txt. Any change to the printed tag
 * fails here, before a ZIP is built.
 *
 * A deliberate change: regenerate with
 *   PA_WRITE_TAG_FIXTURES=1 vendor/bin/phpunit --filter PrintedTagTest
 * review the fixture diff, and say in the changelog that the printed tag
 * changed and why.
 *
 * The second test keeps every other script on a reader's page away from
 * Google Analytics: none of them may call gtag(), touch the dataLayer or
 * send to a Google Analytics host.
 */
final class PrintedTagTest extends TestCase {

	private const FIXTURES = __DIR__ . '/fixtures/printed-tag';

	/** Attributes as the busiest production site has them (read 2026-12-09): author, category, post type, page type. */
	private const MAIN_ATTRIBUTES = [
		'author'         => true,
		'post_type'      => true,
		'category'       => true,
		'tags'           => false,
		'post_id'        => false,
		'page_type'      => true,
		'logged_in'      => false,
		'user_role'      => false,
		'published_year' => false,
		'params'         => [],
	];

	/**
	 * Stored settings for each profile (on top of the plugin's defaults).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function profiles(): array {
		$gtag = [ 'measurement_id' => 'G-TEST123', 'transport' => 'gtag', 'tag_path' => '', 'debug_mode' => false ];
		$gtm  = [ 'gtm_id' => 'GTM-TEST45', 'transport' => 'gtm', 'tag_path' => '', 'debug_mode' => false ];
		$deny = [ 'enabled' => true, 'analytics_default' => 'denied', 'ad_default' => 'denied', 'eea_only' => true, 'url_passthrough' => true, 'wait_for_update' => 500 ];
		return [
			// The main production site: gtag.js straight from Google, no sampling, consent mode off, events off.
			'main-site'             => [ 'general' => $gtag, 'attributes' => self::MAIN_ATTRIBUTES, 'sampling' => [ 'enabled' => false, 'exclude_logged_in' => false, 'exclude_roles' => [] ], 'consent' => [ 'enabled' => false ], 'events' => [ 'enabled' => false, 'scroll_depth' => false ] ],
			'defaults'              => [ 'general' => [ 'measurement_id' => 'G-TEST123' ] ],
			'debug'                 => [ 'general' => [ 'debug_mode' => true ] + $gtag ],
			'consent-eea'           => [ 'general' => $gtag, 'consent' => $deny ],
			'consent-until-granted' => [ 'general' => $gtag, 'consent' => [ 'until_granted' => true, 'eea_only' => false ] + $deny ],
			'events'                => [ 'general' => $gtag, 'events' => [ 'enabled' => true, 'outbound_links' => true, 'file_downloads' => true, 'scroll_depth' => true, 'download_exts' => 'pdf,zip' ] ],
			'gtm'                   => [ 'general' => $gtm ],
			'gtm-until-granted'     => [ 'general' => $gtm, 'consent' => [ 'until_granted' => true, 'eea_only' => false ] + $deny ],
		];
	}

	/** @var string[] What the page got, in order. */
	private array $out = [];

	protected function setUp(): void {
		parent::setUp();
		Context::reset();
		$post = new WP_Post( [ 'ID' => 123, 'post_author' => 7, 'post_type' => 'post', 'post_status' => 'publish' ] );
		foreach ( [ 'is_admin', 'is_feed', 'is_trackback', 'is_robots', 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_attachment', 'is_page', 'wp_doing_cron', 'is_user_logged_in', 'is_paged' ] as $fn ) {
			Functions\when( $fn )->justReturn( false );
		}
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'is_single' )->justReturn( true );
		Functions\when( 'get_queried_object' )->justReturn( $post );
		Functions\when( 'get_queried_object_id' )->justReturn( 123 );
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_the_author_meta' )->justReturn( 'A "Writer" <x>' );
		Functions\when( 'get_the_category' )->justReturn( [ self::term( 'News & Politics' ) ] );
		Functions\when( 'get_the_tags' )->justReturn( false );
		Functions\when( 'wp_get_current_user' )->alias( static fn() => new \WP_User() );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_url' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_js' )->alias( static fn( $s ) => addslashes( (string) $s ) );
		$this->out = [];
		Functions\when( 'wp_print_script_tag' )->alias( fn( $attrs ) => $this->out[] = 'SCRIPT ' . json_encode( $attrs, JSON_UNESCAPED_SLASHES ) );
		Functions\when( 'wp_print_inline_script_tag' )->alias( fn( $js, $attrs = [] ) => $this->out[] = 'INLINE ' . json_encode( $attrs, JSON_UNESCAPED_SLASHES ) . "\n" . $js );
	}

	protected function tearDown(): void {
		Context::reset();
		parent::tearDown();
	}

	private static function term( string $name ): WP_Term {
		$term          = new WP_Term();
		$term->term_id = 3;
		$term->name    = $name;
		$term->slug    = 'news';
		return $term;
	}

	/** Everything the tag path prints on a post page with these settings, as one text. */
	private function page( array $stored ): string {
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'precision_analytics' === $name ? $stored : $default );
		$this->out = [];
		$options   = new Options();
		$tracking  = new Tracking( $options );
		ob_start();
		echo "-- wp_head\n";
		$tracking->output();
		$this->flush();
		echo "-- wp_body_open\n";
		$tracking->bodyNoscript();
		$this->flush();
		echo "-- wp_footer\n";
		if ( 'gtag' === $options->str( 'general.transport', 'gtag' ) ) {
			( new Events( $options ) )->script();
		}
		$this->flush();
		return (string) ob_get_clean();
	}

	private function flush(): void {
		foreach ( $this->out as $line ) {
			echo $line, "\n";
		}
		$this->out = [];
	}

	public function testThePrintedTagIsExactlyAsFrozen(): void {
		$write = '1' === getenv( 'PA_WRITE_TAG_FIXTURES' );
		foreach ( self::profiles() as $name => $stored ) {
			$file = self::FIXTURES . '/' . $name . '.txt';
			$html = $this->page( $stored );
			$this->assertStringContainsString( 'googletagmanager.com', $html, "{$name}: the tag printed at all." );
			if ( $write ) {
				if ( ! is_dir( self::FIXTURES ) ) {
					mkdir( self::FIXTURES, 0777, true );
				}
				file_put_contents( $file, $html );
				continue;
			}
			$this->assertFileExists( $file, "{$name}: no frozen copy yet (PA_WRITE_TAG_FIXTURES=1 makes one)." );
			$this->assertSame(
				(string) file_get_contents( $file ),
				$html,
				"The printed Google tag changed for the '{$name}' profile. What it prints decides what Google Analytics counts. If the change is meant, regenerate with PA_WRITE_TAG_FIXTURES=1, review the diff, and say in the changelog that the printed tag changed."
			);
		}
		if ( $write ) {
			$this->markTestIncomplete( 'Fixtures written: review them, then run again without PA_WRITE_TAG_FIXTURES.' );
		}
	}

	public function testTheMainSiteGetsOneTagFromGoogleAndOnePageView(): void {
		$html = $this->page( self::profiles()['main-site'] );
		$this->assertSame( 1, substr_count( $html, 'SCRIPT ' ), 'One script tag.' );
		$this->assertStringContainsString( 'SCRIPT {"async":true,"src":"https://www.googletagmanager.com/gtag/js?id=G-TEST123","id":"precision-analytics-gtag-js"}', $html );
		$this->assertSame( 1, substr_count( $html, 'gtag("config"' ), 'One config, so one page_view.' );
		$this->assertStringNotContainsString( 'send_page_view', $html );
		$this->assertStringNotContainsString( 'gtag("event"', $html );
		$this->assertStringNotContainsString( 'createElement', $html, 'No loader, so no fallback request.' );
		$this->assertStringNotContainsString( 'consent', $html );
		$this->assertStringNotContainsString( 'debug_mode', $html );
	}

	/**
	 * Every reader-page script that isn't Google's tag: the view counter and
	 * its ad-block check, the click tracker, the reader boxes, the views
	 * shortcode and the page-script versioning. None may call gtag(), touch
	 * the dataLayer or send to Google Analytics. The ad-block check may only
	 * ask for the tag's own file (HEAD, no cookies), which records nothing.
	 */
	public function testNoOtherReaderScriptTalksToGoogleAnalytics(): void {
		$files = array_merge(
			glob( dirname( __DIR__ ) . '/src/{Counter,Clicks,Reader,Support}/*.php', GLOB_BRACE ) ?: [],
			[ dirname( __DIR__ ) . '/src/template-tags.php', dirname( __DIR__ ) . '/src/Plugin.php' ],
			glob( dirname( __DIR__ ) . '/assets/front/*.js' ) ?: []
		);
		$this->assertGreaterThan( 20, count( $files ) );
		foreach ( $files as $file ) {
			$src  = (string) file_get_contents( $file );
			$name = basename( dirname( $file ) ) . '/' . basename( $file );
			foreach ( [ 'gtag(', 'dataLayer', 'google-analytics.com', 'analytics.google.com', '/g/collect', '/mp/collect', 'measurement_id' ] as $never ) {
				$this->assertStringNotContainsString( $never, $src, "{$name} mentions {$never}: only src/Tracking prints Google's tag." );
			}
			if ( 'Counter/AdBlock.php' !== $name ) {
				$this->assertStringNotContainsString( 'googletagmanager.com', $src, "{$name}: only the ad-block check may refer to Google's tag file." );
			}
		}

		// The ad-block check: one reference, a selector for the tag already on the page, fetched with HEAD and no cookies.
		$adblock = (string) file_get_contents( dirname( __DIR__ ) . '/src/Counter/AdBlock.php' );
		$this->assertSame( 1, substr_count( $adblock, 'googletagmanager.com' ) );
		$this->assertStringContainsString( 'script[src*="googletagmanager.com/"]', $adblock, 'A selector for the tag already on the page.' );
		$this->assertMatchesRegularExpression( '/\$fetch\s*=\s*[^;]*method[^;]*HEAD[^;]*credentials[^;]*omit/s', $adblock, 'Its requests are HEAD with no cookies.' );
	}
}
