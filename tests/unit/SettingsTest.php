<?php
/**
 * Tests for settings defaults, sanitising and key storage.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_Settings
 */
class SettingsTest extends CQC_YO_TestCase {

	/**
	 * Stub the cron functions with no schedule present, unless a test overrides.
	 *
	 * @param int|false $next Next scheduled timestamp.
	 */
	private function stub_cron( $next = false ) {
		Functions\when( 'wp_next_scheduled' )->justReturn( $next );
		Functions\when( 'wp_unschedule_event' )->justReturn( true );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
	}

	protected function setUp(): void {
		parent::setUp();
		// The two cron tests set their own expectations (Brain Monkey cannot
		// redefine a function it already stubbed).
		if ( ! in_array( $this->getName(), array( 'test_save_reschedules_cron', 'test_save_schedules_cron_when_none_existed' ), true ) ) {
			$this->stub_cron();
		}
	}

	public function test_get_merges_saved_over_defaults() {
		$this->set_settings( array( 'min_score' => 50 ) );

		$s = CQC_YO_Settings::get();

		$this->assertSame( 50, $s['min_score'] );
		$this->assertSame( 70, $s['max_score'] );
		$this->assertSame( 'openai', $s['default_provider'] );
	}

	public function test_get_survives_non_array_option() {
		$this->options[ CQC_YO_OPTION_KEY ] = 'garbage';

		$this->assertSame( CQC_YO_Settings::defaults(), CQC_YO_Settings::get() );
	}

	public function test_value_returns_setting_or_fallback() {
		$this->assertSame( 15, CQC_YO_Settings::value( 'cron_batch_size' ) );
		$this->assertSame( 'fallback', CQC_YO_Settings::value( 'nope', 'fallback' ) );
		$this->assertNull( CQC_YO_Settings::value( 'nope' ) );
	}

	public function test_save_rejects_unknown_enum_values() {
		$out = CQC_YO_Settings::save(
			array(
				'default_provider' => 'skynet',
				'apply_mode'       => 'yolo',
				'cron_recurrence'  => 'every_second',
			)
		);

		$this->assertSame( 'openai', $out['default_provider'] );
		$this->assertSame( 'draft', $out['apply_mode'] );
		$this->assertSame( 'daily', $out['cron_recurrence'] );
	}

	public function test_save_accepts_valid_enum_values() {
		$out = CQC_YO_Settings::save(
			array(
				'default_provider' => 'anthropic',
				'apply_mode'       => 'auto',
				'cron_recurrence'  => 'hourly',
			)
		);

		$this->assertSame( 'anthropic', $out['default_provider'] );
		$this->assertSame( 'auto', $out['apply_mode'] );
		$this->assertSame( 'hourly', $out['cron_recurrence'] );
		$this->assertSame( $out, $this->options[ CQC_YO_OPTION_KEY ] );
	}

	public function test_save_normalises_checkboxes_to_zero_or_one() {
		$out = CQC_YO_Settings::save(
			array(
				'fix_meta_desc' => 'on',
				'fix_seo_title' => '1',
				'fix_body'      => '',
			)
		);

		$this->assertSame( 1, $out['fix_meta_desc'] );
		$this->assertSame( 1, $out['fix_seo_title'] );
		$this->assertSame( 0, $out['fix_body'] );
		$this->assertSame( 0, $out['fix_alt_text'] ); // Absent = unchecked.
		$this->assertSame( 0, $out['update_yoast_score'] );
	}

	/**
	 * @dataProvider score_window_provider
	 *
	 * @param array $input    Input min/max.
	 * @param int   $expected_min Expected min.
	 * @param int   $expected_max Expected max.
	 */
	public function test_save_clamps_and_orders_score_window( array $input, $expected_min, $expected_max ) {
		$out = CQC_YO_Settings::save( $input );

		$this->assertSame( $expected_min, $out['min_score'] );
		$this->assertSame( $expected_max, $out['max_score'] );
	}

