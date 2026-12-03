<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\PrecisionAnalytics\Plugin;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountKey;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

/**
 * What the update does to a live site's data: a plain service-account key
 * from before 0.7.0 is sealed whenever it is found (not only when a version
 * change is noticed — a half-finished upload can record the new version
 * without running that), and uninstall clears the fixed-name transients
 * through the API, so a persistent object cache loses the access token too.
 */
final class UpgradeSafetyTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	/** @var string[] */
	private array $deleted = [];

	private function plainKey(): string {
		$pair = openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
		openssl_pkey_export( $pair, $pem );
		return (string) json_encode(
			[
				'type'           => 'service_account',
				'project_id'     => 'p',
				'private_key_id' => 'k1',
				'private_key'    => $pem,
				'client_email'   => 'pa@p.iam.gserviceaccount.com',
			]
		);
	}

	public function testAPlainKeyIsSealedEvenWhenTheVersionAlreadyMatches(): void {
		$this->store = [
			Options::OPTION                 => [ 'reporting' => [ 'service_account_json' => $this->plainKey() ] ],
			'precision_analytics_version'   => PRECISION_ANALYTICS_VERSION, // Recorded by the old boot mid-upload.
		];
		$cleared     = 0;
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->store[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'did_action' )->justReturn( 1 ); // After init: sealing runs straight away.
		Functions\when( 'add_shortcode' )->justReturn( null );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->alias( static function () use ( &$cleared ) {
			++$cleared;
			return 0;
		} );
		Functions\when( 'delete_option' )->justReturn( true );
		if ( ! defined( 'PRECISION_ANALYTICS_BASENAME' ) ) {
			define( 'PRECISION_ANALYTICS_BASENAME', 'precision-analytics/precision-analytics.php' );
		}
		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );

		Plugin::instance()->boot();

		$stored = $this->store[ Options::OPTION ]['reporting']['service_account_json'];
		$this->assertStringStartsWith( ServiceAccountKey::SEALED_PREFIX, $stored );
		$this->assertSame( 0, $cleared, 'No version change: the cron schedule was left alone.' );
		$this->assertFalse( ServiceAccountKey::sealLegacy(), 'Sealed once; nothing left to do.' );
	}

	public function testAnUpdateStartsThePurgeNoticeAFreshInstallDoesnt(): void {
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->store[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'add_shortcode' )->justReturn( null );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'delete_option' )->justReturn( true );
		if ( ! defined( 'PRECISION_ANALYTICS_BASENAME' ) ) {
			define( 'PRECISION_ANALYTICS_BASENAME', 'precision-analytics/precision-analytics.php' );
		}
		$option = \OrchardGrove\PrecisionAnalytics\Support\FrontScripts::OPTION;
		foreach ( [ 'a fresh install' => [ [], false ], 'an update' => [ [ 'precision_analytics_version' => '0.10.6' ], true ] ] as $case => [ $store, $notice ] ) {
			$this->store = $store;
			( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
			Plugin::instance()->boot();
			$this->assertSame( \OrchardGrove\PrecisionAnalytics\Support\FrontScripts::VERSION, $this->store[ $option ]['v'] ?? null, $case );
			$this->assertSame( $notice, ( $this->store[ $option ]['since'] ?? 0 ) > 0, $case );
		}
	}

	public function testUninstallClearsTheAccessTokenFromAnyObjectCache(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'precision-analytics/precision-analytics.php' );
		}
		$this->deleted = [];
		Functions\when( 'get_option' )->justReturn( [ 'advanced' => [ 'delete_data_on_uninstall' => true ] ] );
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				$this->deleted[] = 'option:' . $name;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				$this->deleted[] = 'transient:' . $name;
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		$GLOBALS['wpdb'] = new class() {
			public string $prefix  = 'wp_';
			public string $options = 'wp_options';
			public function query( string $sql ): int {
				return 0;
			}
			public function prepare( string $sql, ...$args ): string {
				return $sql;
			}
			public function esc_like( string $text ): string {
				return $text;
			}
		};
		include __DIR__ . '/../uninstall.php';
		unset( $GLOBALS['wpdb'] );

		foreach ( [ 'precision_analytics_token', 'precision_analytics_oauth_token', 'precision_analytics_oauth_state', 'precision_analytics_recent_titles', 'precision_analytics_notice' ] as $name ) {
			$this->assertContains( 'transient:' . $name, $this->deleted, $name );
		}
		foreach ( [ 'precision_analytics_summary_read', 'precision_analytics_unsealable', 'precision_analytics_property_tz', 'precision_analytics_reporting_verified', \OrchardGrove\PrecisionAnalytics\Reader\Trending::SOURCES_OPTION, \OrchardGrove\PrecisionAnalytics\Reporting\LiveTally::OPTION, \OrchardGrove\PrecisionAnalytics\Support\FrontScripts::OPTION ] as $name ) {
			$this->assertContains( 'option:' . $name, $this->deleted, $name );
		}
	}

	public function testUninstallingALeftoverCopyKeepsTheDataTheActiveCopyUses(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'precision-analytics/precision-analytics.php' );
		}
		foreach ( [ [ 'precision-analytics-old/precision-analytics.php' ], [ WP_UNINSTALL_PLUGIN, 'other/other.php' ], 'network' ] as $active ) {
			$this->deleted = [];
			Functions\when( 'is_multisite' )->justReturn( 'network' === $active );
			Functions\when( 'get_site_option' )->justReturn( [ 'precision-analytics-old/precision-analytics.php' => time() ] );
			Functions\when( 'get_option' )->alias( static fn( $name ) => 'active_plugins' === $name ? ( 'network' === $active ? [] : $active ) : [ 'advanced' => [ 'delete_data_on_uninstall' => true ] ] );
			Functions\when( 'delete_option' )->alias(
				function ( $name ) {
					$this->deleted[] = $name;
					return true;
				}
			);
			Functions\when( 'delete_transient' )->justReturn( true );
			Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
			$GLOBALS['wpdb'] = new class() {
				public string $prefix  = 'wp_';
				public string $options = 'wp_options';
				public function query( string $sql ): int {
					return 0;
				}
				public function prepare( string $sql, ...$args ): string {
					return $sql;
				}
				public function esc_like( string $text ): string {
					return $text;
				}
			};
			include __DIR__ . '/../uninstall.php';
			unset( $GLOBALS['wpdb'] );
			if ( 'network' === $active || 'precision-analytics-old/precision-analytics.php' === $active[0] ) {
				$this->assertSame( [], $this->deleted, 'Another copy is active (on this site or network-wide): its settings and key stay.' );
			} else {
				$this->assertContains( 'precision_analytics', $this->deleted, 'No other copy: the opted-in clean-up runs.' );
			}
		}
	}
}
