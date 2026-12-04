<?php
/**
 * Tests for the plugin bootstrap/orchestrator.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_Plugin
 */
class PluginTest extends CQC_YO_TestCase {

	protected function setUp(): void {
		parent::setUp();
		// Table already current, so init() does not run dbDelta.
		$this->options[ CQC_YO_DB::DB_VERSION_OPTION ] = CQC_YO_DB::DB_VERSION;
		$this->set_settings();
	}

	public function test_instance_is_a_singleton() {
		$this->assertSame( CQC_YO_Plugin::instance(), CQC_YO_Plugin::instance() );
	}

	public function test_init_front_end_wires_engine_queue_and_cron_but_not_admin() {
		Functions\when( 'is_admin' )->justReturn( false );
		Actions\expectAdded( 'init' )->once();
		$plugin = new CQC_YO_Plugin();

		$plugin->init();

		$this->assertInstanceOf( CQC_YO_Optimizer::class, $plugin->optimizer );
		$this->assertInstanceOf( CQC_YO_Queue::class, $plugin->queue );
		$this->assertInstanceOf( CQC_YO_Cron::class, $plugin->cron );
		$this->assertNull( $plugin->admin );
		$this->assertNotFalse( has_action( CQC_YO_Queue::BATCH_HOOK ) );
		$this->assertNotFalse( has_action( CQC_YO_CRON_HOOK ) );
	}

	public function test_init_in_admin_also_builds_admin() {
		Functions\when( 'is_admin' )->justReturn( true );
		$plugin = new CQC_YO_Plugin();

		$plugin->init();

		$this->assertInstanceOf( CQC_YO_Admin::class, $plugin->admin );
		$this->assertNotFalse( has_action( 'admin_menu' ) );
	}

	public function test_init_installs_table_when_db_version_is_behind() {
		Functions\when( 'is_admin' )->justReturn( false );
		$this->options = array();
		$this->make_wpdb();
		Functions\expect( 'dbDelta' )->once();

		( new CQC_YO_Plugin() )->init();
	}

	public function test_load_textdomain() {
		Functions\expect( 'load_plugin_textdomain' )->once()->with( 'cqc-yoast-optimizer', false, 'cqc-yoast-optimizer/languages' );

		( new CQC_YO_Plugin() )->load_textdomain();
	}

	public function test_yoast_active_is_false_without_yoast() {
		$this->assertFalse( CQC_YO_Plugin::yoast_active() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_yoast_active_when_version_constant_defined() {
		define( 'WPSEO_VERSION', '22.0' );

		$this->assertTrue( CQC_YO_Plugin::yoast_active() );
	}
}
