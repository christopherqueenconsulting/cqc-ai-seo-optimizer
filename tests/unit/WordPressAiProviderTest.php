<?php
/**
 * The "wordpress" provider, which sends prompts through the WordPress AI Client
 * (wp_ai_client_prompt(), WordPress 7.0+). Runs in its own process because it
 * declares wp_ai_client_prompt() and wp_supports_ai(), which would make the
 * WordPress AI Client look available to every other test.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Functions;

/**
 * Stand-in for WP_AI_Client_Prompt_Builder: records the calls made on it.
 */
class CQC_YO_Test_AI_Builder {

	/**
	 * Every call made on any builder, in order: [ method, args ].
	 *
	 * @var array
	 */
	public static $calls = array();

	/**
	 * Text-generation support answer: [ 'json' => bool|WP_Error, 'plain' => bool|WP_Error ].
	 *
	 * @var array
	 */
	public static $supported = array(
		'json'  => true,
		'plain' => true,
	);

	/**
	 * What generate_text_result() returns.
	 *
	 * @var mixed
	 */
	public static $result = null;

	/**
	 * Whether as_json_response() was called on this builder.
	 *
	 * @var bool
	 */
	private $json = false;

	/**
	 * Constructor.
	 *
	 * @param mixed $prompt Initial prompt.
	 */
	public function __construct( $prompt ) {
		self::$calls[] = array( 'prompt', array( $prompt ) );
	}

	/**
	 * Record a fluent call.
	 *
	 * @param string $name Method.
	 * @param array  $args Arguments.
	 * @return self
	 */
	public function __call( $name, $args ) {
		self::$calls[] = array( $name, $args );
		if ( 'as_json_response' === $name ) {
			$this->json = true;
		}
		return $this;
	}

	/**
	 * Support check.
	 *
	 * @return bool|WP_Error
	 */
	public function is_supported_for_text_generation() {
		self::$calls[] = array( 'is_supported_for_text_generation', array() );
		return self::$supported[ $this->json ? 'json' : 'plain' ];
	}

	/**
	 * Generate.
	 *
	 * @return mixed
	 */
	public function generate_text_result() {
		self::$calls[] = array( 'generate_text_result', array( $this->json ) );
		return self::$result;
	}

	/**
	 * Names of the calls made, in order.
	 *
	 * @return string[]
	 */
	public static function names() {
		return array_map(
			function ( $c ) {
				return $c[0];
			},
			self::$calls
		);
	}

	/**
	 * Args of the last call with a given name.
	 *
	 * @param string $name Method.
	 * @return array|null
	 */
	public static function args( $name ) {
		$found = null;
		foreach ( self::$calls as $c ) {
			if ( $c[0] === $name ) {
				$found = $c[1];
			}
		}
		return $found;
	}
}

/**
 * Stand-in for GenerativeAiResult.
 */
class CQC_YO_Test_AI_Result {

	/**
	 * Text, or null to throw from toText().
	 *
	 * @var string|null
	 */
	private $text;

	/**
	 * Model ID WordPress used.
	 *
	 * @var string
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * @param string|null $text  Text, or null to throw.
	 * @param string      $model Model ID.
	 */
	public function __construct( $text, $model = 'wp-chosen-model' ) {
		$this->text  = $text;
		$this->model = $model;
	}

	/**
	 * Text of the first candidate.
	 *
	 * @return string
	 * @throws RuntimeException When built without text.
	 */
	public function toText() {
		if ( null === $this->text ) {
			throw new RuntimeException( 'No text content found in first candidate' );
		}
		return $this->text;
	}

	/**
	 * Model metadata.
	 *
	 * @return object
	 */
	public function getModelMetadata() {
		$model = $this->model;
		return new class( $model ) {
			/**
			 * Model ID.
			 *
			 * @var string
			 */
			private $id;

			/**
			 * Constructor.
			 *
			 * @param string $id Model ID.
			 */
			public function __construct( $id ) {
				$this->id = $id;
			}

			/**
			 * Model ID.
			 *
			 * @return string
			 */
			public function getId() {
				return $this->id;
			}
		};
	}
}

