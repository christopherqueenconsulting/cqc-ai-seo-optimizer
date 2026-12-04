<?php
/**
 * Plugin Name:       CQC Yoast SEO Optimizer
 * Plugin URI:        https://christopherqueenconsulting.com/
 * Description:        Finds posts Yoast SEO rates "ok" and uses an LLM (OpenAI / OpenRouter / Anthropic) to improve meta description, SEO title, focus keyphrase, image alt text, and body content. Changes are saved as drafts/revisions so the live post is never touched until you approve. Includes a background "optimize everything" queue, bulk apply/discard of the review queue, per-run apply mode, on-save and cron catch-up, and a DB table that tracks what has already been processed to avoid duplicate work.
 * x-release-please-start-version
 * Version:           1.5.0
 * x-release-please-end
 * Author:            Christopher Queen Consulting
 * Author URI:        https://christopherqueenconsulting.com/
 * License:           GPL-2.0-or-later
 * Text Domain:       cqc-yoast-optimizer
 * Requires PHP:      7.4
 * Requires at least: 5.8
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

// x-release-please-start-version.
define( 'CQC_YO_VERSION', '1.5.0' );
// x-release-please-end.
define( 'CQC_YO_FILE', __FILE__ );
define( 'CQC_YO_PATH', plugin_dir_path( __FILE__ ) );
define( 'CQC_YO_URL', plugin_dir_url( __FILE__ ) );
define( 'CQC_YO_BASENAME', plugin_basename( __FILE__ ) );

// Option / meta keys used throughout the plugin.
define( 'CQC_YO_OPTION_KEY', 'cqc_yo_settings' );
define( 'CQC_YO_CRON_HOOK', 'cqc_yo_cron_scan' );
define( 'CQC_YO_TABLE', 'cqc_yo_tracking' );
define( 'CQC_YO_RUN_OPTION', 'cqc_yo_run' );

/**
 * Simple include-based loader. Files are small and explicit so the load order
 * is predictable and easy to audit.
 */
require_once CQC_YO_PATH . 'includes/class-cqc-yo-db.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-settings.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-slop-guard.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-yoast-reader.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-yoast-writer.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-llm-client.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-optimizer.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-queue.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-cron.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-admin.php';
require_once CQC_YO_PATH . 'includes/class-cqc-yo-plugin.php';

/**
 * Activation: create the tracking table and schedule cron.
 */
function cqc_yo_activate() {
	CQC_YO_DB::install();

	if ( ! wp_next_scheduled( CQC_YO_CRON_HOOK ) ) {
		$settings   = CQC_YO_Settings::get();
		$recurrence = isset( $settings['cron_recurrence'] ) ? $settings['cron_recurrence'] : 'daily';
		wp_schedule_event( time() + 300, $recurrence, CQC_YO_CRON_HOOK );
	}
}
register_activation_hook( __FILE__, 'cqc_yo_activate' );

/**
 * Deactivation: clear the scheduled cron. The tracking table is kept so history
 * survives a deactivate/reactivate cycle. It is removed only on uninstall.
 */
function cqc_yo_deactivate() {
	$timestamp = wp_next_scheduled( CQC_YO_CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, CQC_YO_CRON_HOOK );
	}
	wp_clear_scheduled_hook( CQC_YO_CRON_HOOK );
}
register_deactivation_hook( __FILE__, 'cqc_yo_deactivate' );

/**
 * Boot the plugin once all plugins are loaded (so we can detect Yoast).
 */
function cqc_yo_boot() {
	CQC_YO_Plugin::instance()->init();
}
add_action( 'plugins_loaded', 'cqc_yo_boot' );
