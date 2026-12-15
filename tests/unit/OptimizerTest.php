<?php
/**
 * Tests for the optimizer engine: validation/normalisation of model output,
 * process/preview flows, applying changes (incl. date preservation) and
 * candidate discovery.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_Optimizer
 */
class OptimizerTest extends CQC_YO_TestCase {

	/**
	 * Engine under test.
	 *
	 * @var CQC_YO_Optimizer
	 */
	private $opt;

	/**
	 * The error_log ini value before the test, and the temp file that replaces it.
	 *
	 * @var array
	 */
	private $error_log = array();

	protected function setUp(): void {
		parent::setUp();
		$this->opt = new CQC_YO_Optimizer();
		$this->set_settings_with_key();
		// Hook failures are written to the PHP error log; keep them out of the test output.
		$this->error_log = array( ini_get( 'error_log' ), tempnam( sys_get_temp_dir(), 'cqc-yo-log' ) );
		ini_set( 'error_log', $this->error_log[1] );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', (string) $this->error_log[0] );
		@unlink( $this->error_log[1] );
		parent::tearDown();
	}

	/**
	 * Run preview_post() with a canned model answer and return the proposed changes.
	 *
	 * @param array $llm         Model JSON as an array.
	 * @param array $post_fields Post fields.
	 * @param array $yoast       Yoast meta.
	 * @param array $settings    Settings overrides (merged over the key setup).
	 * @return array Preview result.
	 */
	private function preview( array $llm, array $post_fields = array(), array $yoast = array(), array $settings = array() ) {
		$this->set_settings_with_key( $settings );
		$this->make_post( array_merge( array( 'ID' => 1, 'post_title' => 'Title', 'post_content' => '<p>Short body text.</p>' ), $post_fields ) );
		$this->set_yoast( 1, array_merge( array( 'focus' => 'old kw', 'score' => 50 ), $yoast ) );
		$this->llm_returns( wp_json_encode( $llm ) );

		return $this->opt->preview_post( 1 );
	}

	// --- content_hash ----------------------------------------------------

	public function test_content_hash_is_stable_and_sensitive_to_each_input() {
		$post = new WP_Post( array( 'post_content' => 'c', 'post_title' => 't' ) );
		$meta = array( 'focus_keyphrase' => 'k', 'meta_description' => 'd', 'seo_title' => 's' );

		$base = $this->opt->content_hash( $post, $meta );

		$this->assertSame( $base, $this->opt->content_hash( $post, $meta ) );
		$this->assertSame( 40, strlen( $base ) );
		$this->assertNotSame( $base, $this->opt->content_hash( new WP_Post( array( 'post_content' => 'c2', 'post_title' => 't' ) ), $meta ) );
		$this->assertNotSame( $base, $this->opt->content_hash( new WP_Post( array( 'post_content' => 'c', 'post_title' => 't2' ) ), $meta ) );
		foreach ( array_keys( $meta ) as $k ) {
			$this->assertNotSame( $base, $this->opt->content_hash( $post, array_merge( $meta, array( $k => 'changed' ) ) ), $k );
		}
	}

	// --- normalise_changes (through preview_post) ------------------------

	public function test_normalise_keyphrase_sanitised_and_only_when_different() {
		$res = $this->preview( array( 'focus_keyphrase' => '  <b>new   kw</b> ' ) );
		$this->assertSame( 'new kw', $res['changes']['focus_keyphrase'] );

		$res = $this->preview( array( 'focus_keyphrase' => 'old kw', 'meta_description' => 'A description' ) );
		$this->assertArrayNotHasKey( 'focus_keyphrase', $res['changes'] );
	}

	public function test_normalise_meta_description_strips_tags_and_trims() {
		$res = $this->preview( array( 'meta_description' => '  <em>Great</em> description  ' ) );

		$this->assertSame( 'Great description', $res['changes']['meta_description'] );
	}

	public function test_normalise_meta_description_clamped_over_160_chars() {
		$res = $this->preview( array( 'meta_description' => str_repeat( 'é', 200 ) ) );

		$this->assertSame( 156, mb_strlen( $res['changes']['meta_description'] ) );

		$res = $this->preview( array( 'meta_description' => str_repeat( 'a', 160 ) ) );
		$this->assertSame( 160, strlen( $res['changes']['meta_description'] ) );
	}

	public function test_normalise_meta_description_ignores_non_string_and_unchanged() {
		$res = $this->preview( array( 'meta_description' => array( 'x' ), 'seo_title' => 'Okay' ) );
		$this->assertArrayNotHasKey( 'meta_description', $res['changes'] );

		$res = $this->preview( array( 'meta_description' => 'Same', 'seo_title' => 'Okay' ), array(), array( 'desc' => 'Same' ) );
		$this->assertArrayNotHasKey( 'meta_description', $res['changes'] );
	}

	public function test_normalise_seo_title() {
		$res = $this->preview( array( 'seo_title' => ' <i>New</i> title ' ) );
		$this->assertSame( 'New title', $res['changes']['seo_title'] );

		$res = $this->preview( array( 'seo_title' => 'Same', 'meta_description' => 'x' ), array(), array( 'title' => 'Same' ) );
		$this->assertArrayNotHasKey( 'seo_title', $res['changes'] );
	}

	public function test_normalise_image_alts_drops_blank_and_injects_into_body() {
		$content = '<p>Body</p><img src="/a.jpg" alt="old"><img src="/b.jpg"><img src="/c.jpg">';
		$res     = $this->preview(
			array(
				'image_alts' => array(
					'/a.jpg' => 'New <b>alt</b>',
					'/b.jpg' => 'Second "quoted"',
					'/c.jpg' => '   ',
					'/zzz'   => 'not in post',
				),
			),
			array( 'post_content' => $content )
		);

		$this->assertSame(
			array(
				'/a.jpg' => 'New alt',
				'/b.jpg' => 'Second "quoted"',
				'/zzz'   => 'not in post',
			),
			$res['changes']['image_alts']
		);
		$body = $res['changes']['body_html'];
		$this->assertStringContainsString( 'alt="New alt"', $body );
		$this->assertStringNotContainsString( 'alt="old"', $body );
		$this->assertStringContainsString( 'alt="Second &quot;quoted&quot;"', $body );
		$this->assertStringContainsString( '<img src="/c.jpg">', $body ); // Blank alt left untouched.
	}

	public function test_normalise_alt_injection_without_matching_src_yields_no_body_change() {
		$res = $this->preview(
			array( 'image_alts' => array( '/nothing.jpg' => 'alt' ) ),
			array( 'post_content' => '<p>Body</p><img src="/a.jpg">' )
		);

		$this->assertArrayHasKey( 'image_alts', $res['changes'] );
		$this->assertArrayNotHasKey( 'body_html', $res['changes'] );
	}

	public function test_normalise_body_accepts_reasonable_rewrite() {
		$old = '<p>' . str_repeat( 'word ', 40 ) . '</p>';
		$new = '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>';
		$res = $this->preview( array( 'body_html' => $new ), array( 'post_content' => $old ) );

		$this->assertSame( $new, $res['changes']['body_html'] );
	}

	public function test_normalise_body_rejects_truncated_identical_and_non_string() {
		$old = '<p>' . str_repeat( 'word ', 40 ) . '</p>';

		$res = $this->preview( array( 'body_html' => '<p>too short</p>', 'seo_title' => 'T' ), array( 'post_content' => $old ) );
		$this->assertArrayNotHasKey( 'body_html', $res['changes'] );

		$res = $this->preview( array( 'body_html' => $old, 'seo_title' => 'T' ), array( 'post_content' => $old ) );
		$this->assertArrayNotHasKey( 'body_html', $res['changes'] );

		$res = $this->preview( array( 'body_html' => array( 'x' ), 'seo_title' => 'T' ), array( 'post_content' => $old ) );
		$this->assertArrayNotHasKey( 'body_html', $res['changes'] );
	}

