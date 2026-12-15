<?php
/**
 * The optimizer engine: assess a post, ask the LLM for improvements, then store
 * those improvements either as a pending draft/revision (default) or apply them
 * live (auto mode).
 *
 * Apply modes:
 *  - "draft": the live post is NEVER modified. Body improvements are written as a
 *    WordPress revision (restore from the Revisions screen), and meta/alt changes
 *    are stored as pending and surfaced in the admin review screen with an Apply
 *    button. Nothing the public sees changes until you approve.
 *  - "auto": changes are written to the live post immediately.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optimizer engine: assess a post, request improvements from the LLM, then store
 * or apply the resulting change set per the configured apply mode.
 */
class CQC_YO_Optimizer {

	const PENDING_META = '_cqc_yo_pending';

	/**
	 * Key in the pending change set that holds the content hash of the post the
	 * changes were generated from. Apply refuses the changes when the post has
	 * changed since.
	 */
	const PENDING_HASH_KEY = '_base_hash';

	/**
	 * Message for a post that is not sent to the LLM (see is_sendable()).
	 */
	const NOT_SENDABLE_MESSAGE = 'Skipped: only published, public posts without a password are sent to the LLM.';

	/**
	 * Max body bytes sent to the model; longer bodies are cut and never rewritten.
	 */
	const BODY_PROMPT_LIMIT = 18000;

	/**
	 * Whether the last request_changes() call ran the guard's retry.
	 *
	 * @var bool
	 */
	private $retried = false;

	/**
	 * True while we are writing changes to a live post. The save/score hooks check
	 * this so the plugin does not react to its own writes (which would schedule a
	 * redundant deferred re-process and churn the tracking row).
	 *
	 * @var bool
	 */
	private static $applying_live = false;

	/**
	 * Whether the optimizer is mid-write to a live post.
	 *
	 * @return bool
	 */
	public static function is_applying_live() {
		return self::$applying_live;
	}

	/**
	 * Compute a stable hash for the content we base decisions on. If this hash is
	 * unchanged and the post is already handled, we skip it.
	 *
	 * @param WP_Post $post Post.
	 * @param array   $meta Yoast meta.
	 * @return string
	 */
	public function content_hash( $post, $meta ) {
		return sha1( // nosemgrep: php.lang.security.weak-crypto.weak-crypto -- change-detection fingerprint, not a security control.
			$post->post_content . '|' .
			$post->post_title . '|' .
			$meta['focus_keyphrase'] . '|' .
			$meta['meta_description'] . '|' .
			$meta['seo_title']
		);
	}

