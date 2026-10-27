<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Clicks\Clicks;
use OrchardGrove\PrecisionAnalytics\Context;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

/**
 * The front-end gates: which page renders get the beacon script. Marking
 * itself needs core's WP_HTML_Tag_Processor (covered by the E2E harness);
 * here no anchor is marked, so a script appears only for the view beacon —
 * which is exactly the "in-scope post with no tracked links" case.
 */
final class ClicksFrontEndTest extends TestCase {

	/** @var array<string,mixed> */
	private array $state = [];

	protected function setUp(): void {
		parent::setUp();
		Context::reset();
		$this->state = [
			'singular'  => true,
			'in_loop'   => true,
			'main'      => true,
			'the_id'    => 501,
			'queried'   => 501,
			'logged_in' => false,
			'author'    => 90,
		];
		foreach ( [ 'is_admin', 'is_feed', 'is_preview', 'is_trackback', 'is_robots', 'wp_doing_cron', 'has_category', 'has_tag' ] as $fn ) {
			Functions\when( $fn )->justReturn( false );
		}
		Functions\when( 'is_singular' )->alias( fn() => $this->state['singular'] );
		Functions\when( 'in_the_loop' )->alias( fn() => $this->state['in_loop'] );
		Functions\when( 'is_main_query' )->alias( fn() => $this->state['main'] );
		Functions\when( 'get_the_ID' )->alias( fn() => $this->state['the_id'] );
		Functions\when( 'get_queried_object_id' )->alias( fn() => $this->state['queried'] );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->state['logged_in'] );
		Functions\when( 'get_post' )->alias( fn() => new WP_Post( [ 'ID' => 501, 'post_author' => $this->state['author'], 'post_status' => 'publish', 'post_content' => '<p>Words only.</p>' ] ) );
		Functions\when( 'get_user_by' )->alias( static fn( $field, $value ) => 'promotedpost' === $value ? (object) [ 'ID' => 90 ] : false );
		Functions\when( 'sanitize_title' )->returnArg( 1 );
		Functions\when( 'home_url' )->justReturn( 'https://www.thegatewaypundit.com/' );
		Functions\when( 'rest_url' )->alias( static fn( $path ) => 'https://www.thegatewaypundit.com/wp-json/' . $path );
		Functions\when( 'wp_print_inline_script_tag' )->alias( static function ( $js, $attrs ) {
			echo '<script id="' . $attrs['id'] . '">' . $js . '</script>';
		} );
	}

	protected function tearDown(): void {
		Context::reset();
		parent::tearDown();
	}

	/** Render the post body through the module and return the footer output. */
	private function footer( array $clicks = [] ): string {
		Functions\when( 'get_option' )->justReturn( [ 'clicks' => $clicks + [ 'enabled' => true, 'authors' => 'promotedpost', 'view_sample' => 10 ] ] );
		$module = new Clicks( new Options() );
		$this->assertSame( '<p>Words only.</p>', $module->filterContent( '<p>Words only.</p>' ), 'Content is never altered without tracked links.' );
		ob_start();
		$module->printScript();
		return (string) ob_get_clean();
	}

	public function testTrackedPostGetsTheViewBeaconEvenWithoutLinks(): void {
		$out = $this->footer();
		$this->assertStringContainsString( 'id="precision-analytics-clicks"', $out );
		$this->assertStringContainsString( 'x({p:501,v:1,r:r})', $out );
		$this->assertStringContainsString( 'var r=10,', $out );
		$this->assertStringContainsString( '"https:\/\/www.thegatewaypundit.com\/wp-json\/precision-analytics\/v1\/c"', $out );
	}

	public function testNoScriptWhenViewsAreOffAndNothingWasMarked(): void {
		$this->assertSame( '', $this->footer( [ 'view_sample' => 0 ] ) );
	}

	public function testLoggedInStaffGetNoScriptUnlessCounted(): void {
		$this->state['logged_in'] = true;
		$this->assertSame( '', $this->footer() );
		$this->assertStringContainsString( 'v:1', $this->footer( [ 'count_logged_in' => true ] ) );
	}

	public function testOnlyTheMainSingularPostInTheLoop(): void {
		foreach ( [ 'singular' => false, 'in_loop' => false, 'main' => false ] as $gate => $value ) {
			$this->setUp();
			$this->state[ $gate ] = $value;
			$this->assertSame( '', $this->footer(), $gate );
		}
		// A related-posts block rendering another post's content on the page.
		$this->setUp();
		$this->state['the_id'] = 777;
		$this->assertSame( '', $this->footer(), 'the_content for a post other than the queried one.' );
	}

	public function testOutOfScopePostGetsNothing(): void {
		$this->state['author'] = 7;
		$this->assertSame( '', $this->footer() );
	}

	public function testNothingWhenTheRequestIsNotTrackable(): void {
		Functions\when( 'is_preview' )->justReturn( true );
		$this->assertSame( '', $this->footer() );
	}
}
