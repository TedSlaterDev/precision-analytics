<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Counter;

defined( 'ABSPATH' ) || exit;

/**
 * The ad-block measurement's tally (see AdBlock): per day (the site's time
 * zone), device and flag set, how many sampled views reported it. At most
 * 3 × 64 rows a day, whatever the traffic. Shares are ratios of these
 * samples — each stands for the counter's 1 in N views, so the weight
 * cancels. Rows older than KEEP_DAYS are pruned once a day.
 *
 * Increments are single atomic INSERT … ON DUPLICATE KEY UPDATEs.
 */
final class AdBlockStore {

	public const DB_VERSION        = '1';
	public const DB_VERSION_OPTION = 'precision_analytics_adblock_db';

	/** When the last prune ran (not autoloaded). */
	public const PRUNED_OPTION = 'precision_analytics_adblock_pruned';

	/** Days kept: over a year, to compare a month with the same one last year. */
	public const KEEP_DAYS = 400;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pa_adblock';
	}

	/** Create the table when the stored schema version is stale. */
	public static function maybeInstall(): void {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Create the table. dbDelta() can report success without creating
	 * anything, so the version is recorded only once SHOW TABLES finds it.
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				day date NOT NULL,
				device tinyint(3) unsigned NOT NULL,
				flags tinyint(3) unsigned NOT NULL,
				samples int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,device,flags)
			) {$charset};"
		);
		if ( ! self::exists() ) {
			return false;
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		return true;
	}

	public static function exists(): bool {
		global $wpdb;
		$table = self::table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Recreate a missing table. True only if it was missing and now exists. */
	public static function repair(): bool {
		return ! self::exists() && self::install();
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		delete_option( self::DB_VERSION_OPTION );
		delete_option( self::PRUNED_OPTION );
	}

	/** One sampled view's flags (AdBlock::isValid()) on $day (Y-m-d) from $device. False if the write failed. */
	public static function record( string $day, int $device, int $flags ): bool {
		global $wpdb;
		$table = self::table();
		return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (day, device, flags, samples) VALUES (%s, %d, %d, 1) ON DUPLICATE KEY UPDATE samples = samples + 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$day,
				$device,
				$flags
			)
		);
	}

	/**
	 * The rows from $from to $to (Y-m-d, both included), oldest first; null
	 * if they can't be read (no table yet).
	 *
	 * @return array<int,array{day:string,device:int,flags:int,samples:int}>|null
	 */
	public static function rows( string $from, string $to ): ?array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT day, device, flags, samples FROM {$table} WHERE day BETWEEN %s AND %s ORDER BY day", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $rows ) ) {
			return null;
		}
		return array_map(
			static fn( array $r ): array => [
				'day'     => (string) $r['day'],
				'device'  => (int) $r['device'],
				'flags'   => (int) $r['flags'],
				'samples' => (int) $r['samples'],
			],
			$rows
		);
	}

	/**
	 * Drop days older than KEEP_DAYS, at most once a day, in batches so a
	 * long-unpruned table can't hold one big lock.
	 */
	public static function maybePrune( ?int $now = null ): void {
		$now = $now ?? time();
		if ( $now - (int) get_option( self::PRUNED_OPTION, 0 ) < 86400 || ! get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}
		update_option( self::PRUNED_OPTION, $now, false );
		global $wpdb;
		$table  = self::table();
		$cutoff = wp_date( 'Y-m-d', $now - self::KEEP_DAYS * 86400 );
		for ( $i = 0; $i < 20; $i++ ) {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s LIMIT 10000", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			if ( ! is_int( $deleted ) || $deleted < 10000 ) {
				break;
			}
		}
	}
}
