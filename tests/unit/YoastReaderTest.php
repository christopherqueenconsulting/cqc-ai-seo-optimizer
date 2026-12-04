<?php
/**
 * Tests for the server-side reconstruction of Yoast's checks.
 *
 * @package CQC_Yoast_Optimizer
 */

/**
 * @covers CQC_YO_Yoast_Reader
 */
class YoastReaderTest extends CQC_YO_TestCase {

	/**
	 * Settings with every fixer on.
	 *
	 * @param array $over Overrides.
	 * @return array
	 */
	private function all_on( array $over = array() ) {
		return array_merge(
			CQC_YO_Settings::defaults(),
			array(
				'fix_meta_desc' => 1,
				'fix_seo_title' => 1,
				'fix_focus_kw'  => 1,
				'fix_alt_text'  => 1,
				'fix_body'      => 1,
			),
			$over
		);
	}

	/**
	 * Issue ids from an assessment.
	 *
	 * @param array $assessment Result of assess().
	 * @return string[]
	 */
	private function ids( array $assessment ) {
		return array_column( $assessment['issues'], 'id' );
	}

	/**
	 * Build the plain text for a post of $n words, with $kw sprinkled $times times.
	 *
	 * @param int    $n     Total words.
	 * @param string $kw    Keyphrase (single word assumed).
	 * @param int    $times Occurrences.
	 * @return string
	 */
	private function words( $n, $kw, $times ) {
		$out = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$out[] = $i < $times ? $kw : 'filler';
		}
		return implode( ' ', $out );
	}

	/**
	 * @dataProvider rank_provider
	 *
	 * @param mixed  $score    Score.
	 * @param string $expected Rank.
	 */
	public function test_rank( $score, $expected ) {
		$this->assertSame( $expected, CQC_YO_Yoast_Reader::rank( $score ) );
	}

	/**
	 * @return array
	 */
	public function rank_provider() {
		return array(
			'null'        => array( null, 'none' ),
			'zero'        => array( 0, 'none' ),
			'negative'    => array( -5, 'none' ),
			'bad low'     => array( 1, 'bad' ),
			'bad high'    => array( 40, 'bad' ),
			'ok low'      => array( 41, 'ok' ),
			'ok high'     => array( 70, 'ok' ),
			'good low'    => array( 71, 'good' ),
			'good high'   => array( 100, 'good' ),
			'numeric str' => array( '55', 'ok' ),
		);
	}

	public function test_get_meta_reads_and_casts_yoast_fields() {
		$this->set_yoast(
			5,
			array(
				'focus'       => 'blue widgets',
				'desc'        => 'A description',
				'title'       => 'A title',
				'score'       => '55',
				'readability' => '60',
				'cornerstone' => '1',
			)
		);

		$meta = CQC_YO_Yoast_Reader::get_meta( 5 );

		$this->assertSame( 'blue widgets', $meta['focus_keyphrase'] );
		$this->assertSame( 'A description', $meta['meta_description'] );
		$this->assertSame( 'A title', $meta['seo_title'] );
		$this->assertSame( '55', $meta['seo_score'] );
		$this->assertSame( '60', $meta['readability_score'] );
		$this->assertTrue( $meta['is_cornerstone'] );
	}

	public function test_get_meta_defaults_when_nothing_stored() {
		$meta = CQC_YO_Yoast_Reader::get_meta( 99 );

		$this->assertSame( '', $meta['focus_keyphrase'] );
		$this->assertFalse( $meta['is_cornerstone'] );
	}

	public function test_effective_title_resolves_template_vars_in_override() {
		$post = $this->make_post( array( 'post_title' => 'My Post' ) );
		$meta = array( 'seo_title' => '%%title%% | %%sitename%%' );

		$this->assertSame( 'My Post | Test Site', CQC_YO_Yoast_Reader::effective_title( $post, $meta ) );
	}

	public function test_effective_title_falls_back_to_post_title() {
		$post = $this->make_post( array( 'post_title' => 'My Post' ) );

		$this->assertSame( 'My Post', CQC_YO_Yoast_Reader::effective_title( $post, array( 'seo_title' => '' ) ) );
	}

	/**
	 * @dataProvider candidate_provider
	 *
	 * @param array $yoast    Yoast meta (set_yoast keys).
	 * @param array $settings Setting overrides.
	 * @param bool  $expected Expected result.
	 */
	public function test_is_ok_candidate( array $yoast, array $settings, $expected ) {
		$this->set_yoast( 7, $yoast );
		$settings = $this->all_on( array_merge( array( 'min_score' => 41, 'max_score' => 70 ), $settings ) );

		$this->assertSame( $expected, CQC_YO_Yoast_Reader::is_ok_candidate( 7, $settings ) );
	}

	/**
	 * @return array
	 */
	public function candidate_provider() {
		$kw = array( 'focus' => 'kw' );
		return array(
			'score at lower bound'          => array( $kw + array( 'score' => 41 ), array(), true ),
			'score at upper bound'          => array( $kw + array( 'score' => 70 ), array(), true ),
			'score below window'            => array( $kw + array( 'score' => 40 ), array( 'fix_body' => 0 ), false ),
			'score above window'            => array( $kw + array( 'score' => 71 ), array( 'fix_body' => 0 ), false ),
			'good seo but ok readability'   => array( $kw + array( 'score' => 90, 'readability' => 55 ), array(), true ),
			'readability ignored w/o body'  => array( $kw + array( 'score' => 90, 'readability' => 55 ), array( 'fix_body' => 0 ), false ),
			'no keyphrase suggests'         => array( array( 'score' => 0 ), array( 'fix_body' => 0 ), true ),
			'no keyphrase, option off'      => array( array( 'score' => 0 ), array( 'fix_body' => 0, 'include_no_keyphrase' => 0 ), false ),
			'no keyphrase, fix_focus off'   => array( array( 'score' => 0 ), array( 'fix_body' => 0, 'fix_focus_kw' => 0 ), false ),
			'whitespace keyphrase is empty' => array( array( 'score' => 0, 'focus' => '   ' ), array( 'fix_body' => 0 ), true ),
			'custom window'                 => array( $kw + array( 'score' => 85 ), array( 'min_score' => 80, 'max_score' => 90, 'fix_body' => 0 ), true ),
		);
	}

	// --- assess() ---------------------------------------------------------

	/**
	 * Create a post and Yoast meta, then assess it.
	 *
	 * @param array $post_fields Post fields.
	 * @param array $yoast       Yoast meta.
	 * @param array $settings    Settings overrides.
	 * @return array
	 */
	private function assess_post( array $post_fields, array $yoast, array $settings = array() ) {
		$post = $this->make_post( array_merge( array( 'ID' => 10, 'post_title' => 'A reasonable post title here' ), $post_fields ) );
		$this->set_yoast( 10, $yoast );
		return CQC_YO_Yoast_Reader::assess( $post, $this->all_on( $settings ) );
	}

	public function test_assess_flags_missing_focus_keyphrase() {
		$res = $this->assess_post( array( 'post_content' => '<p>Hello</p>' ), array() );

		$this->assertContains( 'focus_keyphrase_missing', $this->ids( $res ) );
		// No keyphrase: keyphrase-dependent body checks are skipped entirely.
		$this->assertNotContains( 'kw_not_in_intro', $this->ids( $res ) );
		$this->assertNotContains( 'content_thin', $this->ids( $res ) );
	}

	public function test_assess_does_not_flag_missing_keyphrase_when_fix_disabled() {
		$res = $this->assess_post( array( 'post_content' => '<p>Hello</p>' ), array(), array( 'fix_focus_kw' => 0 ) );

		$this->assertNotContains( 'focus_keyphrase_missing', $this->ids( $res ) );
	}

	/**
	 * @dataProvider metadesc_provider
	 *
	 * @param string      $desc     Meta description.
	 * @param string|null $expected Issue id expected, or null for none of the length issues.
	 */
	public function test_assess_meta_description_length( $desc, $expected ) {
		$res = $this->assess_post( array( 'post_content' => '<p>x</p>' ), array( 'focus' => 'kw', 'desc' => $desc ) );
		$ids = $this->ids( $res );

		foreach ( array( 'metadesc_missing', 'metadesc_short', 'metadesc_long' ) as $id ) {
			if ( $id === $expected ) {
				$this->assertContains( $id, $ids );
			} else {
				$this->assertNotContains( $id, $ids );
			}
		}
	}

	/**
	 * @return array
	 */
	public function metadesc_provider() {
		return array(
			'empty'        => array( '', 'metadesc_missing' ),
			'119 short'    => array( 'kw ' . str_repeat( 'a', 116 ), 'metadesc_short' ),
			'120 ok'       => array( 'kw ' . str_repeat( 'a', 117 ), null ),
			'156 ok'       => array( 'kw ' . str_repeat( 'a', 153 ), null ),
			'157 long'     => array( 'kw ' . str_repeat( 'a', 154 ), 'metadesc_long' ),
			'multibyte ok' => array( 'kw ' . str_repeat( 'é', 117 ), null ),
		);
	}

	public function test_assess_meta_description_missing_keyphrase_is_case_insensitive() {
		$desc = str_repeat( 'x', 130 );
		$res  = $this->assess_post( array( 'post_content' => '<p>x</p>' ), array( 'focus' => 'Blue Widgets', 'desc' => $desc ) );
		$this->assertContains( 'metadesc_no_keyphrase', $this->ids( $res ) );

		$desc = str_repeat( 'x', 100 ) . ' BLUE widgets ' . str_repeat( 'x', 20 );
		$res  = $this->assess_post( array( 'post_content' => '<p>x</p>' ), array( 'focus' => 'Blue Widgets', 'desc' => $desc ) );
		$this->assertNotContains( 'metadesc_no_keyphrase', $this->ids( $res ) );
	}

	public function test_assess_skips_meta_description_checks_when_disabled() {
		$res = $this->assess_post( array( 'post_content' => '<p>x</p>' ), array( 'focus' => 'kw', 'desc' => '' ), array( 'fix_meta_desc' => 0 ) );

		$this->assertNotContains( 'metadesc_missing', $this->ids( $res ) );
	}

	public function test_assess_title_without_keyphrase() {
		$res = $this->assess_post( array( 'post_title' => 'Completely unrelated heading text' ), array( 'focus' => 'blue widgets' ) );

		$this->assertContains( 'title_no_keyphrase', $this->ids( $res ) );
	}

	public function test_assess_title_with_keyphrase_in_override() {
		$res = $this->assess_post( array(), array( 'focus' => 'blue widgets', 'title' => 'Buy Blue Widgets online today in our shop' ) );

		$this->assertNotContains( 'title_no_keyphrase', $this->ids( $res ) );
	}

	public function test_assess_title_width_thresholds() {
		// 9 px per character: >600px means > 66 chars; <240px means < 27 chars.
		$long = $this->assess_post( array( 'post_title' => 'kw ' . str_repeat( 'a', 70 ) ), array( 'focus' => 'kw' ) );
		$this->assertContains( 'title_long', $this->ids( $long ) );

		$short = $this->assess_post( array( 'post_title' => 'kw short' ), array( 'focus' => 'kw' ) );
		$this->assertContains( 'title_short', $this->ids( $short ) );

		$ok = $this->assess_post( array( 'post_title' => 'kw ' . str_repeat( 'a', 40 ) ), array( 'focus' => 'kw' ) );
		$this->assertNotContains( 'title_long', $this->ids( $ok ) );
		$this->assertNotContains( 'title_short', $this->ids( $ok ) );
	}

	public function test_assess_skips_title_checks_when_disabled() {
		$res = $this->assess_post( array( 'post_title' => 'x' ), array( 'focus' => 'kw' ), array( 'fix_seo_title' => 0 ) );

		$this->assertNotContains( 'title_no_keyphrase', $this->ids( $res ) );
		$this->assertNotContains( 'title_short', $this->ids( $res ) );
	}

	public function test_assess_keyphrase_in_introduction() {
		$missing = $this->assess_post( array( 'post_content' => '<p>Nothing relevant here.</p><p>kw appears later</p>' ), array( 'focus' => 'kw' ) );
		$this->assertContains( 'kw_not_in_intro', $this->ids( $missing ) );

		$present = $this->assess_post( array( 'post_content' => '<p>Our KW guide.</p><p>More</p>' ), array( 'focus' => 'kw' ) );
		$this->assertNotContains( 'kw_not_in_intro', $this->ids( $present ) );
	}

	public function test_assess_intro_falls_back_to_first_100_words_without_paragraphs() {
		$content = 'kw ' . $this->words( 150, 'kw', 0 );
		$res     = $this->assess_post( array( 'post_content' => $content ), array( 'focus' => 'kw' ) );
		$this->assertNotContains( 'kw_not_in_intro', $this->ids( $res ) );

		// Keyphrase only after word 100 is not "in the introduction".
		$content = $this->words( 120, 'filler', 0 ) . ' kw';
		$res     = $this->assess_post( array( 'post_content' => $content ), array( 'focus' => 'kw' ) );
		$this->assertContains( 'kw_not_in_intro', $this->ids( $res ) );
	}

	public function test_assess_intro_skips_empty_first_paragraph() {
		$res = $this->assess_post( array( 'post_content' => '<p>  </p> kw is here' ), array( 'focus' => 'kw' ) );

		$this->assertNotContains( 'kw_not_in_intro', $this->ids( $res ) );
	}

	public function test_assess_keyphrase_in_subheadings() {
		$content = '<p>kw intro</p><h2>Unrelated</h2><h3>Also unrelated</h3>';
		$missing = $this->assess_post( array( 'post_content' => $content ), array( 'focus' => 'kw' ) );
		$this->assertContains( 'kw_not_in_subheading', $this->ids( $missing ) );

		$issue = $missing['issues'][ array_search( 'kw_not_in_subheading', $this->ids( $missing ), true ) ];
		$this->assertSame( 'Unrelated | Also unrelated', $issue['current'] );

		$present = $this->assess_post( array( 'post_content' => '<p>kw intro</p><h2>About KW</h2>' ), array( 'focus' => 'kw' ) );
		$this->assertNotContains( 'kw_not_in_subheading', $this->ids( $present ) );
	}

	public function test_assess_h4_counts_as_subheading_and_empty_headings_ignored() {
		$res = $this->assess_post( array( 'post_content' => '<p>kw intro</p><h4>kw deep</h4><h2></h2>' ), array( 'focus' => 'kw' ) );

		$this->assertNotContains( 'kw_not_in_subheading', $this->ids( $res ) );
		$this->assertNotContains( 'no_subheadings', $this->ids( $res ) );
	}

	public function test_assess_no_subheadings_only_flagged_for_long_content() {
		$long = $this->assess_post( array( 'post_content' => '<p>kw ' . $this->words( 320, 'filler', 0 ) . '</p>' ), array( 'focus' => 'kw' ) );
		$this->assertContains( 'no_subheadings', $this->ids( $long ) );

		$short = $this->assess_post( array( 'post_content' => '<p>kw ' . $this->words( 50, 'filler', 0 ) . '</p>' ), array( 'focus' => 'kw' ) );
		$this->assertNotContains( 'no_subheadings', $this->ids( $short ) );
	}

	/**
	 * @dataProvider density_provider
	 *
	 * @param int         $words    Word count.
	 * @param int         $times    Keyphrase occurrences.
	 * @param string|null $expected Expected density issue id.
	 */
	public function test_assess_keyphrase_density( $words, $times, $expected ) {
		$content = '<p>' . $this->words( $words, 'kw', $times ) . '</p><h2>kw heading</h2>';
		$res     = $this->assess_post( array( 'post_content' => $content ), array( 'focus' => 'kw' ) );
		$ids     = $this->ids( $res );

		foreach ( array( 'kw_density_low', 'kw_density_high' ) as $id ) {
			if ( $id === $expected ) {
				$this->assertContains( $id, $ids );
			} else {
				$this->assertNotContains( $id, $ids );
			}
		}
	}

	/**
	 * Note: the H2 "kw heading" adds two words (one is the keyphrase) to the counts.
	 *
	 * @return array
	 */
	public function density_provider() {
		return array(
			'too low'                 => array( 400, 0, 'kw_density_low' ),
			'just under 0.5%'         => array( 400, 1, 'kw_density_low' ),
			'healthy'                 => array( 400, 8, null ),
			'too high'                => array( 400, 40, 'kw_density_high' ),
			'under 100 words skipped' => array( 90, 0, null ),
		);
	}

	public function test_assess_multi_word_keyphrase_density_counts_each_word() {
		// 200 words, keyphrase "blue widgets" (2 words) used 4 times = 4%: high.
		$body    = str_repeat( 'blue widgets ', 4 ) . $this->words( 192, 'filler', 0 );
		$content = '<p>' . $body . '</p><h2>blue widgets</h2>';
		$res     = $this->assess_post( array( 'post_content' => $content ), array( 'focus' => 'blue widgets' ) );

		$this->assertContains( 'kw_density_high', $this->ids( $res ) );
	}

	public function test_assess_content_length() {
		$thin = $this->assess_post( array( 'post_content' => '<p>kw short</p><h2>kw</h2>' ), array( 'focus' => 'kw' ) );
		$this->assertContains( 'content_thin', $this->ids( $thin ) );
		$issue = $thin['issues'][ array_search( 'content_thin', $this->ids( $thin ), true ) ];
		$this->assertStringContainsString( '(2 words)', $issue['message'] );

		$full = $this->assess_post( array( 'post_content' => '<p>' . $this->words( 300, 'kw', 6 ) . '</p><h2>kw</h2>' ), array( 'focus' => 'kw' ) );
		$this->assertNotContains( 'content_thin', $this->ids( $full ) );
	}

	public function test_assess_skips_body_checks_when_disabled() {
		$res = $this->assess_post( array( 'post_content' => '<p>nothing</p>' ), array( 'focus' => 'kw' ), array( 'fix_body' => 0 ) );

		$this->assertNotContains( 'kw_not_in_intro', $this->ids( $res ) );
		$this->assertNotContains( 'content_thin', $this->ids( $res ) );
	}

	public function test_assess_strips_shortcodes_and_scripts_from_plain_content() {
		$res = $this->assess_post( array( 'post_content' => '<p>Hello [gallery ids="1"] world<script>var x=1;</script></p>' ), array( 'focus' => 'kw' ) );

		$this->assertSame( 'Hello  world', $res['plain_content'] );
		$this->assertSame( 2, $res['word_count'] );
	}

	public function test_assess_image_alt_text() {
		$content = '<p>kw</p>'
			. '<img src="/a.jpg" alt="">'
			. '<img src="/b.jpg">'
			. "<img src='/c.jpg' alt='A kw photo'>";
		$res     = $this->assess_post( array( 'post_content' => $content ), array( 'focus' => 'kw' ) );
		$ids     = $this->ids( $res );

		$this->assertContains( 'images_missing_alt', $ids );
		$this->assertNotContains( 'kw_not_in_alt', $ids );
		$issue = $res['issues'][ array_search( 'images_missing_alt', $ids, true ) ];
		$this->assertStringContainsString( '2 image(s)', $issue['message'] );
		$this->assertSame( '/a.jpg, /b.jpg', $issue['current'] );
	}

	public function test_assess_keyphrase_missing_from_every_alt() {
		$res = $this->assess_post( array( 'post_content' => '<p>kw</p><img src="/a.jpg" alt="A photo">' ), array( 'focus' => 'kw' ) );

		$this->assertNotContains( 'images_missing_alt', $this->ids( $res ) );
		$this->assertContains( 'kw_not_in_alt', $this->ids( $res ) );
	}

	public function test_assess_no_images_no_alt_issues_and_toggle() {
		$none = $this->assess_post( array( 'post_content' => '<p>kw</p>' ), array( 'focus' => 'kw' ) );
		$this->assertNotContains( 'images_missing_alt', $this->ids( $none ) );
		$this->assertNotContains( 'kw_not_in_alt', $this->ids( $none ) );

		$off = $this->assess_post( array( 'post_content' => '<img src="/a.jpg">' ), array( 'focus' => 'kw' ), array( 'fix_alt_text' => 0 ) );
		$this->assertNotContains( 'images_missing_alt', $this->ids( $off ) );
	}

	public function test_assess_result_shape_and_issue_fields() {
		$res = $this->assess_post( array( 'post_content' => '<p>Hi</p>', 'post_title' => 'T' ), array( 'focus' => '' ) );

		$this->assertSame( array( 'meta', 'issues', 'plain_content', 'word_count', 'effective_title' ), array_keys( $res ) );
		$this->assertSame( 'T', $res['effective_title'] );
		$this->assertSame( array( 'id', 'area', 'severity', 'message', 'current' ), array_keys( $res['issues'][0] ) );
		$this->assertSame( 'high', $res['issues'][0]['severity'] );
	}

	public function test_snippet_is_truncated_for_long_intro() {
		$res   = $this->assess_post( array( 'post_content' => '<p>' . str_repeat( 'word ', 100 ) . '</p>' ), array( 'focus' => 'kw' ) );
		$ids   = $this->ids( $res );
		$issue = $res['issues'][ array_search( 'kw_not_in_intro', $ids, true ) ];

		$this->assertSame( 161, mb_strlen( $issue['current'] ) );
		$this->assertStringEndsWith( '…', $issue['current'] );
	}
}
