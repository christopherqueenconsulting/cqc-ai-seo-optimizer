<?php
/**
 * Tests for the admin AJAX endpoints' validation and delegation. The
 * HTML-rendering screens are excluded from coverage and not tested here.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_Admin
 */
class AdminAjaxTest extends CQC_YO_TestCase {

	/**
	 * Mocked engine.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $optimizer;

	/**
	 * Mocked queue.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $queue;

	/**
	 * Admin under test.
	 *
	 * @var CQC_YO_Admin
	 */
	private $admin;

	/**
	 * Whether the current user may manage options.
	 *
	 * @var bool
	 */
	private $can = true;

	/**
	 * Whether the current user may edit the post in the request.
	 *
	 * @var bool
	 */
	private $can_edit = true;

	/**
	 * Nonce checks performed: [ action, query_arg ].
	 *
	 * @var array
	 */
	private $nonce_checks = array();

	protected function setUp(): void {
		parent::setUp();
		$this->optimizer    = Mockery::mock( CQC_YO_Optimizer::class );
		$this->queue        = Mockery::mock( CQC_YO_Queue::class );
		$this->admin        = new CQC_YO_Admin( $this->optimizer, $this->queue );
		$this->can          = true;
		$this->can_edit     = true;
		$this->nonce_checks = array();
		$_POST              = array();

		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return 'edit_post' === $cap ? $this->can_edit : $this->can;
			}
		);
		Functions\when( 'check_ajax_referer' )->alias(
			function ( $action, $arg ) {
				$this->nonce_checks[] = array( $action, $arg );
				return 1;
			}
		);
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/edit' );
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * Run an endpoint and return the JSON response it produced.
	 *
	 * @param string $method Endpoint method.
	 * @return CQC_YO_Test_JsonResponse
	 */
	private function call( $method ) {
		try {
			$this->admin->$method();
		} catch ( CQC_YO_Test_JsonResponse $r ) {
			return $r;
		}
		$this->fail( "{$method} did not send a JSON response." );
	}

	public function test_register_hooks_menu_assets_and_save_handler() {
		Actions\expectAdded( 'admin_menu' )->once();
		Actions\expectAdded( 'admin_enqueue_scripts' )->once();
		Actions\expectAdded( 'admin_post_cqc_yo_save_settings' )->once();
		Actions\expectAdded( 'wp_ajax_cqc_yo_test_connection' )->once();
		Actions\expectAdded( 'wp_ajax_cqc_yo_run_start' )->once();
		Actions\expectAdded( 'wp_ajax_cqc_yo_run_status' )->once();
		Actions\expectAdded( 'wp_ajax_cqc_yo_run_control' )->once();

		$this->admin->register();
	}

	/**
	 * @return array
	 */
	public function endpoint_provider() {
		$names = array(
			'ajax_test_connection',
			'ajax_collect_candidates',
			'ajax_process_one',
			'ajax_preview_one',
			'ajax_apply_pending',
			'ajax_discard_pending',
			'ajax_run_start',
			'ajax_run_status',
			'ajax_run_control',
		);
		return array_combine( $names, array_map( function ( $n ) {
			return array( $n );
		}, $names ) );
	}

	/**
	 * @dataProvider endpoint_provider
	 *
	 * @param string $method Endpoint.
	 */
	public function test_every_endpoint_requires_capability_before_anything_else( $method ) {
		$this->can = false;
		$this->optimizer->shouldReceive( Mockery::any() )->never();
		$this->queue->shouldReceive( Mockery::any() )->never();

		$res = $this->call( $method );

		$this->assertFalse( $res->success );
		$this->assertSame( 403, $res->status );
		$this->assertSame( 'Insufficient permissions.', $res->data['message'] );
		$this->assertSame( array(), $this->nonce_checks );
	}

	/**
	 * @dataProvider endpoint_provider
	 *
	 * @param string $method Endpoint.
	 */
	public function test_every_endpoint_checks_the_nonce( $method ) {
		$this->optimizer->shouldReceive( 'find_candidates' )->andReturn( array() );
		$this->optimizer->shouldReceive( 'apply_pending' )->andReturn( array( 'ok' => true ) );
		$this->optimizer->shouldReceive( 'discard_pending' )->andReturn( array( 'ok' => true ) );
		$this->queue->shouldReceive( 'start' )->andReturn( array( 'ok' => true ) );
		$this->queue->shouldReceive( 'control' )->andReturn( array( 'ok' => true ) );
		$this->queue->shouldReceive( 'snapshot' )->andReturn( null );
		$this->make_wpdb( array( 'get_var' => 0 ) );
		$_POST = array( 'post_id' => 0 );

		$this->call( $method );

		$this->assertSame( array( array( 'cqc_yo_nonce', 'nonce' ) ), $this->nonce_checks );
	}

	public function test_test_connection_reports_not_ready_provider() {
		$_POST = array( 'provider' => 'OpenAI' );

		$res = $this->call( 'ajax_test_connection' );

		$this->assertFalse( $res->success );
		$this->assertStringContainsString( 'no API key', $res->data['message'] );
	}

	public function test_test_connection_success() {
		$this->set_settings_with_key();
		$this->llm_returns( '{"ok":true}' );
		$_POST = array( 'provider' => 'openai' );

		$res = $this->call( 'ajax_test_connection' );

		$this->assertTrue( $res->success );
		$this->assertTrue( $res->data['ok'] );
	}

	public function test_collect_candidates_returns_ids_and_total() {
		$this->optimizer->shouldReceive( 'find_candidates' )->once()->with( Mockery::type( 'array' ), 1000, true )->andReturn( array( 4 => 10, 9 => 11 ) );

		$res = $this->call( 'ajax_collect_candidates' );

		$this->assertTrue( $res->success );
		$this->assertSame( array( 10, 11 ), $res->data['ids'] );
		$this->assertSame( 2, $res->data['total'] );
	}

	public function test_collect_candidates_force_includes_handled_posts() {
		$this->optimizer->shouldReceive( 'find_candidates' )->once()->with( Mockery::type( 'array' ), 1000, false )->andReturn( array() );
		$_POST = array( 'force' => '1' );

		$this->assertSame( 0, $this->call( 'ajax_collect_candidates' )->data['total'] );
	}

	public function test_process_one_requires_post_id() {
		$this->optimizer->shouldReceive( 'process_post' )->never();

		$res = $this->call( 'ajax_process_one' );

		$this->assertFalse( $res->success );
		$this->assertSame( 'Missing post_id.', $res->data['message'] );
	}

	public function test_process_one_delegates_and_shapes_the_row() {
		$this->make_post( array( 'ID' => 12, 'post_title' => 'Hello' ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 12, true, 'auto' )->andReturn( array( 'status' => 'optimized', 'message' => 'done' ) );
		$_POST = array( 'post_id' => '12', 'force' => '1', 'apply_mode' => 'AUTO' );

		$res = $this->call( 'ajax_process_one' );

		$this->assertTrue( $res->success );
		$this->assertSame(
			array(
				'post_id' => 12,
				'title'   => 'Hello',
				'edit'    => 'https://example.test/edit',
				'status'  => 'optimized',
				'message' => 'done',
			),
			$res->data
		);
	}

	public function test_process_one_ignores_invalid_apply_mode_and_falls_back_to_id_title() {
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 13, false, null )->andReturn( array( 'status' => 'skipped', 'message' => 'm' ) );
		$_POST = array( 'post_id' => '13', 'apply_mode' => 'sideways' );

		$this->assertSame( '#13', $this->call( 'ajax_process_one' )->data['title'] );
	}

	public function test_process_one_returns_the_title_as_plain_text() {
		$this->make_post( array( 'ID' => 14, 'post_title' => '<img src=x onerror=alert(1)>Tom &amp; <b>Jerry</b>' ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 14, false, null )->andReturn( array( 'status' => 'optimized', 'message' => 'm' ) );
		$_POST = array( 'post_id' => '14' );

		$this->assertSame( 'Tom & Jerry', $this->call( 'ajax_process_one' )->data['title'] );
	}

	public function test_process_one_falls_back_to_id_title_when_title_is_only_markup() {
		$this->make_post( array( 'ID' => 15, 'post_title' => '<script>alert(1)</script>' ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 15, false, null )->andReturn( array( 'status' => 'skipped', 'message' => 'm' ) );
		$_POST = array( 'post_id' => '15' );

		$this->assertSame( '#15', $this->call( 'ajax_process_one' )->data['title'] );
	}

	public function test_preview_one_requires_post_id() {
		$res = $this->call( 'ajax_preview_one' );

		$this->assertFalse( $res->success );
		$this->assertStringContainsString( 'Choose a post', $res->data['message'] );
	}

	public function test_preview_one_passes_failures_through() {
		$this->optimizer->shouldReceive( 'preview_post' )->once()->with( 5 )->andReturn( array( 'ok' => false, 'message' => 'nope' ) );
		$_POST = array( 'post_id' => '5' );

		$res = $this->call( 'ajax_preview_one' );

		$this->assertFalse( $res->success );
		$this->assertSame( 'nope', $res->data['message'] );
	}

	public function test_preview_one_success_adds_title_edit_link_and_escaped_html() {
		$this->make_post( array( 'ID' => 5, 'post_title' => 'Preview me' ) );
		$this->optimizer->shouldReceive( 'preview_post' )->once()->with( 5 )->andReturn(
			array(
				'ok'           => true,
				'rank'         => 'ok',
				'score'        => 55,
				'in_scope'     => false,
				'default_lang' => false,
				'issues'       => array( array( 'message' => 'Meta too short' ) ),
				'meta'         => array( 'seo_title' => '', 'meta_description' => 'old', 'focus_keyphrase' => '' ),
				'changes'      => array(
					'seo_title'        => 'New title',
					'meta_description' => 'New desc',
					'image_alts'       => array( '/wp-content/a.jpg' => 'alt text' ),
					'body_html'        => '<p>new body</p>',
					'notes'            => 'because',
				),
			)
		);
		$_POST = array( 'post_id' => '5' );

		$res = $this->call( 'ajax_preview_one' );

		$this->assertTrue( $res->success );
		$this->assertSame( 'Preview me', $res->data['title'] );
		$this->assertSame( 'https://example.test/edit', $res->data['edit'] );
		$html = $res->data['html'];
		$this->assertStringContainsString( 'Meta too short', $html );
		$this->assertStringContainsString( 'New title', $html );
		$this->assertStringContainsString( '(empty)', $html );
		$this->assertStringContainsString( 'a.jpg', $html );
		$this->assertStringContainsString( 'outside your configured scope', $html );
		$this->assertStringContainsString( 'not in the default language', $html );
		$this->assertStringContainsString( 'nothing was written', $html );
		$this->assertStringContainsString( 'because', $html );
	}

	/**
	 * @return array
	 */
	public function per_post_endpoint_provider() {
		return array(
			'process'  => array( 'ajax_process_one' ),
			'preview'  => array( 'ajax_preview_one' ),
			'apply'    => array( 'ajax_apply_pending' ),
			'discard'  => array( 'ajax_discard_pending' ),
		);
	}

	/**
	 * @dataProvider per_post_endpoint_provider
	 *
	 * @param string $method Endpoint.
	 */
	public function test_per_post_endpoints_require_edit_post_on_that_post( $method ) {
		$this->can_edit = false;
		$this->optimizer->shouldReceive( Mockery::any() )->never();
		$_POST = array( 'post_id' => '5' );

		$res = $this->call( $method );

		$this->assertFalse( $res->success );
		$this->assertSame( 403, $res->status );
		$this->assertSame( 'You are not allowed to edit this post.', $res->data['message'] );
	}

	public function test_preview_one_returns_the_title_as_plain_text() {
		$this->make_post( array( 'ID' => 14, 'post_title' => '<img src=x onerror=alert(1)>Tom &amp; <b>Jerry</b>' ) );
		$this->optimizer->shouldReceive( 'preview_post' )->once()->with( 14 )->andReturn( array( 'ok' => true, 'changes' => array(), 'issues' => array() ) );
		$_POST = array( 'post_id' => '14' );

		$this->assertSame( 'Tom & Jerry', $this->call( 'ajax_preview_one' )->data['title'] );
	}

	public function test_preview_html_escapes_markup_in_every_field() {
		Functions\stubEscapeFunctions();
		$x = '<img src=x onerror=1>';
		$this->optimizer->shouldReceive( 'preview_post' )->once()->with( 5 )->andReturn(
			array(
				'ok'      => true,
				'rank'    => $x,
				'score'   => 55,
				'issues'  => array( array( 'message' => $x ) ),
				'meta'    => array( 'seo_title' => $x, 'meta_description' => $x, 'focus_keyphrase' => $x ),
				'changes' => array(
					'seo_title'                  => $x,
					'meta_description'           => $x,
					'focus_keyphrase'            => $x,
					'image_alts'                 => array( '/a/' . $x => $x ),
					'body_html'                  => '<p>' . $x . 'Body</p>',
					'notes'                      => $x,
					CQC_YO_Slop_Guard::FLAGS_KEY => array( 'seo_title' => array( $x ) ),
				),
			)
		);
		$_POST = array( 'post_id' => '5' );

		$html = $this->call( 'ajax_preview_one' )->data['html'];

		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( 'onerror=1>', $html );
		$this->assertGreaterThanOrEqual( 9, substr_count( $html, '&lt;img src=x onerror=1&gt;' ) );
	}

	public function test_preview_one_without_changes_says_so() {
		$this->optimizer->shouldReceive( 'preview_post' )->andReturn( array( 'ok' => true, 'changes' => array(), 'issues' => array() ) );
		$_POST = array( 'post_id' => '5' );

		$res = $this->call( 'ajax_preview_one' );

		$this->assertStringContainsString( 'No proposed changes.', $res->data['html'] );
		$this->assertSame( '#5', $res->data['title'] );
	}

	public function test_apply_and_discard_map_ok_to_success_or_error() {
		$this->optimizer->shouldReceive( 'apply_pending' )->with( 3 )->andReturn( array( 'ok' => true, 'message' => 'applied' ) );
		$this->optimizer->shouldReceive( 'apply_pending' )->with( 0 )->andReturn( array( 'ok' => false, 'message' => 'Post not found.' ) );
		$this->optimizer->shouldReceive( 'discard_pending' )->with( 3 )->andReturn( array( 'ok' => true, 'message' => 'discarded' ) );

		$_POST = array( 'post_id' => '3' );
		$this->assertTrue( $this->call( 'ajax_apply_pending' )->success );
		$this->assertTrue( $this->call( 'ajax_discard_pending' )->success );

		$_POST = array();
		$res   = $this->call( 'ajax_apply_pending' );
		$this->assertFalse( $res->success );
		$this->assertSame( 'Post not found.', $res->data['message'] );
	}

	public function test_run_start_passes_sanitised_type_mode_and_force() {
		$this->queue->shouldReceive( 'start' )->once()->with( 'optimize', array( 'apply_mode' => 'auto', 'force' => true ) )->andReturn( array( 'ok' => true, 'message' => 'Started' ) );
		$_POST = array( 'type' => 'Optimize', 'apply_mode' => 'AUTO', 'force' => 'yes' );

		$this->assertTrue( $this->call( 'ajax_run_start' )->success );
	}

	public function test_run_start_defaults_and_failure() {
		$this->queue->shouldReceive( 'start' )->once()->with( '', array( 'apply_mode' => 'inherit', 'force' => false ) )->andReturn( array( 'ok' => false, 'message' => 'Unknown run type.' ) );

		$res = $this->call( 'ajax_run_start' );

		$this->assertFalse( $res->success );
		$this->assertSame( 'Unknown run type.', $res->data['message'] );
	}

	public function test_run_status_returns_snapshot_and_pending_count() {
		$this->make_wpdb( array( 'get_var' => '3' ) );
		$this->queue->shouldReceive( 'snapshot' )->once()->andReturn( array( 'id' => 'run_1' ) );

		$res = $this->call( 'ajax_run_status' );

		$this->assertTrue( $res->success );
		$this->assertSame( array( 'run' => array( 'id' => 'run_1' ), 'pending' => 3 ), $res->data );
	}

	public function test_run_control_passes_sanitised_action() {
		$this->queue->shouldReceive( 'control' )->once()->with( 'pause' )->andReturn( array( 'ok' => true, 'message' => 'Paused.' ) );
		$_POST = array( 'control' => 'PAUSE' );

		$this->assertTrue( $this->call( 'ajax_run_control' )->success );
	}

	public function test_run_control_failure() {
		$this->queue->shouldReceive( 'control' )->once()->with( '' )->andReturn( array( 'ok' => false, 'message' => 'Unknown control action.' ) );

		$this->assertFalse( $this->call( 'ajax_run_control' )->success );
	}

	// --- menu / assets / notice / settings save ---------------------------

	public function test_menu_registers_top_level_page_and_three_submenus() {
		Functions\expect( 'add_menu_page' )->once()->with( Mockery::any(), Mockery::any(), 'manage_options', 'cqc-yo', Mockery::type( 'array' ), 'dashicons-search', 81 );
		Functions\expect( 'add_submenu_page' )->times( 3 );

		$this->admin->menu();
	}

	public function test_assets_only_load_on_plugin_screens() {
		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();

		$this->admin->assets( 'plugins.php' );
	}

	public function test_assets_enqueue_and_localize_nonce_on_plugin_screens() {
		$localized = null;
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\expect( 'wp_enqueue_style' )->once()->with( 'cqc-yo-admin', CQC_YO_URL . 'assets/admin.css', array(), CQC_YO_VERSION );
		Functions\expect( 'wp_enqueue_script' )->once();
		Functions\expect( 'wp_localize_script' )->once()->andReturnUsing(
			function ( $handle, $name, $data ) use ( &$localized ) {
				$localized = array( $name, $data );
			}
		);

		$this->admin->assets( 'toplevel_page_cqc-yo' );

		$this->assertSame( 'CQC_YO', $localized[0] );
		$this->assertSame( 'nonce123', $localized[1]['nonce'] );
		$this->assertSame( 'https://example.test/wp-admin/admin-ajax.php', $localized[1]['ajaxUrl'] );
	}

	public function test_yoast_notice_shown_on_plugin_screens_when_yoast_missing() {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'toplevel_page_cqc-yo' ) );

		$this->expectOutputRegex( '/Yoast SEO does not appear to be active/' );

		$this->admin->maybe_yoast_notice();
	}

	public function test_yoast_notice_hidden_on_other_screens_or_without_screen() {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'dashboard' ) );
		$this->admin->maybe_yoast_notice();

		Functions\when( 'get_current_screen' )->justReturn( null );
		$this->admin->maybe_yoast_notice();

		$this->expectOutputString( '' );
	}

	public function test_save_settings_requires_capability() {
		$this->can = false;

		$this->expectException( CQC_YO_Test_Die::class );

		$this->admin->handle_save_settings();
	}

	public function test_save_settings_persists_unslashed_post_then_redirects() {
		$this->can = true;
		$saved     = null;
		$_POST     = array( 'default_provider' => 'anthropic', 'cron_recurrence' => 'hourly' );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\expect( 'wp_safe_redirect' )->once()->andReturnUsing(
			function ( $url ) use ( &$saved ) {
				$saved = $url;
				// Stop before the production code calls exit().
				throw new RuntimeException( 'redirected' );
			}
		);

		try {
			$this->admin->handle_save_settings();
			$this->fail( 'Expected redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		$this->assertSame( 'anthropic', $this->options[ CQC_YO_OPTION_KEY ]['default_provider'] );
		$this->assertStringContainsString( 'page=cqc-yo-settings&updated=1', $saved );
	}
}
