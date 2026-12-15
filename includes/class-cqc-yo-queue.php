<?php
/**
 * Background run/queue manager.
 *
 * Drains a snapshot of work (optimize candidates, or apply/discard the pending
 * review queue) in small, time-bounded batches on the server so the browser tab
 * does not need to stay open.
 *
 * Engine: if Action Scheduler is available we chain one async action per batch
 * (its own runner drains them reliably). Otherwise we fall back to a WP-Cron
 * single event PLUS a non-blocking loopback request, so batches keep advancing
 * even on a low-traffic site where cron rarely fires on its own.
 *
 * Only one run is active at a time; its state lives in a single option
 * (CQC_YO_RUN_OPTION). Pause / Resume / Cancel are honoured between (and during)
 * batches, and a transient lock prevents two batch workers from overlapping.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages a single active background run and drains it in bounded batches.
 */
class CQC_YO_Queue {

	const BATCH_HOOK  = 'cqc_yo_run_batch';
	const KICK_ACTION = 'cqc_yo_run_kick';
	const LOCK_KEY    = 'cqc_yo_batch_lock';
	const AS_GROUP    = 'cqc-yo';

	/**
	 * Batch lock lifetime in seconds. One post can make two LLM calls of up to
	 * 60 s each (a guard retry), so the lock must outlive one post with room to
	 * spare; it is renewed after every post.
	 */
	const LOCK_TTL = 300;

	// Run types.
	const TYPE_OPTIMIZE = 'optimize';
	const TYPE_APPLY    = 'apply_pending';
	const TYPE_DISCARD  = 'discard_pending';

	// Run states.
	const STATE_RUNNING  = 'running';
	const STATE_PAUSED   = 'paused';
	const STATE_DONE     = 'done';
	const STATE_CANCELED = 'canceled';

	/**
	 * Optimizer engine instance.
	 *
	 * @var CQC_YO_Optimizer
	 */
	private $optimizer;

	/**
	 * Constructor.
	 *
	 * @param CQC_YO_Optimizer $optimizer Engine.
	 */
	public function __construct( CQC_YO_Optimizer $optimizer ) {
		$this->optimizer = $optimizer;
	}

	/**
	 * Wire the batch worker and the loopback endpoint.
	 */
	public function register() {
		add_action( self::BATCH_HOOK, array( $this, 'run_batch' ), 10, 1 );
		add_action( 'wp_ajax_' . self::KICK_ACTION, array( $this, 'handle_kick' ) );
		add_action( 'wp_ajax_nopriv_' . self::KICK_ACTION, array( $this, 'handle_kick' ) );
	}

	/**
	 * Start a new run. Refuses if one is already running.
	 *
	 * @param string $type Run type (optimize|apply_pending|discard_pending).
	 * @param array  $args { apply_mode?: 'inherit'|'draft'|'auto', force?: bool }.
	 * @return array{ok: bool, message: string, run?: array}
	 */
	public function start( $type, array $args = array() ) {
		if ( ! in_array( $type, array( self::TYPE_OPTIMIZE, self::TYPE_APPLY, self::TYPE_DISCARD ), true ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Unknown run type.', 'cqc-ai-seo-optimizer' ),
			);
		}

		$current = $this->get_run();
		if ( $current && self::STATE_RUNNING === $current['state'] ) {
			return array(
				'ok'      => false,
				'message' => __( 'A run is already in progress. Pause or cancel it first.', 'cqc-ai-seo-optimizer' ),
			);
		}

		$settings   = CQC_YO_Settings::get();
		$force      = ! empty( $args['force'] );
		$apply_mode = isset( $args['apply_mode'] ) && in_array( $args['apply_mode'], array( 'draft', 'auto' ), true )
			? $args['apply_mode']
			: 'inherit';

		$ids = $this->build_ids( $type, $settings, $force );

		$run = array(
			'id'         => $this->new_id(),
			'type'       => $type,
			'state'      => self::STATE_RUNNING,
			'apply_mode' => $apply_mode,
			'force'      => $force,
			'token'      => wp_generate_password( 20, false ),
			'ids'        => $ids,
			'cursor'     => 0,
			'counts'     => array(
				'total'     => count( $ids ),
				'processed' => 0,
				'optimized' => 0,
				'applied'   => 0,
				'nochange'  => 0,
				'skipped'   => 0,
				'error'     => 0,
			),
			'message'    => '',
			'started_at' => current_time( 'mysql' ),
			'updated_at' => current_time( 'mysql' ),
		);

		if ( empty( $ids ) ) {
			$run['state']   = self::STATE_DONE;
			$run['message'] = __( 'Nothing to process — the queue is empty.', 'cqc-ai-seo-optimizer' );
			$this->save_run( $run );
			return array(
				'ok'      => true,
				'message' => $run['message'],
				'run'     => $this->public_run( $run ),
			);
		}

		$this->save_run( $run );
		$this->dispatch_next( $run );

		return array(
			'ok'      => true,
			/* translators: %d: number of queued items. */
			'message' => sprintf( __( 'Started — %d item(s) queued.', 'cqc-ai-seo-optimizer' ), count( $ids ) ),
			'run'     => $this->public_run( $run ),
		);
	}

