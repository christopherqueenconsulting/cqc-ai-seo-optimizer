<?php
/**
 * LLM client. One small abstraction over OpenAI, OpenRouter and Anthropic.
 *
 * All three are chat-completion-style JSON APIs. We send a system + user message
 * and ask for a strict JSON object back, then decode it. The caller (optimizer)
 * owns the prompt and the schema.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Small abstraction over OpenAI, OpenRouter and Anthropic chat APIs.
 */
class CQC_YO_LLM_Client {

	const OPENAI_URL     = 'https://api.openai.com/v1/chat/completions';
	const OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';
	const ANTHROPIC_URL  = 'https://api.anthropic.com/v1/messages';

	/**
	 * Selected provider slug.
	 *
	 * @var string
	 */
	private $provider;

	/**
	 * Model identifier for the selected provider.
	 *
	 * @var string
	 */
	private $model;

	/**
	 * API key for the selected provider.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Constructor.
	 *
	 * @param string|null $provider Force a provider, else use default setting.
	 */
	public function __construct( $provider = null ) {
		$settings       = CQC_YO_Settings::get();
		$this->provider = $provider ? $provider : $settings['default_provider'];
		$this->api_key  = CQC_YO_Settings::api_key( $this->provider );

		$model_map   = array(
			'openai'     => $settings['openai_model'],
			'openrouter' => $settings['openrouter_model'],
			'anthropic'  => $settings['anthropic_model'],
		);
		$this->model = isset( $model_map[ $this->provider ] ) ? $model_map[ $this->provider ] : '';
	}

	/**
	 * Get the active provider slug.
	 *
	 * @return string
	 */
	public function provider() {
		return $this->provider;
	}

	/**
	 * Get the active model identifier.
	 *
	 * @return string
	 */
	public function model() {
		return $this->model;
	}

	/**
	 * Whether a usable API key and model are configured.
	 *
	 * @return bool
	 */
	public function is_ready() {
		return '' !== $this->api_key && '' !== $this->model;
	}

