<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Tracking\Consent;
use OrchardGrove\PrecisionAnalytics\Tracking\DataLayer;
use OrchardGrove\PrecisionAnalytics\Tracking\Gtag;
use OrchardGrove\PrecisionAnalytics\Tracking\Tracking;

/**
 * "Load Google's tag only after consent": the page holds Google's tag (or the
 * Tag Manager container) back until analytics consent is granted, however the
 * banner says so — run in node against a fake page by tests/js/consent-harness.cjs.
 */
final class ConsentLoaderTest extends TestCase {

	/** @var array<int,array{0:string,1:array<string,mixed>}> Script tags printed: [kind, attributes or inline JS]. */
	private array $printed = [];

	protected function setUp(): void {
		parent::setUp();
		$this->printed = [];
		Functions\when( 'wp_print_script_tag' )->alias(
			function ( $attrs ) {
				$this->printed[] = [ 'src', $attrs ];
			}
		);
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			function ( $js, $attrs ) {
				$this->printed[] = [ 'inline', $attrs + [ 'js' => $js ] ];
			}
		);
	}

	/** @param array<string,mixed> $consent */
	private function options( array $consent ): Options {
		Functions\when( 'get_option' )->justReturn( [ 'consent' => $consent + [ 'enabled' => true, 'analytics_default' => 'denied' ] ] );
		return new Options();
	}

	/** @param array<string,mixed> $consent */
	private function gtag( array $consent = [ 'until_granted' => true ] ): string {
		$options = $this->options( $consent );
		( new Gtag( $options, new Consent( $options ) ) )->render( 'G-TEST123', [ 'post_type' => 'post' ] );
		return $this->inline();
	}

	private function inline(): string {
		return implode( "\n", array_map( static fn( $p ) => $p[1]['js'], array_filter( $this->printed, static fn( $p ) => 'inline' === $p[0] ) ) );
	}

	/** @return array{atStart:int,added:array<int,array{src:string,id:string,async:bool}>,queued:array<int,mixed>} */
	private function page( string $js, string $mode ): array {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'pa-consent-' );
		file_put_contents( $file, $js );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/consent-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $mode ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return $data;
	}

	public function testItNeedsConsentModeOnAndAnalyticsDeniedByDefault(): void {
		$this->assertTrue( ( new Consent( $this->options( [ 'until_granted' => true ] ) ) )->untilGranted() );
		$this->assertFalse( ( new Consent( $this->options( [ 'until_granted' => false ] ) ) )->untilGranted(), 'Off by default…' );
		$this->assertFalse( ( new Consent( $this->options( [ 'until_granted' => true, 'enabled' => false ] ) ) )->untilGranted(), '…nothing without Consent Mode…' );
		$this->assertFalse( ( new Consent( $this->options( [ 'until_granted' => true, 'analytics_default' => 'granted' ] ) ) )->untilGranted(), '…and nothing to wait for when analytics is granted by default.' );
		Functions\when( 'get_option' )->justReturn( [] );
		$this->assertFalse( ( new Options() )->bool( 'consent.until_granted' ), 'Nothing saved yet: off.' );
	}

	public function testWaitingForConsentDeniesEveryoneEvenWithEeaOnly(): void {
		$commands = ( new Consent( $this->options( [ 'until_granted' => true, 'eea_only' => true ] ) ) )->defaultCommands();
		$this->assertCount( 1, $commands, 'No worldwide grant: it would load the tag for everyone.' );
		$this->assertSame( 'denied', $commands[0]['analytics_storage'] );
		$this->assertArrayNotHasKey( 'region', $commands[0] );
	}

	public function testWithoutTheOptionTheTagLoadsWithThePageAsBefore(): void {
		$js = $this->gtag( [ 'until_granted' => false ] );
		$this->assertSame( 'https://www.googletagmanager.com/gtag/js?id=G-TEST123', $this->printed[0][1]['src'] ?? null );
		$this->assertStringNotContainsString( 'createElement', $js );
	}

	public function testGoogleTagWaitsUntilTheVisitorAcceptsAnalytics(): void {
		$js = $this->gtag();
		$this->assertSame( [ 'inline' ], array_column( $this->printed, 0 ), 'No <script src> for Google\'s tag in the page.' );

		$none = $this->page( $js, 'none' );
		$this->assertSame( [], $none['added'], 'Before an answer: nothing loaded.' );
		$this->assertContains( [ 'config', 'G-TEST123' ], $none['queued'], 'The page view waits in the dataLayer for the tag.' );

		$tag = [ [ 'src' => 'https://www.googletagmanager.com/gtag/js?id=G-TEST123', 'id' => 'precision-analytics-gtag-js', 'async' => true ] ];
		$this->assertSame( $tag, $this->page( $js, 'accept' )['added'], 'Accepted through updateConsent(): the tag loads, once for two answers.' );
		$this->assertSame( $tag, $this->page( $js, 'direct' )['added'], 'A banner sending gtag("consent","update") itself.' );
		$before = $this->page( $js, 'before' );
		$this->assertSame( [ 1, $tag ], [ $before['atStart'], $before['added'] ], 'A banner earlier in the page had already granted: at once.' );

		$this->assertSame( [], $this->page( $js, 'deny' )['added'], 'Declined: never.' );
		$this->assertSame( [], $this->page( $js, 'ads' )['added'], 'Ads consent alone isn\'t analytics consent.' );
		$this->assertSame( [], $this->page( $js, 'region' )['added'], 'A grant for some regions only: the visitor\'s region isn\'t known without the tag.' );
	}

	public function testTheTagManagerContainerWaitsToo(): void {
		$options = $this->options( [ 'until_granted' => true ] );
		( new DataLayer( new Consent( $options ) ) )->render( 'GTM-TEST', [ 'post_type' => 'post' ] );
		$js = $this->inline();

		$this->assertSame( [], $this->page( $js, 'none' )['added'] );
		$this->assertSame( [ [ 'src' => 'https://www.googletagmanager.com/gtm.js?id=GTM-TEST', 'id' => 'precision-analytics-gtm-js', 'async' => true ] ], $this->page( $js, 'accept' )['added'] );
	}

	public function testNoTagManagerFallbackForBrowsersWithoutScripts(): void {
		Functions\when( 'esc_url' )->returnArg( 1 );
		$noscript = function ( array $consent ): string {
			Functions\when( 'get_option' )->justReturn( [ 'consent' => $consent + [ 'enabled' => true, 'analytics_default' => 'denied' ], 'general' => [ 'transport' => 'gtm', 'gtm_id' => 'GTM-TEST' ] ] );
			$tracking = new Tracking( new Options() );
			( new \ReflectionProperty( Tracking::class, 'renderedGtm' ) )->setValue( $tracking, true );
			ob_start();
			$tracking->bodyNoscript();
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( 'ns.html?id=GTM-TEST', $noscript( [ 'until_granted' => false ] ), 'Without the option, the usual <noscript> container.' );
		$this->assertSame( '', $noscript( [ 'until_granted' => true ] ), 'Waiting for consent: none — without scripts no banner can grant it.' );
	}
}