	public function test_normalise_body_boundary_is_60_percent() {
		$old = str_repeat( 'a', 100 );

		$res = $this->preview( array( 'body_html' => str_repeat( 'b', 59 ), 'seo_title' => 'T' ), array( 'post_content' => $old ) );
		$this->assertArrayNotHasKey( 'body_html', $res['changes'] );

		$res = $this->preview( array( 'body_html' => str_repeat( 'b', 60 ) ), array( 'post_content' => $old ) );
		$this->assertSame( str_repeat( 'b', 60 ), $res['changes']['body_html'] );
	}

	public function test_normalise_full_body_wins_over_alt_injection() {
		$old = '<p>' . str_repeat( 'word ', 40 ) . '</p><img src="/a.jpg">';
		$new = '<p>' . str_repeat( 'word ', 40 ) . '</p><img src="/a.jpg" alt="from body">';
		$res = $this->preview( array( 'body_html' => $new, 'image_alts' => array( '/a.jpg' => 'from alts' ) ), array( 'post_content' => $old ) );

		$this->assertSame( $new, $res['changes']['body_html'] );
	}

	public function test_normalise_notes_only_is_not_a_change() {
		$res = $this->preview( array( 'notes' => 'I did nothing' ) );

		$this->assertSame( array(), $res['changes'] );
		$this->assertSame( 'The model returned no usable changes for this post.', $res['message'] );
	}

	public function test_normalise_notes_kept_alongside_real_change() {
		$res = $this->preview( array( 'seo_title' => 'New', 'notes' => ' <b>Did it</b> ' ) );

		$this->assertSame( 'Did it', $res['changes']['notes'] );
	}

	public function test_normalise_respects_permission_settings() {
		$llm = array(
			'focus_keyphrase'  => 'brand new',
			'meta_description' => 'desc',
			'seo_title'        => 'title',
			'image_alts'       => array( '/a.jpg' => 'alt' ),
			'body_html'        => '<p>kw ' . str_repeat( 'word ', 40 ) . '</p>',
		);
		$off = array(
			'fix_meta_desc' => 0,
			'fix_seo_title' => 0,
			'fix_focus_kw'  => 0,
			'fix_alt_text'  => 0,
			'fix_body'      => 0,
		);

		// Keep one issue detectable so the model is consulted: images w/o alt is an
		// alt-text issue, so leave fix_alt_text on for the detection run only.
		$res = $this->preview( $llm, array( 'post_content' => '<p>x</p><img src="/a.jpg">' ), array( 'focus' => '' ), $off );
		$this->assertSame( 'Checked (rank: ok, score: 50) — no actionable issues detected, so there is nothing to preview.', $res['message'] );

		$expected = array(
			'fix_meta_desc' => array( 'meta_description' ),
			'fix_seo_title' => array( 'seo_title' ),
			'fix_focus_kw'  => array( 'focus_keyphrase' ),
			'fix_alt_text'  => array( 'body_html', 'image_alts' ), // Alt edits are also injected into the body.
			'fix_body'      => array( 'body_html' ),
		);
		foreach ( array_keys( $off ) as $enabled ) {
			$only = array_merge( $off, array( $enabled => 1 ) );
			$res  = $this->preview( $llm, array( 'post_content' => '<p>x</p><img src="/a.jpg">' ), array( 'focus' => 'fix_body' === $enabled ? 'kw' : '' ), $only );
			$keys = array_keys( $res['changes'] );
			sort( $keys );
			$this->assertSame( $expected[ $enabled ], $keys, $enabled );
		}
	}

	// --- preview_post ----------------------------------------------------

	public function test_preview_missing_or_trashed_post() {
		$this->assertFalse( $this->opt->preview_post( 404 )['ok'] );

		$this->make_post( array( 'ID' => 2, 'post_status' => 'trash' ) );
		$this->assertSame( 'Post not found or trashed.', $this->opt->preview_post( 2 )['message'] );
	}

	public function test_preview_requires_ready_client() {
		$this->set_settings( array() ); // No key.
		$this->make_post( array( 'ID' => 1 ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertFalse( $res['ok'] );
		$this->assertStringContainsString( 'No LLM provider configured', $res['message'] );
	}

	public function test_preview_reports_scope_and_rank_and_never_writes() {
		$res = $this->preview( array( 'seo_title' => 'New' ), array( 'post_type' => 'page' ) );

		$this->assertTrue( $res['ok'] );
		$this->assertTrue( $res['preview'] );
		$this->assertFalse( $res['in_scope'] );
		$this->assertSame( 'ok', $res['rank'] );
		$this->assertSame( 50, $res['score'] );
		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[1] );
		$this->assertCount( 0, $this->db_calls );
	}

	public function test_preview_with_no_issues_skips_the_model() {
		Functions\expect( 'wp_remote_post' )->never();
		$settings = array( 'fix_meta_desc' => 0, 'fix_seo_title' => 0, 'fix_focus_kw' => 0, 'fix_alt_text' => 0, 'fix_body' => 0 );
		$this->set_settings_with_key( $settings );
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 60 ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( array(), $res['issues'] );
		$this->assertStringContainsString( 'nothing to preview', $res['message'] );
	}

	public function test_preview_surfaces_llm_error() {
		$this->set_settings_with_key();
		$this->make_post( array( 'ID' => 1 ) );
		Functions\when( 'wp_remote_post' )->justReturn( $this->http_response( 'boom', 500 ) );

		$res = $this->opt->preview_post( 1 );

		$this->assertFalse( $res['ok'] );
		$this->assertStringStartsWith( 'LLM error: ', $res['message'] );
	}

	public function test_preview_sends_prompt_with_issues_permissions_and_truncated_body() {
		$captured = null;
		$this->set_settings_with_key();
		$this->make_post( array( 'ID' => 1, 'post_title' => 'My Title', 'post_content' => '<p>' . str_repeat( 'x', 20000 ) . '</p><img src="/a.jpg" alt="old">' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = json_decode( $args['body'], true );
				return $this->http_response( '{"choices":[{"message":{"content":"{}"}}]}' );
			}
		);

		$this->opt->preview_post( 1 );

		$user = $captured['messages'][1]['content'];
		$this->assertStringContainsString( 'POST TITLE: My Title', $user );
		$this->assertStringContainsString( 'FOCUS KEYPHRASE: kw', $user );
		$this->assertStringContainsString( 'DETECTED ISSUES TO FIX:', $user );
		$this->assertStringContainsString( '- [meta_desc]', $user );
		$this->assertStringContainsString( '"allow_body_html":true', $user );
		$this->assertStringContainsString( 'truncated for analysis', $user );
		$this->assertStringContainsString( '"current_alt":"old"', $user );
		$this->assertStringContainsString( 'CURRENT META DESCRIPTION: (empty)', $user );
		$this->assertStringContainsString( 'SEO copy editor', $captured['messages'][0]['content'] );
	}

	public function test_prompt_without_keyphrase_asks_model_to_suggest_one() {
		$captured = null;
		$this->set_settings_with_key( array( 'fix_alt_text' => 0 ) );
		$this->make_post( array( 'ID' => 1 ) );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = json_decode( $args['body'], true );
				return $this->http_response( '{"choices":[{"message":{"content":"{}"}}]}' );
			}
		);

		$this->opt->preview_post( 1 );

