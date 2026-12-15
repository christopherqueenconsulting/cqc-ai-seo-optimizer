<?php
/**
 * Tests for the background run queue: starting, controlling, batching, locking
 * and stall recovery.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_Queue
 */
class QueueTest extends CQC_YO_TestCase {

	/**
	 * Mocked engine.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $optimizer;

	/**
	 * Queue under test.
	 *
	 * @var CQC_YO_Queue
	 */
	private $queue;

	/**
	 * Single events scheduled through the cron fallback.
	 *
	 * @var array
	 */
	private $scheduled = array();

	/**
	 * Loopback HTTP calls made.
	 *
	 * @var array
	 */
	private $loopbacks = array();

	protected function setUp(): void {
		parent::setUp();
		$this->optimizer = Mockery::mock( CQC_YO_Optimizer::class );
		$this->queue     = new CQC_YO_Queue( $this->optimizer );
		$this->scheduled = array();
		$this->loopbacks = array();

		Functions\when( 'wp_next_scheduled' )->alias(
			function ( $hook, $args ) {
				foreach ( $this->scheduled as $e ) {
					if ( $e[0] === $hook && $e[1] === $args ) {
						return 123;
					}
				}
				return false;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args ) {
				$this->scheduled[] = array( $hook, $args );
				return true;
			}
		);
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) {
				$this->loopbacks[] = array( $url, $args );
				return array();
			}
		);
	}

	/**
	 * Persist a run record.
	 *
	 * @param array $over Overrides.
	 * @return array The saved run.
	 */
	private function put_run( array $over = array() ) {
		$ids = isset( $over['ids'] ) ? $over['ids'] : array( 10, 11, 12 );
		$run = array_merge(
			array(
				'id'         => 'run_abc',
				'type'       => CQC_YO_Queue::TYPE_OPTIMIZE,
				'state'      => CQC_YO_Queue::STATE_RUNNING,
				'apply_mode' => 'inherit',
				'force'      => false,
				'token'      => 'secret-token',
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
				'started_at' => 'x',
				'updated_at' => 'x',
			),
			$over
		);
		$this->options[ CQC_YO_RUN_OPTION ] = $run;
		return $run;
	}

	/**
	 * The currently stored run.
	 *
	 * @return array
	 */
	private function saved_run() {
		return $this->options[ CQC_YO_RUN_OPTION ];
	}

	// --- start -----------------------------------------------------------

	public function test_start_rejects_unknown_type() {
		$res = $this->queue->start( 'explode' );

		$this->assertFalse( $res['ok'] );
		$this->assertSame( 'Unknown run type.', $res['message'] );
		$this->assertArrayNotHasKey( CQC_YO_RUN_OPTION, $this->options );
	}

	public function test_start_refuses_when_a_run_is_already_running() {
		$this->put_run();

		$res = $this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE );

		$this->assertFalse( $res['ok'] );
		$this->assertStringContainsString( 'already in progress', $res['message'] );
	}

	public function test_start_allowed_over_a_finished_or_paused_run() {
		foreach ( array( CQC_YO_Queue::STATE_DONE, CQC_YO_Queue::STATE_PAUSED, CQC_YO_Queue::STATE_CANCELED ) as $state ) {
			$this->put_run( array( 'state' => $state ) );
			$this->optimizer->shouldReceive( 'find_candidates' )->once()->andReturn( array( 1 ) );

			$this->assertTrue( $this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE )['ok'], $state );
		}
	}

	public function test_start_with_empty_queue_completes_immediately_without_dispatch() {
		$this->optimizer->shouldReceive( 'find_candidates' )->once()->andReturn( array() );

		$res = $this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE );

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 'Nothing to process — the queue is empty.', $res['message'] );
		$this->assertSame( CQC_YO_Queue::STATE_DONE, $this->saved_run()['state'] );
		$this->assertSame( 100, $res['run']['percent'] );
		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( array(), $this->loopbacks );
	}

	public function test_start_optimize_snapshots_candidates_and_dispatches() {
		$this->optimizer->shouldReceive( 'find_candidates' )
			->once()
			->with( Mockery::type( 'array' ), 10000, false ) // force => also re-process already-handled posts.
			->andReturn( array( 5, 6 ) );

		$res = $this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE, array( 'force' => true, 'apply_mode' => 'auto' ) );

		$this->assertSame( 'Started — 2 item(s) queued.', $res['message'] );
		$saved = $this->saved_run();
		$this->assertSame( array( 5, 6 ), $saved['ids'] );
		$this->assertSame( 'auto', $saved['apply_mode'] );
		$this->assertTrue( $saved['force'] );
		$this->assertSame( 2, $saved['counts']['total'] );
		$this->assertSame( 'run_xxxxxxxxxxxx', $saved['id'] );
		$this->assertSame( CQC_YO_Queue::STATE_RUNNING, $saved['state'] );
		// Public copy hides the token and the id list.
		$this->assertArrayNotHasKey( 'token', $res['run'] );
		$this->assertArrayNotHasKey( 'ids', $res['run'] );
		$this->assertSame( 0, $res['run']['percent'] );
		// Fallback engine: cron event + loopback.
		$this->assertSame( array( array( CQC_YO_Queue::BATCH_HOOK, array( 'run_xxxxxxxxxxxx' ) ) ), $this->scheduled );
		$this->assertCount( 1, $this->loopbacks );
	}

	public function test_start_without_force_only_collects_unhandled_posts() {
		$this->optimizer->shouldReceive( 'find_candidates' )->once()->with( Mockery::type( 'array' ), 10000, true )->andReturn( array( 1 ) );

		$this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE );

		$this->assertSame( 'inherit', $this->saved_run()['apply_mode'] );
	}

	public function test_start_rejects_bad_apply_mode_as_inherit() {
		$this->optimizer->shouldReceive( 'find_candidates' )->andReturn( array( 1 ) );

		$this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE, array( 'apply_mode' => 'yolo' ) );

		$this->assertSame( 'inherit', $this->saved_run()['apply_mode'] );
	}

	public function test_start_apply_and_discard_use_the_pending_queue() {
		$this->make_wpdb( array( 'get_col' => array( '8', '9' ) ) );
		$this->optimizer->shouldReceive( 'find_candidates' )->never();

		$this->queue->start( CQC_YO_Queue::TYPE_APPLY );
		$this->assertSame( array( 8, 9 ), $this->saved_run()['ids'] );

		$this->queue->control( 'cancel' );
		$this->queue->start( CQC_YO_Queue::TYPE_DISCARD );
		$this->assertSame( CQC_YO_Queue::TYPE_DISCARD, $this->saved_run()['type'] );
	}

	public function test_dispatch_does_not_double_schedule_the_cron_event() {
		$this->optimizer->shouldReceive( 'find_candidates' )->andReturn( array( 1 ) );

		$this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE );
		$this->queue->maybe_resume();

		$this->assertCount( 1, $this->scheduled );
		$this->assertCount( 2, $this->loopbacks );
	}

	public function test_loopback_is_non_blocking_and_carries_token() {
		$this->optimizer->shouldReceive( 'find_candidates' )->andReturn( array( 1 ) );

		$this->queue->start( CQC_YO_Queue::TYPE_OPTIMIZE );

		list( $url, $args ) = $this->loopbacks[0];
		$this->assertSame( 'https://example.test/wp-admin/admin-ajax.php', $url );
		$this->assertFalse( $args['blocking'] );
		$this->assertSame( CQC_YO_Queue::KICK_ACTION, $args['body']['action'] );
		$this->assertSame( 'run_xxxxxxxxxxxx', $args['body']['run'] );
		$this->assertSame( str_repeat( 'x', 20 ), $args['body']['token'] );
	}

	// --- control / snapshot / resume --------------------------------------

	public function test_control_without_a_run() {
		$res = $this->queue->control( 'pause' );

		$this->assertFalse( $res['ok'] );
		$this->assertSame( 'No run to control.', $res['message'] );
	}

	public function test_control_unknown_action() {
		$this->put_run();

		$this->assertSame( 'Unknown control action.', $this->queue->control( 'nuke' )['message'] );
	}

	public function test_pause_then_resume_redispatches() {
		$this->put_run();

		$res = $this->queue->control( 'pause' );
		$this->assertSame( CQC_YO_Queue::STATE_PAUSED, $this->saved_run()['state'] );
		$this->assertSame( 'Paused.', $res['message'] );
		$this->assertSame( array(), $this->loopbacks );

		$res = $this->queue->control( 'resume' );
		$this->assertSame( CQC_YO_Queue::STATE_RUNNING, $this->saved_run()['state'] );
		$this->assertSame( 'Resumed.', $res['message'] );
		$this->assertCount( 1, $this->loopbacks );
	}

	public function test_resume_is_a_noop_unless_paused() {
		$this->put_run( array( 'state' => CQC_YO_Queue::STATE_DONE ) );

		$this->queue->control( 'resume' );

		$this->assertSame( CQC_YO_Queue::STATE_DONE, $this->saved_run()['state'] );
		$this->assertSame( array(), $this->loopbacks );
	}

	public function test_pause_only_applies_to_running_runs() {
		$this->put_run( array( 'state' => CQC_YO_Queue::STATE_DONE ) );

		$this->queue->control( 'pause' );

		$this->assertSame( CQC_YO_Queue::STATE_DONE, $this->saved_run()['state'] );
	}

	public function test_cancel() {
		$this->put_run();

		$res = $this->queue->control( 'cancel' );

		$this->assertSame( CQC_YO_Queue::STATE_CANCELED, $this->saved_run()['state'] );
		$this->assertSame( 'Canceled.', $res['run']['message'] );
	}

	public function test_snapshot() {
		$this->assertNull( $this->queue->snapshot() );

		$this->put_run( array( 'cursor' => 1 ) );
		$snap = $this->queue->snapshot();

		$this->assertSame( 33, $snap['percent'] );
		$this->assertArrayNotHasKey( 'token', $snap );
	}

	public function test_get_run_ignores_non_array_option() {
		$this->options[ CQC_YO_RUN_OPTION ] = 'junk';

		$this->assertNull( $this->queue->snapshot() );
	}

	public function test_maybe_resume_only_nudges_a_running_unfinished_run() {
		$this->queue->maybe_resume();
		$this->assertCount( 0, $this->loopbacks );

		$this->put_run( array( 'state' => CQC_YO_Queue::STATE_PAUSED ) );
		$this->queue->maybe_resume();
		$this->assertCount( 0, $this->loopbacks );

		$this->put_run( array( 'cursor' => 3 ) ); // Finished cursor.
		$this->queue->maybe_resume();
		$this->assertCount( 0, $this->loopbacks );

		$this->put_run( array( 'cursor' => 1 ) );
		$this->queue->maybe_resume();
		$this->assertCount( 1, $this->loopbacks );
	}

	// --- run_batch --------------------------------------------------------

	public function test_batch_ignores_wrong_run_or_non_running_state() {
		$this->optimizer->shouldReceive( 'process_post' )->never();

		$this->queue->run_batch( 'run_abc' ); // No run at all.

		$this->put_run();
		$this->queue->run_batch( 'other' );

		$this->put_run( array( 'state' => CQC_YO_Queue::STATE_PAUSED ) );
		$this->queue->run_batch( 'run_abc' );
	}

	public function test_batch_respects_the_lock() {
		$this->put_run();
		$this->transients[ CQC_YO_Queue::LOCK_KEY ] = 1;
		$this->optimizer->shouldReceive( 'process_post' )->never();

		$this->queue->run_batch( 'run_abc' );

		$this->assertSame( 0, $this->saved_run()['cursor'] );
		$this->assertArrayHasKey( CQC_YO_Queue::LOCK_KEY, $this->transients, 'Another worker owns the lock; leave it.' );
	}

	public function test_lock_outlives_a_batch_whose_posts_each_take_two_llm_timeouts() {
		// A simulated clock: each post "takes" two 60 s LLM calls plus margin (a
		// guard retry), so the batch runs well past the old 120 s lock.
		$clock   = 0;
		$expires = null;
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value, $ttl = 0 ) use ( &$clock, &$expires ) {
				$this->transients[ $key ] = $value;
				if ( CQC_YO_Queue::LOCK_KEY === $key ) {
					$expires = $clock + $ttl;
				}
				return true;
			}
		);
		$this->put_run( array( 'ids' => array( 1, 2, 3 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->times( 3 )->andReturnUsing(
			function () use ( &$clock, &$expires ) {
				$this->assertGreaterThan( $clock, $expires, 'Lock still held when a post starts.' );
				$clock += 130;
				$this->assertGreaterThan( $clock, $expires, 'Lock still held when a post ends.' );
				return array( 'status' => CQC_YO_DB::STATUS_OPTIMIZED );
			}
		);

		$this->queue->run_batch( 'run_abc' );

		$this->assertSame( 3, $this->saved_run()['cursor'] );
		$this->assertArrayNotHasKey( CQC_YO_Queue::LOCK_KEY, $this->transients, 'Lock released.' );
	}

	public function test_batch_processes_all_items_tallies_statuses_and_finishes() {
		$this->put_run( array( 'ids' => array( 10, 11, 12, 13, 14 ) ) );
		$statuses = array(
			10 => CQC_YO_DB::STATUS_OPTIMIZED,
			11 => CQC_YO_DB::STATUS_SKIPPED,
			12 => CQC_YO_DB::STATUS_NOCHANGE,
			13 => CQC_YO_DB::STATUS_ERROR,
			14 => 'something_else',
		);
		$this->optimizer->shouldReceive( 'process_post' )->times( 5 )->andReturnUsing(
			function ( $id ) use ( $statuses ) {
				return array( 'status' => $statuses[ $id ] );
			}
		);

		$this->queue->run_batch( 'run_abc' );

		$run = $this->saved_run();
		$this->assertSame( CQC_YO_Queue::STATE_DONE, $run['state'] );
		$this->assertSame( 'Completed — 5 processed.', $run['message'] );
		$this->assertSame( 5, $run['cursor'] );
		$this->assertSame( 5, $run['counts']['processed'] );
		$this->assertSame( 1, $run['counts']['optimized'] );
		$this->assertSame( 1, $run['counts']['skipped'] );
		$this->assertSame( 1, $run['counts']['nochange'] );
		$this->assertSame( 1, $run['counts']['error'] );
		$this->assertSame( array(), $this->loopbacks, 'No next batch when done.' );
		$this->assertArrayNotHasKey( CQC_YO_Queue::LOCK_KEY, $this->transients, 'Lock released.' );
	}

	public function test_batch_is_bounded_by_batch_size_and_chains_the_next() {
		$this->put_run( array( 'ids' => array( 1, 2, 3, 4, 5, 6, 7 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->times( 5 )->andReturn( array( 'status' => CQC_YO_DB::STATUS_NOCHANGE ) );

		$this->queue->run_batch( 'run_abc' );

		$run = $this->saved_run();
		$this->assertSame( 5, $run['cursor'] );
		$this->assertSame( CQC_YO_Queue::STATE_RUNNING, $run['state'] );
		$this->assertCount( 1, $this->loopbacks );
	}

	public function test_batch_size_filter_is_honoured() {
		$this->put_run( array( 'ids' => array( 1, 2, 3, 4 ) ) );
		Filters\expectApplied( 'cqc_yo_run_batch_size' )->andReturn( 2 );
		$this->optimizer->shouldReceive( 'process_post' )->times( 2 )->andReturn( array( 'status' => 'optimized' ) );

		$this->queue->run_batch( 'run_abc' );

		$this->assertSame( 2, $this->saved_run()['cursor'] );
	}

	public function test_time_budget_stops_the_batch_early() {
		$this->put_run();
		Filters\expectApplied( 'cqc_yo_run_time_budget' )->andReturn( 0.0 );
		$this->optimizer->shouldReceive( 'process_post' )->never();

		$this->queue->run_batch( 'run_abc' );

		$this->assertSame( 0, $this->saved_run()['cursor'] );
		$this->assertCount( 1, $this->loopbacks, 'Still running, so the next batch is chained.' );
	}

	public function test_force_and_apply_mode_are_passed_to_the_engine() {
		$this->put_run( array( 'ids' => array( 1, 2 ), 'force' => true, 'apply_mode' => 'auto' ) );
		$this->optimizer->shouldReceive( 'process_post' )->twice()->with( Mockery::type( 'int' ), true, 'auto' )->andReturn( array( 'status' => 'optimized' ) );

		$this->queue->run_batch( 'run_abc' );
	}

	public function test_inherit_apply_mode_passes_null() {
		$this->put_run( array( 'ids' => array( 1 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 1, false, null )->andReturn( array( 'status' => 'optimized' ) );

		$this->queue->run_batch( 'run_abc' );
	}

	public function test_apply_run_counts_applied_and_errors() {
		$this->put_run( array( 'type' => CQC_YO_Queue::TYPE_APPLY, 'ids' => array( 1, 2 ) ) );
		$this->optimizer->shouldReceive( 'apply_pending' )->with( 1, true )->andReturn( array( 'ok' => true ) );
		$this->optimizer->shouldReceive( 'apply_pending' )->with( 2, true )->andReturn( array( 'ok' => false ) );

		$this->queue->run_batch( 'run_abc' );

		$counts = $this->saved_run()['counts'];
		$this->assertSame( 1, $counts['applied'] );
		$this->assertSame( 1, $counts['error'] );
		$this->assertSame( 2, $counts['processed'] );
	}

	public function test_apply_run_counts_a_post_that_is_no_longer_public_as_skipped() {
		$this->put_run( array( 'type' => CQC_YO_Queue::TYPE_APPLY, 'ids' => array( 1 ) ) );
		$this->optimizer->shouldReceive( 'apply_pending' )->with( 1, true )->andReturn(
			array(
				'ok'      => false,
				'skipped' => true,
				'message' => 'Not applied: this post is no longer published and public, or it has a password.',
			)
		);

		$this->queue->run_batch( 'run_abc' );

		$run = $this->saved_run();
		$this->assertSame( 1, $run['counts']['skipped'] );
		$this->assertSame( 0, $run['counts']['error'] );
		$this->assertStringContainsString( '1 skipped (AI-style phrases, the post is no longer public, or it changed since the draft)', $run['message'] );
	}

	public function test_apply_run_counts_a_change_with_nothing_left_to_apply_as_no_change() {
		$this->put_run( array( 'type' => CQC_YO_Queue::TYPE_APPLY, 'ids' => array( 1 ) ) );
		$this->optimizer->shouldReceive( 'apply_pending' )->with( 1, true )->andReturn(
			array(
				'ok'       => true,
				'nochange' => true,
				'message'  => 'Nothing applied.',
			)
		);

		$this->queue->run_batch( 'run_abc' );

		$counts = $this->saved_run()['counts'];
		$this->assertSame( 1, $counts['nochange'] );
		$this->assertSame( 0, $counts['applied'] );
	}

	public function test_discard_run_counts_only_processed() {
		$this->put_run( array( 'type' => CQC_YO_Queue::TYPE_DISCARD, 'ids' => array( 1, 2 ) ) );
		$this->optimizer->shouldReceive( 'discard_pending' )->twice();

		$this->queue->run_batch( 'run_abc' );

		$counts = $this->saved_run()['counts'];
		$this->assertSame( 2, $counts['processed'] );
		$this->assertSame( 0, $counts['applied'] );
	}

	public function test_unknown_run_type_is_uncounted() {
		$this->put_run( array( 'type' => 'weird', 'ids' => array( 1 ) ) );

		$this->queue->run_batch( 'run_abc' );

		$this->assertSame( 1, $this->saved_run()['counts']['processed'] );
	}

	public function test_pause_issued_mid_batch_stops_processing_without_losing_progress() {
		$this->put_run( array( 'ids' => array( 1, 2, 3 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->andReturnUsing(
			function () {
				// Admin hits Pause while the first item is being processed.
				$this->options[ CQC_YO_RUN_OPTION ]['state'] = CQC_YO_Queue::STATE_PAUSED;
				return array( 'status' => CQC_YO_DB::STATUS_OPTIMIZED );
			}
		);

		$this->queue->run_batch( 'run_abc' );

		$run = $this->saved_run();
		$this->assertSame( CQC_YO_Queue::STATE_PAUSED, $run['state'] );
		$this->assertSame( 1, $run['cursor'] );
		$this->assertSame( 1, $run['counts']['optimized'] );
		$this->assertSame( array(), $this->loopbacks, 'A paused run does not chain.' );
		$this->assertArrayNotHasKey( CQC_YO_Queue::LOCK_KEY, $this->transients );
	}

	/**
	 * @return array
	 */
	public function stop_state_provider() {
		return array(
			'cancel' => array( CQC_YO_Queue::STATE_CANCELED, 'Canceled.' ),
			'pause'  => array( CQC_YO_Queue::STATE_PAUSED, 'Paused.' ),
		);
	}

	/**
	 * @dataProvider stop_state_provider
	 *
	 * @param string $state   State written while the last post processes.
	 * @param string $message Its message.
	 */
	public function test_a_stop_during_the_last_post_of_a_batch_is_kept( $state, $message ) {
		$this->put_run( array( 'ids' => array( 1, 2, 3, 4, 5, 6, 7 ) ) );
		$n = 0;
		$this->optimizer->shouldReceive( 'process_post' )->times( 5 )->andReturnUsing(
			function () use ( &$n, $state, $message ) {
				if ( 5 === ++$n ) {
					// The batch's last post: the admin stops the run while it processes.
					$this->options[ CQC_YO_RUN_OPTION ]['state']   = $state;
					$this->options[ CQC_YO_RUN_OPTION ]['message'] = $message;
				}
				return array( 'status' => CQC_YO_DB::STATUS_OPTIMIZED );
			}
		);

		$this->queue->run_batch( 'run_abc' );

		$run = $this->saved_run();
		$this->assertSame( $state, $run['state'] );
		$this->assertSame( $message, $run['message'] );
		$this->assertSame( 5, $run['cursor'] );
		$this->assertSame( 5, $run['counts']['optimized'] );
		$this->assertSame( array(), $this->loopbacks, 'No next batch is dispatched.' );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_run_replaced_during_the_last_post_is_not_overwritten() {
		$this->put_run( array( 'ids' => array( 1 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->andReturnUsing(
			function () {
				$this->options[ CQC_YO_RUN_OPTION ]['id'] = 'run_new';
				return array( 'status' => 'optimized' );
			}
		);

		$this->queue->run_batch( 'run_abc' );

		$this->assertSame( 'run_new', $this->saved_run()['id'] );
		$this->assertSame( 0, $this->saved_run()['cursor'] );
		$this->assertArrayNotHasKey( CQC_YO_Queue::LOCK_KEY, $this->transients );
	}

	public function test_a_replaced_run_mid_batch_aborts_the_old_worker() {
		$this->put_run( array( 'ids' => array( 1, 2 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->andReturnUsing(
			function () {
				$this->options[ CQC_YO_RUN_OPTION ]['id'] = 'run_new';
				return array( 'status' => 'optimized' );
			}
		);

		$this->queue->run_batch( 'run_abc' );

		$this->assertSame( 'run_new', $this->saved_run()['id'] );
		$this->assertSame( 0, $this->saved_run()['cursor'], 'The old worker must not overwrite the new run.' );
		$this->assertArrayNotHasKey( CQC_YO_Queue::LOCK_KEY, $this->transients );
	}

	public function test_lock_is_released_when_the_engine_throws() {
		$this->put_run( array( 'ids' => array( 1 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->andThrow( new RuntimeException( 'boom' ) );

		try {
			$this->queue->run_batch( 'run_abc' );
			$this->fail( 'Expected exception.' );
		} catch ( RuntimeException $e ) {
			$this->assertArrayNotHasKey( CQC_YO_Queue::LOCK_KEY, $this->transients );
		}
	}

	// --- handle_kick / register -------------------------------------------

	public function test_register_hooks_batch_and_kick_endpoints() {
		Actions\expectAdded( CQC_YO_Queue::BATCH_HOOK )->once();
		Actions\expectAdded( 'wp_ajax_' . CQC_YO_Queue::KICK_ACTION )->once();
		Actions\expectAdded( 'wp_ajax_nopriv_' . CQC_YO_Queue::KICK_ACTION )->once();

		$this->queue->register();
	}

	/**
	 * @dataProvider bad_kick_provider
	 *
	 * @param array $request Request params.
	 */
	public function test_kick_rejects_bad_credentials( array $request ) {
		$this->put_run();
		$this->optimizer->shouldReceive( 'process_post' )->never();
		$_REQUEST = $request;

		try {
			$this->queue->handle_kick();
			$this->fail( 'Expected wp_die.' );
		} catch ( CQC_YO_Test_Die $e ) {
			$this->assertSame( 403, $e->args['response'] );
		} finally {
			$_REQUEST = array();
		}
	}

	/**
	 * @return array
	 */
	public function bad_kick_provider() {
		return array(
			'no params'   => array( array() ),
			'wrong token' => array( array( 'run' => 'run_abc', 'token' => 'nope' ) ),
			'wrong run'   => array( array( 'run' => 'other', 'token' => 'secret-token' ) ),
			'empty token' => array( array( 'run' => 'run_abc', 'token' => '' ) ),
		);
	}

	public function test_kick_with_no_run_is_forbidden() {
		$_REQUEST = array( 'run' => 'run_abc', 'token' => 'secret-token' );

		try {
			$this->queue->handle_kick();
			$this->fail( 'Expected wp_die.' );
		} catch ( CQC_YO_Test_Die $e ) {
			$this->assertSame( 403, $e->args['response'] );
		} finally {
			$_REQUEST = array();
		}
	}

	public function test_kick_with_valid_token_runs_a_batch() {
		$this->put_run( array( 'ids' => array( 1 ) ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->andReturn( array( 'status' => 'optimized' ) );
		$_REQUEST = array( 'run' => 'run_abc', 'token' => 'secret-token' );

		try {
			$this->queue->handle_kick();
			$this->fail( 'Expected wp_die.' );
		} catch ( CQC_YO_Test_Die $e ) {
			$this->assertSame( 200, $e->args['response'] );
		} finally {
			$_REQUEST = array();
		}
		$this->assertSame( CQC_YO_Queue::STATE_DONE, $this->saved_run()['state'] );
	}
}