	/**
	 * Write an exception from another plugin's hook to the PHP error log, when
	 * logging is switched on in Settings.
	 *
	 * @param string     $where Hook or function that raised it.
	 * @param \Throwable $e     The exception.
	 * @return void
	 */
	private static function log_exception( $where, $e ) {
		$settings = CQC_YO_Settings::get();
		if ( empty( $settings['enable_logging'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in diagnostics (Settings > logging) for failures in other plugins' hooks.
		error_log( sprintf( 'CQC AI SEO Optimizer: %s raised %s: %s', $where, get_class( $e ), $e->getMessage() ) );
	}

	/**
	 * Hash of the post as it is stored right now (re-read, not the object in hand).
	 *
	 * Used after a live write, because WordPress may filter the saved content.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null Null when the post cannot be read.
	 */
	private function current_hash( $post_id ) {
		$fresh = get_post( $post_id );
		if ( ! $fresh ) {
			return null;
		}
		return $this->content_hash( $fresh, CQC_YO_Yoast_Reader::get_meta( $post_id ) );
	}

	/**
	 * Whether a post may be sent to the LLM provider: it must be published, have
	 * no password and be of a publicly viewable post type. Drafts, pending,
	 * scheduled, private and password-protected posts never leave the site.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function is_sendable( $post ) {
		return $post
			&& 'publish' === $post->post_status
			&& '' === (string) $post->post_password
			// 'publish' is only public for a viewable post type. Plugins store
			// private records (form entries, settings) as published posts of a
			// non-viewable type.
			&& is_post_type_viewable( $post->post_type );
	}

	/**
	 * Assess one post and (if it is an "ok" candidate with issues) generate and
	 * store improvements.
	 *
	 * @param int         $post_id    Post ID.
	 * @param bool        $force      Ignore the already-handled short-circuit.
	 * @param string|null $apply_mode Per-run apply-mode override ('draft' or 'auto').
	 *                                When null, the global Settings value is used.
	 * @return array Result summary: status, message, issues, changes.
	 */
	public function process_post( $post_id, $force = false, $apply_mode = null ) {
		$settings = CQC_YO_Settings::get();
		$post     = get_post( $post_id );

		if ( ! $post || 'trash' === $post->post_status ) {
			return $this->result( CQC_YO_DB::STATUS_ERROR, 'Post not found or trashed.' );
		}

		// Privacy: never send unpublished, password-protected or non-public content to the LLM.
		if ( ! self::is_sendable( $post ) ) {
			return $this->result( CQC_YO_DB::STATUS_SKIPPED, __( 'Skipped: only published, public posts without a password are sent to the LLM.', 'cqc-ai-seo-optimizer' ) );
		}

		// Post type allowed?
		if ( ! in_array( $post->post_type, (array) $settings['post_types'], true ) ) {
			return $this->result( CQC_YO_DB::STATUS_SKIPPED, sprintf( 'Post type "%s" is not in scope.', $post->post_type ) );
		}

		// Polylang: only the default language is in scope (when enabled). Posts in
		// another language or with no language assigned are skipped.
		if ( ! self::is_default_language( $post_id, $settings ) ) {
			return $this->result( CQC_YO_DB::STATUS_SKIPPED, 'Not in the default language, or has no language assigned (Polylang).' );
		}

		$meta = CQC_YO_Yoast_Reader::get_meta( $post_id );
		$hash = $this->content_hash( $post, $meta );

		// Skip if unchanged and already handled.
		if ( ! $force && CQC_YO_DB::already_handled( $post_id, $hash ) ) {
			return $this->result( CQC_YO_DB::STATUS_SKIPPED, 'Already handled and unchanged since last run.' );
		}

		// An apply of reviewed changes failed: keep them for the admin to retry or
		// discard, rather than replacing them with a new model answer.
		if ( ! $force && get_post_meta( $post_id, self::PENDING_META, true ) ) {
			$record = CQC_YO_DB::get_record( $post_id );
			if ( $record && CQC_YO_DB::STATUS_ERROR === $record['status'] ) {
				return $this->result( CQC_YO_DB::STATUS_SKIPPED, __( 'Skipped: pending changes are waiting for review. Apply or discard them first.', 'cqc-ai-seo-optimizer' ) );
			}
		}

		// Is it an "ok" candidate?
		if ( ! CQC_YO_Yoast_Reader::is_ok_candidate( $post_id, $settings ) ) {
			$rank = CQC_YO_Yoast_Reader::rank( $meta['seo_score'] );
			CQC_YO_DB::upsert(
				$post_id,
				array(
					'status'                   => CQC_YO_DB::STATUS_SKIPPED,
					'seo_score_before'         => (int) $meta['seo_score'],
					'readability_score_before' => (int) $meta['readability_score'],
					'content_hash'             => $hash,
					'focus_keyphrase'          => $meta['focus_keyphrase'],
					'message'                  => sprintf(
						/* translators: 1: Yoast rank label, 2: SEO score. */
						__( 'Not an "ok" candidate (rank: %1$s, score: %2$d).', 'cqc-ai-seo-optimizer' ),
						$rank,
						(int) $meta['seo_score']
					),
				)
			);
			return $this->result(
				CQC_YO_DB::STATUS_SKIPPED,
				/* translators: %s: Yoast rank label. */
				sprintf( __( 'Not "ok" rated (rank %s).', 'cqc-ai-seo-optimizer' ), $rank )
			);
		}

		// Assess to get a concrete issue list.
		$assessment = CQC_YO_Yoast_Reader::assess( $post, $settings );
		$issues     = $assessment['issues'];

		if ( empty( $issues ) ) {
			CQC_YO_DB::upsert(
				$post_id,
				array(
					'status'                   => CQC_YO_DB::STATUS_NOCHANGE,
					'seo_score_before'         => (int) $meta['seo_score'],
					'readability_score_before' => (int) $meta['readability_score'],
					'content_hash'             => $hash,
					'focus_keyphrase'          => $meta['focus_keyphrase'],
					'issues_json'              => wp_json_encode( array() ),
					'message'                  => __( 'Rated "ok" but no actionable issues were detected by the checks.', 'cqc-ai-seo-optimizer' ),
				)
			);
			return $this->result( CQC_YO_DB::STATUS_NOCHANGE, __( 'No actionable issues found.', 'cqc-ai-seo-optimizer' ) );
		}

		// Ask the LLM for improvements.
		$client = new CQC_YO_LLM_Client();
		if ( ! $client->is_ready() ) {
			CQC_YO_DB::upsert(
				$post_id,
				array(
					'status'           => CQC_YO_DB::STATUS_ERROR,
					'seo_score_before' => (int) $meta['seo_score'],
					'content_hash'     => $hash,
					'focus_keyphrase'  => $meta['focus_keyphrase'],
					'issues_json'      => wp_json_encode( $issues ),
					/* translators: %s: why the provider cannot be used. */
					'message'          => sprintf( __( 'No LLM provider configured. %s', 'cqc-ai-seo-optimizer' ), $client->not_ready_message() ),
				)
			);
			return $this->result( CQC_YO_DB::STATUS_ERROR, 'No LLM provider configured.' );
		}

		$changes = $this->request_changes( $client, $post, $meta, $assessment, $settings );
		if ( is_wp_error( $changes ) ) {
			$llm = $changes;
			CQC_YO_DB::upsert(
				$post_id,
				array(
					'status'           => CQC_YO_DB::STATUS_ERROR,
					'seo_score_before' => (int) $meta['seo_score'],
					'content_hash'     => $hash,
					'focus_keyphrase'  => $meta['focus_keyphrase'],
					'issues_json'      => wp_json_encode( $issues ),
					'provider'         => $client->provider(),
					'model'            => $client->model(),
					/* translators: %s: error message from the provider or the plugin. */
					'message'          => sprintf( __( 'LLM error: %s', 'cqc-ai-seo-optimizer' ), $changes->get_error_message() ),
				)
			);
			return $this->result( CQC_YO_DB::STATUS_ERROR, $changes->get_error_message() );
		}

		if ( empty( $changes ) ) {
			CQC_YO_DB::upsert(
				$post_id,
				array(
					'status'           => CQC_YO_DB::STATUS_NOCHANGE,
					'seo_score_before' => (int) $meta['seo_score'],
					'content_hash'     => $hash,
					'focus_keyphrase'  => $meta['focus_keyphrase'],
					'issues_json'      => wp_json_encode( $issues ),
					'provider'         => $client->provider(),
					'model'            => $client->model(),
					'message'          => __( 'Model returned no usable changes.', 'cqc-ai-seo-optimizer' ),
				)
			);
			return $this->result( CQC_YO_DB::STATUS_NOCHANGE, __( 'Model returned no usable changes.', 'cqc-ai-seo-optimizer' ) );
		}

		// Apply according to mode. A per-run override (from a queued run) wins over
		// the global Settings value when supplied.
		$mode  = in_array( $apply_mode, array( 'draft', 'auto' ), true ) ? $apply_mode : $settings['apply_mode'];
		$flags = isset( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ) ? $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] : array();
		if ( $flags ) {
			// Never write flagged text live automatically; a person reviews it first.
			$mode = 'draft';
		}
		$apply = $this->apply_changes( $post, $changes, $mode, $hash );
		if ( ! empty( $apply['failed'] ) ) {
			if ( ! empty( $apply['written'] ) ) {
				// The body was saved before the write failed. Track the post as it
				// is now, so the next sweep does not take our own write for an edit.
				$written = $this->current_hash( $post_id );
				if ( null !== $written ) {
					$hash = $written;
				}
			}
			CQC_YO_DB::upsert(
				$post_id,
				array(
					'status'           => CQC_YO_DB::STATUS_ERROR,
					'seo_score_before' => (int) $meta['seo_score'],
					'content_hash'     => $hash,
					'focus_keyphrase'  => $meta['focus_keyphrase'],
					'issues_json'      => wp_json_encode( $issues ),
					'provider'         => $client->provider(),
					'model'            => $client->model(),
					'message'          => $apply['message'],
				)
			);
			return $this->result( CQC_YO_DB::STATUS_ERROR, $apply['message'] );
		}
		if ( 'auto' === $mode ) {
			// The live post just changed. Track it as it is now, so already_handled()
			// does not mistake our own write for a later edit and send it round again.
			$written = $this->current_hash( $post_id );
			if ( null !== $written ) {
				$hash = $written;
			}
		}
		if ( $this->retried ) {
			$apply['message'] .= ' ' . __( 'Retried once for AI-style phrases.', 'cqc-ai-seo-optimizer' );
		}
		if ( $flags ) {
			$apply['message'] .= ' ' . sprintf(
				/* translators: %s: list of flagged phrases and the fields they were found in. */
				__( 'AI-style phrases found (%s): held for review, not applied automatically.', 'cqc-ai-seo-optimizer' ),
				CQC_YO_Slop_Guard::describe_flags( $flags )
			);
		}

		CQC_YO_DB::upsert(
			$post_id,
			array(
				'status'                   => CQC_YO_DB::STATUS_OPTIMIZED,
				'seo_score_before'         => (int) $meta['seo_score'],
				'readability_score_before' => (int) $meta['readability_score'],
				'content_hash'             => $hash,
				'focus_keyphrase'          => isset( $changes['focus_keyphrase'] ) ? $changes['focus_keyphrase'] : $meta['focus_keyphrase'],
				'issues_json'              => wp_json_encode( $issues ),
				'changes_json'             => wp_json_encode( $changes ),
				'revision_id'              => isset( $apply['revision_id'] ) ? (int) $apply['revision_id'] : null,
				'provider'                 => $client->provider(),
				'model'                    => $client->model(),
				'message'                  => $apply['message'],
			)
		);

		return $this->result( CQC_YO_DB::STATUS_OPTIMIZED, $apply['message'], $issues, $changes );
	}

	/**
	 * Dry run: assess one post and ask the LLM for improvements, but DO NOT
	 * persist anything — no tracking row, no pending meta, no revision, no live
	 * write. Used by the "Preview a single post" tool so you can see exactly what
	 * would change before running bulk / enabling auto mode.
	 *
	 * @param int $post_id Post ID.
	 * @return array{ok: bool, message: string, issues?: array, changes?: array, meta?: array}
	 */
	public function preview_post( $post_id ) {
		$settings = CQC_YO_Settings::get();
		$post     = get_post( $post_id );

		if ( ! $post || 'trash' === $post->post_status ) {
			return array(
				'ok'      => false,
				'message' => __( 'Post not found or trashed.', 'cqc-ai-seo-optimizer' ),
			);
		}

		// Privacy: never send unpublished, password-protected or non-public content to the LLM.
		if ( ! self::is_sendable( $post ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Skipped: only published, public posts without a password are sent to the LLM.', 'cqc-ai-seo-optimizer' ),
			);
		}

		$in_scope = in_array( $post->post_type, (array) $settings['post_types'], true );
		$meta     = CQC_YO_Yoast_Reader::get_meta( $post_id );
		$rank     = CQC_YO_Yoast_Reader::rank( $meta['seo_score'] );

		$client = new CQC_YO_LLM_Client();
		if ( ! $client->is_ready() ) {
			return array(
				'ok'      => false,
				/* translators: %s: why the provider cannot be used. */
				'message' => sprintf( __( 'No LLM provider configured. %s', 'cqc-ai-seo-optimizer' ), $client->not_ready_message() ),
			);
		}

		$assessment = CQC_YO_Yoast_Reader::assess( $post, $settings );
		$issues     = $assessment['issues'];

		$base = array(
			'ok'           => true,
			'preview'      => true,
			'post_id'      => (int) $post_id,
			'rank'         => $rank,
			'score'        => (int) $meta['seo_score'],
			'in_scope'     => $in_scope,
			'default_lang' => self::is_default_language( $post_id, $settings ),
			'issues'       => $issues,
			'meta'         => $meta,
			'changes'      => array(),
		);

		if ( empty( $issues ) ) {
			$base['message'] = sprintf(
				/* translators: 1: Yoast rank label, 2: SEO score. */
				__( 'Checked (rank: %1$s, score: %2$d) — no actionable issues detected, so there is nothing to preview.', 'cqc-ai-seo-optimizer' ),
				$rank,
				(int) $meta['seo_score']
			);
			return $base;
		}

		$changes = $this->request_changes( $client, $post, $meta, $assessment, $settings );
		if ( is_wp_error( $changes ) ) {
			return array(
				'ok'      => false,
				/* translators: %s: error message from the provider or the plugin. */
				'message' => sprintf( __( 'LLM error: %s', 'cqc-ai-seo-optimizer' ), $changes->get_error_message() ),
			);
		}

		$base['changes'] = $changes;
		$base['message'] = empty( $changes )
			? __( 'The model returned no usable changes for this post.', 'cqc-ai-seo-optimizer' )
			: sprintf(
				/* translators: %d: number of detected issues. */
				__( 'Preview only — nothing was written. %d issue(s) detected; proposed changes shown below.', 'cqc-ai-seo-optimizer' ),
				count( $issues )
			);

		return $base;
	}

	/**
	 * Ask the model for changes and normalise them. With the AI-style phrase guard
	 * on, the writing rules are added to the system prompt, the result is scanned
	 * for phrases the model added, and one retry names what to remove. Flags that
	 * survive the retry are stored under CQC_YO_Slop_Guard::FLAGS_KEY.
	 *
	 * @param CQC_YO_LLM_Client $client     Ready client.
	 * @param WP_Post           $post       Post being optimized.
	 * @param array             $meta       Yoast meta fields.
	 * @param array             $assessment Assessment data.
	 * @param array             $settings   Plugin settings.
	 * @return array|WP_Error Change set (empty if none), or the LLM error.
	 */
	private function request_changes( $client, $post, $meta, $assessment, $settings ) {
		$this->retried = false;
		$guard         = CQC_YO_Slop_Guard::enabled( $settings );
		$system        = $this->build_system_prompt( $settings );
		if ( $guard ) {
			$system .= "\n" . CQC_YO_Slop_Guard::prompt_rules();
		}
		$user = $this->build_user_prompt( $post, $meta, $assessment, $settings );

		$llm = $client->complete_json( $system, $user );
		if ( is_wp_error( $llm ) ) {
			return $llm;
		}

		// Normalise + validate the model's proposed changes.
		$changes = $this->normalise_changes( $llm, $post, $meta, $assessment, $settings );
		if ( ! $guard || empty( $changes ) ) {
			return $changes;
		}

		$original = array(
			'meta_description' => $meta['meta_description'],
			'seo_title'        => $meta['seo_title'],
			'focus_keyphrase'  => $meta['focus_keyphrase'],
			'body_html'        => $post->post_content,
			'image_alts'       => CQC_YO_Slop_Guard::existing_alts( $post->post_content ),
			'post_title'       => $post->post_title,
		);
		$flags    = CQC_YO_Slop_Guard::scan( $changes, $original );

		if ( $flags ) {
			// One retry. If it errors or returns nothing usable, keep the first result.
			$retry         = $client->complete_json(
				$system,
				$user . "\n\nYour previous answer used wording we do not allow: " . CQC_YO_Slop_Guard::describe_flags( $flags ) . '. Return the same JSON again with the same changes, without those phrases, em dashes or new rhetorical questions.'
			);
			$this->retried = true;
			if ( ! is_wp_error( $retry ) ) {
				$retried = $this->normalise_changes( $retry, $post, $meta, $assessment, $settings );
				if ( ! empty( $retried ) ) {
					$retry_flags = CQC_YO_Slop_Guard::scan( $retried, $original );
					// Keep the retry only when it is cleaner than the first answer.
					if ( count( $retry_flags ) < count( $flags ) ) {
						$changes = $retried;
						$flags   = $retry_flags;
					}
				}
			}
		}

		if ( $flags ) {
			$changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] = $flags;
		}
		return $changes;
	}

	/*
	 * ------------------------------------------------------------------ *
	 * Prompt building
	 * ------------------------------------------------------------------
	 */

	/**
	 * Build the static system prompt instructing the model on SEO editing rules.
	 *
	 * @param array $settings Plugin settings.
	 * @return string System prompt text.
	 */
	private function build_system_prompt( $settings ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Kept for a stable internal prompt-builder signature shared with build_user_prompt().
		return implode(
			"\n",
			array(
				'You are an expert SEO copy editor optimizing WordPress posts to satisfy the Yoast SEO analysis.',
				'You will be given a post, its focus keyphrase, current SEO fields, and a list of detected issues.',
				'Fix the issues while preserving the author\'s meaning, voice, facts, and HTML structure.',
				'Rules:',
				'- Meta description: 120–156 characters, compelling, includes the focus keyphrase once, no quotes around it.',
				'- SEO title: <= 60 characters, include the focus keyphrase near the front, no clickbait.',
				'- Keep all existing HTML tags valid. Only modify body HTML if body changes are requested.',
				'- For body edits: keep the same overall structure; you may adjust the intro sentence, add the keyphrase naturally, tweak one or two subheadings, and smooth keyphrase density. Do NOT fabricate facts or add filler.',
				'- For image alt text: write concise, descriptive alt text (under ~125 chars) describing the image; include the keyphrase only where it genuinely fits.',
				'- Never invent statistics, names, dates, prices, or claims.',
				'Respond with ONLY a single JSON object matching the requested schema.',
			)
		);
	}

	/**
	 * Whether the post body is longer than what is sent to the model.
	 *
	 * @param string $body Post content.
	 * @return bool
	 */
	private static function body_is_truncated( $body ) {
		return strlen( (string) $body ) > self::BODY_PROMPT_LIMIT;
	}

	/**
	 * Build the per-post user prompt describing the post, its SEO fields, detected
	 * issues, and the change permissions derived from settings.
	 *
	 * @param WP_Post $post       Post being optimized.
	 * @param array   $meta       Yoast meta fields.
	 * @param array   $assessment Assessment data (issues, word count, title).
	 * @param array   $settings   Plugin settings.
	 * @return string User prompt text.
	 */
	private function build_user_prompt( $post, $meta, $assessment, $settings ) {
		$keyword = $meta['focus_keyphrase'];
		$issues  = array();
		foreach ( $assessment['issues'] as $i ) {
			$issues[] = sprintf( '- [%s] %s', $i['area'], $i['message'] );
		}

		// Only include the image list if alt fixing is on and there are images.
		$image_block = '';
		if ( ! empty( $settings['fix_alt_text'] ) ) {
			$images = array();
			if ( preg_match_all( '/<img[^>]*>/i', $post->post_content, $tags ) ) {
				foreach ( $tags[0] as $tag ) {
					$src = '';
					$alt = '';
					if ( preg_match( '/src\s*=\s*("|\')(.*?)\1/i', $tag, $s ) ) {
						$src = $s[2];
					}
					if ( preg_match( '/alt\s*=\s*("|\')(.*?)\1/i', $tag, $a ) ) {
						$alt = $a[2];
					}
					$images[] = array(
						'src'         => $src,
						'current_alt' => $alt,
					);
				}
			}
			if ( $images ) {
				$image_block = "\n\nImages in the post (provide alt text keyed by src):\n" . wp_json_encode( $images );
			}
		}

		// Cap body length sent to the model to control token cost.
		$body = $post->post_content;
		if ( self::body_is_truncated( $body ) ) {
			$body = substr( $body, 0, self::BODY_PROMPT_LIMIT ) . "\n<!-- truncated for analysis -->";
		}

		$schema = array(
			'focus_keyphrase'  => 'string (suggested keyphrase; echo the existing one if it is already good)',
			'meta_description' => 'string (120-156 chars) or null if no change needed',
			'seo_title'        => 'string (<=60 chars) or null if no change needed',
			'body_html'        => 'string full revised post HTML, or null if no body change needed',
			'image_alts'       => 'object mapping image src => alt text, or {} if none',
			'notes'            => 'short string explaining what you changed',
		);

		$flags = array(
			'allow_meta_description' => (bool) $settings['fix_meta_desc'],
			'allow_seo_title'        => (bool) $settings['fix_seo_title'],
			'allow_focus_keyphrase'  => (bool) $settings['fix_focus_kw'],
			'allow_image_alts'       => (bool) $settings['fix_alt_text'],
			'allow_body_html'        => (bool) $settings['fix_body'],
		);

		return implode(
			"\n",
			array(
				'POST TITLE: ' . get_the_title( $post ),
				'FOCUS KEYPHRASE: ' . ( '' !== $keyword ? $keyword : '(none set — suggest one based on the content)' ),
				'CURRENT SEO TITLE: ' . ( '' !== $meta['seo_title'] ? $meta['seo_title'] : $assessment['effective_title'] ),
				'CURRENT META DESCRIPTION: ' . ( '' !== $meta['meta_description'] ? $meta['meta_description'] : '(empty)' ),
				'WORD COUNT: ' . $assessment['word_count'],
				'',
				'DETECTED ISSUES TO FIX:',
				implode( "\n", $issues ),
				$image_block,
				'',
				'PERMISSIONS (only change fields whose flag is true): ' . wp_json_encode( $flags ),
				'',
				'POST BODY HTML:',
				$body,
				'',
				'Return JSON with exactly these keys: ' . wp_json_encode( array_keys( $schema ) ),
				'Field guidance: ' . wp_json_encode( $schema ),
				'Set a field to null (or {} for image_alts) when no change is needed or not permitted.',
				self::body_is_truncated( $post->post_content ) ? 'The post body above was truncated, so body_html MUST be null. Never return a partial body.' : '',
			)
		);
	}

	/*
	 * ------------------------------------------------------------------ *
	 * Validate + normalise model output
	 * ------------------------------------------------------------------
	 */

	/**
	 * Validate and normalise the model's raw output into a sanitised change set,
	 * honouring which fields the settings permit changing.
	 *
	 * @param array   $llm        Decoded model response.
	 * @param WP_Post $post       Post being optimized.
	 * @param array   $meta       Yoast meta fields.
	 * @param array   $assessment Assessment data.
	 * @param array   $settings   Plugin settings.
	 * @return array Sanitised change set (empty if no actionable changes).
	 */
	private function normalise_changes( $llm, $post, $meta, $assessment, $settings ) {
		$changes = array();

		// Focus keyphrase.
		if ( ! empty( $settings['fix_focus_kw'] ) && ! empty( $llm['focus_keyphrase'] ) ) {
			$kw = sanitize_text_field( $llm['focus_keyphrase'] );
			if ( $kw && $kw !== $meta['focus_keyphrase'] ) {
				$changes['focus_keyphrase'] = $kw;
			}
		}

		// Meta description.
		if ( ! empty( $settings['fix_meta_desc'] ) && ! empty( $llm['meta_description'] ) && is_string( $llm['meta_description'] ) ) {
			$md = trim( wp_strip_all_tags( $llm['meta_description'] ) );
			// Clamp to a safe length.
			if ( function_exists( 'mb_substr' ) && mb_strlen( $md ) > 160 ) {
				$md = mb_substr( $md, 0, 156 );
			}
			if ( $md && $md !== $meta['meta_description'] ) {
				$changes['meta_description'] = $md;
			}
		}

		// SEO title.
		if ( ! empty( $settings['fix_seo_title'] ) && ! empty( $llm['seo_title'] ) && is_string( $llm['seo_title'] ) ) {
			$st = trim( wp_strip_all_tags( $llm['seo_title'] ) );
			if ( $st && $st !== $meta['seo_title'] ) {
				$changes['seo_title'] = $st;
			}
		}

		// Image alts.
		if ( ! empty( $settings['fix_alt_text'] ) && ! empty( $llm['image_alts'] ) && is_array( $llm['image_alts'] ) ) {
			$alts = array();
			foreach ( $llm['image_alts'] as $src => $alt ) {
				$alt = trim( wp_strip_all_tags( (string) $alt ) );
				if ( '' !== $alt ) {
					$alts[ (string) $src ] = $alt;
				}
			}
			if ( $alts ) {
				$changes['image_alts'] = $alts;
			}
		}

		// Body HTML.
		// A body the model only saw in part is never replaced: the rewrite would drop the cut-off tail.
		if ( ! empty( $settings['fix_body'] ) && ! self::body_is_truncated( $post->post_content ) && ! empty( $llm['body_html'] ) && is_string( $llm['body_html'] ) ) {
			$new_body = $this->sanitize_body( $llm['body_html'] );
			// Guard against the model returning something drastically shorter
			// (likely a truncation or refusal) — require >= 60% of original length.
			if ( $new_body && strlen( $new_body ) >= ( strlen( $post->post_content ) * 0.6 ) && $new_body !== $post->post_content ) {
				$changes['body_html'] = $new_body;
			}
		}

		// Apply alt-text changes into the body too (if we are not already
		// replacing the whole body), so alt edits survive.
		if ( isset( $changes['image_alts'] ) && ! isset( $changes['body_html'] ) ) {
			$updated_body = $this->inject_alt_text( $post->post_content, $changes['image_alts'] );
			if ( $updated_body !== $post->post_content ) {
				$changes['body_html'] = $updated_body;
			}
		}

		if ( ! empty( $llm['notes'] ) ) {
			$changes['notes'] = sanitize_text_field( $llm['notes'] );
		}

		// Remove notes-only "changes".
		$actionable = array_diff( array_keys( $changes ), array( 'notes' ) );
		return empty( $actionable ) ? array() : $changes;
	}

	/**
	 * Allow the post's existing HTML tag set through. Uses post kses so we keep
	 * iframes/embeds the author already had.
	 *
	 * @param string $html Body HTML to sanitise.
	 * @return string Sanitised HTML.
	 */
	private function sanitize_body( $html ) {
		return wp_kses_post( $html );
	}

	/**
	 * Inject / replace alt attributes on <img> tags by matching src.
	 *
	 * @param string $html  Body HTML.
	 * @param array  $alts  src => alt.
	 * @return string
	 */
	private function inject_alt_text( $html, array $alts ) {
		return preg_replace_callback(
			'/<img[^>]*>/i',
			function ( $m ) use ( $alts ) {
				$tag = $m[0];
				$src = '';
				if ( preg_match( '/src\s*=\s*("|\')(.*?)\1/i', $tag, $s ) ) {
					$src = $s[2];
				}
				if ( '' === $src || ! isset( $alts[ $src ] ) ) {
					return $tag;
				}
				$alt = esc_attr( $alts[ $src ] );
				if ( preg_match( '/alt\s*=\s*("|\').*?\1/i', $tag ) ) {
					$tag = preg_replace( '/alt\s*=\s*("|\').*?\1/i', 'alt="' . $alt . '"', $tag );
				} else {
					$tag = preg_replace( '/<img/i', '<img alt="' . $alt . '"', $tag, 1 );
				}
				return $tag;
			},
			$html
		);
	}

	/*
	 * ------------------------------------------------------------------ *
	 * Applying changes
	 * ------------------------------------------------------------------
	 */

	/**
	 * Apply the change set per mode.
	 *
	 * @param WP_Post $post    Post.
	 * @param array   $changes Change set.
	 * @param string  $mode    draft|auto.
	 * @param string  $base_hash Optional. Content hash of the post the changes were
	 *                           generated from, stored with a draft.
	 * @return array{message: string, revision_id?: int}
	 */
	public function apply_changes( $post, array $changes, $mode, $base_hash = null ) {
		if ( 'auto' === $mode ) {
			return $this->apply_live( $post, $changes );
		}
		return $this->apply_as_draft( $post, $changes, $base_hash );
	}

	/**
	 * Draft mode: do not touch the live post. Store meta/alt changes as pending,
	 * and write the improved body as a WordPress revision the user can restore.
	 *
	 * @param WP_Post     $post      Post being optimized.
	 * @param array       $changes   Change set to stage.
	 * @param string|null $base_hash Content hash of the post the changes were built from.
	 * @return array{message: string, revision_id: int}
	 */
	private function apply_as_draft( $post, array $changes, $base_hash = null ) {
		// Store pending meta/alt/body so the review screen can apply later, with
		// the hash of the post they were built from so Apply can detect later edits.
		$pending = $changes;
		if ( null !== $base_hash ) {
			$pending[ self::PENDING_HASH_KEY ] = $base_hash;
		}
		update_post_meta( $post->ID, self::PENDING_META, wp_slash( $pending ) );

		$revision_id = 0;
		if ( ! empty( $changes['body_html'] ) && function_exists( '_wp_put_post_revision' ) ) {
			$revision_id = $this->create_body_revision( $post, $changes['body_html'] );
		}

		$parts = array();
		foreach ( array( 'meta_description', 'seo_title', 'focus_keyphrase', 'image_alts', 'body_html' ) as $k ) {
			if ( isset( $changes[ $k ] ) ) {
				$parts[] = $k;
			}
		}

		$message = sprintf(
			/* translators: 1: comma-separated list of changed fields, 2: optional note about the saved revision. */
			__( 'Draft saved. Proposed changes (%1$s) are pending your approval — the live post is unchanged.%2$s', 'cqc-ai-seo-optimizer' ),
			implode( ', ', $parts ),
			$revision_id ? sprintf(
				/* translators: %d: revision ID. */
				__( ' Body saved as revision #%d (restore it from the post\'s Revisions screen).', 'cqc-ai-seo-optimizer' ),
				$revision_id
			) : ''
		);

		return array(
			'message'     => $message,
			'revision_id' => $revision_id,
		);
	}

	/**
	 * Auto mode: write changes to the live post and Yoast meta immediately.
	 *
	 * @param WP_Post $post    Post being optimized.
	 * @param array   $changes Change set to apply.
	 * @return array{message: string, revision_id: int, hook_error?: string, failed?: bool}
	 */
	private function apply_live( $post, array $changes ) {
		// Suppress our own save/score reactions while we write, so the plugin does
		// not re-queue this post in response to its own edits.
		self::$applying_live = true;
		try {
			return $this->do_apply_live( $post, $changes );
		} finally {
			self::$applying_live = false;
		}
	}

	/**
	 * Inner implementation of the live write (wrapped by apply_live so the
	 * self-write guard is always cleared, even on failure).
	 *
	 * @param WP_Post $post    Post being optimized.
	 * @param array   $changes Change set to apply.
	 * @return array{message: string, revision_id: int, hook_error?: string, failed?: bool, written?: bool}
	 */
	private function do_apply_live( $post, array $changes ) {
		// Save a revision of the current state first so there is an undo point.
		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post->ID );
		}

