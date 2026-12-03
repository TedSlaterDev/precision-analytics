<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Tracking\Consent;
use OrchardGrove\PrecisionAnalytics\Tracking\DataLayer;
use OrchardGrove\PrecisionAnalytics\Tracking\Gtag;

final class GtagTest extends TestCase {

	public function testEmptyParamsEncodeAsObjectNotArray(): void {
		// gtag('config', id, []) is ignored by GA4 — an empty map must be {}.
		$this->assertSame( '{}', Gtag::configJson( [] ) );
	}

	public function testConfigPutsUserScopedValuesUnderUserProperties(): void {
		$config = Gtag::config( [ 'post_type' => 'post' ], [ 'logged_in' => 'yes' ], false );

		$this->assertSame( 'post', $config['post_type'] );
		$this->assertIsObject( $config['user_properties'] );
		$this->assertSame( 'yes', $config['user_properties']->logged_in );
		// Serialises as a nested JSON object, never an array.
		$this->assertStringContainsString( '"user_properties":{"logged_in":"yes"}', Gtag::configJson( $config ) );
	}

	public function testConfigOmitsUserPropertiesWhenEmptyAndPutsDebugFirst(): void {
		$this->assertArrayNotHasKey( 'user_properties', Gtag::config( [ 'a' => '1' ], [], false ) );
		$this->assertSame( 'debug_mode', array_key_first( Gtag::config( [ 'a' => '1' ], [], true ) ) );
	}

	public function testParamsEncodeAsObject(): void {
		$json = Gtag::configJson( [ 'post_id' => '42', 'post_type' => 'post' ] );
		$this->assertStringStartsWith( '{', $json );
		$this->assertStringContainsString( '"post_id":"42"', $json );
		$this->assertStringContainsString( '"post_type":"post"', $json );
	}

	/** @var array<int,array{0:string,1:array<string,mixed>}> Script tags printed: [kind, attributes or inline JS]. */
	private array $printed = [];

	/** @param array<string,mixed> $general */
	private function render( array $general, string $transport = 'gtag' ): void {
		$this->printed = [];
		Functions\when( 'wp_print_script_tag' )->alias( fn( $attrs ) => $this->printed[] = [ 'src', $attrs ] );
		Functions\when( 'wp_print_inline_script_tag' )->alias( fn( $js, $attrs ) => $this->printed[] = [ 'inline', $attrs + [ 'js' => $js ] ] );
		Functions\when( 'get_option' )->justReturn( [ 'general' => $general ] );
		$options = new Options();
		if ( 'gtm' === $transport ) {
			( new DataLayer( new Consent( $options ), Gtag::base( $options ) ) )->render( 'GTM-TEST', [] );
			return;
		}
		( new Gtag( $options, new Consent( $options ) ) )->render( 'G-TEST123', [ 'post_type' => 'post' ] );
	}

	public function testAGatewayPathIsOneWordWordPressDoesntUse(): void {
		foreach ( [ '/metrics' => '/metrics', 'metrics' => '/metrics', '/metrics/' => '/metrics', 'https://www.example.com/abc1/' => '/abc1', 'http://x.test/a_b-c' => '/a_b-c', ' /Gt9 ' => '/Gt9' ] as $raw => $want ) {
			$this->assertSame( $want, Gtag::path( $raw ), "'{$raw}'" );
		}
		$this->assertSame( '/' . str_repeat( 'a', 100 ), Gtag::path( str_repeat( 'a', 100 ) ), 'Up to 100 characters.' );
		foreach ( [ '', '/', 'a/b', '/a.js', 'me trics', '/metrics?id=G-1', str_repeat( 'a', 101 ), '2026', '/WP-Admin', 'wp-json', 'feed', 'tag', 'category', 'https://www.example.com/' ] as $raw ) {
			$this->assertSame( '', Gtag::path( $raw ), "'{$raw}'" );
		}
	}

	public function testWithoutAGatewayTheTagLoadsFromGoogleAsBefore(): void {
		$this->render( [] );
		$this->assertSame( [ 'src', [ 'async' => true, 'src' => 'https://www.googletagmanager.com/gtag/js?id=G-TEST123', 'id' => 'precision-analytics-gtag-js' ] ], $this->printed[0] );
		$this->assertCount( 2, $this->printed );
		$this->assertStringNotContainsString( 'createElement', $this->printed[1][1]['js'] );
		$this->render( [ 'tag_path' => 'wp-admin' ] );
		$this->assertSame( 'src', $this->printed[0][0], 'A path that isn\'t usable (saved by hand, say) is no gateway.' );
	}

	public function testThroughAGatewayItLoadsFromThePathWithGoogleToFallBackOn(): void {
		$this->render( [ 'tag_path' => '/metrics' ] );
		$this->assertCount( 1, $this->printed, 'One inline script: config, then the loader.' );
		$js = $this->printed[0][1]['js'];
		$this->assertStringContainsString( 'gtag("config","G-TEST123"', $js );
		$this->assertStringContainsString( 'a("\/metrics\/gtag\/js?id=G-TEST123","https:\/\/www.googletagmanager.com\/gtag\/js?id=G-TEST123")', $js );
		$this->assertLessThan( strpos( $js, 'createElement' ), strpos( $js, 'gtag("config"' ), 'The config is queued before the tag can load.' );
	}

	public function testTagManagerTakesTheGatewayToo(): void {
		$this->render( [ 'transport' => 'gtm', 'gtm_id' => 'GTM-TEST' ], 'gtm' );
		$this->assertStringContainsString( 'a("https:\/\/www.googletagmanager.com","")', $this->printed[1][1]['js'] );
		$this->render( [ 'transport' => 'gtm', 'gtm_id' => 'GTM-TEST', 'tag_path' => 'metrics' ], 'gtm' );
		$this->assertStringContainsString( 'a("\/metrics","https:\/\/www.googletagmanager.com")', $this->printed[1][1]['js'] );
	}
}