	/**
	 * Send a chat request and return the decoded JSON object from the model.
	 *
	 * @param string $system System prompt.
	 * @param string $user   User prompt.
	 * @return array|WP_Error Decoded associative array, or WP_Error.
	 */
	public function complete_json( $system, $user ) {
		if ( ! $this->is_ready() ) {
			return new WP_Error(
				'cqc_yo_not_ready',
				/* translators: %s: provider name. */
				sprintf( __( 'No API key/model configured for provider "%s".', 'cqc-optimizer-for-yoast-seo' ), $this->provider )
			);
		}

		switch ( $this->provider ) {
			case 'anthropic':
				$result = $this->call_anthropic( $system, $user );
				break;
			case 'openrouter':
				$result = $this->call_openai_compatible( self::OPENROUTER_URL, $system, $user );
				break;
			case 'openai':
			default:
				$result = $this->call_openai_compatible( self::OPENAI_URL, $system, $user );
				break;
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->decode_json_blob( $result );
	}

	/**
	 * OpenAI + OpenRouter share the same request shape.
	 *
	 * @param string $url             Endpoint.
	 * @param string $system          System prompt.
	 * @param string $user            User prompt.
	 * @return string|WP_Error Raw model text.
	 */
	private function call_openai_compatible( $url, $system, $user ) {
		$body = array(
			'model'       => $this->model,
			'messages'    => array(
				array(
					'role'    => 'system',
					'content' => $system,
				),
				array(
					'role'    => 'user',
					'content' => $user,
				),
			),
			'temperature' => 0.4,
		);

		// Ask for JSON output where supported. Harmless if ignored.
		$body['response_format'] = array( 'type' => 'json_object' );

		$headers = array(
			'Authorization' => 'Bearer ' . $this->api_key,
			'Content-Type'  => 'application/json',
		);
		// No OpenRouter attribution headers (HTTP-Referer, X-Title): OpenRouter
		// lists attributed apps publicly by default, which would publish each
		// site's URL. Both headers are optional.

		$response = wp_remote_post(
			$url,
			array(
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'cqc_yo_http',
				/* translators: 1: provider name, 2: HTTP status code, 3: start of the response body. */
				sprintf( __( '%1$s API error (HTTP %2$d): %3$s', 'cqc-optimizer-for-yoast-seo' ), $this->provider, $code, self::truncate( $raw ) )
			);
		}

		$data = json_decode( $raw, true );
		if ( ! isset( $data['choices'][0]['message']['content'] ) ) {
			return new WP_Error(
				'cqc_yo_parse',
				/* translators: %s: start of the response body. */
				sprintf( __( 'Unexpected API response shape: %s', 'cqc-optimizer-for-yoast-seo' ), self::truncate( $raw ) )
			);
		}
		return (string) $data['choices'][0]['message']['content'];
	}

	/**
	 * Anthropic Messages API.
	 *
	 * @param string $system System prompt.
	 * @param string $user   User prompt.
	 * @return string|WP_Error Raw model text.
	 */
	private function call_anthropic( $system, $user ) {
		$body = array(
			'model'       => $this->model,
			'max_tokens'  => 2000,
			'system'      => $system . "\n\nRespond with a single valid JSON object and nothing else.",
			'messages'    => array(
				array(
					'role'    => 'user',
					'content' => $user,
				),
			),
			'temperature' => 0.4,
		);

		$response = wp_remote_post(
			self::ANTHROPIC_URL,
			array(
				'headers' => array(
					'x-api-key'         => $this->api_key,
					'anthropic-version' => '2023-06-01',
					'Content-Type'      => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'cqc_yo_http',
				/* translators: 1: HTTP status code, 2: start of the response body. */
				sprintf( __( 'Anthropic API error (HTTP %1$d): %2$s', 'cqc-optimizer-for-yoast-seo' ), $code, self::truncate( $raw ) )
			);
		}

		$data = json_decode( $raw, true );
		if ( ! isset( $data['content'][0]['text'] ) ) {
			return new WP_Error(
				'cqc_yo_parse',
				/* translators: %s: start of the response body. */
				sprintf( __( 'Unexpected Anthropic response shape: %s', 'cqc-optimizer-for-yoast-seo' ), self::truncate( $raw ) )
			);
		}
		return (string) $data['content'][0]['text'];
	}

	/**
	 * Decode a model text blob into an array, tolerating code fences / prose.
	 *
	 * @param string $text Model output.
	 * @return array|WP_Error
	 */
	private function decode_json_blob( $text ) {
		$text = trim( $text );

		// Strip any surrounding Markdown code fences when present.
		if ( preg_match( '/```(?:json)?\s*(.+?)```/is', $text, $m ) ) {
			$text = trim( $m[1] );
		}

		$decoded = json_decode( $text, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}

		// Last resort: grab the outermost {...} block.
		if ( preg_match( '/\{.*\}/s', $text, $m ) ) {
			$decoded = json_decode( $m[0], true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}

		return new WP_Error(
			'cqc_yo_json',
			/* translators: %s: start of the model output. */
			sprintf( __( 'Could not parse JSON from model output: %s', 'cqc-optimizer-for-yoast-seo' ), self::truncate( $text ) )
		);
	}

	/**
	 * Truncate a string to a maximum length for safe display in error messages.
	 *
	 * @param string $s   Input string.
	 * @param int    $len Maximum length before truncation.
	 * @return string
	 */
	private static function truncate( $s, $len = 500 ) {
		$s = (string) $s;
		return strlen( $s ) > $len ? substr( $s, 0, $len ) . '…' : $s;
	}

	/**
	 * Lightweight connectivity test used by the settings page.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function test_connection() {
		if ( ! $this->is_ready() ) {
			return array(
				'ok'      => false,
				/* translators: %s: provider name. */
				'message' => sprintf( __( 'Provider "%s" has no API key or model set.', 'cqc-optimizer-for-yoast-seo' ), $this->provider ),
			);
		}
		$res = $this->complete_json(
			'You are a connectivity test. Reply with JSON.',
			'Return {"ok": true} exactly.'
		);
		if ( is_wp_error( $res ) ) {
			return array(
				'ok'      => false,
				'message' => $res->get_error_message(),
			);
		}
		return array(
			'ok'      => true,
			/* translators: 1: provider name, 2: model name. */
			'message' => sprintf( __( 'Connected to %1$s using model %2$s.', 'cqc-optimizer-for-yoast-seo' ), $this->provider, $this->model ),
		);
	}
}
