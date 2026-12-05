<?php
/**
 * Tests for provider selection and LLM response parsing.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_LLM_Client
 */
class LlmClientTest extends CQC_YO_TestCase {

	public function test_provider_and_model_follow_default_setting() {
		$this->set_settings_with_key( array( 'anthropic_model' => 'claude-x' ), 'anthropic' );

		$client = new CQC_YO_LLM_Client();

		$this->assertSame( 'anthropic', $client->provider() );
		$this->assertSame( 'claude-x', $client->model() );
		$this->assertTrue( $client->is_ready() );
	}

	public function test_explicit_provider_overrides_default() {
		$this->set_settings_with_key( array(), 'openai' );

		$client = new CQC_YO_LLM_Client( 'openrouter' );

		$this->assertSame( 'openrouter', $client->provider() );
		$this->assertSame( 'openai/gpt-4o-mini', $client->model() );
		$this->assertFalse( $client->is_ready() ); // No openrouter key.
	}

	public function test_unknown_provider_has_no_model_and_is_not_ready() {
		$client = new CQC_YO_LLM_Client( 'skynet' );

		$this->assertSame( '', $client->model() );
		$this->assertFalse( $client->is_ready() );
	}

	public function test_complete_json_requires_key() {
		Functions\expect( 'wp_remote_post' )->never();

		$res = ( new CQC_YO_LLM_Client( 'openai' ) )->complete_json( 's', 'u' );

		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'cqc_yo_not_ready', $res->get_error_code() );
	}

	public function test_openai_request_shape_and_parse() {
		$this->set_settings_with_key();
		$captured = null;
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = array( $url, $args );
				return $this->http_response( '{"choices":[{"message":{"content":"{\"a\":1}"}}]}' );
			}
		);

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 'SYS', 'USER' );

		$this->assertSame( array( 'a' => 1 ), $res );
		$this->assertSame( CQC_YO_LLM_Client::OPENAI_URL, $captured[0] );
		$this->assertSame( 'Bearer sk-test-key', $captured[1]['headers']['Authorization'] );
		$this->assertArrayNotHasKey( 'HTTP-Referer', $captured[1]['headers'] );
		$body = json_decode( $captured[1]['body'], true );
		$this->assertSame( 'gpt-4o-mini', $body['model'] );
		$this->assertSame( 'SYS', $body['messages'][0]['content'] );
		$this->assertSame( 'USER', $body['messages'][1]['content'] );
		$this->assertSame( array( 'type' => 'json_object' ), $body['response_format'] );
	}

	public function test_openrouter_adds_referer_headers() {
		$this->set_settings_with_key( array(), 'openrouter' );
		$captured = null;
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = array( $url, $args );
				return $this->http_response( '{"choices":[{"message":{"content":"{}"}}]}' );
			}
		);

		( new CQC_YO_LLM_Client() )->complete_json( 's', 'u' );

		$this->assertSame( CQC_YO_LLM_Client::OPENROUTER_URL, $captured[0] );
		// No attribution headers: OpenRouter would list the site URL publicly.
		$this->assertArrayNotHasKey( 'HTTP-Referer', $captured[1]['headers'] );
		$this->assertArrayNotHasKey( 'X-Title', $captured[1]['headers'] );
	}

	public function test_anthropic_request_shape_and_parse() {
		$this->set_settings_with_key( array(), 'anthropic' );
		$captured = null;
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) use ( &$captured ) {
				$captured = array( $url, $args );
				return $this->http_response( '{"content":[{"type":"text","text":"{\"ok\":true}"}]}' );
			}
		);

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 'SYS', 'USER' );

		$this->assertSame( array( 'ok' => true ), $res );
		$this->assertSame( CQC_YO_LLM_Client::ANTHROPIC_URL, $captured[0] );
		$this->assertSame( 'sk-test-key', $captured[1]['headers']['x-api-key'] );
		$this->assertSame( '2023-06-01', $captured[1]['headers']['anthropic-version'] );
		$body = json_decode( $captured[1]['body'], true );
		$this->assertStringStartsWith( 'SYS', $body['system'] );
		$this->assertStringContainsString( 'single valid JSON object', $body['system'] );
		$this->assertSame( 'USER', $body['messages'][0]['content'] );
	}

	/**
	 * @dataProvider provider_slugs
	 *
	 * @param string $provider Provider slug.
	 */
	public function test_transport_error_is_returned_unchanged( $provider ) {
		$this->set_settings_with_key( array(), $provider );
		$error = new WP_Error( 'http_request_failed', 'cURL error 28' );
		Functions\when( 'wp_remote_post' )->justReturn( $error );

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 's', 'u' );

		$this->assertSame( $error, $res );
	}

	/**
	 * @return array
	 */
	public function provider_slugs() {
		return array(
			'openai'     => array( 'openai' ),
			'openrouter' => array( 'openrouter' ),
			'anthropic'  => array( 'anthropic' ),
		);
	}

	/**
	 * @dataProvider provider_slugs
	 *
	 * @param string $provider Provider slug.
	 */
	public function test_non_2xx_is_an_http_error_with_truncated_body( $provider ) {
		$this->set_settings_with_key( array(), $provider );
		Functions\when( 'wp_remote_post' )->justReturn( $this->http_response( str_repeat( 'x', 700 ), 429 ) );

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 's', 'u' );

		$this->assertSame( 'cqc_yo_http', $res->get_error_code() );
		$this->assertStringContainsString( '(HTTP 429)', $res->get_error_message() );
		$this->assertStringEndsWith( '…', $res->get_error_message() );
		$this->assertLessThan( 600, strlen( $res->get_error_message() ) );
	}

	public function test_unexpected_openai_shape_is_a_parse_error() {
		$this->set_settings_with_key();
		Functions\when( 'wp_remote_post' )->justReturn( $this->http_response( '{"error":"nope"}' ) );

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 's', 'u' );

		$this->assertSame( 'cqc_yo_parse', $res->get_error_code() );
	}

	public function test_unexpected_anthropic_shape_is_a_parse_error() {
		$this->set_settings_with_key( array(), 'anthropic' );
		Functions\when( 'wp_remote_post' )->justReturn( $this->http_response( '{"content":[]}' ) );

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 's', 'u' );

		$this->assertSame( 'cqc_yo_parse', $res->get_error_code() );
	}

	/**
	 * @dataProvider blob_provider
	 *
	 * @param string     $text     Raw model text.
	 * @param array|null $expected Decoded array, or null for a JSON error.
	 */
	public function test_model_text_decoding( $text, $expected ) {
		$this->set_settings_with_key();
		$this->llm_returns( $text );

		$res = ( new CQC_YO_LLM_Client() )->complete_json( 's', 'u' );

		if ( null === $expected ) {
			$this->assertInstanceOf( WP_Error::class, $res );
			$this->assertSame( 'cqc_yo_json', $res->get_error_code() );
		} else {
			$this->assertSame( $expected, $res );
		}
	}

	/**
	 * @return array
	 */
	public function blob_provider() {
		return array(
			'plain json'            => array( '{"a":1}', array( 'a' => 1 ) ),
			'surrounding whitespace' => array( "  \n{\"a\":1}\n ", array( 'a' => 1 ) ),
			'json code fence'       => array( "```json\n{\"a\":1}\n```", array( 'a' => 1 ) ),
			'bare code fence'       => array( "```\n{\"a\":2}\n```", array( 'a' => 2 ) ),
			'prose around json'     => array( 'Sure! Here you go: {"a":3} Hope that helps.', array( 'a' => 3 ) ),
			'nested object'         => array( 'x {"a":{"b":[1,2]}} y', array( 'a' => array( 'b' => array( 1, 2 ) ) ) ),
			'not json at all'       => array( 'I cannot help with that.', null ),
			'broken json'           => array( '{"a":', null ),
			'scalar json'           => array( '42', null ),
		);
	}

	public function test_wordpress_provider_is_unavailable_without_the_ai_client() {
		$this->assertFalse( function_exists( 'wp_ai_client_prompt' ) );
		$this->set_settings( array( 'default_provider' => 'wordpress' ) );
		Functions\expect( 'wp_remote_post' )->never();

		$client = new CQC_YO_LLM_Client();
		$res    = $client->complete_json( 's', 'u' );

		$this->assertSame( 'wordpress', $client->provider() );
		$this->assertFalse( $client->is_ready() );
		$this->assertStringContainsString( 'needs WordPress 7.0 or later', $client->not_ready_message() );
		$this->assertSame( 'cqc_yo_not_ready', $res->get_error_code() );
		$this->assertStringContainsString( 'not available on this site', $res->get_error_message() );
		$this->assertFalse( $client->test_connection()['ok'] );
	}

	public function test_not_ready_message_is_empty_when_ready() {
		$this->set_settings_with_key();

		$this->assertSame( '', ( new CQC_YO_LLM_Client() )->not_ready_message() );
	}

	public function test_test_connection_not_ready() {
		$res = ( new CQC_YO_LLM_Client( 'openai' ) )->test_connection();

		$this->assertFalse( $res['ok'] );
		$this->assertStringContainsString( 'no API key', $res['message'] );
	}

	public function test_test_connection_success() {
		$this->set_settings_with_key();
		$this->llm_returns( '{"ok":true}' );

		$res = ( new CQC_YO_LLM_Client() )->test_connection();

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Connected to openai using model gpt-4o-mini.', $res['message'] );
	}

	public function test_test_connection_reports_api_error() {
		$this->set_settings_with_key();
		Functions\when( 'wp_remote_post' )->justReturn( $this->http_response( 'bad key', 401 ) );

		$res = ( new CQC_YO_LLM_Client() )->test_connection();

		$this->assertFalse( $res['ok'] );
		$this->assertStringContainsString( 'HTTP 401', $res['message'] );
	}
}