/**
 * @covers CQC_YO_LLM_Client
 * @covers CQC_YO_Settings
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WordPressAiProviderTest extends CQC_YO_TestCase {

	/**
	 * Whether wp_supports_ai() returns true.
	 *
	 * @var bool
	 */
	private $ai_supported = true;

	protected function setUp(): void {
		parent::setUp();
		CQC_YO_Test_AI_Builder::$calls     = array();
		CQC_YO_Test_AI_Builder::$supported = array(
			'json'  => true,
			'plain' => true,
		);
		CQC_YO_Test_AI_Builder::$result    = new CQC_YO_Test_AI_Result( '{"ok":true}' );
		$this->ai_supported                = true;

		Functions\when( 'wp_supports_ai' )->alias(
			function () {
				return $this->ai_supported;
			}
		);
		Functions\when( 'wp_ai_client_prompt' )->alias(
			function ( $prompt = null ) {
				return new CQC_YO_Test_AI_Builder( $prompt );
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_unschedule_event' )->justReturn( true );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
	}

	/**
	 * Save settings that select the WordPress AI provider.
	 *
	 * @param array $overrides Overrides.
	 */
	private function use_wordpress( array $overrides = array() ) {
		$this->set_settings( array_merge( array( 'default_provider' => 'wordpress' ), $overrides ) );
	}

	public function test_happy_path_sends_system_and_user_prompt_and_decodes_json() {
		$this->use_wordpress( array( 'wordpress_model' => 'gpt-preferred' ) );
		CQC_YO_Test_AI_Builder::$result = new CQC_YO_Test_AI_Result( "```json\n{\"a\":1}\n```", 'gpt-actual' );
		Functions\expect( 'wp_remote_post' )->never();

		$client = new CQC_YO_LLM_Client();
		$res    = $client->complete_json( 'SYS', 'USER' );

		$this->assertSame( array( 'a' => 1 ), $res );
		$this->assertSame( array( 'USER' ), CQC_YO_Test_AI_Builder::args( 'prompt' ) );
		$system = CQC_YO_Test_AI_Builder::args( 'using_system_instruction' )[0];
		$this->assertStringStartsWith( 'SYS', $system );
		$this->assertStringContainsString( 'single valid JSON object', $system );
		$this->assertSame( array( 'gpt-preferred' ), CQC_YO_Test_AI_Builder::args( 'using_model_preference' ) );
		$this->assertSame( array( true ), CQC_YO_Test_AI_Builder::args( 'generate_text_result' ) );
		// The model WordPress actually used is reported, not the preference.
		$this->assertSame( 'gpt-actual', $client->model() );
	}

	public function test_empty_model_lets_wordpress_choose() {
		$this->use_wordpress();

		$client = new CQC_YO_LLM_Client();
		$res    = $client->complete_json( 'SYS', 'USER' );

		$this->assertSame( array( 'ok' => true ), $res );
		$this->assertNotContains( 'using_model_preference', CQC_YO_Test_AI_Builder::names() );
		$this->assertSame( 'wp-chosen-model', $client->model() );
	}

	public function test_is_ready_without_any_api_key() {
		$this->use_wordpress();

		$client = new CQC_YO_LLM_Client();

		$this->assertSame( 'wordpress', $client->provider() );
		$this->assertSame( '', $client->model() );
		$this->assertTrue( $client->is_ready() );
		$this->assertSame( '', $client->not_ready_message() );
		$this->assertSame( '', CQC_YO_Settings::api_key( 'wordpress' ) );
		$this->assertTrue( CQC_YO_Settings::provider_ready( 'wordpress' ) );
	}

	public function test_falls_back_to_plain_text_when_no_model_supports_json_output() {
		$this->use_wordpress();
		CQC_YO_Test_AI_Builder::$supported = array(
			'json'  => false,
			'plain' => true,
		);

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 'SYS', 'USER' );

		$this->assertSame( array( 'ok' => true ), $res );
		$this->assertSame( array( false ), CQC_YO_Test_AI_Builder::args( 'generate_text_result' ) );
	}

	public function test_no_text_generation_connector_is_a_clear_error() {
		$this->use_wordpress();
		CQC_YO_Test_AI_Builder::$supported = array(
			'json'  => false,
			'plain' => false,
		);

		$client = new CQC_YO_LLM_Client();
		$res    = $client->complete_json( 'SYS', 'USER' );

		$this->assertFalse( $client->is_ready() );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'cqc_yo_not_ready', $res->get_error_code() );
		$this->assertStringContainsString( 'Settings > Connectors', $res->get_error_message() );
		$this->assertNotContains( 'generate_text_result', CQC_YO_Test_AI_Builder::names() );

		$test = $client->test_connection();
		$this->assertFalse( $test['ok'] );
		$this->assertStringContainsString( 'Settings > Connectors', $test['message'] );
		$this->assertFalse( CQC_YO_Settings::provider_ready( 'wordpress' ) );
	}

	public function test_support_lost_between_check_and_send_is_a_clear_error() {
		$this->use_wordpress();
		$client = new CQC_YO_LLM_Client();
		$this->assertTrue( $client->is_ready() );
		CQC_YO_Test_AI_Builder::$supported = array(
			'json'  => false,
			'plain' => new WP_Error( 'prompt_prevented', 'Prompt execution was prevented by a filter.' ),
		);

		$res = $client->complete_json( 'SYS', 'USER' );

		$this->assertSame( 'cqc_yo_not_ready', $res->get_error_code() );
		$this->assertStringContainsString( 'Settings > Connectors', $res->get_error_message() );
	}

	public function test_generation_error_is_reported_with_its_code() {
		$this->use_wordpress();
		CQC_YO_Test_AI_Builder::$result = new WP_Error( 'prompt_client_error', str_repeat( 'Incorrect API key. ', 50 ) );

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 'SYS', 'USER' );

		$this->assertSame( 'cqc_yo_wp_ai', $res->get_error_code() );
		$this->assertStringContainsString( 'WordPress AI error (prompt_client_error)', $res->get_error_message() );
		$this->assertStringEndsWith( '…', $res->get_error_message() );
	}

	public function test_result_without_text_is_a_parse_error() {
		$this->use_wordpress();
		CQC_YO_Test_AI_Builder::$result = new CQC_YO_Test_AI_Result( null );

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 'SYS', 'USER' );

		$this->assertSame( 'cqc_yo_parse', $res->get_error_code() );
		$this->assertStringContainsString( 'No text content', $res->get_error_message() );
	}

	public function test_test_connection_reports_the_model_used() {
		$this->use_wordpress();

		$res = ( new CQC_YO_LLM_Client() )->test_connection();

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Connected to wordpress using model wp-chosen-model.', $res['message'] );
	}

	public function test_nothing_is_sent_before_settings_are_saved_once() {
		$this->assertArrayNotHasKey( CQC_YO_OPTION_KEY, $this->options );

		$client = new CQC_YO_LLM_Client();
		$res    = $client->complete_json( 'SYS', 'USER' );

		$this->assertSame( 'wordpress', $client->provider() );
		$this->assertFalse( $client->is_ready() );
		$this->assertStringContainsString( 'Save the CQC AI SEO settings once', $client->not_ready_message() );
		$this->assertSame( 'cqc_yo_not_ready', $res->get_error_code() );
		$this->assertSame( array(), CQC_YO_Test_AI_Builder::$calls );
	}

	public function test_ai_disabled_by_wp_supports_ai_makes_it_unavailable() {
		$this->ai_supported = false;
		$this->use_wordpress();

		$client = new CQC_YO_LLM_Client();

		$this->assertFalse( CQC_YO_Settings::wordpress_ai_available() );
		$this->assertFalse( $client->is_ready() );
		$this->assertStringContainsString( 'not available on this site', $client->not_ready_message() );
		$this->assertSame( array( 'openai', 'openrouter', 'anthropic' ), CQC_YO_Settings::providers() );
		$this->assertSame( 'openai', CQC_YO_Settings::defaults()['default_provider'] );
	}

	public function test_fresh_install_defaults_to_wordpress_when_available() {
		$this->assertSame( 'wordpress', CQC_YO_Settings::get()['default_provider'] );
		$this->assertSame( '', CQC_YO_Settings::get()['wordpress_model'] );
		$this->assertSame( array( 'wordpress', 'openai', 'openrouter', 'anthropic' ), CQC_YO_Settings::providers() );
	}

	/**
	 * @dataProvider saved_provider_slugs
	 *
	 * @param string $provider Provider an existing install saved.
	 */
	public function test_existing_settings_keep_their_provider( $provider ) {
		$this->set_settings_with_key( array(), $provider );

		$this->assertSame( $provider, CQC_YO_Settings::get()['default_provider'] );
		$this->assertSame( $provider, ( new CQC_YO_LLM_Client() )->provider() );
	}

	/**
	 * @return array
	 */
	public function saved_provider_slugs() {
		return array(
			'openai'     => array( 'openai' ),
			'openrouter' => array( 'openrouter' ),
			'anthropic'  => array( 'anthropic' ),
		);
	}

	public function test_save_accepts_wordpress_and_sanitises_its_model() {
		$out = CQC_YO_Settings::save(
			array(
				'default_provider' => 'wordpress',
				'wordpress_model'  => ' <b>claude-x</b> ',
			)
		);

		$this->assertSame( 'wordpress', $out['default_provider'] );
		$this->assertSame( 'claude-x', $out['wordpress_model'] );
		$this->assertArrayNotHasKey( 'wordpress_key', $out );
		$this->assertTrue( CQC_YO_Settings::has_saved() );
		$this->assertTrue( ( new CQC_YO_LLM_Client() )->is_ready() );
	}

	public function test_optimizer_reports_why_wordpress_ai_is_not_ready() {
		$this->ai_supported = false;
		$this->use_wordpress();
		$this->make_post(
			array(
				'ID'           => 1,
				'post_content' => '<p>Body</p>',
			)
		);

		$res = ( new CQC_YO_Optimizer() )->preview_post( 1 );

		$this->assertFalse( $res['ok'] );
		$this->assertStringContainsString( 'No LLM provider configured. The WordPress AI Client is not available', $res['message'] );
	}
}
