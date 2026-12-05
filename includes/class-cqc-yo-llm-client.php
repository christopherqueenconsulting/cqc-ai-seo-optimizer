<?php
/**
 * LLM client. One small abstraction over the WordPress AI Client and the direct
 * OpenAI, OpenRouter and Anthropic APIs.
 *
 * The WordPress AI provider sends the prompt through wp_ai_client_prompt()
 * (WordPress 7.0+), which uses whichever AI provider the site owner set up under
 * Settings > Connectors. The three direct providers are chat-completion-style
 * JSON APIs called with the API key saved in this plugin. Either way we send a
 * system + user message, ask for a strict JSON object back, then decode it. The
 * caller (optimizer) owns the prompt and the schema.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Small abstraction over the WordPress AI Client and the OpenAI, OpenRouter and
 * Anthropic chat APIs.
 */
class CQC_YO_LLM_Client {

	/**
	 * Provider slug for the WordPress AI Client (Settings > Connectors).
	 */
	const PROVIDER_WORDPRESS = 'wordpress';

	// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- direct API kept as an opt-in fallback for sites without the WordPress AI Client (WP < 7.0).
	const OPENAI_URL = 'https://api.openai.com/v1/chat/completions';
	// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- direct API kept as an opt-in fallback for sites without the WordPress AI Client (WP < 7.0), and because OpenRouter has no core connector.
	const OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';
	// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- direct API kept as an opt-in fallback for sites without the WordPress AI Client (WP < 7.0).
	const ANTHROPIC_URL = 'https://api.anthropic.com/v1/messages';

	/**
	 * Instruction appended to the system prompt when the API has no strict JSON mode.
	 */
	const JSON_ONLY = "\n\nRespond with a single valid JSON object and nothing else.";

	/**
	 * Longest model ID kept, the width of the tracking table's model column.
	 */
	const MODEL_MAX_LENGTH = 100;

	/**
	 * Text-generation support answers from the WordPress AI Client, cached for
	 * the rest of the request so a batch or a page render does not ask once per
	 * post. Keyed by model preference and whether JSON output is requested.
	 *
	 * @var array<string, bool>
	 */
	private static $text_support = array();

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
	 * Cached reason the WordPress AI provider cannot be used ('' when it can),
	 * or null before the first check.
	 *
	 * @var string|null
	 */
	private $wordpress_problem = null;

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
			self::PROVIDER_WORDPRESS => $settings['wordpress_model'],
			'openai'                 => $settings['openai_model'],
			'openrouter'             => $settings['openrouter_model'],
			'anthropic'              => $settings['anthropic_model'],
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
	 * Whether the provider can be used: a usable API key and model for a direct
	 * provider, or a WordPress AI Client with a text-generation connector for
	 * the WordPress AI provider (no API key or model needed in this plugin).
	 *
	 * @return bool
	 */
	public function is_ready() {
		if ( self::PROVIDER_WORDPRESS === $this->provider ) {
			return '' === $this->wordpress_problem();
		}
		return '' !== $this->api_key && '' !== $this->model;
	}

	/**
	 * Whether the WordPress AI Client (WordPress 7.0+) can be used on this site:
	 * wp_ai_client_prompt() exists and wp_supports_ai() allows AI. Every call to
	 * the WordPress AI Client in this class is reached only after this check.
	 *
	 * @return bool
	 */
	public static function wordpress_ai_available() {
		return function_exists( 'wp_ai_client_prompt' )
			&& function_exists( 'wp_supports_ai' )
			&& wp_supports_ai();
	}

	/**
	 * Why the provider is not ready, for display. Empty when it is ready.
	 *
	 * @return string
	 */
	public function not_ready_message() {
		if ( $this->is_ready() ) {
			return '';
		}
		if ( self::PROVIDER_WORDPRESS === $this->provider ) {
			return $this->wordpress_problem();
		}
		/* translators: %s: provider name. */
		return sprintf( __( 'Provider "%s" has no API key or model set.', 'cqc-ai-seo-optimizer' ), $this->provider );
	}

	/**
	 * Check the WordPress AI provider once per instance.
	 *
	 * Nothing is sent through it until the plugin's settings have been saved at
	 * least once, so activating the plugin on a site whose connectors are already
	 * set up does not start sending posts before the owner has seen the settings.
	 *
	 * @return string Reason it cannot be used, or '' when it can.
	 */
	private function wordpress_problem() {
		if ( null !== $this->wordpress_problem ) {
			return $this->wordpress_problem;
		}

		if ( ! self::wordpress_ai_available() ) {
			$this->wordpress_problem = __( 'The WordPress AI Client is not available on this site. It needs WordPress 7.0 or later with AI features enabled.', 'cqc-ai-seo-optimizer' );
		} elseif ( ! CQC_YO_Settings::has_saved() ) {
			$this->wordpress_problem = __( 'Save the CQC AI SEO settings once to confirm WordPress AI as the provider. Nothing is sent before then.', 'cqc-ai-seo-optimizer' );
		} elseif ( ! self::cached_support( 'ping', wp_ai_client_prompt( 'ping' ) ) ) {
			$this->wordpress_problem = self::no_text_connector_message();
		} else {
			$this->wordpress_problem = '';
		}

		return $this->wordpress_problem;
	}

	/**
	 * Whether a WordPress AI Client prompt is supported for text generation,
	 * asked once per key and request.
	 *
	 * @param string $key     Cache key.
	 * @param object $builder WP_AI_Client_Prompt_Builder to ask on a cache miss.
	 * @return bool
	 */
	private static function cached_support( $key, $builder ) {
		if ( ! array_key_exists( $key, self::$text_support ) ) {
			self::$text_support[ $key ] = true === $builder->is_supported_for_text_generation();
		}
		return self::$text_support[ $key ];
	}

