<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Tracking\Consent;
use OrchardGrove\PrecisionAnalytics\Tracking\DataLayer;
use OrchardGrove\PrecisionAnalytics\Tracking\Gtag;

/**
 * Google's tag through a Google tag gateway path on the site: it loads from
 * the path, and when the path fails — or answers with something that isn't
 * Google's tag, as a page does when the gateway is off — from Google's own
 * host instead, so GA4 never stops counting. Run in node against a fake page
 * by tests/js/gateway-harness.cjs.
 */
final class TagGatewayTest extends TestCase {

	private const PATH   = '/metrics/gtag/js?id=G-TEST123';
	private const GOOGLE = 'https://www.googletagmanager.com/gtag/js?id=G-TEST123';

	/** @var array<int,array{0:string,1:array<string,mixed>}> */
	private array $printed = [];

	/**
	 * The scripts printed for these settings, as one page's JS (a src tag
	 * becomes the element a browser would add for it).
	 *
	 * @param array<string,mixed> $stored
	 */
	private function scripts( array $stored, string $transport = 'gtag' ): string {
		$this->printed = [];
		Functions\when( 'wp_print_script_tag' )->alias( fn( $attrs ) => $this->printed[] = 'var t=document.createElement("script");t.async=true;t.src=' . json_encode( $attrs['src'] ) . ';t.id=' . json_encode( $attrs['id'] ) . ';document.head.appendChild(t);' );
		Functions\when( 'wp_print_inline_script_tag' )->alias( fn( $js ) => $this->printed[] = $js );
		Functions\when( 'get_option' )->justReturn( $stored );
		$options = new Options();
		if ( 'gtm' === $transport ) {
			( new DataLayer( new Consent( $options ), Gtag::base( $options ) ) )->render( 'GTM-TEST', [] );
		} else {
			( new Gtag( $options, new Consent( $options ) ) )->render( 'G-TEST123', [] );
		}
		return implode( "\n", $this->printed );
	}

	/**
	 * @param array<string,string> $outcomes src => tag | page | error.
	 * @return array{beforeGrant:int,added:array<int,array{src:string,id:string,async:bool,handlers:bool}>,tag:bool}
	 */
	private function page( string $js, array $outcomes = [], bool $grant = false ): array {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'pa-gateway-' );
		file_put_contents( $file, $js );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/gateway-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( (string) json_encode( (object) $outcomes ) ) . ( $grant ? ' grant' : '' ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return $data;
	}

	/** @return array<int,array{0:string,1:string}> [src, id] of each script added. */
	private static function loads( array $page ): array {
		return array_map( static fn( $a ) => [ $a['src'], $a['id'] ], $page['added'] );
	}

	public function testThroughAWorkingGatewayGoogleIsNeverAsked(): void {
		$page = $this->page( $this->scripts( [ 'general' => [ 'tag_path' => '/metrics' ] ] ) );
		$this->assertSame( [ [ self::PATH, 'precision-analytics-gtag-js' ] ], self::loads( $page ) );
		$this->assertTrue( $page['added'][0]['async'] );
		$this->assertTrue( $page['tag'] );
	}

	public function testAGatewayThatFailsGivesWayToGoogle(): void {
		$page = $this->page( $this->scripts( [ 'general' => [ 'tag_path' => '/metrics' ] ] ), [ self::PATH => 'error' ] );
		$this->assertSame( [ [ self::PATH, '' ], [ self::GOOGLE, 'precision-analytics-gtag-js' ] ], self::loads( $page ), 'The fallback takes the id, so the ad-block check asks for the tag that loads.' );
		$this->assertFalse( $page['added'][1]['handlers'], 'No fallback for the fallback.' );
		$this->assertTrue( $page['tag'] );
	}