		if ( isset( $changes['body_html'] ) ) {
			// Preserve the post's dates. Optimization is a behind-the-scenes SEO edit:
			// it must not change the published date (post_date) or bump the "Updated"
			// date (post_modified). WordPress forces post_modified to the current time
			// on every update, so we pin all four date fields back to their originals
			// for this one write via wp_insert_post_data, then remove the filter.
			$pid            = (int) $post->ID;
			$preserve_dates = static function ( $data, $postarr ) use ( $pid, $post ) {
				if ( isset( $postarr['ID'] ) && (int) $postarr['ID'] === $pid ) {
					$data['post_date']         = $post->post_date;
					$data['post_date_gmt']     = $post->post_date_gmt;
					$data['post_modified']     = $post->post_modified;
					$data['post_modified_gmt'] = $post->post_modified_gmt;
				}
				return $data;
			};
			add_filter( 'wp_insert_post_data', $preserve_dates, 99, 2 );

			try {
				$updated = wp_update_post(
					array(
						'ID'           => $post->ID,
						'post_content' => wp_slash( $changes['body_html'] ),
					),
					true
				);
			} catch ( \Throwable $e ) {
				// Another plugin's save_post or wp_insert_post listener threw. The
				// body may already be saved; report the failure so the post is
				// tracked and the run moves on instead of stopping here.
				self::log_exception( 'wp_update_post', $e );
				$fresh   = get_post( $post->ID );
				$written = $fresh && $fresh->post_content !== $post->post_content;
				return array(
					'message'     => sprintf(
						/* translators: %s: PHP exception class name. */
						__( 'Writing the post failed: a save hook raised %s.', 'cqc-ai-seo-optimizer' ),
						get_class( $e )
					) . ( $written ? ' ' . __( 'The body was saved; the SEO fields were not.', 'cqc-ai-seo-optimizer' ) : '' ),
					'revision_id' => 0,
					'failed'      => true,
					'written'     => $written,
				);
			} finally {
				remove_filter( 'wp_insert_post_data', $preserve_dates, 99 );
			}

			if ( is_wp_error( $updated ) || empty( $updated ) ) {
				// Nothing was written. Leave the pending changes and the post's
				// tracking state alone so the post is retried, and tell nobody
				// downstream the post changed.
				return array(
					'message'     => sprintf(
						/* translators: %s: reason the write failed. */
						__( 'Writing the post failed: %s', 'cqc-ai-seo-optimizer' ),
						is_wp_error( $updated ) ? $updated->get_error_message() : __( 'WordPress did not save it.', 'cqc-ai-seo-optimizer' )
					),
					'revision_id' => 0,
					'failed'      => true,
				);
			}
		}

