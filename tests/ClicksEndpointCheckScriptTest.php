<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;

/**
 * The Settings → Outgoing clicks "Check endpoint" button, run in node by
 * tests/js/probe-harness.cjs: an http endpoint can't be checked from an
 * https admin (the browser blocks it), so it says why instead of "failed".
 */
final class ClicksEndpointCheckScriptTest extends TestCase {

	/** @return array{out:string,fetched:string[]} */
	private function check( string $endpoint, string $page_protocol ): array {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$script = '';
		Functions\when( 'get_option' )->justReturn( [ 'clicks' => [ 'enabled' => true ] ] );
		Functions\when( 'rest_url' )->justReturn( $endpoint );
		foreach ( [ 'esc_html__', 'esc_html', 'esc_attr' ] as $fn ) {
			Functions\when( $fn )->returnArg();
		}
		Functions\when( 'wp_print_inline_script_tag' )->alias( static function ( $js ) use ( &$script ) {
			$script = $js;
		} );
		ob_start();
		( new \ReflectionMethod( SettingsPage::class, 'clicksEndpointCheck' ) )->invoke( new SettingsPage( new Options() ) );
		ob_end_clean();
		$file = tempnam( sys_get_temp_dir(), 'pa-probe-' );
		file_put_contents( $file, $script );
		$json = shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( __DIR__ . '/js/probe-harness.cjs' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $page_protocol ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'Harness output: ' . $json );
		return $data;
	}

	public function testAnHttpEndpointFromAnHttpsAdminIsExplainedNotFailed(): void {
		$run = $this->check( 'http://example.test/wp-json/precision-analytics/v1/c', 'https' );
		$this->assertSame( [], $run['fetched'], 'The browser would block it: not tried.' );
		$this->assertStringContainsString( 'uses http while this page uses https', $run['out'] );
	}

	public function testOtherwiseItChecks(): void {
		$run = $this->check( 'https://example.test/wp-json/precision-analytics/v1/c', 'https' );
		$this->assertCount( 1, $run['fetched'] );
		$this->assertStringContainsString( 'Reachable', $run['out'] );
		$this->assertCount( 1, $this->check( 'http://example.test/wp-json/precision-analytics/v1/c', 'http' )['fetched'], 'http on both sides is fine.' );
	}
}
