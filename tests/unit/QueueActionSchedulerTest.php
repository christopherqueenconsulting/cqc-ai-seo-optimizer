<?php
/**
 * Queue dispatch through Action Scheduler. Runs in its own process because it
 * must define as_enqueue_async_action(), which would otherwise change the
 * engine choice for every other test.
 *
 * @package CQC_Yoast_Optimizer
 */

/**
 * @covers CQC_YO_Queue
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class QueueActionSchedulerTest extends CQC_YO_TestCase {

	public function test_dispatch_prefers_action_scheduler() {
		$GLOBALS['cqc_yo_as_calls'] = array();
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			// phpcs:ignore
			eval( 'function as_enqueue_async_action( $hook, $args, $group ) { $GLOBALS["cqc_yo_as_calls"][] = array( $hook, $args, $group ); }' );
		}
		$optimizer = Mockery::mock( CQC_YO_Optimizer::class );
		$optimizer->shouldReceive( 'find_candidates' )->andReturn( array( 1, 2 ) );
		$queue = new CQC_YO_Queue( $optimizer );

		$queue->start( CQC_YO_Queue::TYPE_OPTIMIZE );

		$this->assertCount( 1, $GLOBALS['cqc_yo_as_calls'] );
		$this->assertSame( CQC_YO_Queue::BATCH_HOOK, $GLOBALS['cqc_yo_as_calls'][0][0] );
		$this->assertSame( array( 'run_xxxxxxxxxxxx' ), $GLOBALS['cqc_yo_as_calls'][0][1] );
		$this->assertSame( 'cqc-yo', $GLOBALS['cqc_yo_as_calls'][0][2] );
	}
}