	/**
	 * @return array
	 */
	public function score_window_provider() {
		return array(
			'defaults when absent' => array( array(), 41, 70 ),
			'normal'               => array( array( 'min_score' => '30', 'max_score' => '60' ), 30, 60 ),
			'clamped low'          => array( array( 'min_score' => '-5', 'max_score' => '0' ), 1, 1 ),
			'clamped high'         => array( array( 'min_score' => '500', 'max_score' => '900' ), 100, 100 ),
			'swapped when reversed' => array( array( 'min_score' => '80', 'max_score' => '20' ), 20, 80 ),
		);
	}

	public function test_save_clamps_batch_size() {
		$this->assertSame( 100, CQC_YO_Settings::save( array( 'cron_batch_size' => '9999' ) )['cron_batch_size'] );
		$this->assertSame( 1, CQC_YO_Settings::save( array( 'cron_batch_size' => '0' ) )['cron_batch_size'] );
		$this->assertSame( 15, CQC_YO_Settings::save( array() )['cron_batch_size'] );
	}

	public function test_save_sanitises_post_types_and_defaults_when_empty() {
		$out = CQC_YO_Settings::save( array( 'post_types' => array( 'Post', 'My Page!', '' ) ) );
		$this->assertSame( array( 'post', 'mypage' ), $out['post_types'] );

		$out = CQC_YO_Settings::save( array( 'post_types' => array() ) );
		$this->assertSame( array( 'post' ), $out['post_types'] );

		$out = CQC_YO_Settings::save( array( 'post_types' => 'page' ) );
		$this->assertSame( array( 'page' ), $out['post_types'] );
	}

	public function test_save_sanitises_model_names() {
		$out = CQC_YO_Settings::save( array( 'openai_model' => '  <b>gpt-x</b> ' ) );

		$this->assertSame( 'gpt-x', $out['openai_model'] );
		$this->assertSame( 'openai/gpt-4o-mini', $out['openrouter_model'] );
	}

	public function test_save_encrypts_new_key_and_keeps_existing_when_blank_or_masked() {
		$out = CQC_YO_Settings::save( array( 'openai_key' => 'sk-secret-1' ) );
		$this->assertStringStartsWith( 'enc:', $out['openai_key'] );
		$this->assertStringNotContainsString( 'sk-secret-1', $out['openai_key'] );
		$stored = $out['openai_key'];

		$out = CQC_YO_Settings::save( array( 'openai_key' => '' ) );
		$this->assertSame( $stored, $out['openai_key'] );

		$out = CQC_YO_Settings::save( array( 'openai_key' => '********' ) );
		$this->assertSame( $stored, $out['openai_key'] );

		$out = CQC_YO_Settings::save( array( 'openai_key' => '  sk-secret-2  ' ) );
		$this->assertSame( 'sk-secret-2', CQC_YO_Settings::decrypt( $out['openai_key'] ) );
	}

	public function test_save_reschedules_cron() {
		Functions\expect( 'wp_next_scheduled' )->andReturn( 1234 );
		Functions\expect( 'wp_unschedule_event' )->once()->with( 1234, CQC_YO_CRON_HOOK );
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'twicedaily', CQC_YO_CRON_HOOK );

