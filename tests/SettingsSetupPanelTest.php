<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\OAuthAuth;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;

/**
 * The Reporting tab's setup instructions: open until the connection is set
 * up and proven (service account) or connected (OAuth), then folded away.
 */
final class SettingsSetupPanelTest extends TestCase {
	use FakeGoogle;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpFakeGoogle();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'wp_print_inline_script_tag' )->justReturn( '' );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( (array) $args ) );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => number_format( (float) $n ) );
		Functions\when( 'human_time_diff' )->justReturn( '1 min' );
		Functions\when( 'sanitize_html_class' )->returnArg( 1 );
	}

	private function panel( string $method ): string {
		$render = new \ReflectionMethod( SettingsPage::class, $method );
		$level  = ob_get_level();
		ob_start();
		try {
			$render->invoke( new SettingsPage( new Options() ) );
		} finally {
			$html = '';
			while ( ob_get_level() > $level ) {
				$html = (string) ob_get_clean() . $html;
			}
		}
		return $html;
	}

	public function testTheServiceAccountStepsFoldAwayOnceTheConnectionIsProven(): void {
		$this->assertStringContainsString( '<details class="pa-setup-steps" open><summary>', $this->panel( 'serviceAccountSetup' ), 'Set up, not yet proven: open.' );
		$this->options[ Reports::VERIFIED_OPTION ] = ( new Reports( new Options() ) )->accessFingerprint();
		$this->assertStringContainsString( '<details class="pa-setup-steps"><summary>', $this->panel( 'serviceAccountSetup' ), 'Proven: folded away.' );
		$this->options[ Options::OPTION ]['reporting']['enabled'] = false;
		$this->assertStringContainsString( '<details class="pa-setup-steps" open><summary>', $this->panel( 'serviceAccountSetup' ), 'Reporting off: open again.' );
	}

	public function testTheOAuthStepsFoldAwayOnceConnected(): void {
		$this->assertStringContainsString( '<details class="pa-setup-steps" open><summary>', $this->panel( 'oauthRows' ), 'Not connected: open.' );
		$this->options[ OAuthAuth::TOKENS_OPTION ] = [ 'refresh_token' => 'r', 'connected_at' => time() ];
		$this->assertStringContainsString( '<details class="pa-setup-steps"><summary>', $this->panel( 'oauthRows' ), 'Connected: folded away.' );
	}
}
