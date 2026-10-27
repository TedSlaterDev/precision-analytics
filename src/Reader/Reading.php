<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use OrchardGrove\PrecisionAnalytics\Reporting\Explorer;
use OrchardGrove\PrecisionAnalytics\Reporting\Reports;
use OrchardGrove\PrecisionAnalytics\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * "1,200+ reading now": readers on each post in the last five minutes,
 * from Google's live (Realtime) report.
 *
 * Realtime knows pages only by title, so titles are matched to posts the
 * way Live does it. Asked at most once a minute, site-wide, by the first
 * reader request after the copy goes stale (after that request's response
 * is sent); every reader then reads the stored copy.
 *
 * Honest by construction: real counts only, always rounded DOWN (340+,
 * 1,200+, 12,000+), shown only from a set minimum and only while the copy
 * is at most three minutes old, never ticking. Off while GA4 sampling is
 * on (Google would see only part of the readers).
 */
final class Reading {

	public const OPTION = 'precision_analytics_reading';

	/** Seconds a copy is used before the next request asks Google again. */
	public const FRESH = 60;

	/** Seconds after which a copy is not shown at all. */
	public const MAX_AGE = 180;

	public function __construct(
		private Options $options,
		private Reports $reports,
		private Explorer $explorer
	) {}

	public function enabled(): bool {
		return $this->options->bool( 'reader.reading_enabled' ) && $this->reports->isConfigured() && '' === $this->explorer->samplingNote();
	}

	/**
	 * Whether the stored copy is due for a refresh: FRESH old (less a few
	 * seconds, so each minute's first request refreshes), and not while
	 * backing off after Google failed (1, 2, 4… minutes, up to 15).
	 */
	public function stale( ?int $now = null, bool $fresh = false ): bool {
		$now   = $now ?? time();
		$state = $fresh ? self::readFresh() : self::read();
		$fails = (int) ( $state['fails'] ?? 0 );
		if ( $fails > 0 && $now - (int) ( $state['failed'] ?? 0 ) < min( 900, 60 * ( 2 ** min( 4, $fails - 1 ) ) ) ) {
			return false;
		}
		return $now - (int) ( $state['at'] ?? 0 ) >= self::FRESH - 5;
	}

	/** Ask Realtime for readers per title over the last five minutes and store them by post. One at a time. */
	public function refresh( ?int $now = null ): bool {
		$now = $now ?? time(); // When the counts were asked for, so their age is honest.
		if ( ! $this->enabled() || ! self::lock() ) {
			return false;
		}
		try {
			if ( ! $this->stale( $now, true ) ) {
				return false; // Another request refreshed it while this one waited.
			}
			$response = $this->reports->client()->runRealtimeReport(
				[
					'dimensions'   => [ [ 'name' => 'unifiedScreenName' ] ],
					'metrics'      => [ [ 'name' => 'activeUsers' ] ],
					'minuteRanges' => [ [ 'startMinutesAgo' => 4, 'endMinutesAgo' => 0 ] ],
					'orderBys'     => [ [ 'metric' => [ 'metricName' => 'activeUsers' ], 'desc' => true ] ],
					'limit'        => 100,
				]
			);
			if ( is_wp_error( $response ) ) {
				$state = self::read();
				update_option( self::OPTION, [ 'failed' => time(), 'fails' => (int) ( $state['fails'] ?? 0 ) + 1 ] + $state, false );
				return false;
			}
			$rows = [];
			foreach ( is_array( $response['rows'] ?? null ) ? $response['rows'] : [] as $row ) {
				$title = (string) ( $row['dimensionValues'][0]['value'] ?? '' );
				if ( '' !== $title ) {
					$rows[ $title ] = ( $rows[ $title ] ?? 0 ) + (int) ( $row['metricValues'][0]['value'] ?? 0 );
				}
			}
			$posts = [];
			foreach ( $this->explorer->postsForTitles( array_keys( $rows ) ) as $title => $id ) {
				$posts[ (int) $id ] = ( $posts[ (int) $id ] ?? 0 ) + $rows[ $title ];
			}
			update_option( self::OPTION, [ 'at' => $now, 'posts' => $posts ], false );
			return true;
		} finally {
			self::unlock();
		}
	}

	/**
	 * The labels to show ("1,200+ reading now"), for these posts, from the
	 * stored copy: only posts at or above the minimum, and nothing at all
	 * when the copy is too old or the feature is off.
	 *
	 * @param int[] $post_ids
	 * @return array<int,string> post ID => label
	 */
	public function labels( array $post_ids, ?int $now = null ): array {
		$state = self::read();
		if ( ! $this->enabled() || ( $now ?? time() ) - (int) ( $state['at'] ?? 0 ) > self::MAX_AGE ) {
			return [];
		}
		$min = max( 10, $this->options->int( 'reader.reading_min', 100 ) ); // Rounded down to tens, fewer than 10 would read "0+".
		$out = [];
		foreach ( $post_ids as $id ) {
			$readers = (int) ( $state['posts'][ $id ] ?? 0 );
			if ( $readers >= $min ) {
				$out[ (int) $id ] = sprintf(
					/* translators: %s: a number of readers, rounded down. */
					__( '%s+ reading now', 'precision-analytics' ),
					number_format_i18n( self::roundDown( $readers ) )
				);
			}
		}
		return $out;
	}

	/** When the stored copy was made (0 if never). */
	public static function at(): int {
		return (int) ( self::read()['at'] ?? 0 );
	}

	/** Round DOWN so a count never overstates: to tens under 1,000, hundreds under 10,000, thousands above. */
	public static function roundDown( int $n ): int {
		$step = $n < 1000 ? 10 : ( $n < 10000 ? 100 : 1000 );
		return intdiv( max( 0, $n ), $step ) * $step;
	}

	/** @return array<string,mixed> */
	private static function read(): array {
		$state = get_option( self::OPTION, [] );
		return is_array( $state ) ? $state : [];
	}

	/** @return array<string,mixed> The stored copy from the database itself, past this request's caches. */
	private static function readFresh(): array {
		global $wpdb;
		$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$state = is_string( $raw ) ? maybe_unserialize( $raw ) : [];
		return is_array( $state ) ? $state : [];
	}

	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( 'reading_lock', 1, 'precision_analytics', 30 );
		}
		if ( false !== get_transient( 'precision_analytics_reading_lock' ) ) {
			return false;
		}
		set_transient( 'precision_analytics_reading_lock', 1, 30 );
		return true;
	}

	private static function unlock(): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( 'reading_lock', 'precision_analytics' );
			return;
		}
		delete_transient( 'precision_analytics_reading_lock' );
	}
}