		$user = $captured['messages'][1]['content'];
		$this->assertStringContainsString( '(none set', $user );
		$this->assertStringNotContainsString( 'Images in the post', $user );
	}

	// --- process_post ----------------------------------------------------

	/**
	 * The status/message recorded by the first tracking-table write.
	 *
	 * @return array
	 */
	private function tracked() {
		$call = $this->db_call( 'insert' );
		return $call ? $call[1] : array();
	}

	public function test_process_missing_post_is_error() {
		$this->make_wpdb();

		$res = $this->opt->process_post( 404 );

		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $res['status'] );
		$this->assertCount( 0, $this->db_calls );
	}

	public function test_process_out_of_scope_type_is_skipped() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 1, 'post_type' => 'page' ) );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_SKIPPED, $res['status'] );
		$this->assertStringContainsString( '"page"', $res['message'] );
	}

	public function test_process_skips_unchanged_already_handled_post_unless_forced() {
		$this->make_wpdb();
		$post = $this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$hash         = $this->opt->content_hash( $post, CQC_YO_Yoast_Reader::get_meta( 1 ) );
		$this->db_row = array( 'status' => 'optimized', 'content_hash' => $hash );
		$this->llm_returns( '{"seo_title":"Forced"}' );

		$res = $this->opt->process_post( 1 );
		$this->assertSame( CQC_YO_DB::STATUS_SKIPPED, $res['status'] );
		$this->assertSame( 'Already handled and unchanged since last run.', $res['message'] );

		$forced = $this->opt->process_post( 1, true );
		$this->assertSame( CQC_YO_DB::STATUS_OPTIMIZED, $forced['status'] );
	}

	public function test_process_non_candidate_is_recorded_as_skipped_with_rank() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 90 ) );
		$this->set_settings_with_key( array( 'fix_body' => 0 ) );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_SKIPPED, $res['status'] );
		$this->assertSame( 'Not "ok" rated (rank good).', $res['message'] );
		$row = $this->tracked();
		$this->assertSame( 'skipped', $row['status'] );
		$this->assertSame( 90, $row['seo_score_before'] );
		$this->assertStringContainsString( 'rank: good, score: 90', $row['message'] );
	}

	public function test_process_candidate_without_issues_is_no_change() {
		$this->make_wpdb();
		Functions\expect( 'wp_remote_post' )->never();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->set_settings_with_key( array( 'fix_meta_desc' => 0, 'fix_seo_title' => 0, 'fix_focus_kw' => 0, 'fix_alt_text' => 0, 'fix_body' => 0 ) );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_NOCHANGE, $res['status'] );
		$this->assertSame( '[]', $this->tracked()['issues_json'] );
	}

	public function test_process_without_api_key_is_error_and_records_issues() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->set_settings( array() );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $res['status'] );
		$this->assertSame( 'No LLM provider configured.', $res['message'] );
		$this->assertNotSame( '[]', $this->tracked()['issues_json'] );
	}

	public function test_process_llm_failure_is_recorded_with_provider_and_model() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		Functions\when( 'wp_remote_post' )->justReturn( $this->http_response( 'down', 503 ) );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $res['status'] );
		$row = $this->tracked();
		$this->assertSame( 'openai', $row['provider'] );
		$this->assertSame( 'gpt-4o-mini', $row['model'] );
		$this->assertStringStartsWith( 'LLM error: ', $row['message'] );
	}

	public function test_process_model_with_no_usable_changes_is_no_change() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->llm_returns( '{"notes":"nothing"}' );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_NOCHANGE, $res['status'] );
		$this->assertSame( 'Model returned no usable changes.', $res['message'] );
		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[1] );
	}

	public function test_process_draft_mode_stores_pending_and_leaves_live_post_alone() {
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		Functions\when( '_wp_put_post_revision' )->justReturn( 77 );
		$old = '<p>' . str_repeat( 'word ', 40 ) . '</p>';
		$new = '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>';
		$this->make_post( array( 'ID' => 1, 'post_content' => $old ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->llm_returns( wp_json_encode( array( 'meta_description' => 'New desc', 'body_html' => $new ) ) );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_OPTIMIZED, $res['status'] );
		$this->assertStringContainsString( 'Draft saved', $res['message'] );
		$this->assertStringContainsString( 'meta_description, body_html', $res['message'] );
		$this->assertStringContainsString( 'revision #77', $res['message'] );
		$this->assertSame( 'New desc', $this->meta[1]['_cqc_yo_pending']['meta_description'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $this->meta[1] );
		$row = $this->tracked();
		$this->assertSame( 'optimized', $row['status'] );
		$this->assertSame( 77, $row['revision_id'] );
		$this->assertSame( 'kw', $row['focus_keyphrase'] );
	}

	public function test_process_draft_mode_revision_failure_reports_no_revision() {
		$this->make_wpdb();
		Functions\when( '_wp_put_post_revision' )->justReturn( new WP_Error( 'x', 'y' ) );
		$old = '<p>' . str_repeat( 'word ', 40 ) . '</p>';
		$this->make_post( array( 'ID' => 1, 'post_content' => $old ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->llm_returns( wp_json_encode( array( 'body_html' => $old . ' more' ) ) );

		$res = $this->opt->process_post( 1 );

		$this->assertStringNotContainsString( 'revision #', $res['message'] );
		$this->assertSame( 0, $this->tracked()['revision_id'] );
	}

	public function test_process_per_run_apply_mode_overrides_setting() {
		$this->make_wpdb();
		Functions\when( 'wp_update_post' )->justReturn( 1 );
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->llm_returns( '{"meta_description":"Live desc"}' );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( 'Changes applied live to the post and Yoast fields.', $res['message'] );
		$this->assertSame( 'Live desc', $this->meta[1]['_yoast_wpseo_metadesc'] );
		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[1] );
	}

	public function test_process_invalid_override_falls_back_to_setting() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->set_settings_with_key( array( 'apply_mode' => 'draft' ) );
		$this->llm_returns( '{"meta_description":"Desc"}' );

		$res = $this->opt->process_post( 1, false, 'bogus' );

		$this->assertStringContainsString( 'Draft saved', $res['message'] );
	}

	// --- apply_changes / live writes -------------------------------------

	public function test_live_apply_preserves_post_dates_on_the_body_write_only() {
		$post     = $this->make_post( array( 'ID' => 5 ) );
		$captured = null;
		$result   = null;
		$other    = null;
		Filters\expectAdded( 'wp_insert_post_data' )->once()->whenHappen(
			function ( $callback, $priority, $args ) use ( &$captured ) {
				$captured = array( $callback, $priority, $args );
			}
		);
		Filters\expectRemoved( 'wp_insert_post_data' )->once();
		Functions\when( 'wp_update_post' )->alias(
			function ( $args ) use ( &$captured, &$result, &$other ) {
				$now    = array(
					'post_content'      => $args['post_content'],
					'post_date'         => 'NOW',
					'post_date_gmt'     => 'NOW',
					'post_modified'     => 'NOW',
					'post_modified_gmt' => 'NOW',
				);
				$result = $captured[0]( $now, array( 'ID' => $args['ID'] ) );
				$other  = $captured[0]( $now, array( 'ID' => 999 ) );
				return 5;
			}
		);

		$this->opt->apply_changes( $post, array( 'body_html' => '<p>new body</p>' ), 'auto' );

		$this->assertSame( 99, $captured[1] );
		$this->assertSame( 2, $captured[2] );
		$this->assertSame( '2020-01-02 03:04:05', $result['post_date'] );
		$this->assertSame( '2020-01-02 08:04:05', $result['post_date_gmt'] );
		$this->assertSame( '2021-02-03 04:05:06', $result['post_modified'] );
		$this->assertSame( '2021-02-03 09:05:06', $result['post_modified_gmt'] );
		$this->assertSame( '<p>new body</p>', $result['post_content'] );
		$this->assertSame( 'NOW', $other['post_date'], 'Other posts must not be touched.' );
		$this->assertSame( 'NOW', $other['post_modified'] );
	}

	public function test_live_apply_without_body_does_not_touch_post_row() {
		$post = $this->make_post( array( 'ID' => 5 ) );
		Functions\expect( 'wp_update_post' )->never();
		Filters\expectAdded( 'wp_insert_post_data' )->never();

		$this->opt->apply_changes( $post, array( 'seo_title' => 'T', 'focus_keyphrase' => 'kw' ), 'auto' );

		$this->assertSame( 'T', $this->meta[5]['_yoast_wpseo_title'] );
		$this->assertSame( 'kw', $this->meta[5]['_yoast_wpseo_focuskw'] );
	}

	public function test_live_apply_saves_revision_clears_pending_and_updates_score() {
		$post                          = $this->make_post( array( 'ID' => 5 ) );
		$this->meta[5]['_cqc_yo_pending'] = array( 'x' => 1 );
		$saved                         = null;
		Functions\when( 'wp_save_post_revision' )->alias(
			function ( $id ) use ( &$saved ) {
				$saved = $id;
			}
		);

		$this->opt->apply_changes( $post, array( 'meta_description' => 'D' ), 'auto' );

		$this->assertSame( 5, $saved );

		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[5] );
		$this->assertArrayHasKey( '_yoast_wpseo_linkdex', $this->meta[5] );
	}

	public function test_live_apply_skips_score_write_when_disabled() {
		$post = $this->make_post( array( 'ID' => 5 ) );
		$this->set_settings_with_key( array( 'update_yoast_score' => 0 ) );

		$this->opt->apply_changes( $post, array( 'meta_description' => 'D' ), 'auto' );

		$this->assertArrayNotHasKey( '_yoast_wpseo_linkdex', $this->meta[5] );
	}

	public function test_live_apply_fires_retranslate_hooks_for_default_language() {
		$post = $this->make_post( array( 'ID' => 5 ) );
		Actions\expectDone( 'cqc_yo_post_updated_live' )->once()->with( 5, array( 'meta_description' => 'D' ) );
		Actions\expectDone( 'cq_afi_retranslate_post' )->once()->with( 5 );

		$this->opt->apply_changes( $post, array( 'meta_description' => 'D' ), 'auto' );
	}

	public function test_live_apply_does_not_fire_retranslate_when_disabled() {
		$post = $this->make_post( array( 'ID' => 5 ) );
		$this->set_settings_with_key( array( 'retranslate_on_apply' => 0 ) );
		Actions\expectDone( 'cq_afi_retranslate_post' )->never();

		$this->opt->apply_changes( $post, array( 'meta_description' => 'D' ), 'auto' );
	}

	public function test_applying_live_flag_is_set_during_write_and_cleared_after() {
		$post  = $this->make_post( array( 'ID' => 5 ) );
		$seen  = null;
		Functions\when( 'wp_update_post' )->alias(
			function () use ( &$seen ) {
				$seen = CQC_YO_Optimizer::is_applying_live();
				return 5;
			}
		);

		$this->assertFalse( CQC_YO_Optimizer::is_applying_live() );
		$this->opt->apply_changes( $post, array( 'body_html' => 'b' ), 'auto' );

		$this->assertTrue( $seen );
		$this->assertFalse( CQC_YO_Optimizer::is_applying_live() );
	}

	public function test_applying_live_flag_is_cleared_even_when_write_throws() {
		$post = $this->make_post( array( 'ID' => 5 ) );
		Functions\when( 'wp_update_post' )->alias(
			function () {
				throw new RuntimeException( 'db down' );
			}
		);

		try {
			$this->opt->apply_changes( $post, array( 'body_html' => 'b' ), 'auto' );
			$this->fail( 'Expected exception.' );
		} catch ( RuntimeException $e ) {
			$this->assertFalse( CQC_YO_Optimizer::is_applying_live() );
		}
	}

	// --- apply_pending / discard_pending ---------------------------------

	public function test_apply_pending_requires_post_and_pending_changes() {
		$this->make_wpdb();

		$this->assertSame( 'Post not found.', $this->opt->apply_pending( 404 )['message'] );

		$this->make_post( array( 'ID' => 5 ) );
		$res = $this->opt->apply_pending( 5 );
		$this->assertFalse( $res['ok'] );
		$this->assertSame( 'No pending changes for this post.', $res['message'] );

		$this->meta[5]['_cqc_yo_pending'] = 'not-an-array';
		$this->assertFalse( $this->opt->apply_pending( 5 )['ok'] );
	}

	public function test_apply_pending_writes_live_and_marks_applied() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 5 ) );
		$this->meta[5]['_cqc_yo_pending'] = array( 'seo_title' => 'Pending title' );

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Pending title', $this->meta[5]['_yoast_wpseo_title'] );
		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[5] );
		$this->assertSame( 'applied', $this->tracked()['status'] );
	}

	public function test_apply_pending_drops_cut_body_for_long_post_but_keeps_other_fields() {
		$old = '<p>' . str_repeat( 'x', 24990 ) . '</p>';
		$cut = '<p>' . str_repeat( 'x', 17990 ) . '</p>';
		foreach ( array( false, true ) as $skip ) {
			$this->meta = array();
			$this->make_wpdb();
			$this->make_post( array( 'ID' => 5, 'post_content' => $old ) );
			$this->meta[5]['_cqc_yo_pending'] = array(
				'body_html' => $cut,
				'seo_title' => 'Pending title',
			);
			$writes = array();
			Functions\when( 'wp_update_post' )->alias(
				function ( $args ) use ( &$writes ) {
					$writes[] = $args;
					return 1;
				}
			);

			$res = $this->opt->apply_pending( 5, $skip );

			$this->assertTrue( $res['ok'] );
			$this->assertStringContainsString( 'body change was dropped', $res['message'] );
			$this->assertSame( array(), $writes );
			$this->assertSame( 'Pending title', $this->meta[5]['_yoast_wpseo_title'] );
		}
	}

	public function test_apply_pending_applies_alt_only_body_for_long_post() {
		$old  = '<p>' . str_repeat( 'x', 24990 ) . '</p><img src="/a.jpg">';
		$full = '<p>' . str_repeat( 'x', 24990 ) . '</p><img alt="New alt" src="/a.jpg">';
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 5, 'post_content' => $old ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'body_html'  => $full,
			'image_alts' => array( '/a.jpg' => 'New alt' ),
		);
		$writes = array();
		Functions\when( 'wp_update_post' )->alias(
			function ( $args ) use ( &$writes ) {
				$writes[] = $args;
				return 1;
			}
		);

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertStringNotContainsString( 'dropped', $res['message'] );
		$this->assertCount( 1, $writes );
		$this->assertSame( wp_slash( $full ), $writes[0]['post_content'] );
	}

	// --- post-write hash --------------------------------------------------

	/**
	 * Stub wp_update_post() so it rewrites the stored post, the way WordPress does
	 * (and, like a kses-filtered save, changes the content slightly on the way in).
	 *
	 * @return void
	 */
	private function stub_live_write() {
		Functions\when( 'wp_update_post' )->alias(
			function ( $args ) {
				$written               = clone $this->posts[ $args['ID'] ];
				$written->post_content = $args['post_content'] . '<!-- filtered -->';
				$this->posts[ $args['ID'] ] = $written;
				return $args['ID'];
			}
		);
	}

	/**
	 * Hash of a post as it is currently stored.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private function stored_hash( $id ) {
		return $this->opt->content_hash( $this->posts[ $id ], CQC_YO_Yoast_Reader::get_meta( $id ) );
	}

	public function test_process_auto_mode_stores_the_post_write_hash_and_is_not_picked_up_again() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '1' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		$this->stub_live_write();
		$old = '<p>' . str_repeat( 'word ', 40 ) . '</p>';
		$new = '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>';
		$this->make_post( array( 'ID' => 1, 'post_content' => $old ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( wp_json_encode( array( 'meta_description' => 'New desc', 'body_html' => $new ) ) );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( CQC_YO_DB::STATUS_OPTIMIZED, $res['status'] );
		$this->assertStringContainsString( '<!-- filtered -->', $this->posts[1]->post_content );
		$row = $this->tracked();
		$this->assertNotSame( $before, $row['content_hash'] );
		$this->assertSame( $this->stored_hash( 1 ), $row['content_hash'] );

		// The next sweep, on-save pass or find_candidates() leaves it alone.
		$this->db_row = array( 'status' => $row['status'], 'content_hash' => $row['content_hash'] );
		$this->assertTrue( CQC_YO_DB::already_handled( 1, $this->stored_hash( 1 ) ) );
		$this->assertSame( array(), $this->opt->find_candidates( CQC_YO_Settings::get(), 10, true ) );
		$again = $this->opt->process_post( 1 );
		$this->assertSame( CQC_YO_DB::STATUS_SKIPPED, $again['status'] );
		$this->assertSame( 'Already handled and unchanged since last run.', $again['message'] );
	}

	public function test_post_edited_after_our_live_write_is_picked_up_again() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '1' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		$this->stub_live_write();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->llm_returns( '{"meta_description":"Live desc"}' );

		$this->opt->process_post( 1, false, 'auto' );
		$row          = $this->tracked();
		$this->db_row = array( 'status' => $row['status'], 'content_hash' => $row['content_hash'] );
		$this->assertSame( array(), $this->opt->find_candidates( CQC_YO_Settings::get(), 10, true ) );

		$this->meta[1]['_yoast_wpseo_metadesc'] = 'Edited by an author';

		$this->assertSame( array( 1 ), $this->opt->find_candidates( CQC_YO_Settings::get(), 10, true ) );
	}

	public function test_apply_pending_stores_the_post_write_hash() {
		$this->make_wpdb();
		$this->stub_live_write();
		$old = '<p>' . str_repeat( 'word ', 40 ) . '</p>';
		$this->make_post( array( 'ID' => 5, 'post_content' => $old ) );
		$this->set_yoast( 5, array( 'focus' => 'kw', 'score' => 50 ) );
		$before                           = $this->stored_hash( 5 );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>',
			'seo_title' => 'Pending title',
		);

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$row = $this->tracked();
		$this->assertSame( 'applied', $row['status'] );
		$this->assertNotSame( $before, $row['content_hash'] );
		$this->assertSame( $this->stored_hash( 5 ), $row['content_hash'] );
		$this->db_row = array( 'status' => $row['status'], 'content_hash' => $row['content_hash'] );
		$this->assertTrue( CQC_YO_DB::already_handled( 5, $this->stored_hash( 5 ) ) );
	}

	// --- pending changes against a post that changed since the draft ------

	public function test_process_draft_mode_stores_the_hash_the_change_was_built_from() {
		$this->make_wpdb();
		Functions\when( '_wp_put_post_revision' )->justReturn( 77 );
		$this->make_post( array( 'ID' => 1, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( wp_json_encode( array( 'meta_description' => 'New desc' ) ) );

		$this->opt->process_post( 1 );

		$this->assertSame( $before, $this->meta[1]['_cqc_yo_pending'][ CQC_YO_Optimizer::PENDING_HASH_KEY ] );
		$this->assertArrayNotHasKey( CQC_YO_Optimizer::PENDING_HASH_KEY, json_decode( $this->tracked()['changes_json'], true ), 'The hash is not part of the change set shown in the history.' );
	}

	public function test_apply_pending_refuses_when_the_post_changed_since_the_draft() {
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		Functions\expect( 'wp_save_post_revision' )->never();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>Original</p>' ) );
		$base = $this->stored_hash( 5 );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'body_html'                         => '<p>Optimized original</p>',
			'seo_title'                         => 'Pending title',
			CQC_YO_Optimizer::PENDING_HASH_KEY => $base,
		);
		// The author edits the post after the Draft run.
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>Original plus the author\'s later edit</p>' ) );

		foreach ( array( false, true ) as $skip ) {
			$res = $this->opt->apply_pending( 5, $skip );

			$this->assertFalse( $res['ok'] );
			$this->assertTrue( $res['skipped'] );
			$this->assertStringContainsString( 'changed since', $res['message'] );
			$this->assertArrayHasKey( '_cqc_yo_pending', $this->meta[5], 'The pending change stays until it is discarded.' );
			$this->assertArrayNotHasKey( '_yoast_wpseo_title', $this->meta[5] );
		}
	}

	public function test_apply_pending_checks_an_older_pending_change_against_the_tracking_row() {
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>Edited after the draft</p>' ) );
		// Saved before the hash was stored with the change: the draft run's row holds it.
		$this->db_row                     = array( 'status' => 'optimized', 'content_hash' => 'hash-at-draft-time' );
		$this->meta[5]['_cqc_yo_pending'] = array( 'body_html' => '<p>Old optimized body</p>' );

		$res = $this->opt->apply_pending( 5 );

		$this->assertFalse( $res['ok'] );
		$this->assertTrue( $res['skipped'] );
		$this->assertArrayHasKey( '_cqc_yo_pending', $this->meta[5] );
	}

	public function test_apply_pending_applies_when_the_post_is_unchanged_and_hides_the_hash_from_hooks() {
		$this->make_wpdb();
		$this->stub_live_write();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 5, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'seo_title'                         => 'Pending title',
			CQC_YO_Optimizer::PENDING_HASH_KEY => $this->stored_hash( 5 ),
		);
		Actions\expectDone( 'cqc_yo_post_updated_live' )->once()->with( 5, array( 'seo_title' => 'Pending title' ) );

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Pending title', $this->meta[5]['_yoast_wpseo_title'] );
		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[5] );
	}

	public function test_apply_pending_with_only_a_dropped_body_writes_nothing() {
		$old = '<p>' . str_repeat( 'x', 24990 ) . '</p>';
		$cut = '<p>' . str_repeat( 'x', 17990 ) . '</p>';
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		Functions\expect( 'wp_save_post_revision' )->never();
		Actions\expectDone( 'cq_afi_retranslate_post' )->never();
		Actions\expectDone( 'cqc_yo_post_updated_live' )->never();
		$this->make_post( array( 'ID' => 5, 'post_content' => $old ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'body_html' => $cut,
			'notes'     => 'Shortened.',
		);

		$res = $this->opt->apply_pending( 5, true );

		$this->assertTrue( $res['ok'] );
		$this->assertTrue( $res['nochange'] );
		$this->assertStringContainsString( 'Nothing applied', $res['message'] );
		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[5], 'Nothing is left to apply, so the pending change is cleared.' );
		$this->assertSame( CQC_YO_DB::STATUS_NOCHANGE, $this->tracked()['status'] );
	}

	// --- hook errors and failed writes ------------------------------------

	/**
	 * Make a listener on cq_afi_retranslate_post throw.
	 *
	 * @return void
	 */
	private function throwing_retranslate_listener() {
		Actions\expectDone( 'cq_afi_retranslate_post' )->once()->andThrow( new RuntimeException( 'translator down' ) );
	}

	public function test_process_auto_mode_survives_a_throwing_hook_and_keeps_the_post_write_hash() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '1' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		$this->stub_live_write();
		$this->throwing_retranslate_listener();
		$this->make_post( array( 'ID' => 1, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( wp_json_encode( array( 'meta_description' => 'New desc', 'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>' ) ) );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( CQC_YO_DB::STATUS_OPTIMIZED, $res['status'] );
		$row = $this->tracked();
		$this->assertStringContainsString( 'A post-update hook failed: RuntimeException', $row['message'] );
		$this->assertNotSame( $before, $row['content_hash'] );
		$this->assertSame( $this->stored_hash( 1 ), $row['content_hash'] );
		$this->db_row = array( 'status' => $row['status'], 'content_hash' => $row['content_hash'] );
		$this->assertTrue( CQC_YO_DB::already_handled( 1, $this->stored_hash( 1 ) ) );
	}

	public function test_apply_pending_survives_a_throwing_hook_and_keeps_the_post_write_hash() {
		$this->make_wpdb();
		$this->stub_live_write();
		$this->throwing_retranslate_listener();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 5, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>',
			'seo_title' => 'Pending title',
		);

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertStringContainsString( 'A post-update hook failed: RuntimeException', $res['message'] );
		$row = $this->tracked();
		$this->assertSame( 'applied', $row['status'] );
		$this->assertSame( $this->stored_hash( 5 ), $row['content_hash'] );
		$this->db_row = array( 'status' => $row['status'], 'content_hash' => $row['content_hash'] );
		$this->assertTrue( CQC_YO_DB::already_handled( 5, $this->stored_hash( 5 ) ) );
	}

	/**
	 * Stub wp_update_post() as a save whose listener throws, after the body was
	 * stored ($saves true) or before ($saves false).
	 *
	 * @param bool $saves Whether the body is stored before the throw.
	 * @return void
	 */
	private function stub_throwing_write( $saves ) {
		Functions\when( 'wp_update_post' )->alias(
			function ( $args ) use ( $saves ) {
				if ( $saves ) {
					$written                    = clone $this->posts[ $args['ID'] ];
					$written->post_content      = $args['post_content'];
					$this->posts[ $args['ID'] ] = $written;
				}
				throw new RuntimeException( 'listener down' );
			}
		);
	}

	/**
	 * The temp file the PHP error log points at for this test (see setUp()).
	 *
	 * @return string The file path.
	 */
	private function capture_error_log() {
		return $this->error_log[1];
	}

	public function test_auto_write_whose_save_hook_throws_after_saving_is_tracked_with_the_post_write_hash() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '1' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		$this->stub_throwing_write( true );
		$log = $this->capture_error_log();
		$this->make_post( array( 'ID' => 1, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( wp_json_encode( array( 'meta_description' => 'New desc', 'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>' ) ) );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $res['status'] );
		$this->assertStringContainsString( 'a save hook raised RuntimeException', $res['message'] );
		$this->assertStringContainsString( 'The body was saved', $res['message'] );
		$this->assertFalse( CQC_YO_Optimizer::is_applying_live() );
		$row = $this->tracked();
		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $row['status'] );
		$this->assertNotSame( $before, $row['content_hash'] );
		$this->assertSame( $this->stored_hash( 1 ), $row['content_hash'], 'Our own write is not taken for an edit.' );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $this->meta[1] );
		$this->assertStringContainsString( 'wp_update_post raised RuntimeException: listener down', (string) file_get_contents( $log ) );
	}

	public function test_auto_write_whose_save_hook_throws_before_saving_keeps_the_old_hash() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '1' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		$this->stub_throwing_write( false );
		$this->capture_error_log();
		$this->make_post( array( 'ID' => 1, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( wp_json_encode( array( 'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>' ) ) );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $res['status'] );
		$this->assertStringNotContainsString( 'The body was saved', $res['message'] );
		$this->assertSame( $before, $this->tracked()['content_hash'] );
	}

	public function test_apply_pending_whose_save_hook_throws_keeps_pending_and_tracks_the_post_write_hash() {
		$this->make_wpdb();
		$this->stub_throwing_write( true );
		$this->capture_error_log();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>',
			'seo_title' => 'Pending title',
		);

		$res = $this->opt->apply_pending( 5 );

		$this->assertFalse( $res['ok'] );
		$this->assertStringContainsString( 'The body was saved', $res['message'] );
		$this->assertArrayHasKey( '_cqc_yo_pending', $this->meta[5] );
		$row = $this->tracked();
		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $row['status'] );
		$this->assertSame( $this->stored_hash( 5 ), $row['content_hash'] );
	}

	public function test_a_failing_first_hook_is_named_logged_and_the_second_is_reported_skipped() {
		$this->make_wpdb();
		$this->stub_live_write();
		$log = $this->capture_error_log();
		Actions\expectDone( 'cqc_yo_post_updated_live' )->once()->andThrow( new RuntimeException( 'listener says no' ) );
		Actions\expectDone( 'cq_afi_retranslate_post' )->never();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->meta[5]['_cqc_yo_pending'] = array( 'seo_title' => 'Pending title' );

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertStringContainsString( 'A post-update hook failed: RuntimeException in cqc_yo_post_updated_live.', $res['message'] );
		$this->assertStringContainsString( 'The cq_afi_retranslate_post hook was skipped.', $res['message'] );
		$this->assertStringContainsString( 'cqc_yo_post_updated_live raised RuntimeException: listener says no', (string) file_get_contents( $log ) );
	}

	public function test_hook_failures_are_not_logged_when_logging_is_off() {
		$this->make_wpdb();
		$this->set_settings_with_key( array( 'enable_logging' => 0 ) );
		$this->stub_live_write();
		$log = $this->capture_error_log();
		$this->throwing_retranslate_listener();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->meta[5]['_cqc_yo_pending'] = array( 'seo_title' => 'Pending title' );

		$res = $this->opt->apply_pending( 5 );

		$this->assertStringContainsString( 'A post-update hook failed: RuntimeException in cq_afi_retranslate_post.', $res['message'] );
		$this->assertSame( '', (string) file_get_contents( $log ) );
	}

	public function test_process_does_not_replace_pending_changes_after_a_failed_apply() {
		$this->make_wpdb();
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		Functions\expect( 'wp_remote_post' )->never();
		$this->make_post( array( 'ID' => 1, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->meta[1]['_cqc_yo_pending'] = array( 'seo_title' => 'Reviewed title' );
		$this->db_row                     = array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => 1, 'updated_at' => '2025-01-01 00:00:00' );

		$res = $this->opt->process_post( 1 );

		$this->assertSame( CQC_YO_DB::STATUS_SKIPPED, $res['status'] );
		$this->assertStringContainsString( 'pending changes are waiting for review', $res['message'] );
		$this->assertSame( array( 'seo_title' => 'Reviewed title' ), $this->meta[1]['_cqc_yo_pending'] );
	}

	public function test_live_write_skips_the_hooks_when_the_post_is_no_longer_public_after_the_write() {
		$this->make_wpdb();
		Actions\expectDone( 'cqc_yo_post_updated_live' )->never();
		Actions\expectDone( 'cq_afi_retranslate_post' )->never();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->meta[5]['_cqc_yo_pending'] = array(
			'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>',
			'seo_title' => 'Pending title',
		);
		// Someone makes the post private while the write is in progress.
		Functions\when( 'wp_update_post' )->alias(
			function () {
				$this->posts[5]->post_status = 'private';
				return 5;
			}
		);

		$res = $this->opt->apply_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Pending title', $this->meta[5]['_yoast_wpseo_title'] );
	}

	public function test_process_auto_mode_failed_write_is_error_without_post_write_hash_or_hooks() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '1' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		Functions\when( 'wp_update_post' )->justReturn( new WP_Error( 'db_update_error', 'Could not update' ) );
		Actions\expectDone( 'cqc_yo_post_updated_live' )->never();
		Actions\expectDone( 'cq_afi_retranslate_post' )->never();
		$this->make_post( array( 'ID' => 1, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( wp_json_encode( array( 'meta_description' => 'New desc', 'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>' ) ) );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $res['status'] );
		$this->assertSame( 'Writing the post failed: Could not update', $res['message'] );
		$row = $this->tracked();
		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $row['status'] );
		$this->assertSame( $before, $row['content_hash'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $this->meta[1] );
		$this->db_row = array( 'status' => $row['status'], 'content_hash' => $row['content_hash'] );
		$this->assertFalse( CQC_YO_DB::already_handled( 1, $this->stored_hash( 1 ) ) );
	}

	public function test_process_auto_mode_write_returning_zero_is_error() {
		$this->make_wpdb();
		Functions\when( 'wp_update_post' )->justReturn( 0 );
		$this->make_post( array( 'ID' => 1, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->llm_returns( wp_json_encode( array( 'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>' ) ) );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $res['status'] );
		$this->assertStringStartsWith( 'Writing the post failed: ', $res['message'] );
	}

	public function test_apply_pending_failed_write_keeps_pending_meta_and_records_error() {
		$this->make_wpdb();
		Functions\when( 'wp_update_post' )->justReturn( new WP_Error( 'db_update_error', 'Could not update' ) );
		Actions\expectDone( 'cqc_yo_post_updated_live' )->never();
		Actions\expectDone( 'cq_afi_retranslate_post' )->never();
		$this->make_post( array( 'ID' => 5, 'post_content' => '<p>' . str_repeat( 'word ', 40 ) . '</p>' ) );
		$pending                          = array(
			'body_html' => '<p>kw ' . str_repeat( 'word ', 39 ) . '</p>',
			'seo_title' => 'Pending title',
		);
		$this->meta[5]['_cqc_yo_pending'] = $pending;

		$res = $this->opt->apply_pending( 5 );

		$this->assertFalse( $res['ok'] );
		$this->assertSame( 'Writing the post failed: Could not update', $res['message'] );
		$this->assertSame( $pending, $this->meta[5]['_cqc_yo_pending'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_title', $this->meta[5] );
		$row = $this->tracked();
		$this->assertSame( CQC_YO_DB::STATUS_ERROR, $row['status'] );
		$this->assertArrayNotHasKey( 'content_hash', $row );
	}

	public function test_process_draft_mode_keeps_the_pre_write_hash() {
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( '{"meta_description":"Desc"}' );

		$this->opt->process_post( 1, false, 'draft' );

		$this->assertSame( $before, $this->tracked()['content_hash'] );
		$this->assertSame( $this->stored_hash( 1 ), $this->tracked()['content_hash'] );
	}

	public function test_flagged_auto_run_is_held_as_draft_and_keeps_the_pre_write_hash() {
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$before = $this->stored_hash( 1 );
		$this->llm_returns( '{"meta_description":"Let us delve into kw"}' );

		$res = $this->opt->process_post( 1, false, 'auto' );

		$this->assertStringContainsString( 'held for review', $res['message'] );
		$this->assertSame( $before, $this->tracked()['content_hash'] );
	}

	public function test_our_own_live_write_does_not_schedule_an_on_save_rerun() {
		$this->make_wpdb();
		$this->set_settings_with_key( array( 'run_on_save' => 1 ) );
		$cron      = new CQC_YO_Cron( $this->opt, null );
		$scheduled = array();
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args ) use ( &$scheduled ) {
				$scheduled[] = array( $hook, $args );
				return true;
			}
		);
		// WordPress fires save_post from inside wp_update_post().
		Functions\when( 'wp_update_post' )->alias(
			function ( $args ) use ( $cron ) {
				$cron->on_save_post( $args['ID'], $this->posts[ $args['ID'] ], true );
				return $args['ID'];
			}
		);
		$post = $this->make_post( array( 'ID' => 5 ) );

		$this->opt->apply_changes( $post, array( 'body_html' => 'b' ), 'auto' );
		$this->assertSame( array(), $scheduled );

		// Control: the same save from anyone else is queued.
		$cron->on_save_post( 5, $post, true );
		$this->assertCount( 1, $scheduled );
	}

	public function test_discard_pending_clears_meta_and_marks_no_change() {
		$this->make_wpdb();
		$this->meta[5]['_cqc_yo_pending'] = array( 'seo_title' => 'x' );

		$res = $this->opt->discard_pending( 5 );

		$this->assertTrue( $res['ok'] );
		$this->assertArrayNotHasKey( '_cqc_yo_pending', $this->meta[5] );
		$this->assertSame( 'no_change', $this->tracked()['status'] );
	}

	// --- is_default_language (Polylang absent) ---------------------------

	public function test_default_language_true_when_filter_off_or_polylang_absent() {
		$this->assertTrue( CQC_YO_Optimizer::is_default_language( 1, array( 'polylang_default_only' => 0 ) ) );
		$this->assertTrue( CQC_YO_Optimizer::is_default_language( 1, array( 'polylang_default_only' => 1 ) ) );
		$this->assertTrue( CQC_YO_Optimizer::is_default_language( 1 ) ); // Settings fetched.
	}

	// --- privacy: only published, unprotected posts reach the LLM ---------

	/**
	 * @return array
	 */
	public function unsendable_post_provider() {
		return array(
			'draft'     => array( array( 'post_status' => 'draft' ) ),
			'pending'   => array( array( 'post_status' => 'pending' ) ),
			'future'    => array( array( 'post_status' => 'future' ) ),
			'private'   => array( array( 'post_status' => 'private' ) ),
			'password'  => array( array( 'post_password' => 'secret' ) ),
			'not viewable type' => array( array( 'post_type' => 'flamingo_inbound' ) ),
		);
	}

	/**
	 * @dataProvider unsendable_post_provider
	 *
	 * @param array $fields Post fields.
	 */
	public function test_process_skips_unsendable_posts_without_calling_the_llm( array $fields ) {
		$this->make_wpdb();
		$this->make_post( array_merge( array( 'ID' => 1 ), $fields ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		Functions\expect( 'wp_remote_post' )->never();

		$res = $this->opt->process_post( 1, true );

		$this->assertSame( CQC_YO_DB::STATUS_SKIPPED, $res['status'] );
		$this->assertSame( CQC_YO_Optimizer::NOT_SENDABLE_MESSAGE, $res['message'] );
	}

	/**
	 * @dataProvider unsendable_post_provider
	 *
	 * @param array $fields Post fields.
	 */
	public function test_preview_refuses_unsendable_posts_without_calling_the_llm( array $fields ) {
		$this->make_post( array_merge( array( 'ID' => 1 ), $fields ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		Functions\expect( 'wp_remote_post' )->never();

		$res = $this->opt->preview_post( 1 );

		$this->assertFalse( $res['ok'] );
		$this->assertSame( CQC_YO_Optimizer::NOT_SENDABLE_MESSAGE, $res['message'] );
	}

	/**
	 * @dataProvider unsendable_post_provider
	 *
	 * @param array $fields Post fields.
	 */
	public function test_apply_pending_refuses_a_post_that_is_no_longer_public( array $fields ) {
		$this->make_wpdb();
		Functions\expect( 'wp_update_post' )->never();
		Actions\expectDone( 'cqc_yo_post_updated_live' )->never();
		Actions\expectDone( 'cq_afi_retranslate_post' )->never();
		$this->make_post( array_merge( array( 'ID' => 5 ), $fields ) );
		$pending                          = array( 'seo_title' => 'Pending title' );
		$this->meta[5]['_cqc_yo_pending'] = $pending;

		$res = $this->opt->apply_pending( 5 );

		$this->assertFalse( $res['ok'] );
		$this->assertTrue( $res['skipped'] );
		$this->assertStringStartsWith( 'Not applied: this post is no longer published', $res['message'] );
		$this->assertSame( $pending, $this->meta[5]['_cqc_yo_pending'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_title', $this->meta[5] );
	}

	public function test_preview_still_works_for_a_normal_published_post() {
		$res = $this->preview( array( 'seo_title' => 'New' ) );

		$this->assertTrue( $res['ok'] );
		$this->assertArrayHasKey( 'seo_title', $res['changes'] );
	}

	public function test_find_candidates_sql_excludes_password_protected_posts() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->twice()->andReturn( array(), array() );

		$this->opt->find_candidates( CQC_YO_Settings::get(), 50, false );

		$queries = 0;
		foreach ( $this->db_calls as $c ) {
			if ( 'prepare' === $c[0] ) {
				++$queries;
				$this->assertStringContainsString( "p.post_status = 'publish'", $c[1][0] );
				$this->assertStringContainsString( "p.post_password = ''", $c[1][0] );
			}
		}
		$this->assertSame( 2, $queries );
	}

	public function test_process_normal_published_post_still_calls_the_llm() {
		$this->make_wpdb();
		$this->make_post( array( 'ID' => 1 ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		$this->llm_returns( '{"meta_description":"A new description"}' );

		$res = $this->opt->process_post( 1, true, 'draft' );

		$this->assertNotSame( CQC_YO_DB::STATUS_SKIPPED, $res['status'] );
	}

	// --- find_candidates -------------------------------------------------

	public function test_find_candidates_merges_ok_window_and_no_keyphrase_posts_without_duplicates() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->twice()->andReturn( array( '1', '2' ), array( '2', '3' ) );

		$ids = $this->opt->find_candidates( CQC_YO_Settings::get(), 50, false );

		$this->assertSame( array( 1, 2, 3 ), $ids );
		$window = null;
		foreach ( $this->db_calls as $c ) {
			if ( 'prepare' === $c[0] && false !== strpos( $c[1][0], 'BETWEEN' ) ) {
				$window = $c[1];
			}
		}
		// prepare( $sql, $params ): the window query binds post types, min, max, limit.
		$this->assertSame( array( 'post', 41, 70, 50 ), $window[1] );
	}

	public function test_find_candidates_queries_only_viewable_post_types() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->twice()->andReturn( array(), array() );
		$this->set_settings_with_key( array( 'post_types' => array( 'post', 'wp_navigation', 'page', 'flamingo_inbound' ) ) );

		$this->opt->find_candidates( CQC_YO_Settings::get(), 50, false );

		$queries = 0;
		foreach ( $this->db_calls as $c ) {
			if ( 'prepare' === $c[0] ) {
				++$queries;
				$this->assertStringContainsString( 'IN (%s,%s)', $c[1][0] );
				$this->assertSame( array( 'post', 'page' ), array_slice( $c[1][1], 0, 2 ) );
				$this->assertNotContains( 'wp_navigation', $c[1][1] );
				$this->assertNotContains( 'flamingo_inbound', $c[1][1] );
			}
		}
		$this->assertSame( 2, $queries );
	}

	public function test_find_candidates_runs_no_query_when_no_post_type_is_viewable() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->never();
		$this->set_settings_with_key( array( 'post_types' => array( 'wp_navigation', 'flamingo_inbound' ) ) );

		$this->assertSame( array(), $this->opt->find_candidates( CQC_YO_Settings::get(), 50, false ) );
		$this->assertCount( 0, $this->db_calls );
	}

	public function test_find_candidates_skips_no_keyphrase_query_when_disabled() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->once()->andReturn( array( '4' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );

		$this->assertSame( array( 4 ), $this->opt->find_candidates( CQC_YO_Settings::get(), 10, false ) );
	}

	public function test_find_candidates_builds_placeholders_for_each_post_type() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$this->set_settings_with_key( array( 'post_types' => array( 'post', 'page', 'news' ) ) );

		$this->opt->find_candidates( CQC_YO_Settings::get(), 10, false );

		$found = false;
		foreach ( $this->db_calls as $c ) {
			if ( 'prepare' === $c[0] && false !== strpos( $c[1][0], 'IN (%s,%s,%s)' ) ) {
				$found = true;
			}
		}
		$this->assertTrue( $found );
	}

	public function test_find_candidates_filters_out_already_handled_posts() {
		$wpdb = $this->make_wpdb();
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '1', '2', '3' ) );
		$this->set_settings_with_key( array( 'include_no_keyphrase' => 0 ) );
		$p1 = $this->make_post( array( 'ID' => 1 ) );
		$this->make_post( array( 'ID' => 2, 'post_content' => 'edited since last run' ) );
		// Post 3 does not exist: skipped.
		$hash         = $this->opt->content_hash( $p1, CQC_YO_Yoast_Reader::get_meta( 1 ) );
		$this->db_row = array( 'status' => 'optimized', 'content_hash' => $hash );

		// The fake returns the same row for every post; only post 1 matches its hash.
		$ids = $this->opt->find_candidates( CQC_YO_Settings::get(), 10, true );

		$this->assertSame( array( 2 ), $ids );
	}

	public function test_long_post_never_accepts_model_body_html() {
		$old = '<p>' . str_repeat( 'x', 24990 ) . '</p>';
		$cut = '<p>' . str_repeat( 'x', 17990 ) . '</p>';
		$res = $this->preview( array( 'body_html' => $cut, 'seo_title' => 'T' ), array( 'post_content' => $old ) );

		$this->assertArrayNotHasKey( 'body_html', $res['changes'] );
		$this->assertSame( 'T', $res['changes']['seo_title'] );
	}

	public function test_short_post_still_accepts_valid_body_html() {
		$old = '<p>' . str_repeat( 'word ', 400 ) . '</p>';
		$new = '<p>kw ' . str_repeat( 'word ', 399 ) . '</p>';
		$res = $this->preview( array( 'body_html' => $new ), array( 'post_content' => $old ) );

		$this->assertSame( $new, $res['changes']['body_html'] );
	}

	public function test_long_post_still_gets_alt_text_injected_into_original_body() {
		$old = '<p>' . str_repeat( 'x', 24990 ) . '</p><img src="/a.jpg">';
		$res = $this->preview(
			array(
				'body_html'  => '<p>' . str_repeat( 'x', 17990 ) . '</p>',
				'image_alts' => array( '/a.jpg' => 'New alt' ),
			),
			array( 'post_content' => $old )
		);

		$body = $res['changes']['body_html'];
		$this->assertStringContainsString( 'alt="New alt"', $body );
		$this->assertStringContainsString( str_repeat( 'x', 24990 ), $body );
	}

	public function test_truncated_prompt_tells_model_body_html_must_be_null() {
		$captured = null;
		$this->set_settings_with_key();
		$this->make_post( array( 'ID' => 1, 'post_title' => 'T', 'post_content' => '<p>' . str_repeat( 'x', 20000 ) . '</p>' ) );
		$this->set_yoast( 1, array( 'focus' => 'kw', 'score' => 50 ) );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = json_decode( $args['body'], true );
				return $this->http_response( '{"choices":[{"message":{"content":"{}"}}]}' );
			}
		);

		$this->opt->preview_post( 1 );

		$this->assertStringContainsString( 'body_html MUST be null', $captured['messages'][1]['content'] );
	}
}
