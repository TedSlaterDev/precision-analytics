<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Support;

use OrchardGrove\PrecisionAnalytics\Clicks\Endpoint;
use OrchardGrove\PrecisionAnalytics\Counter\Store as CounterStore;

defined( 'ABSPATH' ) || exit;

/**
 * The scripts this plugin prints into pages (the view counter and its
 * ad-block checks, the reader features, [pa_views]) have a version of their
 * own, VERSION, bumped only in a release that changes one of them. A page
 * cache keeps serving pages built with the previous scripts for up to a day
 * after an update, so when VERSION changes administrators see a notice to
 * purge it — with, while the site view counter is on, the share of the
 * views it took in the last two hours that came from those older pages
 * (each counter beacon carries `sv`). The notice clears itself once a full
 * hour of views came from new pages only, or is dismissed; after
 * NOTICE_DAYS it goes anyway.
 *
 * One small autoloaded option holds both the version the site last ran and
 * when the notice began, so a beacon reads it at no cost.
 */
final class FrontScripts {

	/** Bump in any release that changes a script printed into pages. */
	public const VERSION = 3; // 3: 0.11.4's Google tag gateway (the tag loader; the ad-block check finds the tag by id). 2: 0.11.1's Trending Now dates.

	/** ['v' => VERSION last seen, 'since' => when the notice began, 0 = none]. Autoloaded. */
	public const OPTION = 'precision_analytics_front_scripts';

	/** The notice goes after this many days, whatever the counter says. */
	public const NOTICE_DAYS = 3;

	/** A full hour needs this many counted views, none from older pages, to clear the notice. */
	public const CLEAR_MIN = 10;

	private const DISMISS = 'precision_analytics_purge_notice';

	/**
	 * Note a change of VERSION (on any request: by state, so an upload that
	 * recorded the plugin version before this file arrived still gets here).
	 * A fresh install has no cached pages with the old scripts: no notice.
	 */
	public static function check( bool $fresh ): void {
		$stored = get_option( self::OPTION );
		if ( is_array( $stored ) && self::VERSION === (int) ( $stored['v'] ?? 0 ) ) {
			return;
		}
		update_option( self::OPTION, [ 'v' => self::VERSION, 'since' => $fresh ? 0 : time() ], true );
	}

	/** When the notice began, or 0 if it isn't showing (none, dismissed, or past NOTICE_DAYS). */
	public static function since( ?int $now = null ): int {
		$stored = get_option( self::OPTION );
		$since  = is_array( $stored ) ? (int) ( $stored['since'] ?? 0 ) : 0;
		return $since > 0 && ( $now ?? time() ) - $since < self::NOTICE_DAYS * 86400 ? $since : 0;
	}

	/** Whether a counter beacon's `sv` is this version's (a JSON number). */
	public static function isCurrent( mixed $version ): bool {
		return self::VERSION === $version;
	}

	public static function register(): void {
		add_action( 'admin_notices', [ self::class, 'notice' ] );
		add_action( 'admin_post_' . self::DISMISS, [ self::class, 'dismiss' ] );
	}

	/**
	 * The share of counted views from older pages over this hour and the
	 * last, and whether the notice may clear: the last full hour had
	 * CLEAR_MIN views or more and none from older pages, nor has this one.
	 *
	 * @param array{current:int,older:int} $last This hour's counts, then the hour before's.
	 * @param array{current:int,older:int} $now
	 * @return array{views:int,older:int,clear:bool}
	 */
	public static function mix( array $last, array $now ): array {
		return [
			'views' => $last['current'] + $last['older'] + $now['current'] + $now['older'],
			'older' => $last['older'] + $now['older'],
			'clear' => $last['current'] >= self::CLEAR_MIN && 0 === $last['older'] && 0 === $now['older'],
		];
	}

	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$since = self::since();
		if ( 0 === $since ) {
			return;
		}
		$older = '';
		if ( method_exists( Endpoint::class, 'scriptsMix' ) && class_exists( CounterStore::class ) ) { // Absent while an upload is still copying files.
			$hour = CounterStore::hourOf( time() );
			$mix  = self::mix( Endpoint::scriptsMix( $hour - 3600 ), Endpoint::scriptsMix( $hour ) );
			if ( $mix['clear'] && time() - $since > 3600 ) {
				self::end();
				return;
			}
			if ( $mix['views'] > 0 ) {
				$older = sprintf(
					/* translators: 1: a percentage, 2: a number of views. */
					__( 'Over the last two hours, %1$s of the %2$s views the site view counter took came from pages cached before the update.', 'precision-analytics' ),
					number_format_i18n( $mix['older'] / $mix['views'] * 100, 0 ) . '%',
					number_format_i18n( $mix['views'] )
				);
			}
		}
		$dismiss = wp_nonce_url( add_query_arg( [ 'action' => self::DISMISS ], admin_url( 'admin-post.php' ) ), self::DISMISS );
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Precision Analytics: purge the page cache', 'precision-analytics' ) . '</strong></p><p>'
			. esc_html__( 'This update changed the scripts Precision Analytics puts in your pages. Pages your host or CDN cached before it keep running the old ones for up to a day, and the views and ad-block checks from them follow the old rules. Purge the page cache now (your host\'s and your CDN\'s) so every page runs the new version.', 'precision-analytics' )
			. ( '' !== $older ? ' ' . esc_html( $older ) : '' )
			. '</p><p><a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'precision-analytics' ) . '</a></p></div>';
	}

	public static function dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '-1', '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::DISMISS );
		self::end();
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	private static function end(): void {
		update_option( self::OPTION, [ 'v' => self::VERSION, 'since' => 0 ], true );
	}
}
