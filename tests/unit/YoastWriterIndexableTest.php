<?php
/**
 * Indexable sync in the Yoast writer. Runs in its own process because it
 * declares YoastSEO() and the indexable repository class, which would change
 * behaviour for every other test.
 *
 * @package CQC_Yoast_Optimizer
 */

namespace Yoast\WP\SEO\Repositories {
	/**
	 * Stand-in for Yoast's indexable repository.
	 */
	class Indexable_Repository {

		/**
		 * Indexable returned by find_by_id_and_type(), or null.
		 *
		 * @var object|null
		 */
		public static $indexable = null;

		/**
		 * Throw from find_by_id_and_type() when true.
		 *
		 * @var bool
		 */
		public static $throw = false;

		/**
		 * Find an indexable.
		 *
		 * @param int    $id   ID.
		 * @param string $type Type.
		 * @param bool   $auto Auto-create.
		 * @return object|null
		 */
		public function find_by_id_and_type( $id, $type, $auto ) {
			if ( self::$throw ) {
				throw new \RuntimeException( 'yoast internals changed' );
			}
			return self::$indexable;
		}
	}
}

namespace {

	/**
	 * @covers CQC_YO_Yoast_Writer
	 *
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	class YoastWriterIndexableTest extends CQC_YO_TestCase {

		protected function setUp(): void {
			parent::setUp();
			if ( ! function_exists( 'YoastSEO' ) ) {
				// phpcs:ignore
				eval( 'function YoastSEO() { return new class() { public $classes; public function __construct() { $this->classes = new class() { public function get( $c ) { return new ' . '\Yoast\WP\SEO\Repositories\Indexable_Repository(); } }; } }; }' );
			}
			\Yoast\WP\SEO\Repositories\Indexable_Repository::$throw     = false;
			\Yoast\WP\SEO\Repositories\Indexable_Repository::$indexable = new class() {
				public $primary_focus_keyword;
				public $primary_focus_keyword_score;
				public $readability_score = 10;
				public $saved             = false;

				public function save() {
					$this->saved = true;
				}
			};
		}

		/**
		 * The fake indexable.
		 *
		 * @return object
		 */
		private function indexable() {
			return \Yoast\WP\SEO\Repositories\Indexable_Repository::$indexable;
		}

		public function test_refresh_copies_postmeta_into_the_indexable_and_saves() {
			$this->meta[3]['_yoast_wpseo_focuskw']       = 'blue widgets';
			$this->meta[3]['_yoast_wpseo_content_score'] = '60';

			CQC_YO_Yoast_Writer::refresh( 3, 77 );

			$this->assertSame( 'blue widgets', $this->indexable()->primary_focus_keyword );
			$this->assertSame( 77, $this->indexable()->primary_focus_keyword_score );
			$this->assertSame( 60, $this->indexable()->readability_score );
			$this->assertTrue( $this->indexable()->saved );
		}

		public function test_refresh_nulls_empty_keyphrase_and_keeps_readability_when_unset() {
			CQC_YO_Yoast_Writer::refresh( 3, null );

			$this->assertNull( $this->indexable()->primary_focus_keyword );
			$this->assertNull( $this->indexable()->primary_focus_keyword_score );
			$this->assertSame( 10, $this->indexable()->readability_score );
			$this->assertTrue( $this->indexable()->saved );
		}

		public function test_refresh_without_an_indexable_does_nothing() {
			\Yoast\WP\SEO\Repositories\Indexable_Repository::$indexable = null;

			CQC_YO_Yoast_Writer::refresh( 3, 50 );

			$this->assertSame( 50, $this->meta[3]['_yoast_wpseo_linkdex'] );
		}

		public function test_refresh_swallows_yoast_failures() {
			\Yoast\WP\SEO\Repositories\Indexable_Repository::$throw = true;

			CQC_YO_Yoast_Writer::refresh( 3, 50 );

			$this->assertSame( 50, $this->meta[3]['_yoast_wpseo_linkdex'], 'Postmeta is still authoritative.' );
		}
	}
}
