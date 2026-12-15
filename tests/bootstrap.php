<?php
/**
 * PHPUnit bootstrap. No WordPress install is loaded: WordPress functions are
 * mocked per test with Brain Monkey, and the few WordPress classes and
 * constants the plugin touches are declared as light stand-ins here.
 *
 * @package CQC_Yoast_Optimizer
 */

// Composer autoload first so Patchwork (via Brain Monkey) can intercept every
// file loaded after it.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Fake WordPress root with an empty upgrade.php so CQC_YO_DB::install() can
// require it. Created in the system temp dir, never inside the repo.
$cqc_yo_wp_root = sys_get_temp_dir() . '/cqc-yo-wp-root-' . md5( __DIR__ ) . '/';
if ( ! is_dir( $cqc_yo_wp_root . 'wp-admin/includes' ) ) {
	mkdir( $cqc_yo_wp_root . 'wp-admin/includes', 0777, true ); // phpcs:ignore
}
if ( ! file_exists( $cqc_yo_wp_root . 'wp-admin/includes/upgrade.php' ) ) {
	file_put_contents( $cqc_yo_wp_root . 'wp-admin/includes/upgrade.php', "<?php\n" ); // phpcs:ignore
}

define( 'ABSPATH', $cqc_yo_wp_root );

// WordPress time constants used by the plugin.
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );

// Constants normally defined by the main plugin file. The main file itself is
// loaded in tests/unit/MainFileTest.php, where the duplicate defines are
// silenced.
define( 'CQC_YO_VERSION', '1.5.0' );
define( 'CQC_YO_FILE', dirname( __DIR__ ) . '/cqc-yoast-optimizer.php' );
define( 'CQC_YO_PATH', dirname( __DIR__ ) . '/' );
define( 'CQC_YO_URL', 'https://example.test/wp-content/plugins/cqc-ai-seo-optimizer/' );
define( 'CQC_YO_BASENAME', 'cqc-ai-seo-optimizer/cqc-yoast-optimizer.php' );
define( 'CQC_YO_OPTION_KEY', 'cqc_yo_settings' );
define( 'CQC_YO_CRON_HOOK', 'cqc_yo_cron_scan' );
define( 'CQC_YO_TABLE', 'cqc_yo_tracking' );
define( 'CQC_YO_RUN_OPTION', 'cqc_yo_run' );

require_once __DIR__ . '/stubs/wordpress.php';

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

require_once __DIR__ . '/unit/TestCase.php';
