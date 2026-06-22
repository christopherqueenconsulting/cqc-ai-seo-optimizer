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
$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_cqc_yo_pending' ) );

// Tracking table.
$table = $wpdb->prefix . 'cqc_yo_tracking';
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

// Clear cron.
wp_clear_scheduled_hook( 'cqc_yo_cron_scan' );
