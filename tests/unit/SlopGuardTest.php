<?php
/**
 * Tests for the AI-style phrase guard: phrase matching, the added-text-only
 * scan, prompt rules and settings sanitising.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Filters;

/**
 * @covers CQC_YO_Slop_Guard
 */
class SlopGuardTest extends CQC_YO_TestCase {

	/**
	 * Matched phrases for a scan of one field.
	 *
	 * @param string $field    Field name.
	 * @param string $new      New value.
	 * @param string $old      Original value.
	 * @return string[]
	 */
	private function found( $field, $new, $old = '' ) {
		$flags = CQC_YO_Slop_Guard::scan( array( $field => $new ), array( $field => $old ) );
		return array_map(
			function ( $f ) {
				return $f['match'];
			},
			$flags
		);
	}

	// --- phrase list -----------------------------------------------------

	public function test_default_list_is_conservative_and_includes_the_em_dash() {
		$list = CQC_YO_Slop_Guard::default_phrases();

		$this->assertGreaterThanOrEqual( 25, count( $list ) );
		$this->assertLessThanOrEqual( 35, count( $list ) );
		$this->assertContains( CQC_YO_Slop_Guard::EM_DASH, $list );
		$this->assertContains( 'delve', $list );
	}

	public function test_enabled_reads_the_setting() {
		$this->assertTrue( CQC_YO_Slop_Guard::enabled( array( 'slop_guard' => 1 ) ) );
		$this->assertFalse( CQC_YO_Slop_Guard::enabled( array( 'slop_guard' => 0 ) ) );
		$this->assertFalse( CQC_YO_Slop_Guard::enabled( array() ) );
	}

	public function test_phrases_merge_extra_lines_dedupe_and_trim() {
		$list = CQC_YO_Slop_Guard::phrases( array( 'slop_extra_phrases' => "Synergy\r\n  DELVE  \n\nleverage\n" ) );

		$this->assertContains( 'Synergy', $list );
		$this->assertContains( 'leverage', $list );
		$this->assertCount( 1, array_filter( $list, function ( $p ) {
			return 'delve' === strtolower( $p );
		} ) );
	}

	public function test_phrases_read_settings_when_not_passed() {
		$this->set_settings( array( 'slop_extra_phrases' => 'synergy' ) );

		$this->assertContains( 'synergy', CQC_YO_Slop_Guard::phrases() );
	}

	public function test_phrases_filter_can_add_and_remove_and_bad_values_are_dropped() {
		Filters\expectApplied( 'cqc_yo_slop_phrases' )->once()->andReturn( array( 'bespoke', 7, '   ', "it\xE2\x80\x99s fine" ) );

		$list = CQC_YO_Slop_Guard::phrases( array() );

		$this->assertSame( array( 'bespoke', "it's fine" ), $list );
	}

	public function test_filter_added_phrase_is_scanned() {
		Filters\expectApplied( 'cqc_yo_slop_phrases' )->andReturn( array( 'bespoke' ) );

		$this->assertSame( array( 'bespoke' ), $this->found( 'meta_description', 'A bespoke plan' ) );
		$this->assertSame( array(), $this->found( 'meta_description', 'We delve in' ) );
	}

	public function test_extra_settings_phrase_is_scanned() {
		$this->set_settings( array( 'slop_extra_phrases' => "synergy\nbest-in-class" ) );

		$this->assertSame( array( 'synergy', 'best-in-class' ), $this->found( 'seo_title', 'Synergy and best-in-class' ) );
	}

	// --- matching --------------------------------------------------------

	public function test_matching_is_case_insensitive() {
		$this->assertSame( array( 'delve' ), $this->found( 'meta_description', 'DeLvE into SEO' ) );
	}

	public function test_matching_respects_word_boundaries() {
		$this->assertSame( array(), $this->found( 'meta_description', 'The realmless undelved paradelve' ) );
		$this->assertSame( array(), $this->found( 'meta_description', 'Surrealm and moreover_x' ) );
		$this->assertSame( array( 'realm' ), $this->found( 'meta_description', 'The realm, today.' ) );
		$this->assertSame( array( 'delves' ), $this->found( 'meta_description', 'She delves.' ) );
	}

	public function test_multi_word_phrases_tolerate_whitespace_and_curly_apostrophes() {
		$this->assertSame( array( 'look no further' ), $this->found( 'meta_description', "Look  no\nfurther!" ) );
		$this->assertSame( array( "it's important to note" ), $this->found( 'body_html', "<p>It\xE2\x80\x99s important to note this.</p>" ) );
	}