	/**
	 * Pause / resume / cancel the active run.
	 *
	 * @param string $action pause|resume|cancel.
	 * @return array{ok: bool, message: string, run?: array}
	 */
	public function control( $action ) {
		$run = $this->get_run();
		if ( ! $run ) {
			return array(
				'ok'      => false,
				'message' => __( 'No run to control.', 'cqc-ai-seo-optimizer' ),
			);
		}

		switch ( $action ) {
			case 'pause':
				if ( self::STATE_RUNNING === $run['state'] ) {
					$run['state']   = self::STATE_PAUSED;
					$run['message'] = __( 'Paused.', 'cqc-ai-seo-optimizer' );
				}
				break;

			case 'resume':
				if ( self::STATE_PAUSED === $run['state'] ) {
					$run['state']      = self::STATE_RUNNING;
					$run['message']    = __( 'Resumed.', 'cqc-ai-seo-optimizer' );
					$run['updated_at'] = current_time( 'mysql' );
					$this->save_run( $run );
					$this->dispatch_next( $run );
					return array(
						'ok'      => true,
						'message' => __( 'Resumed.', 'cqc-ai-seo-optimizer' ),
						'run'     => $this->public_run( $run ),
					);
				}
				break;

			case 'cancel':
				$run['state']   = self::STATE_CANCELED;
				$run['message'] = __( 'Canceled.', 'cqc-ai-seo-optimizer' );
				break;

			default:
				return array(
					'ok'      => false,
					'message' => __( 'Unknown control action.', 'cqc-ai-seo-optimizer' ),
				);
		}

		$run['updated_at'] = current_time( 'mysql' );
		$this->save_run( $run );

		return array(
			'ok'      => true,
			'message' => $run['message'],
			'run'     => $this->public_run( $run ),
		);
	}

	/**
	 * Current run snapshot for status polling (secret token stripped).
	 *
	 * @return array|null
	 */
	public function snapshot() {
		$run = $this->get_run();
		return $run ? $this->public_run( $run ) : null;
	}

	/**
	 * Stall recovery: if a run is meant to be running, nudge the next batch.
	 * Called from the recurring cron sweep so a crashed/stalled run resumes.
	 */
	public function maybe_resume() {
		$run = $this->get_run();
		if ( $run && self::STATE_RUNNING === $run['state'] && $run['cursor'] < count( $run['ids'] ) ) {
			$this->dispatch_next( $run );
		}
	}

