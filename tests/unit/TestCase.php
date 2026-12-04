<?php
/**
 * Shared base class for the unit tests: Brain Monkey + Mockery wiring and an
 * in-memory stand-in for the WordPress functions most classes touch.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

/**
 * Thrown by the wp_send_json_* stubs so tests can inspect the response.
 */
class CQC_YO_Test_JsonResponse extends RuntimeException {

	/**
	 * Whether this was wp_send_json_success().
	 *
	 * @var bool
	 */
	public $success;

	/**
	 * Response payload.
	 *
	 * @var mixed
	 */
	public $data;

	/**
	 * HTTP status passed to the sender, if any.
	 *
	 * @var int|null
	 */
	public $status;

	/**
	 * Constructor.
	 *
	 * @param bool     $success Success flag.
	 * @param mixed    $data    Payload.
	 * @param int|null $status  HTTP status.
	 */
	public function __construct( $success, $data, $status = null ) {
		parent::__construct( $success ? 'json success' : 'json error' );
		$this->success = $success;
		$this->data    = $data;
		$this->status  = $status;
	}
}

/**
 * Thrown by the wp_die stub.
 */
class CQC_YO_Test_Die extends RuntimeException {

	/**
	 * Args passed to wp_die().
	 *
	 * @var mixed
	 */
	public $args;

	/**
	 * Constructor.
	 *
	 * @param string $message Message.
	 * @param mixed  $args    wp_die() args.
	 */
	public function __construct( $message = '', $args = array() ) {
		parent::__construct( (string) $message );
		$this->args = $args;
	}
}

/**
 * Base test case.
 */
