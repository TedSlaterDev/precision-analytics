<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reporting;

use OrchardGrove\PrecisionAnalytics\Counter\AdBlockStore;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;
use OrchardGrove\PrecisionAnalytics\Reader\Trending;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job that refreshes the cached GA4 reports on a schedule, so front-end
 * surfaces never call the API. The custom interval comes from the
 * reporting.sync_interval option (floored at 5 minutes to respect API quotas).
 */
final class Sync {

	public const HOOK     = 'precision_analytics_sync';
	public const SCHEDULE = 'precision_analytics_interval';

	/** The live-views tally (LiveTally): every 5 minutes, inside Realtime's 30-minute window even when cron runs late. */
	public const TALLY_HOOK     = 'precision_analytics_live_tally';
	public const TALLY_SCHEDULE = 'precision_analytics_five_minutes';

	public function __construct( private Options $options ) {}

	public function register(): void {
		add_filter( 'cron_schedules', [ self::class, 'addSchedule' ] );
		add_action( self::HOOK, [ $this, 'run' ] );
		add_action( self::TALLY_HOOK, [ $this, 'tally' ] );
	}

	public function run(): void {
		( new Reports( $this->options ) )->syncAll();
	}

	/** Also refreshes what's trending (reader features) and prunes the site view counter's old hours and the ad-block tally's old days, once a day. */
	public function tally(): void {
		$reports = new Reports( $this->options );
		( new LiveTally( $reports, new Explorer( $this->options, $reports ) ) )->maybePoll();
		if ( $this->options->bool( 'reader.enabled' ) && class_exists( Trending::class ) ) {
			( new Trending( $this->options ) )->refresh();
		}
		if ( class_exists( CounterStore::class ) ) {
			CounterStore::maybePrune();
		}
		if ( class_exists( AdBlockStore::class ) ) {
			AdBlockStore::maybePrune();
		}
	}

	/**
	 * @param array<string,array{interval:int,display:string}> $schedules
	 * @return array<string,array{interval:int,display:string}>
	 */
	public static function addSchedule( array $schedules ): array {
		$interval = max( 300, ( new Options() )->int( 'reporting.sync_interval', 900 ) );

		// `cron_schedules` can fire before `init` (e.g. wp_schedule_event() during
		// boot), where translating would trip WP 6.7+'s just-in-time notice —
		// so only translate once init has run; the label is admin-only anyway.
		$label = 'Precision Analytics sync interval';
		if ( did_action( 'init' ) ) {
			$label = __( 'Precision Analytics sync interval', 'precision-analytics' );
		}

		$schedules[ self::SCHEDULE ]       = [
			'interval' => $interval,
			'display'  => $label,
		];
		$schedules[ self::TALLY_SCHEDULE ] = [
			'interval' => 300,
			'display'  => did_action( 'init' ) ? __( 'Every 5 minutes (Precision Analytics)', 'precision-analytics' ) : 'Every 5 minutes (Precision Analytics)',
		];
		return $schedules;
	}

	public static function ensureScheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
		if ( ! wp_next_scheduled( self::TALLY_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::TALLY_SCHEDULE, self::TALLY_HOOK );
		}
	}

	public static function reschedule(): void {
		self::clear();
		self::ensureScheduled();
	}

	public static function clear(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::TALLY_HOOK );
	}
}