	/**
	 * Process one bounded batch, then chain the next if work remains.
	 *
	 * @param string $run_id Run id this batch belongs to.
	 */
	public function run_batch( $run_id ) {
		$run = $this->get_run();
		if ( ! $run || $run['id'] !== $run_id || self::STATE_RUNNING !== $run['state'] ) {
			return;
		}

		// Mutex: never let two workers run a batch at once.
		if ( get_transient( self::LOCK_KEY ) ) {
			return;
		}
		set_transient( self::LOCK_KEY, 1, self::LOCK_TTL );

		$batch_size = (int) apply_filters( 'cqc_yo_run_batch_size', 5 );
		$budget     = (float) apply_filters( 'cqc_yo_run_time_budget', 20.0 );
		$started    = microtime( true );
		$total      = count( $run['ids'] );

		try {
			$n = 0;
			while ( $run['cursor'] < $total && $n < $batch_size && ( microtime( true ) - $started ) < $budget ) {
				// Honour pause/cancel issued mid-batch (control() only touches
				// state/message, so we keep our own cursor/counts).
				$fresh = $this->get_run();
				if ( ! $fresh || $fresh['id'] !== $run['id'] ) {
					return;
				}
				if ( self::STATE_RUNNING !== $fresh['state'] ) {
					$run['state'] = $fresh['state'];
					break;
				}

				$id     = (int) $run['ids'][ $run['cursor'] ];
				$status = $this->process_id( $run['type'], $id, $run );

				++$run['counts']['processed'];
				if ( isset( $run['counts'][ $status ] ) ) {
					++$run['counts'][ $status ];
				}
				++$run['cursor'];
				++$n;

				// Renew the lock so a long batch keeps it until the finally below.
				set_transient( self::LOCK_KEY, 1, self::LOCK_TTL );
			}

			// A pause or cancel can arrive while the last post of the batch is
			// processing. Re-read the stored state so saving our copy does not undo it.
			$fresh = $this->get_run();
			if ( ! $fresh || $fresh['id'] !== $run['id'] ) {
				return;
			}
			if ( self::STATE_RUNNING === $run['state'] && in_array( $fresh['state'], array( self::STATE_PAUSED, self::STATE_CANCELED ), true ) ) {
				$run['state']   = $fresh['state'];
				$run['message'] = $fresh['message'];
			}

			if ( $run['cursor'] >= $total && self::STATE_RUNNING === $run['state'] ) {
				$run['state'] = self::STATE_DONE;
				/* translators: %d: number of processed items. */
				$run['message'] = sprintf( __( 'Completed — %d processed.', 'cqc-ai-seo-optimizer' ), (int) $run['counts']['processed'] );
				if ( self::TYPE_APPLY === $run['type'] && ! empty( $run['counts']['skipped'] ) ) {
					/* translators: %d: number of skipped items. */
					$run['message'] .= sprintf( __( ' %d skipped (AI-style phrases, the post is no longer public, or it changed since the draft); review those one by one.', 'cqc-ai-seo-optimizer' ), (int) $run['counts']['skipped'] );
				}
			}

			$run['updated_at'] = current_time( 'mysql' );
			$this->save_run( $run );
		} finally {
			delete_transient( self::LOCK_KEY );
		}

		if ( self::STATE_RUNNING === $run['state'] && $run['cursor'] < $total ) {
			$this->dispatch_next( $run );
		}
	}

