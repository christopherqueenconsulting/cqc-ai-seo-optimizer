<?php
/**
 * Tests for uninstall.php: everything the plugin stores or schedules is removed.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Functions;

/**
 * The uninstall file is loaded with require (not require_once) so each test
 * runs it again against fresh stubs.
 */
class UninstallTest extends CQC_YO_TestCase {

	/**
	 * Hooks passed to wp_clear_scheduled_hook(), in order.
	 *
	 * @var array
	 */
	private $cleared = array();

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'cqc-ai-seo-optimizer/cqc-yoast-optimizer.php' );
		}
		$this->cleared = array();
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook ) {
				$this->cleared[] = $hook;
				return 0;
			}
		);
		$this->make_wpdb();
	}

	/**
	 * Run uninstall.php.
	 */
	private function run_uninstall() {
		require CQC_YO_PATH . 'uninstall.php';
	}

	public function test_removes_options_run_state_and_lock() {
		foreach ( array( 'cqc_yo_settings', 'cqc_yo_db_version', 'cqc_yo_last_cron', 'cqc_yo_run', 'unrelated_option' ) as $key ) {
			$this->options[ $key ] = 'x';
		}
		$this->transients['cqc_yo_batch_lock'] = 1;
		$this->transients['unrelated']         = 1;

		$this->run_uninstall();

		$this->assertSame( array( 'unrelated_option' ), array_keys( $this->options ) );
		$this->assertSame( array( 'unrelated' ), array_keys( $this->transients ) );
	}

	public function test_deletes_pending_meta_and_drops_tracking_table() {
		$this->run_uninstall();

		$this->assertSame( array( 'wp_postmeta', array( 'meta_key' => '_cqc_yo_pending' ) ), $this->db_call( 'delete' ) );
		$this->assertSame( array( 'DROP TABLE IF EXISTS wp_cqc_yo_tracking' ), $this->db_call( 'query' ) );
	}

	public function test_clears_every_cron_hook() {
		$this->run_uninstall();

		$this->assertSame( array( 'cqc_yo_cron_scan', 'cqc_yo_process_single', 'cqc_yo_run_batch' ), $this->cleared );
	}

	public function test_cron_hooks_match_the_plugin_constants() {
		$this->assertSame( 'cqc_yo_cron_scan', CQC_YO_CRON_HOOK );
		$this->assertSame( 'cqc_yo_process_single', CQC_YO_Cron::SINGLE_HOOK );
		$this->assertSame( 'cqc_yo_run_batch', CQC_YO_Queue::BATCH_HOOK );
		$this->assertSame( 'cqc_yo_batch_lock', CQC_YO_Queue::LOCK_KEY );
		$this->assertSame( 'cqc-yo', CQC_YO_Queue::AS_GROUP );
		$this->assertSame( 'cqc_yo_run', CQC_YO_RUN_OPTION );
	}

	public function test_unschedules_action_scheduler_group_when_available() {
		Functions\expect( 'as_unschedule_all_actions' )->once()->with( '', array(), 'cqc-yo' );

		$this->run_uninstall();
	}
}