	public function testAPageAnsweringOnThePathGivesWayToGoogleToo(): void {
		// The gateway off: WordPress answers (a 200 page, or a redirect to a guessed post).
		$page = $this->page( $this->scripts( [ 'general' => [ 'tag_path' => '/metrics' ] ] ), [ self::PATH => 'page' ] );
		$this->assertSame( [ [ self::PATH, '' ], [ self::GOOGLE, 'precision-analytics-gtag-js' ] ], self::loads( $page ) );
		$this->assertTrue( $page['tag'] );
	}

	public function testWhenGoogleFailsTooItStopsThere(): void {
		$page = $this->page( $this->scripts( [ 'general' => [ 'tag_path' => '/metrics' ] ] ), [ self::PATH => 'error', self::GOOGLE => 'error' ] );
		$this->assertCount( 2, $page['added'], 'A blocker stopping both: two tries, no loop.' );
		$this->assertFalse( $page['tag'] );
	}

	public function testWithoutAGatewayNothingChanges(): void {
		$page = $this->page( $this->scripts( [] ), [ self::GOOGLE => 'error' ] );
		$this->assertSame( [ [ self::GOOGLE, 'precision-analytics-gtag-js' ] ], self::loads( $page ) );
		$this->assertFalse( $page['added'][0]['handlers'] );
	}

	public function testWaitingForConsentThenTheGateway(): void {
		$stored = [
			'general' => [ 'tag_path' => '/metrics' ],
			'consent' => [ 'enabled' => true, 'analytics_default' => 'denied', 'until_granted' => true ],
		];
		$page = $this->page( $this->scripts( $stored ), [ self::PATH => 'error' ], true );
		$this->assertSame( 0, $page['beforeGrant'], 'Nothing loads before consent.' );
		$this->assertSame( [ [ self::PATH, '' ], [ self::GOOGLE, 'precision-analytics-gtag-js' ] ], self::loads( $page ) );
		$this->assertSame( 0, $this->page( $this->scripts( $stored ), [] )['beforeGrant'] );
	}

	public function testTagManagerThroughTheGateway(): void {
		$stored = [ 'general' => [ 'transport' => 'gtm', 'gtm_id' => 'GTM-TEST', 'tag_path' => '/metrics' ] ];
		$ok     = $this->page( $this->scripts( $stored, 'gtm' ) );
		$this->assertSame( [ [ '/metrics/gtm.js?id=GTM-TEST', 'precision-analytics-gtm-js' ] ], self::loads( $ok ) );
		$failed = $this->page( $this->scripts( $stored, 'gtm' ), [ '/metrics/gtm.js?id=GTM-TEST' => 'page' ] );
		$this->assertSame( [ [ '/metrics/gtm.js?id=GTM-TEST', '' ], [ 'https://www.googletagmanager.com/gtm.js?id=GTM-TEST', 'precision-analytics-gtm-js' ] ], self::loads( $failed ) );
		$plain = $this->page( $this->scripts( [ 'general' => [ 'transport' => 'gtm', 'gtm_id' => 'GTM-TEST' ] ], 'gtm' ) );
		$this->assertSame( [ [ 'https://www.googletagmanager.com/gtm.js?id=GTM-TEST', 'precision-analytics-gtm-js' ] ], self::loads( $plain ) );
		$this->assertFalse( $plain['added'][0]['handlers'] );
	}

	public function testTheTrackingModuleHandsTagManagerThePath(): void {
		$this->printed = [];
		Functions\when( 'wp_print_inline_script_tag' )->alias( fn( $js ) => $this->printed[] = $js );
		Functions\when( 'get_option' )->justReturn( [ 'general' => [ 'transport' => 'gtm', 'gtm_id' => 'GTM-TEST', 'tag_path' => '/metrics' ] ] );
		$tracking = new \OrchardGrove\PrecisionAnalytics\Tracking\Tracking( new Options() );
		( new \ReflectionMethod( $tracking, 'dataLayer' ) )->invoke( $tracking )->render( 'GTM-TEST', [] );
		$this->assertStringContainsString( 'a("\/metrics","https:\/\/www.googletagmanager.com")', implode( "\n", $this->printed ) );
	}
}