	public function test_em_dash_and_spaced_en_dash_are_flagged_but_ranges_and_hyphens_are_not() {
		$dash = CQC_YO_Slop_Guard::EM_DASH;

		$this->assertSame( array( $dash ), $this->found( 'meta_description', "Fast {$dash} and cheap" ) );
		$this->assertSame( array( $dash ), $this->found( 'meta_description', "Fast \xE2\x80\x93 and cheap" ) );
		$this->assertSame( array( $dash ), $this->found( 'body_html', '<p>Fast &mdash; and cheap</p>' ) );
		$this->assertSame( array(), $this->found( 'meta_description', "2020\xE2\x80\x932024 plans, low-cost" ) );
	}

	public function test_body_is_scanned_as_visible_text_not_markup() {
		$this->assertSame( array(), $this->found( 'body_html', '<p class="delve">Hello</p><a href="/in-conclusion">x</a>' ) );
		$this->assertSame( array( 'in conclusion' ), $this->found( 'body_html', '<p>In <b>conclusion</b>, hi</p>' ) );
	}

	public function test_invalid_utf8_does_not_break_the_scan() {
		$this->assertSame( array(), $this->found( 'meta_description', "bad \xC3\x28 bytes" ) );
	}

	// --- added text only -------------------------------------------------

	public function test_authors_existing_phrase_is_not_flagged() {
		$old = '<p>We delve into data. Moreover, it works.</p>';
		$new = '<p>We delve into data. Moreover, it works well.</p>';

		$this->assertSame( array(), $this->found( 'body_html', $new, $old ) );
	}

	public function test_increased_count_is_flagged() {
		$old = '<p>We delve into data.</p>';
		$new = '<p>We delve into data. Then we delve again.</p>';

		$this->assertSame( array( 'delve' ), $this->found( 'body_html', $new, $old ) );
	}

	public function test_phrase_in_original_meta_is_not_flagged_when_kept() {
		$this->assertSame( array(), $this->found( 'meta_description', 'Our tapestry of tools', 'Tapestry' ) );
		$this->assertSame( array( 'tapestry' ), $this->found( 'meta_description', 'Tapestry and tapestry', 'Tapestry' ) );
	}

	public function test_each_text_field_is_scanned_against_its_own_original() {
		// The proposed keyphrase 'moreover seo' is exempt from flagging by design.
		$changes  = array(
			'meta_description' => 'Pivotal results',
			'seo_title'        => 'Pivotal guide',
			'focus_keyphrase'  => 'moreover seo',
		);
		$original = array(
			'meta_description' => 'pivotal',
			'seo_title'        => '',
			'focus_keyphrase'  => '',
		);

		$flags = CQC_YO_Slop_Guard::scan( $changes, $original );

		$this->assertSame(
			array(
				array( 'field' => 'seo_title', 'match' => 'pivotal' ),
			),
			$flags
		);
	}

	public function test_image_alts_are_compared_per_src_and_deduped() {
		$changes  = array(
			'image_alts' => array(
				'/a.jpg' => 'A seamlessly framed view',
				'/b.jpg' => 'Another seamlessly framed view',
				'/c.jpg' => 'Seamlessly kept',
				'/d.jpg' => 'Plain photo',
			),
		);
		$original = array( 'image_alts' => array( '/c.jpg' => 'seamlessly' ) );

		$flags = CQC_YO_Slop_Guard::scan( $changes, $original );

		$this->assertSame( array( array( 'field' => 'image_alt', 'match' => 'seamlessly' ) ), $flags );
	}

	public function test_missing_or_odd_inputs_are_ignored() {
		$this->assertSame( array(), CQC_YO_Slop_Guard::scan( array(), array() ) );
		$this->assertSame( array(), CQC_YO_Slop_Guard::scan( array( 'meta_description' => array( 'delve' ), 'notes' => 'delve' ), array() ) );
		$this->assertSame(
			array( array( 'field' => 'image_alt', 'match' => 'realm' ) ),
			CQC_YO_Slop_Guard::scan( array( 'image_alts' => array( '/a.jpg' => 'realm' ) ), array( 'image_alts' => 'nope' ) )
		);
	}

	// --- rhetorical questions --------------------------------------------