		CQC_YO_Settings::save( array( 'cron_recurrence' => 'twicedaily' ) );
	}

	public function test_save_schedules_cron_when_none_existed() {
		Functions\expect( 'wp_next_scheduled' )->andReturn( false );
		Functions\expect( 'wp_unschedule_event' )->never();
		Functions\expect( 'wp_schedule_event' )->once();

		CQC_YO_Settings::save( array() );
	}

	public function test_encrypt_decrypt_round_trip() {
		$enc = CQC_YO_Settings::encrypt( 'sk-abc' );

		$this->assertStringStartsWith( 'enc:', $enc );
		$this->assertSame( 'sk-abc', CQC_YO_Settings::decrypt( $enc ) );
	}

	public function test_decrypt_handles_base64_plain_and_corrupt_values() {
		$this->assertSame( 'hello', CQC_YO_Settings::decrypt( 'b64:' . base64_encode( 'hello' ) ) );
		$this->assertSame( 'legacy-plain', CQC_YO_Settings::decrypt( 'legacy-plain' ) );
		$this->assertSame( '', CQC_YO_Settings::decrypt( 'enc:not-valid-ciphertext' ) );
	}

	public function test_api_key_and_provider_ready() {
		$this->set_settings( array( 'anthropic_key' => CQC_YO_Settings::encrypt( 'sk-ant' ) ) );

		$this->assertSame( 'sk-ant', CQC_YO_Settings::api_key( 'anthropic' ) );
		$this->assertTrue( CQC_YO_Settings::provider_ready( 'anthropic' ) );
		$this->assertSame( '', CQC_YO_Settings::api_key( 'openai' ) );
		$this->assertFalse( CQC_YO_Settings::provider_ready( 'openai' ) );
		$this->assertSame( '', CQC_YO_Settings::api_key( 'unknown' ) );
	}

	public function test_without_the_wordpress_ai_client_openai_stays_the_default() {
		$this->assertFalse( CQC_YO_Settings::wordpress_ai_available() );
		$this->assertSame( 'openai', CQC_YO_Settings::defaults()['default_provider'] );
		$this->assertSame( array( 'openai', 'openrouter', 'anthropic' ), CQC_YO_Settings::providers() );
		$this->assertFalse( CQC_YO_Settings::provider_ready( 'wordpress' ) );
	}

	public function test_save_rejects_wordpress_when_the_ai_client_is_missing() {
		$out = CQC_YO_Settings::save( array( 'default_provider' => 'wordpress' ) );

		$this->assertSame( 'openai', $out['default_provider'] );
		$this->assertSame( '', $out['wordpress_model'] );
	}

	public function test_has_saved() {
		$this->assertFalse( CQC_YO_Settings::has_saved() );

		$this->options[ CQC_YO_OPTION_KEY ] = 'garbage';
		$this->assertFalse( CQC_YO_Settings::has_saved() );

		$this->set_settings( array( 'min_score' => 50 ) );
		$this->assertTrue( CQC_YO_Settings::has_saved() );
	}

	public function test_save_without_stored_option_keeps_hidden_row_defaults_on() {
		$this->assertArrayNotHasKey( CQC_YO_OPTION_KEY, $this->options );

		$out = CQC_YO_Settings::save( array( 'fix_body' => '1' ) );

		$this->assertSame( 1, $out['polylang_default_only'] );
		$this->assertSame( 1, $out['retranslate_on_apply'] );
	}

	public function test_save_keeps_hidden_row_checkboxes_when_row_not_rendered() {
		$this->set_settings(
			array(
				'polylang_default_only' => 1,
				'retranslate_on_apply'  => 1,
			)
		);

		$out = CQC_YO_Settings::save( array( 'fix_body' => '1' ) );

		$this->assertSame( 1, $out['polylang_default_only'] );
		$this->assertSame( 1, $out['retranslate_on_apply'] );
		$this->assertSame( 1, $out['fix_body'] );
	}

	public function test_save_sets_rendered_row_checkbox_to_zero_when_unchecked() {
		$this->set_settings(
			array(
				'polylang_default_only' => 1,
				'retranslate_on_apply'  => 1,
			)
		);

		$out = CQC_YO_Settings::save( array( 'rendered_rows' => array( 'polylang_default_only', 'retranslate_on_apply' ) ) );

		$this->assertSame( 0, $out['polylang_default_only'] );
		$this->assertSame( 0, $out['retranslate_on_apply'] );
	}

	public function test_save_rendered_row_checkbox_checked_is_one() {
		$this->set_settings( array( 'polylang_default_only' => 0 ) );

		$out = CQC_YO_Settings::save(
			array(
				'rendered_rows'         => array( 'polylang_default_only' ),
				'polylang_default_only' => '1',
			)
		);

		$this->assertSame( 1, $out['polylang_default_only'] );
	}
}