	/**
	 * Loopback endpoint that triggers the next batch immediately (fallback engine).
	 * Authenticated by the per-run secret token rather than a nonce, because it is
	 * fired server-to-server (no logged-in user/cookies).
	 */
	public function handle_kick() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Internal loopback; authenticated by the per-run secret token compared below.
		$run_id = isset( $_REQUEST['run'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['run'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Internal loopback; authenticated by the per-run secret token compared below.
		$token = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';

		$run = $this->get_run();
		if ( ! $run || $run['id'] !== $run_id || ! hash_equals( (string) $run['token'], $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		// We are the only consumer of this response; keep going if the client bails.
		ignore_user_abort( true );
		$this->run_batch( $run_id );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Run one work item by type and return a status key for tallying.
	 *
	 * @param string $type Run type.
	 * @param int    $id   Post ID.
	 * @param array  $run  Run record (for apply_mode/force).
	 * @return string One of the keys in $run['counts'] (or '' if uncounted).
	 */
	private function process_id( $type, $id, array $run ) {
		switch ( $type ) {
			case self::TYPE_OPTIMIZE:
				$mode = 'inherit' === $run['apply_mode'] ? null : $run['apply_mode'];
				$res  = $this->optimizer->process_post( $id, ! empty( $run['force'] ), $mode );
				return $this->status_key( isset( $res['status'] ) ? $res['status'] : '' );

			case self::TYPE_APPLY:
				// Bulk apply never writes AI-style flagged changes; those count as skipped.
				$res = $this->optimizer->apply_pending( $id, true );
				if ( ! empty( $res['skipped'] ) ) {
					return 'skipped';
				}
				if ( ! empty( $res['nochange'] ) ) {
					return 'nochange';
				}
				return ! empty( $res['ok'] ) ? 'applied' : 'error';

			case self::TYPE_DISCARD:
				$this->optimizer->discard_pending( $id );
				return ''; // Counted only in 'processed'.
		}
		return '';
	}

	/**
	 * Map a CQC_YO_DB status constant to a counts bucket key.
	 *
	 * @param string $status Status constant.
	 * @return string
	 */
	private function status_key( $status ) {
		switch ( $status ) {
			case CQC_YO_DB::STATUS_OPTIMIZED:
				return 'optimized';
			case CQC_YO_DB::STATUS_APPLIED:
				return 'applied';
			case CQC_YO_DB::STATUS_NOCHANGE:
				return 'nochange';
			case CQC_YO_DB::STATUS_SKIPPED:
				return 'skipped';
			case CQC_YO_DB::STATUS_ERROR:
				return 'error';
		}
		return '';
	}

	/**
	 * Build the work list for a run.
	 *
	 * @param string $type     Run type.
	 * @param array  $settings Settings.
	 * @param bool   $force    Re-process already-handled posts (optimize only).
	 * @return int[]
	 */
	private function build_ids( $type, $settings, $force ) {
		if ( self::TYPE_OPTIMIZE === $type ) {
			$limit = (int) apply_filters( 'cqc_yo_run_max_candidates', 10000 );
			return $this->optimizer->find_candidates( $settings, $limit, ! $force );
		}
		// apply / discard both drain the pending review queue.
		return CQC_YO_DB::pending_post_ids();
	}

	/**
	 * Schedule the next batch. Prefers Action Scheduler; otherwise WP-Cron plus an
	 * immediate non-blocking loopback.
	 *
	 * @param array $run Run record.
	 */
	private function dispatch_next( array $run ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::BATCH_HOOK, array( $run['id'] ), self::AS_GROUP );
			return;
		}

		// Fallback: a deduped single cron event (safety net) + an immediate kick.
		if ( ! wp_next_scheduled( self::BATCH_HOOK, array( $run['id'] ) ) ) {
			wp_schedule_single_event( time(), self::BATCH_HOOK, array( $run['id'] ) );
		}
		$this->loopback( $run );
	}

	/**
	 * Fire-and-forget HTTP request that drives the next batch right away.
	 *
	 * @param array $run Run record.
	 */
	private function loopback( array $run ) {
		$url = admin_url( 'admin-ajax.php' );
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'cqc_yo_loopback_sslverify', false ),
				'body'      => array(
					'action' => self::KICK_ACTION,
					'run'    => $run['id'],
					'token'  => $run['token'],
				),
			)
		);
	}

	/**
	 * Read the persisted run record.
	 *
	 * @return array|null
	 */
	private function get_run() {
		$run = get_option( CQC_YO_RUN_OPTION, null );
		return is_array( $run ) ? $run : null;
	}

	/**
	 * Persist the run record (autoload off — it changes frequently).
	 *
	 * @param array $run Run record.
	 */
	private function save_run( array $run ) {
		update_option( CQC_YO_RUN_OPTION, $run, false );
	}

	/**
	 * Public-safe copy of a run (drops the secret token, adds a percent).
	 *
	 * @param array $run Run record.
	 * @return array
	 */
	private function public_run( array $run ) {
		unset( $run['token'], $run['ids'] );
		$total          = (int) $run['counts']['total'];
		$run['percent'] = $total > 0 ? (int) round( ( (int) $run['cursor'] / $total ) * 100 ) : 100;
		return $run;
	}

	/**
	 * Generate a short unique run id.
	 *
	 * @return string
	 */
	private function new_id() {
		return 'run_' . wp_generate_password( 12, false );
	}
}
