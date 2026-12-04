<?php
/**
 * Tests for the Yoast score estimate and refresh.
 *
 * @package CQC_Yoast_Optimizer
 */

/**
 * @covers CQC_YO_Yoast_Writer
 */
class YoastWriterTest extends CQC_YO_TestCase {

	/**
	 * Build an assessment with a keyphrase and issues of the given severities.
	 *
	 * @param string[] $severities Severities.
	 * @param string   $keyphrase  Focus keyphrase.
	 * @return array
	 */
	private function assessment( array $severities, $keyphrase = 'kw' ) {
		$issues = array();
		foreach ( $severities as $s ) {
			$issues[] = array( 'severity' => $s );
		}
		return array(
			'meta'   => array( 'focus_keyphrase' => $keyphrase ),
			'issues' => $issues,
		);
	}

	/**
	 * @dataProvider score_provider
	 *
	 * @param string[] $severities Issue severities.
	 * @param int      $expected   Expected score.
	 */
	public function test_estimate_score( array $severities, $expected ) {
		$this->assertSame( $expected, CQC_YO_Yoast_Writer::estimate_score( $this->assessment( $severities ) ) );
	}

	/**
	 * @return array
	 */
	public function score_provider() {
		return array(
			'no issues'                  => array( array(), 100 ),
			'one low'                    => array( array( 'low' ), 95 ),
			'many lows floor into good'  => array( array_fill( 0, 10, 'low' ), 71 ),
			'one medium is ok band'      => array( array( 'medium' ), 70 ),
			'three mediums'              => array( array( 'medium', 'medium', 'medium' ), 64 ),
			'many mediums floor at 41'   => array( array_fill( 0, 10, 'medium' ), 41 ),
			'one high is bad band'       => array( array( 'high' ), 40 ),
			'high caps over lows'        => array( array( 'high', 'low' ), 40 ),
			'many highs floor at 1'      => array( array_fill( 0, 5, 'high' ), 1 ),
			'high beats medium'          => array( array( 'high', 'medium' ), 40 ),
			'unknown severity is low'    => array( array( 'weird' ), 95 ),
		);
	}

	public function test_estimate_score_is_zero_without_keyphrase() {
		$this->assertSame( 0, CQC_YO_Yoast_Writer::estimate_score( $this->assessment( array(), '' ) ) );
		$this->assertSame( 0, CQC_YO_Yoast_Writer::estimate_score( $this->assessment( array(), '   ' ) ) );
		$this->assertSame( 0, CQC_YO_Yoast_Writer::estimate_score( array() ) );
	}

	public function test_estimate_score_tolerates_issue_without_severity() {
		$assessment = array(
			'meta'   => array( 'focus_keyphrase' => 'kw' ),
			'issues' => array( array( 'id' => 'x' ) ),
		);

		$this->assertSame( 95, CQC_YO_Yoast_Writer::estimate_score( $assessment ) );
	}

	public function test_refresh_writes_score_as_int() {
		CQC_YO_Yoast_Writer::refresh( '12', '88' );

		$this->assertSame( 88, $this->meta[12]['_yoast_wpseo_linkdex'] );
	}

	public function test_refresh_leaves_score_alone_when_null() {
		$this->meta[12]['_yoast_wpseo_linkdex'] = 55;

		CQC_YO_Yoast_Writer::refresh( 12, null );

		$this->assertSame( 55, $this->meta[12]['_yoast_wpseo_linkdex'] );
	}

	public function test_refresh_without_yoast_indexable_layer_is_a_noop() {
		// YoastSEO() is not defined in the test environment.
		CQC_YO_Yoast_Writer::refresh( 12, 70 );

		$this->assertSame( 70, $this->meta[12]['_yoast_wpseo_linkdex'] );
	}
}
