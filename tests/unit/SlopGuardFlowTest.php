<?php
/**
 * Tests for how the AI-style phrase guard plugs into the optimizer, the queue,
 * the admin preview and the settings screen's save handler.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_Optimizer
 * @covers CQC_YO_Queue
 * @covers CQC_YO_Settings
 * @covers CQC_YO_Admin
 */
class SlopGuardFlowTest extends CQC_YO_TestCase {

	/**
	 * Engine under test.
	 *
	 * @var CQC_YO_Optimizer
	 */
	private $opt;

	/**
	 * Decoded request bodies sent to the model, in order.
	 *
	 * @var array
	 */
	private $requests = array();

	protected function setUp(): void {
		parent::setUp();
		$this->opt      = new CQC_YO_Optimizer();
		$this->requests = array();
		$this->set_settings_with_key();
		$this->make_post( array( 'ID' => 1, 'post_title' => 'Title', 'post_content' => '<p>Short body text.</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
	}

	/**
	 * Queue model replies in order. An array is JSON content; null is an HTTP 503.
	 *
	 * @param array $replies Replies.
	 */
	private function llm_sequence( array $replies ) {
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$replies ) {
				$this->requests[] = json_decode( $args['body'], true );
				$reply            = array_shift( $replies );
				if ( null === $reply ) {
					return $this->http_response( 'down', 503 );
				}
				return $this->http_response( wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $reply ) ) ) ) ) ) );
			}
		);
	}

	/**
	 * System prompt of a recorded request.
	 *
	 * @param int $n Request index.
	 * @return string
	 */
	private function system_of( $n ) {
		return $this->requests[ $n ]['messages'][0]['content'];
	}

	/**
	 * User prompt of a recorded request.
	 *
	 * @param int $n Request index.
	 * @return string
	 */
	private function user_of( $n ) {
		return $this->requests[ $n ]['messages'][1]['content'];
	}

	/**
	 * Decoded changes of the tracking row written by process_post().
	 *
	 * @return array
	 */
	private function tracked_changes() {
		$call = $this->db_call( 'insert' );
		return json_decode( $call[1]['changes_json'], true );
	}

	// --- prompt rules ----------------------------------------------------

	public function test_rules_are_appended_to_the_system_prompt_only_when_enabled() {
		$this->llm_sequence( array( array(), array() ) );

		$this->opt->preview_post( 1 );
		$this->set_settings_with_key( array( 'slop_guard' => 0 ) );
		$this->opt->preview_post( 1 );

		$this->assertStringContainsString( 'SEO copy editor', $this->system_of( 0 ) );
		$this->assertStringContainsString( 'Writing style rules', $this->system_of( 0 ) );
		$this->assertStringContainsString( 'em dashes', $this->system_of( 0 ) );
		$this->assertStringContainsString( 'SEO copy editor', $this->system_of( 1 ) );
		$this->assertStringNotContainsString( 'Writing style rules', $this->system_of( 1 ) );
	}

	// --- retry -----------------------------------------------------------

	public function test_clean_first_answer_means_no_retry_and_no_flags() {
		$this->llm_sequence( array( array( 'meta_description' => 'A plain, clear description' ) ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 1, $this->requests );
		$this->assertArrayNotHasKey( '_slop_flags', $res['changes'] );
	}

	public function test_flagged_then_clean_uses_the_retry_result() {
		$this->llm_sequence(
			array(
				array( 'meta_description' => 'Delve into our guide' ),
				array( 'meta_description' => 'Read our guide' ),
			)
		);

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'Read our guide', $res['changes']['meta_description'] );
		$this->assertArrayNotHasKey( '_slop_flags', $res['changes'] );
		$this->assertSame( $this->system_of( 0 ), $this->system_of( 1 ) );
		$this->assertStringStartsWith( $this->user_of( 0 ), $this->user_of( 1 ) );
		$this->assertStringContainsString( 'delve (meta description)', $this->user_of( 1 ) );
		$this->assertStringContainsString( 'same JSON', $this->user_of( 1 ) );
	}

	public function test_both_flagged_stores_flags_and_preview_returns_them() {
		$this->llm_sequence(
			array(
				array( 'meta_description' => 'Delve and dive into our guide' ),
				array( 'meta_description' => 'Dive into our guide' ),
			)
		);

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 2, $this->requests ); // Exactly one retry.
		$this->assertSame( 'Dive into our guide', $res['changes']['meta_description'] );
		$this->assertSame(
			array( array( 'field' => 'meta_description', 'match' => 'dive into' ) ),
			$res['changes']['_slop_flags']
		);
	}

	public function test_retry_with_more_flags_or_a_tie_keeps_the_first_answer() {
		$this->llm_sequence(
			array(
				array( 'meta_description' => 'Delve into our guide' ),
				array( 'meta_description' => 'Delve and dive into our guide' ),
				array( 'meta_description' => 'Delve into our guide' ),
				array( 'meta_description' => 'Dive into our guide' ),
			)
		);

		$worse = $this->opt->preview_post( 1 );
		$tie   = $this->opt->preview_post( 1 );

		$this->assertSame( 'Delve into our guide', $worse['changes']['meta_description'] );
		$this->assertSame( 'delve', $worse['changes']['_slop_flags'][0]['match'] );
		$this->assertSame( 'Delve into our guide', $tie['changes']['meta_description'] );
	}

	public function test_a_phrase_in_the_focus_keyphrase_is_not_flagged_and_needs_no_retry() {
		$this->set_yoast( 1, array( 'focus' => 'cutting-edge tools', 'score' => 50 ) );
		$this->llm_sequence( array( array( 'meta_description' => 'Cutting-edge tools for small teams that want a clear, practical start.' ) ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 1, $this->requests );
		$this->assertArrayNotHasKey( '_slop_flags', $res['changes'] );
		$this->assertArrayHasKey( 'meta_description', $res['changes'] );
	}

	public function test_retry_error_keeps_the_first_result_with_its_flags() {
		$this->llm_sequence( array( array( 'meta_description' => 'Delve into our guide' ), null ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'Delve into our guide', $res['changes']['meta_description'] );
		$this->assertSame( 'delve', $res['changes']['_slop_flags'][0]['match'] );
	}

	public function test_retry_with_nothing_usable_keeps_the_first_result() {
		$this->llm_sequence( array( array( 'meta_description' => 'Delve into our guide' ), array( 'notes' => 'sorry' ) ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertSame( 'Delve into our guide', $res['changes']['meta_description'] );
		$this->assertCount( 1, $res['changes']['_slop_flags'] );
	}

	public function test_guard_off_never_retries_or_flags() {
		$this->set_settings_with_key( array( 'slop_guard' => 0 ) );
		$this->llm_sequence( array( array( 'meta_description' => 'Delve into our guide' ) ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 1, $this->requests );
		$this->assertArrayNotHasKey( '_slop_flags', $res['changes'] );
	}

	public function test_a_first_answer_with_no_usable_changes_is_not_retried() {
		$this->llm_sequence( array( array( 'notes' => 'nothing to do' ) ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( array(), $res['changes'] );
	}

	public function test_a_first_error_is_reported_without_a_retry() {
		$this->llm_sequence( array( null ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertFalse( $res['ok'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_authors_own_phrases_are_not_flagged_end_to_end() {
		$old = '<p>We delve into data. ' . str_repeat( 'word ', 30 ) . '</p><img src="/a.jpg" alt="A pivotal moment">';
		$this->make_post( array( 'ID' => 1, 'post_title' => 'Title', 'post_content' => $old ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50, 'desc' => 'Pivotal tips' ) );
		$this->llm_sequence(
			array(
				array(
					'meta_description' => 'Pivotal tips, updated',
					'body_html'        => str_replace( 'word', 'term', $old ),
					'image_alts'       => array( '/a.jpg' => 'A pivotal moment indoors' ),
				),
			)
		);

		$res = $this->opt->preview_post( 1 );

		$this->assertCount( 1, $this->requests );
		$this->assertArrayHasKey( 'body_html', $res['changes'] );
		$this->assertArrayNotHasKey( '_slop_flags', $res['changes'] );
	}

	// --- process_post: draft is forced when flags remain -----------------

	public function test_flagged_change_is_forced_to_draft_even_when_the_run_is_auto() {
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		$this->llm_sequence(
			array(
				array( 'meta_description' => 'Delve into our guide' ),
				array( 'meta_description' => 'Delve deeper into our guide' ),
			)
		);

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( CQC_YO_DB::STATUS_OPTIMIZED, $res['status'] );
		$this->assertStringContainsString( 'Draft saved', $res['message'] );
		$this->assertStringContainsString( 'AI-style phrases found (delve (meta description))', $res['message'] );
		$this->assertStringContainsString( 'not applied automatically', $res['message'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $this->meta[1] );
		$this->assertSame( 'Delve into our guide', $this->meta[1]['_cqc_yo_pending']['meta_description'] );
		$this->assertStringContainsString( 'Retried once for AI-style phrases.', $res['message'] );
		$this->assertStringContainsString( 'Retried once for AI-style phrases.', $this->db_call( 'insert' )[1]['message'] );
		$this->assertSame( 'delve', $this->tracked_changes()['_slop_flags'][0]['match'] );
		$this->assertSame( 'delve', $res['changes']['_slop_flags'][0]['match'] );
	}

	public function test_flagged_change_is_forced_to_draft_when_the_setting_is_auto() {
		$this->make_wpdb();
		$this->set_settings_with_key( array( 'apply_mode' => 'auto' ) );
		$this->llm_sequence( array( array( 'meta_description' => 'Delve in' ), array( 'meta_description' => 'Delve in' ) ) );

		$res = $this->opt->process_post( 1 );

		$this->assertStringContainsString( 'Draft saved', $res['message'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $this->meta[1] );
	}

	public function test_clean_change_still_applies_live_in_auto_mode() {
		$this->make_wpdb();
		Functions\when( 'wp_update_post' )->justReturn( 1 );
		$this->llm_sequence( array( array( 'meta_description' => 'Delve in' ), array( 'meta_description' => 'Read on' ) ) );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertStringStartsWith( 'Changes applied live to the post and Yoast fields.', $res['message'] );
		$this->assertStringContainsString( 'Retried once for AI-style phrases.', $res['message'] );
		$this->assertStringContainsString( 'Retried once for AI-style phrases.', $this->db_call( 'insert' )[1]['message'] );
		$this->assertSame( 'Read on', $this->meta[1]['_yoast_wpseo_metadesc'] );
		$this->assertArrayNotHasKey( '_slop_flags', $this->tracked_changes() );
	}

	public function test_with_the_guard_off_auto_mode_is_unchanged() {
		$this->make_wpdb();
		$this->set_settings_with_key( array( 'slop_guard' => 0 ) );
		$this->llm_sequence( array( array( 'meta_description' => 'Delve in' ) ) );

		$this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( 'Delve in', $this->meta[1]['_yoast_wpseo_metadesc'] );
	}

	// --- apply paths ignore the flags ------------------------------------

	public function test_apply_changes_ignores_the_flags_key_in_both_modes() {
		$post    = $this->make_post( array( 'ID' => 5 ) );
		$changes = array(
			'seo_title'   => 'Title',
			'_slop_flags' => array( array( 'field' => 'seo_title', 'match' => 'delve' ) ),
		);

		$draft = $this->opt->apply_changes( $post, $changes, 'draft' );
		$this->assertStringContainsString( '(seo_title)', $draft['message'] );
		$this->assertStringNotContainsString( '_slop_flags', $draft['message'] );

		Actions\expectDone( 'cqc_yo_post_updated_live' )->once()->with( 5, array( 'seo_title' => 'Title' ) );
		$this->opt->apply_changes( $post, $changes, 'auto' );
		$this->assertSame( 'Title', $this->meta[5]['_yoast_wpseo_title'] );
	}

	public function test_single_apply_of_a_flagged_pending_change_is_allowed() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 5 ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'seo_title'   => 'Reviewed title',
			'_slop_flags' => array( array( 'field' => 'seo_title', 'match' => 'delve' ) ),
		);

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Reviewed title', $this->meta[5]['_yoast_wpseo_title'] );
	}

	public function test_bulk_apply_skips_flagged_pending_changes_and_leaves_them_pending() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 5 ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'seo_title'   => 'Held title',
			'_slop_flags' => array( array( 'field' => 'seo_title', 'match' => 'delve' ) ),
		);

		$res = $this->opt->apply_pending( 5, true );

		$this->assertFalse( $res['ok'] );
		$this->assertTrue( $res['skipped'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_title', $this->meta[5] );
		$this->assertArrayHasKey( '_cqc_yo_pending', $this->meta[5] );
		$this->assertNull( $this->db_call( 'insert' ) );
	}

	public function test_bulk_apply_applies_flagged_changes_when_the_guard_is_off() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 5 ) );
		$this->set_settings_with_key( array( 'slop_guard' => 0 ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'seo_title'   => 'Held title',
			'_slop_flags' => array( array( 'field' => 'seo_title', 'match' => 'delve' ) ),
		);

		$res = $this->opt->apply_pending( 5, true );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Held title', $this->meta[5]['_yoast_wpseo_title'] );
	}

	public function test_bulk_apply_still_applies_unflagged_pending_changes() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 5 ) );
		$this->meta[5]['_cqc_yo_pending'] = array( 'seo_title' => 'Clean title' );

		$res = $this->opt->apply_pending( 5, true );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Clean title', $this->meta[5]['_yoast_wpseo_title'] );
	}

	// --- queue -----------------------------------------------------------

	public function test_apply_all_run_counts_flagged_rows_as_skipped_and_reports_it() {
		$optimizer = Mockery::mock( CQC_YO_Optimizer::class );
		$queue     = new CQC_YO_Queue( $optimizer );
		$run       = array(
			'id'         => 'run_abc',
			'type'       => CQC_YO_Queue::TYPE_APPLY,
			'state'      => CQC_YO_Queue::STATE_RUNNING,
			'apply_mode' => 'inherit',
			'force'      => false,
			'token'      => 't',
			'ids'        => array( 1, 2, 3 ),
			'cursor'     => 0,
			'counts'     => array(
				'total'     => 3,
				'processed' => 0,
				'optimized' => 0,
				'applied'   => 0,
				'nochange'  => 0,
				'skipped'   => 0,
				'error'     => 0,
			),
			'message'    => '',
			'started_at' => 'x',
			'updated_at' => 'x',
		);

		$this->options[ CQC_YO_RUN_OPTION ] = $run;
		$optimizer->shouldReceive( 'apply_pending' )->with( 1, true )->andReturn( array( 'ok' => true ) );
		$optimizer->shouldReceive( 'apply_pending' )->with( 2, true )->andReturn( array( 'ok' => false, 'skipped' => true ) );
		$optimizer->shouldReceive( 'apply_pending' )->with( 3, true )->andReturn( array( 'ok' => false, 'skipped' => true ) );

		$queue->run_batch( 'run_abc' );

		$saved = $this->options[ CQC_YO_RUN_OPTION ];
		$this->assertSame( 1, $saved['counts']['applied'] );
		$this->assertSame( 2, $saved['counts']['skipped'] );
		$this->assertSame( 0, $saved['counts']['error'] );
		$this->assertSame( CQC_YO_Queue::STATE_DONE, $saved['state'] );
		$this->assertStringContainsString( '3 processed', $saved['message'] );
		$this->assertStringContainsString( '2 skipped (AI-style phrases, the post is no longer public, or it changed since the draft)', $saved['message'] );
	}

	// --- admin preview ---------------------------------------------------

	public function test_preview_html_shows_the_flag_notice() {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/edit' );

		$optimizer = Mockery::mock( CQC_YO_Optimizer::class );
		$optimizer->shouldReceive( 'preview_post' )->with( 1 )->andReturn(
			array(
				'ok'      => true,
				'meta'    => array( 'seo_title' => '', 'meta_description' => '', 'focus_keyphrase' => '' ),
				'issues'  => array(),
				'changes' => array(
					'meta_description' => 'Delve in',
					'_slop_flags'      => array( array( 'field' => 'meta_description', 'match' => 'delve' ) ),
				),
			)
		);
		$admin = new CQC_YO_Admin( $optimizer, Mockery::mock( CQC_YO_Queue::class ) );
		$_POST = array( 'post_id' => '1' );

		try {
			$admin->ajax_preview_one();
			$this->fail( 'No JSON response.' );
		} catch ( CQC_YO_Test_JsonResponse $r ) {
			$this->assertStringContainsString( 'AI-style phrases found:', $r->data['html'] );
			$this->assertStringContainsString( 'delve (meta description)', $r->data['html'] );
		} finally {
			$_POST = array();
		}
	}

	// --- settings --------------------------------------------------------

	public function test_settings_default_the_guard_on_with_no_extra_phrases() {
		$defaults = CQC_YO_Settings::defaults();

		$this->assertSame( 1, $defaults['slop_guard'] );
		$this->assertSame( '', $defaults['slop_extra_phrases'] );
		$this->assertSame( '', $defaults['slop_allow_phrases'] );
	}

	public function test_settings_save_sanitises_the_guard_fields() {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );

		$out = CQC_YO_Settings::save(
			array(
				'slop_guard'         => '1',
				'slop_extra_phrases' => " <i>Synergy</i> \n\nsynergy\nleverage ",
				'slop_allow_phrases' => " <b>Realm</b> \nrealm\npivotal ",
			)
		);

		$this->assertSame( 1, $out['slop_guard'] );
		$this->assertSame( "Synergy\nleverage", $out['slop_extra_phrases'] );
		$this->assertSame( "Realm\npivotal", $out['slop_allow_phrases'] );
		$this->assertSame( $out['slop_extra_phrases'], CQC_YO_Settings::get()['slop_extra_phrases'] );

		$off = CQC_YO_Settings::save( array() );
		$this->assertSame( 0, $off['slop_guard'] ); // Unchecked box.
		$this->assertSame( '', $off['slop_extra_phrases'] );
		$this->assertSame( '', $off['slop_allow_phrases'] );
	}
}