		if ( isset( $changes['meta_description'] ) ) {
			update_post_meta( $post->ID, '_yoast_wpseo_metadesc', wp_slash( $changes['meta_description'] ) );
		}
		if ( isset( $changes['seo_title'] ) ) {
			update_post_meta( $post->ID, '_yoast_wpseo_title', wp_slash( $changes['seo_title'] ) );
		}
		if ( isset( $changes['focus_keyphrase'] ) ) {
			update_post_meta( $post->ID, '_yoast_wpseo_focuskw', wp_slash( $changes['focus_keyphrase'] ) );
		}

		// Clear any stale pending marker.
		delete_post_meta( $post->ID, self::PENDING_META );

		$settings   = CQC_YO_Settings::get();
		$hook_error = '';

		// Yoast only recomputes its SEO score in the editor (JS), so this
		// programmatic edit would otherwise leave the dashboard / Posts Overview
		// showing the old "ok" score. Re-assess the now-updated post, estimate a
		// Yoast-style band score from the enabled checks (it can be good, ok, bad
		// or 0), and write it back to Yoast's storage so the dashboard reflects the
		// work. Always sync the indexable (even when the score write is off) so the
		// new focus keyphrase reaches it. See CQC_YO_Yoast_Writer for the full
		// rationale.
		$fresh = get_post( $post->ID );
		if ( $fresh ) {
			$score = ! empty( $settings['update_yoast_score'] )
				? CQC_YO_Yoast_Writer::estimate_score( CQC_YO_Yoast_Reader::assess( $fresh, $settings ) )
				: null;
			CQC_YO_Yoast_Writer::refresh( $post->ID, $score );
		}

