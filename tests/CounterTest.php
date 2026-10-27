<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Context;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

/**
 * The site view counter's front end: which page renders carry its script,
 * and what the script itself sends (run in Node against a fake browser,
 * tests/js/counter-harness.cjs; skipped without Node).
 */
final class CounterTest extends TestCase {

	private const ENDPOINT = 'https://www.example.test/wp-json/precision-analytics/v1/c';

	/** @var array<string,mixed> */
	private array $state = [];

	/** @var array<string,mixed> */
	private static array $run = [];

	protected function setUp(): void {
		parent::setUp();
		Context::reset();
		$this->state = [
			'singular'  => true,
			'post'      => new WP_Post( [ 'ID' => 501 ] ),
			'logged_in' => false,
			'roles'     => [],
			'preview'   => false,
			'options'   => [ 'counter' => [ 'enabled' => true ] ],
		];
		foreach ( [ 'is_admin', 'is_feed', 'is_trackback', 'is_robots', 'wp_doing_cron' ] as $fn ) {
			Functions\when( $fn )->justReturn( false );
		}
		Functions\when( 'is_preview' )->alias( fn() => $this->state['preview'] );
		Functions\when( 'is_singular' )->alias( fn( $types = '' ) => $this->state['singular'] && in_array( $this->state['post']->post_type, (array) $types, true ) );
		Functions\when( 'get_queried_object' )->alias( fn() => $this->state['post'] );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->state['logged_in'] );
		Functions\when( 'wp_get_current_user' )->alias( fn() => (object) [ 'ID' => $this->state['logged_in'] ? 3 : 0, 'roles' => $this->state['roles'] ] );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => Options::OPTION === $name ? $this->state['options'] : $default );
		Functions\when( 'rest_url' )->alias( static fn( $path ) => 'https://www.example.test/wp-json/' . $path );
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( $js, $attrs ) {
				echo '<script id="' . $attrs['id'] . '">' . $js . '</script>';
			}
		);
	}

	protected function tearDown(): void {
		Context::reset();
		parent::tearDown();
	}

	private function footer(): string {
		Context::reset();
		ob_start();
		( new Counter( new Options() ) )->printScript();
		return (string) ob_get_clean();
	}

	public function testAPublishedPostGetsTheCounter(): void {
		$out = $this->footer();
		$this->assertStringContainsString( 'id="precision-analytics-counter"', $out );
		$this->assertStringContainsString( 'var r=100,', $out );
		$this->assertStringContainsString( '{p:501,pv:1,r:r,', $out );
		$this->assertStringContainsString( '"https:\/\/www.example.test\/wp-json\/precision-analytics\/v1\/c"', $out );
	}

	public function testOnlyPublishedPostsOfCountedTypesAreCounted(): void {
		$this->state['singular'] = false;
		$this->assertSame( '', $this->footer(), 'Not a single post.' );
		$this->state['singular'] = true;
		$this->state['post']     = new WP_Post( [ 'ID' => 7, 'post_type' => 'page' ] );
		$this->assertSame( '', $this->footer(), 'Pages aren\'t counted by default.' );
		$this->state['post'] = new WP_Post( [ 'ID' => 8, 'post_status' => 'private' ] );
		$this->assertSame( '', $this->footer() );
		$this->state['post']    = new WP_Post( [ 'ID' => 501 ] );
		$this->state['preview'] = true;
		$this->assertSame( '', $this->footer(), 'Previews are never tracked.' );
	}

	public function testVisitorsGa4LeavesOutArentCountedEither(): void {
		$this->state['logged_in'] = true;
		$this->state['roles']     = [ 'administrator' ];
		$this->assertSame( '', $this->footer(), 'Administrators are excluded by default.' );
		$this->state['roles'] = [ 'editor' ];
		$this->assertNotSame( '', $this->footer(), 'Other logged-in users are tracked by default, so counted too.' );
		$this->state['options']['sampling'] = [ 'exclude_logged_in' => true ];
		$this->assertSame( '', $this->footer() );
	}

	public function testTheRateIsClamped(): void {
		foreach ( [ 0 => 1, 1 => 1, 250 => 250, 5000 => 1000 ] as $set => $want ) {
			$this->state['options']['counter']['rate'] = $set;
			$this->assertSame( $want, Counter::rate( new Options() ), "rate {$set}" );
		}
	}

	public function testTheEndpointIsRegisteredWhenClickTrackingIsnt(): void {
		$hooks = [];
		Functions\when( 'add_action' )->alias(
			static function ( $hook ) use ( &$hooks ) {
				$hooks[] = $hook;
				return true;
			}
		);
		Functions\when( 'add_filter' )->justReturn( true );
		( new Counter( new Options() ) )->register();
		$this->assertSame( [ 'rest_api_init', 'wp_footer' ], $hooks );

		$hooks                             = [];
		$this->state['options']['clicks'] = [ 'enabled' => true ];
		( new Counter( new Options() ) )->register();
		$this->assertSame( [ 'wp_footer' ], $hooks, 'Click tracking registers the shared endpoint itself.' );
	}

	/** @return array<string,mixed> */
	private function harness(): array {
		if ( self::$run ) {
			return self::$run;
		}
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'pa-counter-' );
		file_put_contents( $file, Counter::script( self::ENDPOINT, 501, 100 ) );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/counter-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return self::$run = $data;
	}

	public function testOneInRPageLoadsSendsOneBeacon(): void {
		$run = $this->harness();
		$this->assertCount( 1, $run['sampled'] );
		$sent = $run['sampled'][0];
		$this->assertSame( [ 'beacon', self::ENDPOINT, 'text/plain' ], [ $sent['via'], $sent['url'], $sent['type'] ] );
		$this->assertSame( [ 501, 1, 100 ], [ $sent['body']['p'], $sent['body']['pv'], $sent['body']['r'] ] );
		$this->assertGreaterThan( 4, strlen( (string) $sent['body']['n'] ), 'Cache-busting nonce.' );
		$this->assertArrayNotHasKey( 'u', $sent['body'] );
		$this->assertSame( [], $run['skipped'], 'A draw of 1/100 or more sends nothing.' );
	}

	public function testWithoutSendBeaconItFallsBackToAKeepaliveFetch(): void {
		$sent = $this->harness()['fallback'];
		$this->assertCount( 1, $sent );
		$this->assertSame( [ 'fetch', true, 'omit' ], [ $sent[0]['via'], $sent[0]['keepalive'], $sent[0]['credentials'] ] );
	}

	public function testAPrerenderedPageCountsOnlyOnceShown(): void {
		$run = $this->harness();
		$this->assertSame( 0, $run['prerenderBefore'] );
		$this->assertCount( 1, $run['prerenderAfter'] );
	}
}
