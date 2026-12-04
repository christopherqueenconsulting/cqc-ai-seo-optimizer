<?php
/**
 * Minimal stand-ins for WordPress classes and always-present core functions.
 *
 * Only things that must exist as real declarations live here. Everything else
 * is stubbed per test with Brain Monkey. Functions the plugin guards with
 * function_exists() (revision helpers, Polylang, Action Scheduler, YoastSEO) are
 * deliberately NOT declared here; tests that need them define them themselves.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Tiny WP_Error stand-in.
	 */
	class WP_Error {

		/**
		 * Error code.
		 *
		 * @var string
		 */
		public $code;

		/**
		 * Error message.
		 *
		 * @var string
		 */
		public $message;

		/**
		 * Constructor.
		 *
		 * @param string $code    Code.
		 * @param string $message Message.
		 */
		public function __construct( $code = '', $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		/**
		 * Get the message.
		 *
		 * @return string
		 */
		public function get_error_message() {
			return $this->message;
		}

		/**
		 * Get the code.
		 *
		 * @return string
		 */
		public function get_error_code() {
			return $this->code;
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	/**
	 * Tiny WP_Post stand-in: public fields plus to_array().
	 */
	class WP_Post {

		public $ID                = 0;
		public $post_content      = '';
		public $post_title        = '';
		public $post_status       = 'publish';
		public $post_password     = '';
		public $post_type         = 'post';
		public $post_date         = '2020-01-02 03:04:05';
		public $post_date_gmt     = '2020-01-02 08:04:05';
		public $post_modified     = '2021-02-03 04:05:06';
		public $post_modified_gmt = '2021-02-03 09:05:06';

		/**
		 * Build a post from an array of fields.
		 *
		 * @param array $fields Field overrides.
		 */
		public function __construct( array $fields = array() ) {
			foreach ( $fields as $k => $v ) {
				$this->$k = $v;
			}
		}

		/**
		 * Return the post as an array.
		 *
		 * @return array
		 */
		public function to_array() {
			return get_object_vars( $this );
		}
	}
}