		// The live post (default language) just changed — ask the translation plugin (if
		// active) to refresh the other-language versions. Loosely coupled: this
		// is a no-op unless something listens on 'cq_afi_retranslate_post'.
		// The hooks hand the post to other plugins (the translation plugin sends
		// it to an AI service), so they fire only for a post that is still public.
		if ( $fresh && self::is_sendable( $fresh ) && ! empty( $settings['retranslate_on_apply'] ) && self::is_default_language( $post->ID, $settings ) ) {
			// Listeners get the change set without the guard's metadata.
			unset( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] );
			/**
			 * Fires after the optimizer writes changes to a live source-language post.
			 *
			 * @param int   $post_id Source post ID.
			 * @param array $changes The change set that was applied.
			 */
			$hook = 'cqc_yo_post_updated_live';
			try {
				do_action( 'cqc_yo_post_updated_live', $post->ID, $changes );
				$hook = 'cq_afi_retranslate_post';
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentional cross-plugin integration hook consumed by cq-auto-featured-image-ai-translate.
				do_action( 'cq_afi_retranslate_post', $post->ID );
			} catch ( \Throwable $e ) {
				// The post is already written. A broken listener must not stop it
				// being tracked, or the next sweep would rewrite it.
				self::log_exception( $hook, $e );
				$hook_error = sprintf(
					/* translators: 1: PHP exception class name, 2: hook name. */
					__( ' A post-update hook failed: %1$s in %2$s.', 'cqc-ai-seo-optimizer' ),
					get_class( $e ),
					$hook
				);
				if ( 'cqc_yo_post_updated_live' === $hook ) {
					$hook_error .= ' ' . __( 'The cq_afi_retranslate_post hook was skipped.', 'cqc-ai-seo-optimizer' );
				}
			}
		}

		return array(
			'message'     => __( 'Changes applied live to the post and Yoast fields.', 'cqc-ai-seo-optimizer' ) . $hook_error,
			'revision_id' => 0,
			'hook_error'  => $hook_error,
		);
	}

	/**
	 * Create a revision of the parent post containing the improved body, without
	 * changing the live (current) content.
	 *
	 * @param WP_Post $post     Parent post.
	 * @param string  $new_body Improved HTML.
	 * @return int Revision ID (0 on failure).
	 */
	private function create_body_revision( $post, $new_body ) {
		$data                 = $post->to_array();
		$data['post_content'] = $new_body;
		// _wp_put_post_revision derives the parent from ID and forces type/status.
		$revision_id = _wp_put_post_revision( $data );
		if ( is_wp_error( $revision_id ) || ! $revision_id ) {
			return 0;
		}
		return (int) $revision_id;
	}

	/**
	 * Apply the pending change set for a post to the live post (used by the
	 * review screen's Apply button).
	 *
	 * @param int  $post_id      Post ID.
	 * @param bool $skip_flagged Leave the changes pending when they carry AI-style
	 *                           phrase flags (used by the bulk "Apply all" run).
	 *                           Only while the guard is switched on.
	 * @return array{ok: bool, message: string, skipped?: bool, nochange?: bool}
	 */
	public function apply_pending( $post_id, $skip_flagged = false ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'ok'      => false,
				'message' => __( 'Post not found.', 'cqc-ai-seo-optimizer' ),
			);
		}
		// The changes were made while the post was public. Do not write them, or
		// hand the post to other plugins, once it is a draft, private or
		// password-protected. The pending changes stay until discarded.
		if ( ! self::is_sendable( $post ) ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'message' => __( 'Not applied: this post is no longer published and public, or it has a password. Discard the pending changes, or publish the post first.', 'cqc-ai-seo-optimizer' ),
			);
		}
		$changes = get_post_meta( $post_id, self::PENDING_META, true );
		if ( empty( $changes ) || ! is_array( $changes ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'No pending changes for this post.', 'cqc-ai-seo-optimizer' ),
			);
		}

		if ( $skip_flagged && ! empty( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ) && CQC_YO_Slop_Guard::enabled( CQC_YO_Settings::get() ) ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'message' => __( 'Skipped: AI-style phrases were found. Review and apply this one on its own.', 'cqc-ai-seo-optimizer' ),
			);
		}

		// The changes were built from the post as it was at the Draft run. If it
		// has been edited since, writing them would overwrite those edits.
		$base_hash = isset( $changes[ self::PENDING_HASH_KEY ] ) ? (string) $changes[ self::PENDING_HASH_KEY ] : null;
		unset( $changes[ self::PENDING_HASH_KEY ] );
		if ( null === $base_hash ) {
			// Saved before the hash was stored with the changes: the Draft run's
			// tracking row holds it.
			$row = CQC_YO_DB::get_record( $post_id );
			if ( $row && CQC_YO_DB::STATUS_OPTIMIZED === $row['status'] && ! empty( $row['content_hash'] ) ) {
				$base_hash = (string) $row['content_hash'];
			}
		}
		if ( null !== $base_hash && $this->current_hash( $post_id ) !== $base_hash ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'message' => __( 'Not applied: the post has changed since these changes were generated, and applying them would overwrite those edits. Discard them and optimize the post again.', 'cqc-ai-seo-optimizer' ),
			);
		}

		// Rows saved before the long-post fix can hold a cut model body. Only the
		// alt-only rewrite of the full body is safe to write for a long post.
		$body_dropped = false;
		if ( isset( $changes['body_html'] ) && self::body_is_truncated( $post->post_content ) ) {
			$alt_only = $this->inject_alt_text( $post->post_content, (array) ( isset( $changes['image_alts'] ) ? $changes['image_alts'] : array() ) );
			if ( $changes['body_html'] !== $alt_only ) {
				unset( $changes['body_html'] );
				$body_dropped = true;
			}
		}

		// Nothing the live write can store is left (for example, the only change
		// was a body that was just dropped): do not save a revision, rewrite the
		// score or fire the update hooks.
		if ( ! array_intersect( array_keys( $changes ), array( 'body_html', 'meta_description', 'seo_title', 'focus_keyphrase' ) ) ) {
			$message = $body_dropped
				? __( 'Nothing applied: the only change was to the body, which was dropped because the post is longer than the limit.', 'cqc-ai-seo-optimizer' )
				: __( 'Nothing applied: the pending changes hold nothing that can be written.', 'cqc-ai-seo-optimizer' );
			delete_post_meta( $post_id, self::PENDING_META );
			CQC_YO_DB::upsert(
				$post_id,
				array(
					'status'  => CQC_YO_DB::STATUS_NOCHANGE,
					'message' => $message,
				)
			);
			return array(
				'ok'       => true,
				'nochange' => true,
				'message'  => $message,
			);
		}

		$applied = $this->apply_live( $post, $changes );
		if ( ! empty( $applied['failed'] ) ) {
			// Pending meta is untouched, so the human can retry.
			$row = array(
				'status'  => CQC_YO_DB::STATUS_ERROR,
				'message' => $applied['message'],
			);
			if ( ! empty( $applied['written'] ) ) {
				// The body was saved before the failure: track the post as written.
				$written = $this->current_hash( $post_id );
				if ( null !== $written ) {
					$row['content_hash'] = $written;
				}
			}
			CQC_YO_DB::upsert( $post_id, $row );
			return array(
				'ok'      => false,
				'message' => $applied['message'],
			);
		}

		$row = array(
			'status'  => CQC_YO_DB::STATUS_APPLIED,
			'message' => __( 'Pending changes applied live by admin.', 'cqc-ai-seo-optimizer' ) . ( $body_dropped ? ' ' . __( 'Body change dropped: post is longer than the limit.', 'cqc-ai-seo-optimizer' ) : '' ) . $applied['hook_error'],
		);
		// Store the hash of the post as written, so our own edit is not seen as a
		// change by already_handled() and the post is not processed again.
		$written = $this->current_hash( $post_id );
		if ( null !== $written ) {
			$row['content_hash'] = $written;
		}
		CQC_YO_DB::upsert( $post_id, $row );

		return array(
			'ok'      => true,
			'message' => __( 'Pending changes applied to the live post.', 'cqc-ai-seo-optimizer' ) . ( $body_dropped ? ' ' . __( 'The body change was dropped because the post is longer than the limit.', 'cqc-ai-seo-optimizer' ) : '' ) . $applied['hook_error'],
		);
	}

	/**
	 * Discard pending changes for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array{ok: bool, message: string}
	 */
	public function discard_pending( $post_id ) {
		delete_post_meta( $post_id, self::PENDING_META );
		CQC_YO_DB::upsert(
			$post_id,
			array(
				'status'  => CQC_YO_DB::STATUS_NOCHANGE,
				'message' => __( 'Pending changes discarded by admin.', 'cqc-ai-seo-optimizer' ),
			)
		);
		return array(
			'ok'      => true,
			'message' => __( 'Pending changes discarded.', 'cqc-ai-seo-optimizer' ),
		);
	}

	/**
	 * Polylang: is this post explicitly in the site's default language?
	 *
	 * Returns true (i.e. "in scope") only when the post's language is exactly the
	 * default language. Posts in another language AND posts with NO language
	 * assigned are both treated as out of scope — an unassigned post must be given
	 * a language in Polylang first, otherwise it leaks across every language.
	 *
	 * Always returns true when the filter is off or Polylang is not active.
	 *
	 * @param int        $post_id  Post ID.
	 * @param array|null $settings Settings (fetched if null).
	 * @return bool
	 */
	public static function is_default_language( $post_id, $settings = null ) {
		if ( null === $settings ) {
			$settings = CQC_YO_Settings::get();
		}
		if ( empty( $settings['polylang_default_only'] ) ) {
			return true;
		}
		if ( ! function_exists( 'pll_get_post_language' ) || ! function_exists( 'pll_default_language' ) ) {
			return true; // Polylang not active.
		}
		$default = pll_default_language( 'slug' );
		if ( ! $default ) {
			return true;
		}
		$lang = pll_get_post_language( (int) $post_id, 'slug' );
		return ( '' !== (string) $lang ) && ( $lang === $default );
	}

	/**
	 * Find candidate post IDs ("ok" rated, in-scope) for bulk/cron runs.
	 *
	 * @param array $settings Settings.
	 * @param int   $limit    Max IDs.
	 * @param bool  $only_unhandled Skip posts already handled at current hash.
	 * @return int[]
	 */
	public function find_candidates( $settings, $limit = 200, $only_unhandled = true ) {
		global $wpdb;

		// Only publicly viewable types can be sent to the model (see is_sendable()),
		// so selecting others would re-pick them every sweep and waste batch slots.
		$post_types = array_values( array_filter( (array) $settings['post_types'], 'is_post_type_viewable' ) );
		if ( empty( $post_types ) ) {
			return array();
		}
		$min = (int) $settings['min_score'];
		$max = (int) $settings['max_score'];

		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		// Posts whose Yoast SEO score is within the "ok" window.
		$sql = "
			SELECT p.ID
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_yoast_wpseo_linkdex'
			WHERE p.post_status = 'publish'
			AND p.post_password = ''
			AND p.post_type IN ($placeholders)
			AND CAST(m.meta_value AS UNSIGNED) BETWEEN %d AND %d
			ORDER BY p.post_modified DESC
			LIMIT %d
		";

		$params = array_merge( $post_types, array( $min, $max, (int) $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on the plugin's own custom table; not cacheable.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
		$ids = array_map( 'intval', (array) $ids );

		// Also include in-scope posts that have NO focus keyphrase set. These
		// usually score 0 and so are missed by the "ok" window query above, but
		// they are exactly the posts that need a keyphrase suggested first.
		if ( ! empty( $settings['fix_focus_kw'] ) && ! empty( $settings['include_no_keyphrase'] ) ) {
			$sql_kw    = "
				SELECT p.ID
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} mk ON mk.post_id = p.ID AND mk.meta_key = '_yoast_wpseo_focuskw'
				WHERE p.post_status = 'publish'
				AND p.post_password = ''
				AND p.post_type IN ($placeholders)
				AND ( mk.meta_id IS NULL OR mk.meta_value = '' )
				ORDER BY p.post_modified DESC
				LIMIT %d
			";
			$params_kw = array_merge( $post_types, array( (int) $limit ) );
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on the plugin's own custom table; not cacheable.
			$ids_kw = $wpdb->get_col( $wpdb->prepare( $sql_kw, $params_kw ) );
			$ids    = array_values( array_unique( array_merge( $ids, array_map( 'intval', (array) $ids_kw ) ) ) );
		}

		// Polylang: drop posts that are not in the default language.
		if ( ! empty( $settings['polylang_default_only'] ) && function_exists( 'pll_get_post_language' ) ) {
			$ids = array_values(
				array_filter(
					$ids,
					function ( $id ) use ( $settings ) {
						return self::is_default_language( $id, $settings );
					}
				)
			);
		}

		if ( ! $only_unhandled ) {
			return $ids;
		}

		// Filter out posts already handled at their current content hash.
		$out = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$meta = CQC_YO_Yoast_Reader::get_meta( $id );
			$hash = $this->content_hash( $post, $meta );
			if ( ! CQC_YO_DB::already_handled( $id, $hash ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Build the standard result array returned by the run/optimize methods.
	 *
	 * @param string $status  Status code.
	 * @param string $message Human-readable message.
	 * @param array  $issues  Detected issues (optional).
	 * @param array  $changes Applied change set (optional).
	 * @return array{status: string, message: string, issues: array, changes: array}
	 */
	private function result( $status, $message, $issues = array(), $changes = array() ) {
		return array(
			'status'  => $status,
			'message' => $message,
			'issues'  => $issues,
			'changes' => $changes,
		);
	}
}
