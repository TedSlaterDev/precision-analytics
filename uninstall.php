<?php
/**
 * Uninstall handler. Only deletes data when the user opted in via the
 * "Delete all plugin data when the plugin is deleted" setting.
 *
 * @package OrchardGrove\PrecisionAnalytics
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Another copy of the plugin still active (e.g. an old folder left beside the
// new one after a manual update): its data is in use, so keep it.
$precision_analytics_actives = (array) get_option( 'active_plugins', [] );
if ( function_exists( 'is_multisite' ) && is_multisite() ) {
	$precision_analytics_actives = array_merge( $precision_analytics_actives, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
}
foreach ( $precision_analytics_actives as $precision_analytics_active ) {
	if ( is_string( $precision_analytics_active ) && str_ends_with( $precision_analytics_active, '/precision-analytics.php' ) && WP_UNINSTALL_PLUGIN !== $precision_analytics_active ) {
		return;
	}
}

$precision_analytics_option = get_option( 'precision_analytics', [] );

if ( ! is_array( $precision_analytics_option ) || empty( $precision_analytics_option['advanced']['delete_data_on_uninstall'] ) ) {
	return;
}

delete_option( 'precision_analytics' );
delete_option( 'precision_analytics_version' );
delete_option( 'precision_analytics_reports' );
delete_option( 'precision_analytics_signatures' );
delete_option( 'precision_analytics_oauth' );
delete_option( 'precision_analytics_clicks_db' );
delete_option( 'precision_analytics_reporting_verified' );
delete_option( 'precision_analytics_summary_read' );
delete_option( 'precision_analytics_unsealable' );
delete_option( 'precision_analytics_property_tz' );
delete_option( 'precision_analytics_live_tally' );
delete_option( 'precision_analytics_counter_db' );
delete_option( 'precision_analytics_counter_pruned' );
delete_option( 'precision_analytics_views_imported' );
delete_option( 'precision_analytics_adblock_db' );
delete_option( 'precision_analytics_adblock_pruned' );
delete_option( 'precision_analytics_views_extra' );
delete_option( 'precision_analytics_trending' );
delete_option( 'precision_analytics_box_sources' ); // The box lists pages show (Trending::SOURCES_OPTION).
delete_option( 'precision_analytics_reading' );
delete_option( 'precision_analytics_front_scripts' ); // The purge notice's state (Support\FrontScripts::OPTION).
delete_option( 'widget_pa_trending' ); // The Trending Now widget's settings.

wp_clear_scheduled_hook( 'precision_analytics_sync' );
wp_clear_scheduled_hook( 'precision_analytics_live_tally' );

global $wpdb;

// Click-tracking totals (Clicks report).
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}pa_clicks, {$wpdb->prefix}pa_views" ); // phpcs:ignore WordPress.DB

// The site view counter's hourly counts and all-time totals.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}pa_pageviews, {$wpdb->prefix}pa_view_totals" ); // phpcs:ignore WordPress.DB

// The ad-block measurement's daily tally.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}pa_adblock" ); // phpcs:ignore WordPress.DB

// The fixed-name transients by API too: with a persistent object cache (Redis)
// they live there, not in wp_options — the access token above all. Report
// copies have hashed names; in an object cache they expire within a day.
foreach ( [ 'precision_analytics_token', 'precision_analytics_oauth_token', 'precision_analytics_oauth_state', 'precision_analytics_recent_titles', 'precision_analytics_notice', 'precision_analytics_reading_lock' ] as $precision_analytics_transient ) {
	delete_transient( $precision_analytics_transient );
}

// Drop cached GA4 report payloads and the access token (stored as transients).
$precision_analytics_like = $wpdb->esc_like( '_transient_precision_analytics_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $precision_analytics_like ) ); // phpcs:ignore WordPress.DB
$precision_analytics_like = $wpdb->esc_like( '_transient_timeout_precision_analytics_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $precision_analytics_like ) ); // phpcs:ignore WordPress.DB
