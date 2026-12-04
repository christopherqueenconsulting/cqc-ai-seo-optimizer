<?php
/**
 * Tests for save/score hooks, deferred single-post processing and the cron sweep.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_Cron
 */
class CronTest extends CQC_YO_TestCase {

	/**
	 * Mocked engine.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $optimizer;

	/**
	 * Events scheduled: [ hook, args, timestamp ].
	 *
	 * @var array
	 */
	private $scheduled = array();

	/**
	 * Post statuses by id.
	 *
	 * @var array
	 */
	private $status = array();

	/**
	 * Post types by id.
	 *
	 * @var array
	 */
	private $types = array();

	protected function setUp(): void {
		parent::setUp();
		$this->optimizer = Mockery::mock( CQC_YO_Optimizer::class );
		$this->scheduled = array();
		$this->status    = array( 1 => 'publish' );
		$this->types     = array( 1 => 'post' );
		$this->set_settings();

		Functions\when( 'wp_next_scheduled' )->alias(
			function ( $hook, $args ) {
				foreach ( $this->scheduled as $e ) {
					if ( $e[0] === $hook && $e[1] === $args ) {
						return $e[2];
					}
				}
				return false;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args ) {
				$this->scheduled[] = array( $hook, $args, $ts );
				return true;
			}
		);
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_post_status' )->alias(
			function ( $id ) {
				return isset( $this->status[ $id ] ) ? $this->status[ $id ] : false;
			}
		);
		Functions\when( 'get_post_type' )->alias(
			function ( $id ) {
				return isset( $this->types[ $id ] ) ? $this->types[ $id ] : false;
			}
		);
	}

	/**
	 * Build the unit under test.
	 *
	 * @param CQC_YO_Queue|null $queue Queue.
	 * @return CQC_YO_Cron
	 */
	private function cron( $queue = null ) {
		return new CQC_YO_Cron( $this->optimizer, $queue );
	}

	/**
	 * Toggle the optimizer's private self-write flag.
	 *
	 * @param bool $on Value.
	 */
	private function set_applying_live( $on ) {
		$prop = new ReflectionProperty( CQC_YO_Optimizer::class, 'applying_live' );
		$prop->setAccessible( true );
		$prop->setValue( null, $on );
	}

	public function test_register_hooks_everything_when_run_on_save_is_on() {
		Actions\expectAdded( CQC_YO_CRON_HOOK )->once();
		Actions\expectAdded( CQC_YO_Cron::SINGLE_HOOK )->once();
		Actions\expectAdded( 'save_post' )->once();
		Actions\expectAdded( 'updated_post_meta' )->once();
		Actions\expectAdded( 'added_post_meta' )->once();
		Actions\expectAdded( 'before_delete_post' )->once();

		$this->cron()->register();
	}

	public function test_register_skips_save_post_when_run_on_save_is_off() {
		$this->set_settings( array( 'run_on_save' => 0 ) );
		Actions\expectAdded( 'save_post' )->never();
		Actions\expectAdded( 'updated_post_meta' )->once();

		$this->cron()->register();
	}

	public function test_save_post_schedules_a_deferred_single_event_once() {
		$cron = $this->cron();

		$cron->on_save_post( 1, new WP_Post(), true );
		$cron->on_save_post( 1, new WP_Post(), true );

		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( CQC_YO_Cron::SINGLE_HOOK, $this->scheduled[0][0] );
		$this->assertSame( array( 1 ), $this->scheduled[0][1] );
		$this->assertEqualsWithDelta( time() + 60, $this->scheduled[0][2], 5 );
	}

	public function test_save_of_a_password_protected_post_is_not_queued() {
		$this->status[1] = 'publish';
		$this->types[1]  = 'post';
		$this->options[ CQC_YO_OPTION_KEY ] = array( 'run_on_save' => 1 );

		$this->cron()->on_save_post( 1, new WP_Post( array( 'post_password' => 'secret' ) ), true );

		$this->assertSame( array(), $this->scheduled );
	}

	public function test_score_write_for_a_password_protected_post_is_not_queued() {
		Functions\when( 'get_post_field' )->justReturn( 'secret' );

		$this->cron()->on_yoast_score_saved( 1, 1, '_yoast_wpseo_linkdex', '55' );

		$this->assertSame( array(), $this->scheduled );
	}

	/**
	 * @dataProvider ignored_save_provider
	 *
	 * @param string $case Which guard to trip.
	 */
	public function test_save_post_ignores( $case ) {
		switch ( $case ) {
			case 'revision':
				Functions\when( 'wp_is_post_revision' )->justReturn( 9 );
				break;
			case 'autosave':
				Functions\when( 'wp_is_post_autosave' )->justReturn( 9 );
				break;
			case 'draft':
				$this->status[1] = 'draft';
				break;
			case 'private':
				$this->status[1] = 'private';
				break;
			case 'future':
				$this->status[1] = 'future';
				break;
			case 'type':
				$this->types[1] = 'page';
				break;
			case 'own write':
				$this->set_applying_live( true );
				break;
		}

		try {
			$this->cron()->on_save_post( 1, new WP_Post(), true );
		} finally {
			$this->set_applying_live( false );
		}

		$this->assertSame( array(), $this->scheduled );
	}

	/**
	 * @return array
	 */
	public function ignored_save_provider() {
		return array(
			'revision'  => array( 'revision' ),
			'autosave'  => array( 'autosave' ),
			'draft'     => array( 'draft' ),
			'private'   => array( 'private' ),
			'future'    => array( 'future' ),
			'type'      => array( 'type' ),
			'own write' => array( 'own write' ),
		);
	}

	public function test_yoast_score_write_schedules_processing() {
		$this->cron()->on_yoast_score_saved( 1, 1, '_yoast_wpseo_linkdex', '55' );

		$this->assertCount( 1, $this->scheduled );
	}

	/**
	 * @dataProvider ignored_score_provider
	 *
	 * @param string $case Which guard to trip.
	 */
	public function test_yoast_score_write_ignored( $case ) {
		$key = '_yoast_wpseo_linkdex';
		switch ( $case ) {
			case 'other key':
				$key = '_yoast_wpseo_metadesc';
				break;
			case 'run_on_save off':
				$this->set_settings( array( 'run_on_save' => 0 ) );
				break;
			case 'type':
				$this->types[1] = 'page';
				break;
			case 'draft':
				$this->status[1] = 'draft';
				break;
			case 'private':
				$this->status[1] = 'private';
				break;
			case 'future':
				$this->status[1] = 'future';
				break;
			case 'own write':
				$this->set_applying_live( true );
				break;
		}

		try {
			$this->cron()->on_yoast_score_saved( 1, 1, $key, '55' );
		} finally {
			$this->set_applying_live( false );
		}

		$this->assertSame( array(), $this->scheduled );
	}

	/**
	 * @return array
	 */
	public function ignored_score_provider() {
		return array(
			'other key'       => array( 'other key' ),
			'run_on_save off' => array( 'run_on_save off' ),
			'type'            => array( 'type' ),
			'draft'           => array( 'draft' ),
			'private'         => array( 'private' ),
			'future'          => array( 'future' ),
			'own write'       => array( 'own write' ),
		);
	}

	public function test_run_single_processes_post_without_forcing() {
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 7, false );

		$this->cron()->run_single( '7' );
	}

	public function test_scan_processes_at_most_one_batch_and_logs() {
		$this->set_settings( array( 'cron_batch_size' => 2 ) );
		$this->optimizer->shouldReceive( 'find_candidates' )->once()->with( Mockery::type( 'array' ), 6, true )->andReturn( array( 1, 2, 3, 4 ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 1, false );
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 2, false );

		$this->cron()->run_scan();

		$log = $this->options['cqc_yo_last_cron'];
		$this->assertSame( 2, $log['processed'] );
		$this->assertSame( 2, $log['found'] );
		$this->assertSame( '2026-01-01 00:00:00', $log['time'] );
	}

	public function test_scan_with_nothing_to_do() {
		$this->optimizer->shouldReceive( 'find_candidates' )->andReturn( array() );
		$this->optimizer->shouldReceive( 'process_post' )->never();

		$this->cron()->run_scan();

		$this->assertSame( 0, $this->options['cqc_yo_last_cron']['processed'] );
	}

	public function test_scan_skips_log_when_logging_disabled() {
		$this->set_settings( array( 'enable_logging' => 0 ) );
		$this->optimizer->shouldReceive( 'find_candidates' )->andReturn( array() );

		$this->cron()->run_scan();

		$this->assertArrayNotHasKey( 'cqc_yo_last_cron', $this->options );
	}

	public function test_scan_clamps_batch_size_to_at_least_one() {
		$this->set_settings( array( 'cron_batch_size' => 0 ) );
		$this->optimizer->shouldReceive( 'find_candidates' )->once()->with( Mockery::type( 'array' ), 3, true )->andReturn( array( 1, 2, 3 ) );
		$this->optimizer->shouldReceive( 'process_post' )->once()->with( 1, false );

		$this->cron()->run_scan();
	}

	public function test_scan_nudges_a_stalled_background_run_first() {
		$queue = Mockery::mock( CQC_YO_Queue::class );
		$queue->shouldReceive( 'maybe_resume' )->once();
		$this->optimizer->shouldReceive( 'find_candidates' )->andReturn( array() );

		$this->cron( $queue )->run_scan();
	}
}
