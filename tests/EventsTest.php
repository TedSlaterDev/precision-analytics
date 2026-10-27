<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Context;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Tracking\Events;

/**
 * Client-side events: scroll depth on a switch of its own (MonsterInsights'
 * scroll_depth / percentage, run in node by tests/js/scroll-harness.cjs),
 * and the outbound-link and download events only with "Enable link events".
 */
final class EventsTest extends TestCase {

	/** @var array<string,mixed> */
	private array $stored = [];

	protected function setUp(): void {
		parent::setUp();
		$this->stored = [];
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => Options::OPTION === $name ? $this->stored : $default );
		foreach ( [ 'is_admin', 'is_feed', 'is_trackback', 'is_robots', 'wp_doing_cron' ] as $fn ) {
			Functions\when( $fn )->justReturn( false );
		}
	}

	/** @return array<int,array{0:string,1:string}> [script id, script] printed by Events::script(). */
	private function printed( array $events ): array {
		$this->stored = [ 'events' => $events ];
		$out          = [];
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( $js, $attrs ) use ( &$out ) {
				$out[] = [ $attrs['id'], $js ];
			}
		);
		( new Events( new Options() ) )->script();
		return $out;
	}

	/** @return array{steps:array<int,string[]>,calls:array<int,array<int,mixed>>,listening:int} */
	private function scroll( string $mode ): array {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'pa-scroll-' );
		file_put_contents( $file, Events::scrollScript() );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/scroll-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $mode ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return $data;
	}

	public function testScrollDepthHasASwitchOfItsOwn(): void {
		$this->assertSame( [ 'precision-analytics-scroll' ], array_column( $this->printed( [ 'enabled' => false, 'scroll_depth' => true ] ), 0 ), 'Scroll depth alone: no outbound-link or download events with it.' );
		$this->assertSame( [ 'precision-analytics-events' ], array_column( $this->printed( [ 'enabled' => true ] ), 0 ), 'Link events alone (scroll depth is off by default).' );
		$this->assertSame( [ 'precision-analytics-scroll', 'precision-analytics-events' ], array_column( $this->printed( [ 'enabled' => true, 'scroll_depth' => true ] ), 0 ) );
		$this->assertSame( [], $this->printed( [ 'enabled' => false, 'outbound_links' => true, 'file_downloads' => true ] ), 'The link events need their switch.' );
	}

	public function testItSendsMonsterInsightsScrollDepthAtEachQuarterOnce(): void {
		$read = $this->scroll( 'read' );
		$this->assertSame( [ [ '25%' ], [ '25%', '50%' ], [ '25%', '50%', '75%' ], [ '25%', '50%', '75%', '100%' ], [ '25%', '50%', '75%', '100%' ] ], $read['steps'], 'Each mark once, as the bottom of the window passes it; nothing more after reading back up and down.' );
		foreach ( $read['calls'] as $call ) {
			$this->assertSame( [ 'event', 'scroll_depth' ], array_slice( $call, 0, 2 ) );
			$this->assertSame( [ 'percentage', 'scroll_timing', 'non_interaction' ], array_keys( $call[2] ), 'MonsterInsights\' parameters.' );
			$this->assertIsString( $call[2]['percentage'], '"25%", text, as the old Percentage dimension holds it.' );
			$this->assertIsInt( $call[2]['scroll_timing'] );
			$this->assertTrue( $call[2]['non_interaction'] );
		}
		$this->assertSame( 0, $read['listening'], 'Done at 100%: it stops listening.' );

		$grows = $this->scroll( 'grows' );
		$this->assertSame( [ [ '25%', '50%' ], [ '25%', '50%' ], [ '25%', '50%', '75%', '100%' ] ], $grows['steps'], 'Measured against the page as it grows (more stories loading).' );

		$this->assertSame( [ [ '25%' ], [ '25%' ], [ '25%', '50%', '75%', '100%' ] ], $this->scroll( 'fast' )['steps'], 'One flick to the end: caught by the check half a second after the first scroll.' );

		$this->assertSame( [ [], [], [], [], [] ], $this->scroll( 'nogtag' )['steps'], 'No gtag (a visitor sampling leaves out): nothing.' );
	}
}
