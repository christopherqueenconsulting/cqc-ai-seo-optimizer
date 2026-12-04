<?php
/**
 * Tests for the activation/deactivation/boot functions in the main plugin file.
 *
 * The bootstrap already defines the plugin constants, so the main file's own
 * define() calls are silenced when it is loaded here.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * This class has no covers annotation on purpose: loading the main file runs
 * its top-level code (the constants, the loader and the hook registrations),
 * and that code should count as covered too. With the annotation, a release
 * PR's version bump in the define() line always showed as an uncovered patch.
 */
class MainFileTest extends CQC_YO_TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'plugin_dir_path' )->justReturn( CQC_YO_PATH );
		Functions\when( 'plugin_dir_url' )->justReturn( CQC_YO_URL );
		Functions\when( 'plugin_basename' )->justReturn( CQC_YO_BASENAME );
		Functions\when( 'register_activation_hook' )->justReturn( null );
		Functions\when( 'register_deactivation_hook' )->justReturn( null );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Constants are already defined by the test bootstrap.
		@require_once CQC_YO_FILE;
	}

	public function test_main_file_defines_activation_deactivation_and_boot_functions() {
		$this->assertTrue( function_exists( 'cqc_yo_activate' ) );
		$this->assertTrue( function_exists( 'cqc_yo_deactivate' ) );
		$this->assertTrue( function_exists( 'cqc_yo_boot' ) );
	}

	public function test_activate_installs_table_and_schedules_cron_with_saved_recurrence() {
		$this->make_wpdb();
		$this->set_settings( array( 'cron_recurrence' => 'hourly' ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'dbDelta' )->once();
		Functions\expect( 'wp_schedule_event' )->once()->with( Mockery::type( 'int' ), 'hourly', CQC_YO_CRON_HOOK );

		cqc_yo_activate();
	}

	public function test_activate_does_not_double_schedule() {
		$this->make_wpdb();
		Functions\when( 'dbDelta' )->justReturn( array() );
		Functions\when( 'wp_next_scheduled' )->justReturn( 99999 );
		Functions\expect( 'wp_schedule_event' )->never();

		cqc_yo_activate();
	}

	public function test_deactivate_unschedules_and_clears_hook() {
		Functions\when( 'wp_next_scheduled' )->justReturn( 555 );
		Functions\expect( 'wp_unschedule_event' )->once()->with( 555, CQC_YO_CRON_HOOK );
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( CQC_YO_CRON_HOOK );

		cqc_yo_deactivate();
	}

	public function test_deactivate_without_a_schedule_still_clears_hook() {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_unschedule_event' )->never();
		Functions\expect( 'wp_clear_scheduled_hook' )->once();

		cqc_yo_deactivate();
	}

	public function test_boot_initialises_the_plugin() {
		Functions\when( 'is_admin' )->justReturn( false );
		$this->options[ CQC_YO_DB::DB_VERSION_OPTION ] = CQC_YO_DB::DB_VERSION;
		$this->set_settings();
		Actions\expectAdded( 'init' )->once();

		cqc_yo_boot();

		$this->assertInstanceOf( CQC_YO_Optimizer::class, CQC_YO_Plugin::instance()->optimizer );
	}
}
