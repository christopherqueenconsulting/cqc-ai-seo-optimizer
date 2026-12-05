<?php
/**
 * Settings access + sane defaults. API keys are stored in the options table.
 *
 * Note on key storage: WordPress has no built-in secret vault, so keys live in
 * wp_options like every other plugin's credentials. When OpenSSL is available they
 * are encrypted at rest with AES-256-CBC, using a key derived from the site's WP
 * auth salts; without OpenSSL they fall back to plain base64 (obfuscation only).
 * The key lives on the same site as the data, so this keeps keys out of casual DB
 * dumps but is not a vault: protect the DB and wp-config.php themselves.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings access and storage for the plugin.
 */
class CQC_YO_Settings {

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// wordpress | openai | openrouter | anthropic. A fresh install uses the
			// WordPress AI Client when the site has it; saved settings always keep
			// their own provider, because save() stores this key every time.
			'default_provider'      => self::wordpress_ai_available() ? CQC_YO_LLM_Client::PROVIDER_WORDPRESS : 'openai',
			// Optional model preference for the WordPress AI Client. Empty lets
			// WordPress pick a model from the connectors set up on the site.
			'wordpress_model'       => '',
			'openai_key'            => '',
			'openai_model'          => 'gpt-4o-mini',
			'openrouter_key'        => '',
			'openrouter_model'      => 'openai/gpt-4o-mini',
			'anthropic_key'         => '',
			'anthropic_model'       => 'claude-3-5-sonnet-latest',

			// What the plugin is allowed to change.
			'fix_meta_desc'         => 1,
			'fix_seo_title'         => 1,
			'fix_focus_kw'          => 1,
			'fix_alt_text'          => 1,
			'fix_body'              => 1,

			// Scope / behaviour.
			'post_types'            => array( 'post' ), // Posts only by default.
			'min_score'             => 41,  // "ok" lower bound (Yoast).
			'max_score'             => 70,  // "ok" upper bound (Yoast).
			// Also target posts that have NO focus keyphrase set. These usually
			// score 0 (Yoast cannot analyse without a keyphrase) and so fall
			// outside the "ok" window; with this on, the LLM suggests one so a
			// later pass can optimise the rest. Requires "Focus keyphrase" above.
			'include_no_keyphrase'  => 1,
			// Polylang: when active, only target posts in the site's DEFAULT
			// language. Has no effect if Polylang is not installed.
			'polylang_default_only' => 1,
			// When a change is applied to a live post in the default language, ask
			// the CQ Auto Translate plugin to refresh the other-language versions. Has no
			// effect unless that plugin (which registers the
			// 'cq_afi_retranslate_post' hook) is active.
			'retranslate_on_apply'  => 1,
			'apply_mode'            => 'draft', // draft = save as pending revision, never touch live.
			// After writing changes to a LIVE post, estimate a Yoast SEO score from
			// our own checks and write it to Yoast's storage (postmeta + indexable)
			// so the SEO dashboard / Posts Overview reflect the change without
			// re-opening each post in the editor. This is our estimate from the
			// enabled checks, not Yoast's result: it can be good, ok, bad or 0, and
			// Yoast replaces it when the post is next opened in the editor.
			'update_yoast_score'    => 1,
			'run_on_save'           => 1,
			'cron_recurrence'       => 'daily',
			'cron_batch_size'       => 15,
			'enable_logging'        => 1,

