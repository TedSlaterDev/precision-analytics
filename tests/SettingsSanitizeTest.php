<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Reporting\Cache;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;

/**
 * Regression: in 0.5.0–0.5.2 the "blank secret = unchanged" guard ran after
 * the merge, so saving the Reporting tab (whose secret field is write-only
 * and always submits blank) erased a stored OAuth client secret.
 */
final class SettingsSanitizeTest extends TestCase {

	/** @param array<string,mixed> $stored */
	private function page( array $stored ): SettingsPage {
		Functions\when( 'get_option' )->justReturn( $stored );
		Functions\when( 'sanitize_textarea_field' )->returnArg( 1 );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		return new SettingsPage( new Options() );
	}

	public function testBlankSecretKeepsTheStoredOne(): void {
		$stored = [ 'reporting' => [ 'oauth_client_id' => 'cid', 'oauth_client_secret' => 'KEEP-ME', 'sync_interval' => 900 ] ];
		$out    = $this->page( $stored )->sanitize( [ 'reporting' => [ 'oauth_client_id' => 'cid', 'oauth_client_secret' => '', 'sync_interval' => 900 ] ] );

		$this->assertSame( 'KEEP-ME', $out['reporting']['oauth_client_secret'] );
	}

	public function testNewSecretReplacesTheStoredOne(): void {
		$stored = [ 'reporting' => [ 'oauth_client_secret' => 'OLD', 'sync_interval' => 900 ] ];
		$out    = $this->page( $stored )->sanitize( [ 'reporting' => [ 'oauth_client_secret' => 'NEW', 'sync_interval' => 900 ] ] );

		$this->assertSame( 'NEW', $out['reporting']['oauth_client_secret'] );
	}

	public function testChangingTheHostFilterDropsCachedReports(): void {
		$deleted = [];
		$page    = $this->page( [ 'reporting' => [ 'host_filter' => true, 'sync_interval' => 900 ] ] );
		Functions\when( 'delete_option' )->alias( static function ( $name ) use ( &$deleted ) {
			$deleted[] = $name;
			return true;
		} );
		$page->sanitize( [ 'reporting' => [ 'host_filter' => '1', 'sync_interval' => 900 ] ] );
		$this->assertNotContains( Cache::OPTION, $deleted, 'Unchanged: the copies stay.' );
		$page->sanitize( [ 'reporting' => [ 'host_filter' => '0', 'sync_interval' => 900 ] ] );
		$this->assertContains( Cache::OPTION, $deleted, 'Counted over different hosts now: old copies go.' );
		$this->assertContains( Reports::TIME_ZONE_OPTION, $deleted, '…and the remembered property clock (the next reply names it again).' );
	}

	public function testTheAiSourceListsAreKeptAsCleanPlainLines(): void {
		$out = $this->page( [] )->sanitize(
			[
				'reporting' => [
					'host_filter' => '1',
					'ai_also'     => " You.com\r\n\r\npoe.com\r\nyou.com\r\n<script>x</script>\r\n" . str_repeat( 'z', 101 ),
					'ai_never'    => "copilot-newsletter\n",
				],
			]
		);
		$this->assertSame( "you.com\npoe.com\n<script>x</script>", $out['reporting']['ai_also'], 'Lower case, no blanks or repeats, no over-long line; markup stays text (escaped on output, matched literally).' );
		$this->assertSame( 'copilot-newsletter', $out['reporting']['ai_never'] );
	}

	public function testClicksSettingsAreSanitizedAndKept(): void {
		$out = $this->page( [] )->sanitize(
			[
				'clicks' => [
					'enabled'         => '0',
					'authors'         => ' promotedpost ',
					'ignore_domains'  => "x.com\nfacebook.com",
					'count_logged_in' => '1',
				],
			]
		);
		$this->assertFalse( $out['clicks']['enabled'] );
		$this->assertSame( ' promotedpost ', $out['clicks']['authors'] ); // Trimmed at read time by Scope::tokens().
		$this->assertSame( "x.com\nfacebook.com", $out['clicks']['ignore_domains'] );
		$this->assertTrue( $out['clicks']['count_logged_in'] );
	}

	public function testAdBlockSettingsAreSanitizedAndKept(): void {
		$out = $this->page( [] )->sanitize( [ 'counter' => [ 'enabled' => '0', 'adblock' => '1', 'adblock_cookie' => 'member=1' ] ] );
		$this->assertTrue( $out['counter']['adblock'] );
		$this->assertSame( 'member=1', $out['counter']['adblock_cookie'] );
		$out = $this->page( [ 'counter' => [ 'adblock' => true, 'adblock_cookie' => 'member=1' ] ] )->sanitize( [ 'counter' => [ 'enabled' => '0', 'adblock' => '0' ] ] );
		$this->assertFalse( $out['counter']['adblock'] );
		$this->assertSame( 'member=1', $out['counter']['adblock_cookie'], 'Not submitted: kept.' );
	}

