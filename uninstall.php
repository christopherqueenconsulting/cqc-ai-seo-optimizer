<?php
/**
 * Uninstall: remove the tracking table, options, pending meta and scheduled cron.
 * Runs only when the user deletes the plugin from the Plugins screen.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Options.
delete_option( 'cqc_yo_settings' );
delete_option( 'cqc_yo_db_version' );
delete_option( 'cqc_yo_last_cron' );

// Pending-change post meta.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-time uninstall cleanup of the plugin's own data; caching is irrelevant during uninstall.
$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_cqc_yo_pending' ) );

// Tracking table.
$cqc_yo_table = esc_sql( $wpdb->prefix . 'cqc_yo_tracking' );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping the plugin's own table on uninstall; table name is a trusted $wpdb identifier, not bindable via placeholders.
$wpdb->query( "DROP TABLE IF EXISTS {$cqc_yo_table}" );

// Clear cron.
wp_clear_scheduled_hook( 'cqc_yo_cron_scan' );