	/**
	 * Forget the cached text-generation support answers. For tests and for a
	 * long-running process that changes connectors.
	 *
	 * @return void
	 */
	public static function reset_support_cache() {
		self::$text_support = array();
	}

	/**
	 * Message for a site whose connectors offer no text-generation model.
	 *
	 * @return string
	 */
	private static function no_text_connector_message() {
		return __( 'No AI provider set up under Settings > Connectors supports text generation. Install an AI provider plugin and add its API key there.', 'cqc-ai-seo-optimizer' );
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
			if ( self::PROVIDER_WORDPRESS === $this->provider ) {
				return new WP_Error( 'cqc_yo_not_ready', $this->wordpress_problem() );
			}
			return new WP_Error(
				'cqc_yo_not_ready',
				/* translators: %s: provider name. */
				sprintf( __( 'No API key/model configured for provider "%s".', 'cqc-ai-seo-optimizer' ), $this->provider )
			);
		}

		switch ( $this->provider ) {
			case self::PROVIDER_WORDPRESS:
				$result = $this->call_wordpress( $system, $user );
				break;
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
	 * Send the prompt through the WordPress AI Client (wp_ai_client_prompt()).
	 *
	 * WordPress picks a connector and model that support the request. A saved
	 * model is passed as a preference only: when no connector offers it,
	 * WordPress uses another model. JSON output is requested where a model
	 * supports it; otherwise the system prompt alone asks for JSON, as for
	 * Anthropic.
	 *
	 * @param string $system System prompt.
	 * @param string $user   User prompt.
	 * @return string|WP_Error Raw model text.
	 */
	private function call_wordpress( $system, $user ) {
		$system .= self::JSON_ONLY;

		$builder = $this->wordpress_builder( $system, $user, true );
		if ( ! self::cached_support( 'json|' . $this->model, $builder ) ) {
			$builder = $this->wordpress_builder( $system, $user, false );
			if ( ! self::cached_support( 'plain|' . $this->model, $builder ) ) {
				return new WP_Error( 'cqc_yo_not_ready', self::no_text_connector_message() );
			}
		}

		$result = $builder->generate_text_result();
		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				'cqc_yo_wp_ai',
				/* translators: 1: error code from the WordPress AI Client, 2: start of its error message. */
				sprintf( __( 'WordPress AI error (%1$s): %2$s', 'cqc-ai-seo-optimizer' ), $result->get_error_code(), self::truncate( $result->get_error_message() ) )
			);
		}

		try {
			$text  = (string) $result->toText();
			$model = (string) $result->getModelMetadata()->getId();
		} catch ( Throwable $e ) {
			return new WP_Error(
				'cqc_yo_parse',
				/* translators: %s: start of the error message. */
				sprintf( __( 'Unexpected WordPress AI response: %s', 'cqc-ai-seo-optimizer' ), self::truncate( $e->getMessage() ) )
			);
		}

		// Record the model WordPress actually used, which can differ from the
		// preference. Cut to the width of the tracking table's model column.
		if ( '' !== $model ) {
			$this->model = substr( $model, 0, self::MODEL_MAX_LENGTH );
		}
		return $text;
	}

	/**
	 * Build a WordPress AI Client prompt for the system and user text.
	 *
	 * @param string $system System prompt.
	 * @param string $user   User prompt.
	 * @param bool   $json   Whether to ask for a JSON response.
	 * @return WP_AI_Client_Prompt_Builder
	 */
	private function wordpress_builder( $system, $user, $json ) {
		$builder = wp_ai_client_prompt( $user )->using_system_instruction( $system );
		if ( '' !== $this->model ) {
			$builder = $builder->using_model_preference( $this->model );
		}
		if ( $json ) {
			$builder = $builder->as_json_response();
		}
		return $builder;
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
				sprintf( __( '%1$s API error (HTTP %2$d): %3$s', 'cqc-ai-seo-optimizer' ), $this->provider, $code, self::truncate( $raw ) )
			);
		}

		$data = json_decode( $raw, true );
		if ( ! isset( $data['choices'][0]['message']['content'] ) ) {
			return new WP_Error(
				'cqc_yo_parse',
				/* translators: %s: start of the response body. */
				sprintf( __( 'Unexpected API response shape: %s', 'cqc-ai-seo-optimizer' ), self::truncate( $raw ) )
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
			'system'      => $system . self::JSON_ONLY,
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
				sprintf( __( 'Anthropic API error (HTTP %1$d): %2$s', 'cqc-ai-seo-optimizer' ), $code, self::truncate( $raw ) )
			);
		}

		$data = json_decode( $raw, true );
		if ( ! isset( $data['content'][0]['text'] ) ) {
			return new WP_Error(
				'cqc_yo_parse',
				/* translators: %s: start of the response body. */
				sprintf( __( 'Unexpected Anthropic response shape: %s', 'cqc-ai-seo-optimizer' ), self::truncate( $raw ) )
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
			sprintf( __( 'Could not parse JSON from model output: %s', 'cqc-ai-seo-optimizer' ), self::truncate( $text ) )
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
				'message' => $this->not_ready_message(),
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
			'message' => sprintf( __( 'Connected to %1$s using model %2$s.', 'cqc-ai-seo-optimizer' ), $this->provider, $this->model ),
		);
	}
}
