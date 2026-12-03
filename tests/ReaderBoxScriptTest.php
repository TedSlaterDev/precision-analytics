<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use OrchardGrove\PrecisionAnalytics\Reader\Render;

/**
 * The reader script's box refresh, run in node against a fake page by
 * tests/js/box-harness.cjs: two boxes of one list refresh together without
 * repeating a story, or — when the list is too short for both — neither
 * does, so a box that keeps its stories never shows one the other picked.
 */
final class ReaderBoxScriptTest extends TestCase {

	/** @return array{asked:string,boxes:array<int,int[]>} */
	private function harness( string $mode ): array {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'pa-box-' );
		file_put_contents( $file, Render::script( 'https://example.test/now' ) );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/box-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $mode ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return $data;
	}

	public function testBoxesOfOneListRefreshTogetherOrNotAtAll(): void {
		$enough = $this->harness( 'enough' );
		$this->assertStringContainsString( '&w=7d.0', $enough['asked'], 'One request, for the list the boxes show.' );
		$this->assertSame( [ [ 5, 6 ], [ 7, 8 ], [ 12, 13 ] ], $enough['boxes'], 'Both boxes refreshed, the second with the next stories; the trending box from its own list.' );

		$short = $this->harness( 'short' );
		$this->assertSame( [ [ 1, 2 ], [ 3, 4 ], [ 12, 13 ] ], $short['boxes'], 'Too few for both: both keep their stories (refreshing the first alone would repeat the second\'s).' );
	}

	public function testAnOffsetBoxRefreshesFromItsPlaceWithAuthorsAndDatesAndTheNextBoxTakesWhatItLeft(): void {
		$offset = $this->harness( 'offset' );
		$this->assertStringContainsString( '&a=1', $offset['asked'], 'A box showing authors asks for them.' );
		$this->assertSame( [ [ 8, 9 ], [ 5, 7 ] ], $offset['boxes'], 'On story 6\'s page: the first box from the third place (6 takes no place), the second from the top, without the first box\'s.' );
		$this->assertSame( [ '3', '4' ], $offset['ranks'], 'Its stories keep their places.' );
		$this->assertSame( [ 'by Writer 8', 'by Writer 9' ], $offset['authors'] );
		$this->assertStringContainsString( '&d=1', $offset['asked'], 'A box showing dates asks for them.' );
		$this->assertSame( [ 'November 8, 2026', '' ], $offset['dates'] );
		$this->assertSame( [ '2026-11-08T12:00:00+00:00', null ], $offset['datetimes'], 'A story without a date: no datetime (the template has none).' );

		$this->assertSame( [ [ 1, 2 ], [ 3, 4 ] ], $this->harness( 'offsetshort' )['boxes'], 'Too few stories past the offset: both boxes keep theirs.' );
		$this->assertStringNotContainsString( '&a=1', $this->harness( 'enough' )['asked'], 'No box shows authors: none asked for.' );
		$this->assertStringNotContainsString( '&d=1', $this->harness( 'enough' )['asked'], 'No box shows dates: none asked for.' );
	}

	public function testBoxesOfOneListRefillInTheOrderTheServerPickedThemNotThePagesOrder(): void {
		$this->assertSame( [ [ 7, 8 ], [ 5, 6 ] ], $this->harness( 'seq' )['boxes'], 'The server\'s second box sits higher on the page (moved, or an ad block): it still gets the stories after the first\'s, so nothing swaps at load.' );
	}

	public function testAnEmptyAnswerLeavesEveryBoxAsPrinted(): void {
		$this->assertSame( [ [ 1, 2 ], [ 3, 4 ], [ 10, 11 ] ], $this->harness( 'nothing' )['boxes'], 'Reader features off: /now answers with nothing, and pages cached before keep their stories.' );
	}

	public function testThePlainLineRefreshesToTheTopStoryWithItsTrackedLink(): void {
		$plain = $this->harness( 'plain' );
		$this->assertSame(
			[ 'links' => 1, 'cls' => 'mostpopular-5', 'href' => 'https://example.test/5/?utm_source=website_link_trending1', 'title' => 'Story 5', 'id' => null ],
			array_diff_key( $plain, [ 'asked' => 0 ] ),
			'One story, its class and tracked link swapped with it, and no extra attributes on the link.'
		);
	}
}