abstract class CQC_YO_TestCase extends \PHPUnit\Framework\TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * In-memory wp_options.
	 *
	 * @var array
	 */
	protected $options = array();

	/**
	 * In-memory transients.
	 *
	 * @var array
	 */
	protected $transients = array();

	/**
	 * In-memory post meta: [ post_id => [ key => value ] ].
	 *
	 * @var array
	 */
	protected $meta = array();

	/**
	 * In-memory posts: [ id => WP_Post ].
	 *
	 * @var array
	 */
	protected $posts = array();

	/**
	 * Calls recorded against the fake $wpdb, in order: [ method, args ].
	 *
	 * @var array
	 */
	protected $db_calls = array();

	/**
	 * Rows the fake $wpdb->get_row() returns.
	 *
	 * @var array|null
	 */
	protected $db_row = null;

	/**
	 * Set up Brain Monkey and the common stubs.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options    = array();
		$this->transients = array();
		$this->meta       = array();
		$this->posts      = array();
		$this->db_calls   = array();
		$this->db_row     = null;
		Functions\stubTranslationFunctions();
		$this->stub_wordpress();
	}

	/**
	 * Tear down Brain Monkey.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub the WordPress helpers every class relies on.
	 */
	protected function stub_wordpress() {
		Functions\stubs(
			array(
				'wp_strip_all_tags'                  => function ( $s ) {
					$s = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s );
					return trim( strip_tags( $s ) );
				},
				'strip_shortcodes'                   => function ( $s ) {
					return preg_replace( '/\[[^\]]+\]/', '', (string) $s );
				},
				'sanitize_text_field'                => function ( $s ) {
					return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
				},
				'sanitize_key'                       => function ( $s ) {
					return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
				},
				'wp_parse_args'                      => function ( $args, $defaults = array() ) {
					return array_merge( $defaults, (array) $args );
				},
				'wp_unslash'                         => null,
				'wp_set_script_translations'         => true,
				'wp_kses'                            => null,
				'esc_sql'                            => null,
				'wp_save_post_revision'              => 0,
				'_wp_put_post_revision'              => 0,
				'wp_kses_post'                       => null,
				'esc_html'                           => null,
				'esc_url'                            => null,
				'esc_attr'                           => function ( $s ) {
					return htmlspecialchars( (string) $s, ENT_QUOTES );
				},
				'get_the_title'                      => function ( $post ) {
					if ( is_object( $post ) ) {
						return $post->post_title;
					}
					return isset( $this->posts[ $post ] ) ? $this->posts[ $post ]->post_title : '';
				},
				'get_bloginfo'                       => 'Test Site',
				'current_time'                       => '2026-01-01 00:00:00',
				'wp_generate_password'               => function ( $length = 12 ) {
					return str_repeat( 'x', $length );
				},
				'home_url'                           => 'https://example.test/',
				'is_post_type_viewable'              => function ( $type ) {
					return ! in_array( $type, array( 'wp_navigation', 'flamingo_inbound' ), true );
				},
				'admin_url'                          => function ( $path = '' ) {
					return 'https://example.test/wp-admin/' . $path;
				},
				'wp_remote_retrieve_response_code'   => function ( $r ) {
					return $r['response']['code'];
				},
				'wp_remote_retrieve_body'            => function ( $r ) {
					return $r['body'];
				},
				'get_option'                         => function ( $key, $default = false ) {
					return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
				},
				'update_option'                      => function ( $key, $value ) {
					$this->options[ $key ] = $value;
					return true;
				},
				'delete_option'                      => function ( $key ) {
					unset( $this->options[ $key ] );
					return true;
				},
				'get_transient'                      => function ( $key ) {
					return array_key_exists( $key, $this->transients ) ? $this->transients[ $key ] : false;
				},
				'set_transient'                      => function ( $key, $value ) {
					$this->transients[ $key ] = $value;
					return true;
				},
				'delete_transient'                   => function ( $key ) {
					unset( $this->transients[ $key ] );
					return true;
				},
				'get_post_meta'                      => function ( $post_id, $key = '', $single = false ) {
					return isset( $this->meta[ $post_id ][ $key ] ) ? $this->meta[ $post_id ][ $key ] : '';
				},
				'update_post_meta'                   => function ( $post_id, $key, $value ) {
					$this->meta[ $post_id ][ $key ] = $value;
					return true;
				},
				'delete_post_meta'                   => function ( $post_id, $key ) {
					unset( $this->meta[ $post_id ][ $key ] );
					return true;
				},
				'get_post'                           => function ( $id ) {
					return isset( $this->posts[ $id ] ) ? $this->posts[ $id ] : null;
				},
				'wp_send_json_success'               => function ( $data = null, $status = null ) {
					throw new CQC_YO_Test_JsonResponse( true, $data, $status );
				},
				'wp_send_json_error'                 => function ( $data = null, $status = null ) {
					throw new CQC_YO_Test_JsonResponse( false, $data, $status );
				},
				'wp_die'                             => function ( $message = '', $title = '', $args = array() ) {
					throw new CQC_YO_Test_Die( $message, $args );
				},
			)
		);
	}

	/**
	 * Register a post in the fake store.
	 *
	 * @param array $fields Field overrides (must include ID).
	 * @return WP_Post
	 */
	protected function make_post( array $fields = array() ) {
		$fields = array_merge( array( 'ID' => 1 ), $fields );
		$post   = new WP_Post( $fields );

		$this->posts[ $post->ID ] = $post;
		return $post;
	}

	/**
	 * Set Yoast meta for a post in the fake store.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $yoast   Keys: focus, desc, title, score, readability, cornerstone.
	 */
	protected function set_yoast( $post_id, array $yoast ) {
		$map = array(
			'focus'       => '_yoast_wpseo_focuskw',
			'desc'        => '_yoast_wpseo_metadesc',
			'title'       => '_yoast_wpseo_title',
			'score'       => '_yoast_wpseo_linkdex',
			'readability' => '_yoast_wpseo_content_score',
			'cornerstone' => '_yoast_wpseo_is_cornerstone',
		);
		foreach ( $yoast as $k => $v ) {
			$this->meta[ $post_id ][ $map[ $k ] ] = $v;
		}
	}

	/**
	 * Store plugin settings (merged over the defaults by CQC_YO_Settings::get()).
	 *
	 * @param array $overrides Settings overrides.
	 */
	protected function set_settings( array $overrides = array() ) {
		$this->options[ CQC_YO_OPTION_KEY ] = $overrides;
	}

	/**
	 * Settings with an OpenAI key configured, plus any overrides.
	 *
	 * @param array  $overrides Overrides.
	 * @param string $provider  Provider slug to configure a key for.
	 */
	protected function set_settings_with_key( array $overrides = array(), $provider = 'openai' ) {
		$overrides['default_provider']      = $provider;
		$overrides[ $provider . '_key' ]    = CQC_YO_Settings::encrypt( 'sk-test-key' );
		$this->set_settings( $overrides );
	}

	/**
	 * Install a fake $wpdb that records writes and answers reads from fixtures.
	 *
	 * @param array $reads Optional [ method => return value ] overrides.
	 * @return \Mockery\MockInterface
	 */
	protected function make_wpdb( array $reads = array() ) {
		$wpdb           = Mockery::mock( 'wpdb_stub' );
		$wpdb->prefix   = 'wp_';
		$wpdb->posts    = 'wp_posts';
		$wpdb->postmeta = 'wp_postmeta';
		$wpdb->insert_id = 42;

		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $sql, $args = null ) {
				$all              = func_get_args();
				$this->db_calls[] = array( 'prepare', $all );
				return array(
					'sql'  => $sql,
					'args' => array_slice( $all, 1 ),
				);
			}
		)->byDefault();
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing(
			function () {
				return $this->db_row;
			}
		)->byDefault();
		foreach ( array( 'insert', 'update', 'delete', 'query' ) as $method ) {
			$wpdb->shouldReceive( $method )->andReturnUsing(
				function () use ( $method ) {
					$this->db_calls[] = array( $method, func_get_args() );
					return 1;
				}
			)->byDefault();
		}
		foreach ( array( 'get_col', 'get_results' ) as $method ) {
			$wpdb->shouldReceive( $method )->andReturn( isset( $reads[ $method ] ) ? $reads[ $method ] : array() )->byDefault();
		}
		$wpdb->shouldReceive( 'get_var' )->andReturn( isset( $reads['get_var'] ) ? $reads['get_var'] : 0 )->byDefault();
		$wpdb->shouldReceive( 'get_charset_collate' )->andReturn( 'DEFAULT CHARSET=utf8mb4' )->byDefault();

		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	/**
	 * First recorded $wpdb write of a given kind.
	 *
	 * @param string $method insert|update|delete|query.
	 * @return array|null Args of the call.
	 */
	protected function db_call( $method ) {
		foreach ( $this->db_calls as $call ) {
			if ( $call[0] === $method ) {
				return $call[1];
			}
		}
		return null;
	}

	/**
	 * Call a non-public method.
	 *
	 * @param object|string $target Object, or class name for static methods.
	 * @param string        $method Method name.
	 * @param array         $args   Arguments.
	 * @return mixed
	 */
	protected function call_private( $target, $method, array $args = array() ) {
		$ref = new ReflectionMethod( $target, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( is_object( $target ) ? $target : null, $args );
	}

	/**
	 * Build a successful HTTP response array.
	 *
	 * @param string $body Body.
	 * @param int    $code HTTP code.
	 * @return array
	 */
	protected function http_response( $body, $code = 200 ) {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => $body,
		);
	}

	/**
	 * Make wp_remote_post return an OpenAI-shaped chat completion with $content.
	 *
	 * @param string $content Model text.
	 */
	protected function llm_returns( $content ) {
		Functions\when( 'wp_remote_post' )->justReturn(
			$this->http_response( wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $content ) ) ) ) ) )
		);
	}
}
