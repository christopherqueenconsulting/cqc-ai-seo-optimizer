<?php
/**
 * Event wiring: process posts when they are saved, and a cron job that sweeps up
 * any "ok"-rated posts that changed or were missed since the last run.
 *
 * Because Yoast writes its score asynchronously (the editor saves the score via a
 * REST/AJAX call shortly after the post is saved), we do not optimize instantly
 * on save. Instead we mark the post for processing and let a short single-event
 * cron pick it up a minute later, by which time Yoast has stored the new score.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires up save and cron events and defers post optimization until Yoast has
 * written its score.
 */
class CQC_YO_Cron {

	const SINGLE_HOOK = 'cqc_yo_process_single';

	/**
	 * Optimizer engine instance.
	 *
	 * @var CQC_YO_Optimizer
	 */
	private $optimizer;

	/**
	 * Background run/queue manager (optional).
	 *
	 * @var CQC_YO_Queue|null
	 */
	private $queue;

	/**
	 * Constructor.
	 *
	 * @param CQC_YO_Optimizer  $optimizer Engine.
	 * @param CQC_YO_Queue|null $queue     Background run manager, for stall recovery.
	 */
	public function __construct( CQC_YO_Optimizer $optimizer, $queue = null ) {
		$this->optimizer = $optimizer;
		$this->queue     = $queue;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		// Recurring sweep.
		add_action( CQC_YO_CRON_HOOK, array( $this, 'run_scan' ) );

		// Deferred single-post processing.
		add_action( self::SINGLE_HOOK, array( $this, 'run_single' ), 10, 1 );

		// On save.
		$settings = CQC_YO_Settings::get();
		if ( ! empty( $settings['run_on_save'] ) ) {
			add_action( 'save_post', array( $this, 'on_save_post' ), 20, 3 );
		}

		// Yoast saves its meta via update_post_meta on the SEO score key; catch
		// that too so we react as soon as the score is actually written.
		add_action( 'updated_post_meta', array( $this, 'on_yoast_score_saved' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'on_yoast_score_saved' ), 10, 4 );

		// Clean up tracking when a post is deleted.
		add_action( 'before_delete_post', array( 'CQC_YO_DB', 'delete_record' ) );
	}

	/**
	 * Queue a post for deferred processing (a minute later).
	 *
	 * @param int $post_id Post ID.
	 */
	private function schedule_single( $post_id ) {
		if ( wp_next_scheduled( self::SINGLE_HOOK, array( $post_id ) ) ) {
			return; // Already queued.
		}
		wp_schedule_single_event( time() + 60, self::SINGLE_HOOK, array( $post_id ) );
	}

	/**
	 * Save_post handler.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 * @param bool    $update  Whether this is an update.
	 */
	public function on_save_post( $post_id, $post, $update ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by the save_post callback signature.
		if ( CQC_YO_Optimizer::is_applying_live() ) {
			return; // Our own live write — do not re-queue.
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( 'publish' !== get_post_status( $post_id ) || ! empty( $post->post_password ) ) {
			return; // Drafts, private and password-protected posts are never sent to the LLM.
		}
		$settings = CQC_YO_Settings::get();
		if ( ! in_array( get_post_type( $post_id ), (array) $settings['post_types'], true ) ) {
			return;
		}
		$this->schedule_single( $post_id );
	}

	/**
	 * React when Yoast writes the SEO score meta.
	 *
	 * @param int    $meta_id    Meta row id.
	 * @param int    $object_id  Post id.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Value.
	 */
	public function on_yoast_score_saved( $meta_id, $object_id, $meta_key, $meta_value ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by the updated_post_meta/added_post_meta callback signature.
		if ( '_yoast_wpseo_linkdex' !== $meta_key ) {
			return;
		}
		if ( CQC_YO_Optimizer::is_applying_live() ) {
			return; // We wrote this score ourselves — do not re-queue.
		}
		$settings = CQC_YO_Settings::get();
		if ( empty( $settings['run_on_save'] ) ) {
			return;
		}
		if ( ! in_array( get_post_type( $object_id ), (array) $settings['post_types'], true ) ) {
			return;
		}
		if ( 'publish' !== get_post_status( $object_id ) || '' !== (string) get_post_field( 'post_password', $object_id ) ) {
			return; // Drafts, private and password-protected posts are never sent to the LLM.
		}
		$this->schedule_single( $object_id );
	}

	/**
	 * Process a single queued post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function run_single( $post_id ) {
		// Avoid recursion: in auto mode this writes the post. The save handler
		// ignores that write (is_applying_live()), and process_post() stores the
		// hash of the post as written, so already_handled() skips it on later runs
		// until someone else edits it.
		$this->optimizer->process_post( (int) $post_id, false );
	}

	/**
	 * Recurring sweep: process a batch of unhandled "ok" candidates.
	 */
	public function run_scan() {
		$settings = CQC_YO_Settings::get();
		$batch    = max( 1, (int) $settings['cron_batch_size'] );

		// Stall recovery: if a background run is meant to be running but its loopback
		// chain died (e.g. host killed the request), nudge the next batch here.
		if ( $this->queue ) {
			$this->queue->maybe_resume();
		}

		$candidates = $this->optimizer->find_candidates( $settings, $batch * 3, true );
		$candidates = array_slice( $candidates, 0, $batch );

		$processed = 0;
		foreach ( $candidates as $post_id ) {
			$this->optimizer->process_post( (int) $post_id, false );
			++$processed;
		}

		if ( ! empty( $settings['enable_logging'] ) ) {
			update_option(
				'cqc_yo_last_cron',
				array(
					'time'      => current_time( 'mysql' ),
					'processed' => $processed,
					'found'     => count( $candidates ),
				),
				false
			);
		}
	}
}