			// AI-style phrase guard: writing rules in the prompt, a check of the text the
			// model adds, one retry, and no automatic live writes for flagged changes.
			'slop_guard'            => 1,
			'slop_extra_phrases'    => '', // One phrase per line, added to the built-in list.
			'slop_allow_phrases'    => '', // One phrase per line, removed from the effective list.
		);
	}

	/**
	 * Whether the WordPress AI Client (WordPress 7.0+) can be used on this site.
	 *
	 * True when wp_ai_client_prompt() exists and wp_supports_ai() allows AI. It
	 * does not check that a connector is set up; the LLM client does that.
	 *
	 * @return bool
	 */
	public static function wordpress_ai_available() {
		return CQC_YO_LLM_Client::wordpress_ai_available();
	}

	/**
	 * Slugs of the providers that can be selected on this site.
	 *
	 * @return string[]
	 */
	public static function providers() {
		$providers = array( 'openai', 'openrouter', 'anthropic' );
		if ( self::wordpress_ai_available() ) {
			array_unshift( $providers, CQC_YO_LLM_Client::PROVIDER_WORDPRESS );
		}
		return $providers;
	}

	/**
	 * Every provider slug this plugin knows, whether or not it can be selected
	 * on this site.
	 *
	 * @return string[]
	 */
	public static function known_providers() {
		return array( CQC_YO_LLM_Client::PROVIDER_WORDPRESS, 'openai', 'openrouter', 'anthropic' );
	}

	/**
	 * Whether the settings have been saved at least once.
	 *
	 * @return bool
	 */
	public static function has_saved() {
		$saved = get_option( CQC_YO_OPTION_KEY, array() );
		return is_array( $saved ) && array() !== $saved;
	}

	/**
	 * Get merged settings.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( CQC_YO_OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Single value helper.
	 *
	 * @param string $key           Setting key.
	 * @param mixed  $default_value Fallback.
	 * @return mixed
	 */
	public static function value( $key, $default_value = null ) {
		$all = self::get();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default_value;
	}

	/**
	 * Persist settings after sanitising.
	 *
	 * @param array $input Raw input (usually $_POST).
	 * @return array Saved settings.
	 */
	public static function save( array $input ) {
		$defaults = self::defaults();
		$current  = self::get();
		$out      = array();

		// A provider that is missing from the form or not selectable here keeps the
		// stored one. Browsers leave a disabled <option> out of the form data, so a
		// site whose saved WordPress AI provider became unavailable would otherwise
		// switch to a direct provider on any unrelated save.
		$submitted = $input['default_provider'] ?? '';
		if ( in_array( $submitted, self::providers(), true ) ) {
			$out['default_provider'] = $submitted;
		} elseif ( in_array( $current['default_provider'], self::known_providers(), true ) ) {
			$out['default_provider'] = $current['default_provider'];
		} else {
			$out['default_provider'] = $defaults['default_provider'];
		}

		// API keys: only overwrite if a non-empty value was submitted, so a blank
		// field does not wipe an existing key. Stored obfuscated.
		foreach ( array( 'openai_key', 'openrouter_key', 'anthropic_key' ) as $k ) {
			$submitted = isset( $input[ $k ] ) ? trim( (string) $input[ $k ] ) : '';
			if ( '' !== $submitted && '********' !== $submitted ) {
				$out[ $k ] = self::encrypt( $submitted );
			} else {
				$out[ $k ] = $current[ $k ]; // keep existing (already encrypted).
			}
		}

		foreach ( array( 'wordpress_model', 'openai_model', 'openrouter_model', 'anthropic_model' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) ? sanitize_text_field( $input[ $k ] ) : $defaults[ $k ];
		}

		foreach ( array( 'fix_meta_desc', 'fix_seo_title', 'fix_focus_kw', 'fix_alt_text', 'fix_body', 'run_on_save', 'enable_logging', 'include_no_keyphrase', 'polylang_default_only', 'retranslate_on_apply', 'update_yoast_score', 'slop_guard' ) as $k ) {
			$out[ $k ] = empty( $input[ $k ] ) ? 0 : 1;
		}

		// Rows that only render while another plugin is active post no value when
		// hidden. Keep the stored value unless the form says the row was shown.
		$rendered = isset( $input['rendered_rows'] ) ? (array) $input['rendered_rows'] : array();
		foreach ( array( 'polylang_default_only', 'retranslate_on_apply' ) as $k ) {
			if ( ! in_array( $k, $rendered, true ) ) {
				$out[ $k ] = empty( $current[ $k ] ) ? 0 : 1;
			}
		}

		$out['slop_extra_phrases'] = CQC_YO_Slop_Guard::sanitize_extra_phrases( isset( $input['slop_extra_phrases'] ) ? $input['slop_extra_phrases'] : $defaults['slop_extra_phrases'] );
		$out['slop_allow_phrases'] = CQC_YO_Slop_Guard::sanitize_extra_phrases( isset( $input['slop_allow_phrases'] ) ? $input['slop_allow_phrases'] : $defaults['slop_allow_phrases'] );

		$pt                = isset( $input['post_types'] ) ? (array) $input['post_types'] : array();
		$pt                = array_values( array_filter( array_map( 'sanitize_key', $pt ) ) );
		$out['post_types'] = $pt ? $pt : $defaults['post_types'];

		$out['min_score'] = isset( $input['min_score'] ) ? max( 1, min( 100, (int) $input['min_score'] ) ) : $defaults['min_score'];
		$out['max_score'] = isset( $input['max_score'] ) ? max( 1, min( 100, (int) $input['max_score'] ) ) : $defaults['max_score'];
		if ( $out['min_score'] > $out['max_score'] ) {
			$tmp              = $out['min_score'];
			$out['min_score'] = $out['max_score'];
			$out['max_score'] = $tmp;
		}

		$out['apply_mode']      = 'auto' === ( $input['apply_mode'] ?? '' ) ? 'auto' : 'draft';
		$out['cron_recurrence'] = in_array( $input['cron_recurrence'] ?? '', array( 'hourly', 'twicedaily', 'daily' ), true )
			? $input['cron_recurrence']
			: $defaults['cron_recurrence'];
		$out['cron_batch_size'] = isset( $input['cron_batch_size'] ) ? max( 1, min( 100, (int) $input['cron_batch_size'] ) ) : $defaults['cron_batch_size'];

		update_option( CQC_YO_OPTION_KEY, $out );

		// Re-sync cron schedule if the recurrence changed.
		self::resync_cron( $out['cron_recurrence'] );

		return $out;
	}

	/**
	 * Reschedule cron when recurrence changes.
	 *
	 * @param string $recurrence Schedule slug.
	 */
	private static function resync_cron( $recurrence ) {
		$ts = wp_next_scheduled( CQC_YO_CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, CQC_YO_CRON_HOOK );
		}
		wp_schedule_event( time() + 300, $recurrence, CQC_YO_CRON_HOOK );
	}

	/**
	 * Return the decrypted API key for a provider. Always '' for WordPress AI,
	 * whose keys are kept by WordPress under Settings > Connectors.
	 *
	 * @param string $provider openai|openrouter|anthropic.
	 * @return string
	 */
	public static function api_key( $provider ) {
		$map = array(
			'openai'     => 'openai_key',
			'openrouter' => 'openrouter_key',
			'anthropic'  => 'anthropic_key',
		);
		if ( ! isset( $map[ $provider ] ) ) {
			return '';
		}
		$stored = self::value( $map[ $provider ], '' );
		return $stored ? self::decrypt( $stored ) : '';
	}

	/**
	 * Whether a given provider can be used: a saved key for a direct provider,
	 * or a usable WordPress AI Client for WordPress AI (which needs no key here).
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	public static function provider_ready( $provider ) {
		if ( CQC_YO_LLM_Client::PROVIDER_WORDPRESS === $provider ) {
			return ( new CQC_YO_LLM_Client( $provider ) )->is_ready();
		}
		return '' !== self::api_key( $provider );
	}

	/*
	---------------------------------------------------------------------
	 * Lightweight at-rest obfuscation for stored keys.
	 * -------------------------------------------------------------------
	 */

	/**
	 * Derive a stable cipher key from WordPress salts.
	 *
	 * @return string Binary SHA-256 hash used as the cipher key.
	 */
	private static function cipher_key() {
		// Derive a stable key from WP salts. If salts are the defaults this is
		// weak, but it is strictly better than plaintext.
		$seed = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'cqc' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : 'yo' );
		return hash( 'sha256', $seed, true );
	}

	/**
	 * Obfuscate a plain-text value for storage.
	 *
	 * @param string $plain Plain text.
	 * @return string Base64 string, prefixed so we can detect format.
	 */
	public static function encrypt( $plain ) {
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = substr( hash( 'sha256', self::cipher_key() ), 0, 16 );
			$enc = openssl_encrypt( $plain, 'AES-256-CBC', self::cipher_key(), 0, $iv );
			if ( false !== $enc ) {
				return 'enc:' . $enc;
			}
		}
		// Fallback: base64 only.
		return 'b64:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Reverse the at-rest obfuscation for a stored value.
	 *
	 * @param string $stored Stored value.
	 * @return string Plain text.
	 */
	public static function decrypt( $stored ) {
		if ( 0 === strpos( $stored, 'enc:' ) && function_exists( 'openssl_decrypt' ) ) {
			$iv  = substr( hash( 'sha256', self::cipher_key() ), 0, 16 );
			$dec = openssl_decrypt( substr( $stored, 4 ), 'AES-256-CBC', self::cipher_key(), 0, $iv );
			return false === $dec ? '' : $dec;
		}
		if ( 0 === strpos( $stored, 'b64:' ) ) {
			return (string) base64_decode( substr( $stored, 4 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		}
		// Legacy / plain.
		return $stored;
	}
}
