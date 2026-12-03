<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics;

use OrchardGrove\PrecisionAnalytics\Clicks\Clicks;
use OrchardGrove\PrecisionAnalytics\Clicks\ReportPage;
use OrchardGrove\PrecisionAnalytics\Clicks\Store;
use OrchardGrove\PrecisionAnalytics\Cli\Commands;
use OrchardGrove\PrecisionAnalytics\Counter\AdBlockStore;
use OrchardGrove\PrecisionAnalytics\Counter\Counter;
use OrchardGrove\PrecisionAnalytics\Counter\ViewCount;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Reader\NowEndpoint;
use OrchardGrove\PrecisionAnalytics\Reader\Reader;
use OrchardGrove\PrecisionAnalytics\Reporting\Cache;
use OrchardGrove\PrecisionAnalytics\Reporting\Auth\ServiceAccountKey;
use OrchardGrove\PrecisionAnalytics\Reporting\Reporting;
use OrchardGrove\PrecisionAnalytics\Reporting\Sync;
use OrchardGrove\PrecisionAnalytics\Settings\Options;
use OrchardGrove\PrecisionAnalytics\Settings\SettingsPage;
use OrchardGrove\PrecisionAnalytics\Support\FrontScripts;
use OrchardGrove\PrecisionAnalytics\Tracking\Events;
use OrchardGrove\PrecisionAnalytics\Tracking\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin container. Boots the enabled modules; a disabled module is never
 * constructed and registers no hooks.
 */
final class Plugin {

	private const VERSION_OPTION = 'precision_analytics_version';

	private static ?self $instance = null;

	private Options $options;
	private bool $booted = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->options = new Options();
	}

	public function options(): Options {
		return $this->options;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// WordPress 6.7+ wants textdomains loaded on `init` or later.
		add_action(
			'init',
			static function (): void {
				load_plugin_textdomain( 'precision-analytics', false, dirname( PRECISION_ANALYTICS_BASENAME ) . '/languages' );
			}
		);

		$o = $this->options;

		/** @var ModuleInterface[] $modules */
		$modules = [
			new Tracking( $o ),
			new Reporting( $o ),
		];

		if ( $o->bool( 'events.enabled' ) || $o->bool( 'events.scroll_depth' ) ) {
			$modules[] = new Events( $o );
		}

		if ( $o->bool( 'clicks.enabled' ) ) {
			$modules[] = new Clicks( $o );
		}

		if ( class_exists( ViewCount::class ) ) { // [pa_views]: always registered, so it never prints as text (empty with the counter off).
			$modules[] = new ViewCount( $o );
		}

		if ( $o->bool( 'counter.enabled' ) && class_exists( Counter::class ) ) { // Absent mid-upload.
			$modules[] = new Counter( $o );
		}

		if ( $o->bool( 'reader.enabled' ) && class_exists( Reader::class ) ) {
			$modules[] = new Reader( $o );
		} elseif ( class_exists( Reader::class ) ) {
			// Off: keep the widget registered (WordPress drops an unregistered
			// widget from its sidebar) and the shortcodes (or they print as
			// text); all three print nothing.
			add_action( 'widgets_init', [ Reader::class, 'registerWidget' ] );
			add_shortcode( 'pa_trending', '__return_empty_string' );
			add_shortcode( 'pa_author_most_read', '__return_empty_string' );
			// …and /now, for pages cached while they were on: an empty answer caches keep, not an uncached 404.
			if ( method_exists( NowEndpoint::class, 'routeOff' ) ) { // Absent while an upload is still copying files.
				add_action( 'rest_api_init', [ NowEndpoint::class, 'routeOff' ] );
			}
		}

		if ( is_admin() ) {
			if ( class_exists( FrontScripts::class ) ) { // Absent mid-upload.
				FrontScripts::register();
			}
			$modules[] = new SettingsPage( $o );
			if ( class_exists( ReportPage::class ) ) { // Absent mid-upload; never fatal for it.
				$modules[] = new ReportPage( $o ); // Always available, so past data stays readable when tracking is off.
			}
		}

		foreach ( $modules as $module ) {
			$module->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Commands::register();
		}

		// Seal a plain service-account key saved before 0.7.0 — by its state, not
		// by the version bump (a half-finished upload can record the new version
		// without this ever running). On init: checking a key can build a
		// translated error (WP 6.7 notice). Admin and cron requests only;
		// sealLegacy() returns at once for an empty, sealed or known-bad value.
		// class_exists: the class is new in 0.7.0, and an upload still copying
		// files may not have it yet (that must not break wp-admin).
		$seal = static function (): void {
			if ( ( is_admin() || wp_doing_cron() ) && function_exists( 'sodium_crypto_secretbox' ) && class_exists( ServiceAccountKey::class ) ) {
				ServiceAccountKey::sealLegacy();
			}
		};
		if ( did_action( 'init' ) ) {
			$seal();
		} else {
			add_action( 'init', $seal );
		}

		// The scripts printed into pages changed: tell administrators to purge the page cache (none on
		// a fresh install). By state, on any request, like the seal above.
		$was = get_option( self::VERSION_OPTION );
		if ( class_exists( FrontScripts::class ) ) {
			FrontScripts::check( false === $was );
		}

		// On version change, keep the sync schedule current (interval may have
		// changed) and drop the synced report cache (the cron re-warms it within
		// one interval). Explorer's copies carry the version in their keys.
		if ( $was !== PRECISION_ANALYTICS_VERSION ) {
			update_option( self::VERSION_OPTION, PRECISION_ANALYTICS_VERSION );
			Sync::reschedule();
			Cache::clear();
			if ( $o->bool( 'clicks.enabled' ) ) {
				Store::maybeInstall(); // Schema upgrades for the clicks table.
			}
			if ( $o->bool( 'counter.enabled' ) && class_exists( CounterStore::class ) ) {
				CounterStore::maybeInstall();
			}
			if ( $o->bool( 'counter.enabled' ) && $o->bool( 'counter.adblock' ) && class_exists( AdBlockStore::class ) ) {
				AdBlockStore::maybeInstall();
			}
		}
	}

	public static function activate(): void {
		$options = new Options();
		$options->seedDefaults();
		if ( $options->bool( 'clicks.enabled' ) ) {
			Store::maybeInstall();
		}
		if ( $options->bool( 'counter.enabled' ) ) {
			CounterStore::maybeInstall();
			if ( $options->bool( 'counter.adblock' ) ) {
				AdBlockStore::maybeInstall();
			}
		}
		// Register the custom schedule inline so wp_schedule_event() accepts it
		// regardless of hook order during the activation request.
		add_filter( 'cron_schedules', [ Sync::class, 'addSchedule' ] );
		Sync::ensureScheduled();
	}

	public static function deactivate(): void {
		Sync::clear();
	}
}