	public function testABlankOrOutOfRangeCounterRateKeepsTheStoredOne(): void {
		$errors = [];
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => number_format( (float) $n ) );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'add_settings_error' )->alias(
			static function ( $setting, $code, $message ) use ( &$errors ) {
				$errors[] = $message;
			}
		);
		foreach ( [ '77' => 77, '1' => 1, ' 250 ' => 250, '1000' => 1000 ] as $raw => $want ) {
			$out = $this->page( [ 'counter' => [ 'rate' => 50 ] ] )->sanitize( [ 'counter' => [ 'enabled' => '0', 'rate' => (string) $raw ] ] );
			$this->assertSame( $want, $out['counter']['rate'], "input {$raw}" );
			$this->assertFalse( $out['counter']['enabled'] );
		}
		$this->assertSame( [], $errors );
		foreach ( [ '', '0', '-5', '1001', '99999', 'abc', '7.5' ] as $raw ) {
			$out = $this->page( [ 'counter' => [ 'rate' => 50 ] ] )->sanitize( [ 'counter' => [ 'rate' => $raw ] ] );
			$this->assertSame( 50, $out['counter']['rate'], "input '{$raw}' keeps the stored rate — never 1 (every view)" );
		}
		$this->assertCount( 7, $errors );
		$this->assertStringContainsString( 'kept at 1 in 50', $errors[0] );
		$this->assertSame( 100, $this->page( [] )->sanitize( [ 'counter' => [ 'rate' => '' ] ] )['counter']['rate'], 'Nothing stored yet: the default.' );
		$out = $this->page( [ 'counter' => [ 'enabled' => false, 'rate' => 50 ] ] )->sanitize( [ 'counter' => [ 'enabled' => '0' ] ] );
		$this->assertSame( 50, $out['counter']['rate'], 'Saving the switch alone leaves the stored rate as it was.' );
	}

	public function testTheGatewayPathIsOneUnusedWordOrKeepsTheStoredOne(): void {
		$errors = [];
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'add_settings_error' )->alias(
			static function ( $setting, $code, $message ) use ( &$errors ) {
				$errors[] = $message;
			}
		);
		Functions\when( 'get_page_by_path' )->alias( static fn( $slug ) => 'about' === $slug ? (object) [ 'ID' => 2 ] : null );
		Functions\when( 'get_post_types' )->justReturn( [ (object) [ 'rewrite' => [ 'slug' => 'videos/archive' ], 'has_archive' => 'shows' ] ] );
		Functions\when( 'get_taxonomies' )->justReturn( [ (object) [ 'rewrite' => [ 'slug' => 'topic' ] ] ] );
		$stored = [ 'general' => [ 'tag_path' => '/old' ] ];
		foreach ( [ '/metrics' => '/metrics', 'metrics' => '/metrics', ' /m3tr1cs/ ' => '/m3tr1cs', 'https://www.example.com/abcd' => '/abcd', '' => '' ] as $raw => $want ) {
			$this->assertSame( $want, $this->page( $stored )->sanitize( [ 'general' => [ 'tag_path' => $raw ] ] )['general']['tag_path'], "input '{$raw}'" );
		}
		$this->assertSame( [], $errors, 'Blank turns it off without a complaint.' );
		foreach ( [ '/a/b', 'wp-admin', '/tag', '2026', 'me trics', '/about', '/videos', '/shows', '/Topic' ] as $raw ) {
			$this->assertSame( '/old', $this->page( $stored )->sanitize( [ 'general' => [ 'tag_path' => $raw ] ] )['general']['tag_path'], "input '{$raw}' keeps the stored path" );
		}
		$this->assertCount( 9, $errors );
		$this->assertStringContainsString( 'such as /metrics', $errors[0] );
		$this->assertSame( '', $this->page( [] )->sanitize( [ 'general' => [ 'tag_path' => '/feed' ] ] )['general']['tag_path'], 'Nothing stored yet: off.' );
		$this->assertSame( '/old', $this->page( $stored )->sanitize( [ 'general' => [ 'debug_mode' => '0' ] ] )['general']['tag_path'], 'Saving another field leaves it as it was.' );
	}

	public function testBoxPlacementKeepsOnlySelectorCharactersAndKnownPositions(): void {
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		$out = $this->page( [] )->sanitize( [ 'reader' => [ 'author_target' => ' div.gb-container-4b3663bd.author-box ', 'author_where' => 'after', 'box_target' => '<script>x</script>#comments{color:red}', 'box_where' => 'sideways' ] ] );
		$this->assertSame( 'div.gb-container-4b3663bd.author-box', $out['reader']['author_target'] );
		$this->assertSame( 'after', $out['reader']['author_where'] );
		$this->assertSame( 'x#commentscolor:red', $out['reader']['box_target'], 'Tags and braces go.' );
		$this->assertSame( '', $out['reader']['box_where'], 'An unknown position falls back to the default (after the article).' );
	}

	public function testViewSampleRateIsClamped(): void {
		foreach ( [ '10' => 10, '1' => 1, '0' => 0, '-5' => 0, '99999' => 1000, 'abc' => 0 ] as $raw => $want ) {
			$out = $this->page( [] )->sanitize( [ 'clicks' => [ 'view_sample' => (string) $raw ] ] );
			$this->assertSame( $want, $out['clicks']['view_sample'], "input {$raw}" );
		}
	}
}
