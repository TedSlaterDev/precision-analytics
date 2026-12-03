<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Support\FrontScripts;

/**
 * After an update that changed the scripts printed into pages,
 * administrators are told to purge the page cache, with the share of
 * counted views still coming from older cached pages; the notice clears
 * itself once a full hour came from new pages only.
 */
final class FrontScriptsTest extends TestCase {

	/** @var array<string,mixed> */
	private array $stored = [];

	/** @var array<string,int> Endpoint counters by key. */
	private array $counters = [];

	private bool $admin = true;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->stored[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->stored[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'current_user_can' )->alias( fn() => $this->admin );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_nonce_url' )->alias( static fn( $url ) => $url . '&_wpnonce=n' );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		Functions\when( 'get_transient' )->alias( fn( $name ) => isset( $this->counters[ $name ] ) ? [ 'n' => $this->counters[ $name ], 'until' => time() + 3600 ] : false );
	}

	private function counted( int $hour, int $current, int $older ): void {
		$this->counters[ 'precision_analytics_pa_sv_' . $hour . '_new' ] = $current;
		$this->counters[ 'precision_analytics_pa_sv_' . $hour . '_old' ] = $older;
	}

	private function notice(): string {
		ob_start();
		FrontScripts::notice();
		return (string) ob_get_clean();
	}

	public function testAnUpdateThatChangedTheScriptsStartsTheNoticeAFreshInstallDoesnt(): void {
		FrontScripts::check( true );
		$this->assertSame( [ 'v' => FrontScripts::VERSION, 'since' => 0 ], $this->stored[ FrontScripts::OPTION ], 'A fresh install has no older pages cached.' );
		$this->assertSame( 0, FrontScripts::since() );

		$this->stored = [];
		FrontScripts::check( false );
		$this->assertEqualsWithDelta( time(), FrontScripts::since(), 2, 'Updated from a version without the option: the scripts changed.' );

		$this->stored[ FrontScripts::OPTION ] = [ 'v' => FrontScripts::VERSION, 'since' => 0 ];
		FrontScripts::check( false );
		$this->assertSame( 0, FrontScripts::since(), 'Same scripts: an update that changed none of them says nothing.' );

		$this->stored[ FrontScripts::OPTION ] = [ 'v' => FrontScripts::VERSION - 1, 'since' => 0 ];
		FrontScripts::check( false );
		$this->assertGreaterThan( 0, FrontScripts::since() );
		$this->assertSame( 0, FrontScripts::since( time() + FrontScripts::NOTICE_DAYS * 86400 ), 'It goes after a few days whatever happens.' );
	}

	public function testTheNoticeSaysHowManyViewsStillComeFromOlderPagesAndClearsOnceNoneDo(): void {
		$this->stored[ FrontScripts::OPTION ] = [ 'v' => FrontScripts::VERSION, 'since' => time() - 5 * 3600 ];
		$hour                                 = CounterStore::hourOf( time() );
		$this->counted( $hour - 3600, 300, 100 );
		$this->counted( $hour, 90, 10 );
		$html = $this->notice();
		$this->assertStringContainsString( 'purge the page cache', $html );
		$this->assertStringContainsString( 'Over the last two hours, 22% of the 500 views the site view counter took came from pages cached before the update.', $html );
		$this->assertStringContainsString( 'admin-post.php?action=precision_analytics_purge_notice&_wpnonce=n', $html, 'Dismissed with a nonce.' );

		$this->admin = false;
		$this->assertSame( '', $this->notice(), 'Administrators only.' );
		$this->admin = true;

		// A full hour of new pages only, and none since: the notice clears itself.
		$this->counted( $hour - 3600, 400, 0 );
		$this->counted( $hour, 50, 0 );
		$this->assertSame( '', $this->notice() );
		$this->assertSame( 0, FrontScripts::since() );
	}

	public function testTheNoticeStaysUntilAFullHourIsCleanAndSaysNothingItCantKnow(): void {
		$this->stored[ FrontScripts::OPTION ] = [ 'v' => FrontScripts::VERSION, 'since' => time() - 5 * 3600 ];
		$hour                                 = CounterStore::hourOf( time() );
		$this->counted( $hour - 3600, 400, 0 );
		$this->counted( $hour, 50, 1 );
		$this->assertStringContainsString( 'purge the page cache', $this->notice(), 'One older page this hour: not yet.' );

		$this->counted( $hour - 3600, FrontScripts::CLEAR_MIN - 1, 0 );
		$this->counted( $hour, 0, 0 );
		$this->assertStringContainsString( 'purge the page cache', $this->notice(), 'Too few views to tell (a small site, or the counter off): it stays until dismissed or a few days pass.' );

		$this->counted( $hour - 3600, 0, 0 );
		$this->assertStringNotContainsString( 'Over the last two hours', $this->notice(), 'No views counted: no share to give.' );

		$this->assertSame( [ 'views' => 30, 'older' => 3, 'clear' => false ], FrontScripts::mix( [ 'current' => 20, 'older' => 3 ], [ 'current' => 7, 'older' => 0 ] ) );
		$this->assertTrue( FrontScripts::mix( [ 'current' => FrontScripts::CLEAR_MIN, 'older' => 0 ], [ 'current' => 0, 'older' => 0 ] )['clear'] );
	}
}