	public function test_added_question_marks_are_flagged_in_body_and_meta_only() {
		$q = CQC_YO_Slop_Guard::QUESTION_MATCH;

		$this->assertSame( array( $q ), $this->found( 'meta_description', 'Need help?' ) );
		$this->assertSame( array( $q ), $this->found( 'body_html', '<p>Why wait?</p>' ) );
		$this->assertSame( array(), $this->found( 'seo_title', 'Why wait?' ) );
	}

	public function test_existing_question_is_not_flagged_but_an_extra_one_is() {
		$q = CQC_YO_Slop_Guard::QUESTION_MATCH;

		$this->assertSame( array(), $this->found( 'body_html', '<p>Why wait? Start.</p>', '<p>Why wait?</p>' ) );
		$this->assertSame( array( $q ), $this->found( 'body_html', '<p>Why wait? Who knows?</p>', '<p>Why wait?</p>' ) );
	}

	// --- prompt rules ----------------------------------------------------

	public function test_prompt_rules_cover_each_rule_and_list_the_phrases() {
		$rules = CQC_YO_Slop_Guard::prompt_rules();

		$this->assertStringContainsString( 'em dashes', $rules );
		$this->assertStringContainsString( 'delve', $rules );
		$this->assertStringContainsString( 'hype', $rules );
		$this->assertStringContainsString( 'rhetorical questions', $rules );
		$this->assertStringContainsString( 'conclusion', $rules );
		$this->assertStringContainsString( 'Vary sentence length', $rules );
		$this->assertStringContainsString( 'plain, specific words', $rules );
	}

	// --- flags to text / HTML --------------------------------------------

	public function test_describe_flags_uses_readable_labels() {
		$text = CQC_YO_Slop_Guard::describe_flags(
			array(
				array( 'field' => 'meta_description', 'match' => 'delve' ),
				array( 'field' => 'body_html', 'match' => CQC_YO_Slop_Guard::EM_DASH ),
				array( 'field' => 'image_alt', 'match' => 'realm' ),
				array( 'field' => 'seo_title', 'match' => 'pivotal' ),
				array( 'field' => 'focus_keyphrase', 'match' => 'moreover' ),
				array( 'field' => 'other', 'match' => 'x' ),
				array(),
			)
		);

		$this->assertSame( 'delve (meta description), em dash (body), realm (image alt text), pivotal (SEO title), moreover (focus keyphrase), x (other),  ()', $text );
	}

	public function test_notice_html() {
		$this->assertSame( '', CQC_YO_Slop_Guard::notice_html( array() ) );

		$html = CQC_YO_Slop_Guard::notice_html( array( array( 'field' => 'meta_description', 'match' => 'delve' ) ) );

		$this->assertStringContainsString( 'AI-style phrases found:', $html );
		$this->assertStringContainsString( 'delve (meta description)', $html );
		$this->assertStringContainsString( 'notice-warning', $html );
	}

	public function test_existing_alts_maps_src_to_alt() {
		$alts = CQC_YO_Slop_Guard::existing_alts( '<img src="/a.jpg" alt="Old"><img alt=\'x\' src=\'/b.jpg\'><img src="/c.jpg"><img alt="no src">' );

		$this->assertSame( array( '/a.jpg' => 'Old', '/b.jpg' => 'x', '/c.jpg' => '' ), $alts );
		$this->assertSame( array(), CQC_YO_Slop_Guard::existing_alts( 'no images' ) );
	}

	// --- review round: allow list, exemptions, hardening ------------------

	public function test_allow_phrases_remove_matching_phrases_case_insensitively() {
		$this->set_settings( array( 'slop_extra_phrases' => 'synergy', 'slop_allow_phrases' => "REALM\nSynergy" ) );

		$list = CQC_YO_Slop_Guard::phrases();

		$this->assertNotContains( 'realm', $list );
		$this->assertNotContains( 'synergy', $list );
		$this->assertContains( 'delve', $list );
		$this->assertSame( array(), $this->found( 'meta_description', 'The realm of synergy' ) );
	}

	public function test_allow_list_runs_before_the_filter() {
		$this->set_settings( array( 'slop_allow_phrases' => 'realm' ) );
		Filters\expectApplied( 'cqc_yo_slop_phrases' )->once()->andReturnUsing(
			function ( $list ) {
				$this->assertNotContains( 'realm', $list );
				$list[] = 'realm';
				return $list;
			}
		);

		$this->assertContains( 'realm', CQC_YO_Slop_Guard::phrases() );
	}

	public function test_phrase_in_the_focus_keyphrase_or_title_is_never_flagged() {
		$flags = CQC_YO_Slop_Guard::scan(
			array(
				'focus_keyphrase'  => 'Realm of tools',
				'meta_description' => 'Cutting-edge tools in the realm of SEO, delve in',
				'seo_title'        => 'Pivotal guide',
			),
			array(
				'post_title'      => 'A cutting-edge guide',
				'focus_keyphrase' => 'old',
			)
		);
		$match = array_column( $flags, 'match' );

		$this->assertNotContains( 'cutting-edge', $match );
		$this->assertNotContains( 'realm', $match );
		$this->assertContains( 'delve', $match );
		$this->assertContains( 'pivotal', $match );
	}

	public function test_alt_text_inside_new_body_html_is_flagged_only_when_added() {
		$old = '<p>Hi</p><img src="/a.jpg" alt="A pivotal moment"><img src="/b.jpg" alt="Plain">';
		$new = '<p>Hi</p><img src="/a.jpg" alt="A pivotal moment"><img src="/b.jpg" alt="Delve into it"><img src="/c.jpg" alt="Seamlessly done">';

		$flags = CQC_YO_Slop_Guard::scan( array( 'body_html' => $new ), array( 'body_html' => $old ) );

		$this->assertSame(
			array(
				array( 'field' => 'image_alt', 'match' => 'delve' ),
				array( 'field' => 'image_alt', 'match' => 'seamlessly' ),
			),
			$flags
		);
	}

	public function test_zero_width_and_soft_hyphen_cannot_hide_a_phrase() {
		$this->assertSame( array( 'delve' ), $this->found( 'meta_description', "We del\xE2\x80\x8Bve in" ) );
		$this->assertSame( array( 'delve' ), $this->found( 'meta_description', "We de\xC2\xADlve in" ) );
		$this->assertSame( array( 'in conclusion' ), $this->found( 'body_html', "<p>In\xE2\x80\x8D conclusion</p>" ) );
	}

	public function test_invalid_or_unsplittable_filter_phrases_are_skipped_without_error() {
		Filters\expectApplied( 'cqc_yo_slop_phrases' )->andReturn( array( "bad \xC3\x28 phrase", 'bespoke' ) );

		$this->assertSame( array( 'bespoke' ), CQC_YO_Slop_Guard::phrases( array() ) );
		$this->assertSame( array( 'bespoke' ), $this->found( 'meta_description', 'A bespoke plan' ) );
	}

	public function test_question_marks_inside_headings_are_ignored() {
		$q = CQC_YO_Slop_Guard::QUESTION_MATCH;

		$this->assertSame( array(), $this->found( 'body_html', '<h2>What is SEO?</h2><h3 class="x">Why?</h3><p>Plain.</p>' ) );
		$this->assertSame( array( $q ), $this->found( 'body_html', '<h2>What is SEO?</h2><p>Sure about it?</p>' ) );
		$this->assertSame( array(), $this->found( 'body_html', '<p>Sure?</p><h2>New?</h2>', '<p>Sure?</p>' ) );
	}

	// --- settings sanitising ---------------------------------------------

	public function test_sanitize_extra_phrases_strips_tags_trims_dedupes_and_caps() {
		$raw = "  <b>Synergy</b>  \r\n\r\nsynergy\n<script>x</script>\n" . str_repeat( 'a', 100 ) . "\nleverage";

		$out = CQC_YO_Slop_Guard::sanitize_extra_phrases( $raw );

		$this->assertSame( "Synergy\nx\n" . str_repeat( 'a', CQC_YO_Slop_Guard::MAX_EXTRA_LEN ) . "\nleverage", $out );
	}

	public function test_sanitize_extra_phrases_caps_line_count_and_rejects_non_scalars() {
		$many = implode( "\n", range( 1, 150 ) );

		$this->assertCount( CQC_YO_Slop_Guard::MAX_EXTRA_LINES, explode( "\n", CQC_YO_Slop_Guard::sanitize_extra_phrases( $many ) ) );
		$this->assertSame( '', CQC_YO_Slop_Guard::sanitize_extra_phrases( array( 'a' ) ) );
		$this->assertSame( '', CQC_YO_Slop_Guard::sanitize_extra_phrases( '' ) );
	}
}
