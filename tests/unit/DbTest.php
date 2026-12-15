<?php
/**
 * Tests for the tracking-table data layer, against a mocked $wpdb.
 *
 * @package CQC_Yoast_Optimizer
 */

use Brain\Monkey\Functions;

/**
 * @covers CQC_YO_DB
 */
class DbTest extends CQC_YO_TestCase {

	/**
	 * The SQL of the first prepare() call whose SQL contains $needle.
	 *
	 * @param string $needle Needle.
	 * @return array|null [ sql, ...args ].
	 */
	private function prepared( $needle ) {
		foreach ( $this->db_calls as $call ) {
			if ( 'prepare' === $call[0] && false !== strpos( $call[1][0], $needle ) ) {
				return $call[1];
			}
		}
		return null;
	}

	public function test_table_uses_prefix() {
		$this->make_wpdb();

		$this->assertSame( 'wp_cqc_yo_tracking', CQC_YO_DB::table() );
	}

	public function test_install_runs_dbdelta_and_records_version() {
		$this->make_wpdb( array( 'get_var' => 'attempts' ) );
		$sql = null;
		Functions\expect( 'dbDelta' )->once()->andReturnUsing(
			function ( $q ) use ( &$sql ) {
				$sql = $q;
			}
		);

		CQC_YO_DB::install();

		$this->assertStringContainsString( 'CREATE TABLE wp_cqc_yo_tracking', $sql );
		$this->assertStringContainsString( 'UNIQUE KEY post_id (post_id)', $sql );
		$this->assertStringContainsString( 'attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0', $sql );
		$this->assertStringContainsString( 'DEFAULT CHARSET=utf8mb4', $sql );
		$this->assertSame( CQC_YO_DB::DB_VERSION, $this->options[ CQC_YO_DB::DB_VERSION_OPTION ] );
	}

	public function test_maybe_upgrade_installs_only_when_version_is_behind() {
		$this->make_wpdb( array( 'get_var' => 'attempts' ) );
		Functions\expect( 'dbDelta' )->once();

		CQC_YO_DB::maybe_upgrade(); // No stored version: installs.
		CQC_YO_DB::maybe_upgrade(); // Now current: no second install.
	}

	public function test_uninstall_drops_table_and_version_option() {
		$this->make_wpdb();
		$this->options[ CQC_YO_DB::DB_VERSION_OPTION ] = '1.0.0';

		CQC_YO_DB::uninstall();

		$this->assertSame( array( 'DROP TABLE IF EXISTS wp_cqc_yo_tracking' ), $this->db_call( 'query' ) );
		$this->assertArrayNotHasKey( CQC_YO_DB::DB_VERSION_OPTION, $this->options );
	}

	public function test_get_record_returns_row_or_null() {
		$this->make_wpdb();
		$this->assertNull( CQC_YO_DB::get_record( 3 ) );

		$this->db_row = array( 'post_id' => 3, 'status' => 'applied' );
		$this->assertSame( $this->db_row, CQC_YO_DB::get_record( 3 ) );
	}

	public function test_upsert_inserts_with_timestamps_when_no_row() {
		$this->make_wpdb();

		$id = CQC_YO_DB::upsert( 9, array( 'status' => 'optimized' ) );

		$this->assertSame( 42, $id );
		list( $table, $data ) = $this->db_call( 'insert' );
		$this->assertSame( 'wp_cqc_yo_tracking', $table );
		$this->assertSame( 9, $data['post_id'] );
		$this->assertSame( 'optimized', $data['status'] );
		$this->assertSame( '2026-01-01 00:00:00', $data['assessed_at'] );
		$this->assertSame( '2026-01-01 00:00:00', $data['updated_at'] );
		$this->assertNull( $this->db_call( 'update' ) );
	}

	public function test_upsert_keeps_explicit_assessed_at_on_insert() {
		$this->make_wpdb();

		CQC_YO_DB::upsert( 9, array( 'assessed_at' => '2020-05-05 00:00:00' ) );

		$this->assertSame( '2020-05-05 00:00:00', $this->db_call( 'insert' )[1]['assessed_at'] );
	}

	public function test_upsert_updates_existing_row_without_touching_assessed_at() {
		$this->make_wpdb();
		$this->db_row = array( 'post_id' => 9 );

		$res = CQC_YO_DB::upsert( 9, array( 'status' => 'applied' ) );

		$this->assertTrue( $res );
		list( $table, $data, $where ) = $this->db_call( 'update' );
		$this->assertSame( array( 'post_id' => 9 ), $where );
		$this->assertArrayNotHasKey( 'assessed_at', $data );
		$this->assertSame( 'applied', $data['status'] );
		$this->assertNull( $this->db_call( 'insert' ) );
	}

	public function test_install_keeps_the_old_version_when_the_new_column_is_missing() {
		$this->make_wpdb( array( 'get_var' => null ) );
		Functions\expect( 'dbDelta' )->twice();
		$log = tempnam( sys_get_temp_dir(), 'cqc-yo-log' );
		$old = ini_set( 'error_log', $log );
		$this->options[ CQC_YO_DB::DB_VERSION_OPTION ] = '1.0.0';

		try {
			CQC_YO_DB::maybe_upgrade();
			CQC_YO_DB::maybe_upgrade(); // Still behind, so it tries again.
		} finally {
			ini_set( 'error_log', (string) $old );
		}

		$this->assertSame( '1.0.0', $this->options[ CQC_YO_DB::DB_VERSION_OPTION ] );
		$this->assertStringContainsString( 'could not add the attempts column to wp_cqc_yo_tracking', (string) file_get_contents( $log ) );
		$this->assertNotNull( $this->prepared( 'SHOW COLUMNS FROM wp_cqc_yo_tracking LIKE %s' ) );
		unlink( $log );
	}

	public function test_upsert_leaves_attempts_out_until_the_table_is_upgraded() {
		$this->make_wpdb();
		$this->options[ CQC_YO_DB::DB_VERSION_OPTION ] = '1.0.0';

		CQC_YO_DB::upsert( 9, array( 'status' => 'error', 'content_hash' => 'h' ) );

		$this->assertArrayNotHasKey( 'attempts', $this->db_call( 'insert' )[1] );
	}

	public function test_upsert_reports_and_logs_a_failed_write() {
		$wpdb             = $this->make_wpdb();
		$wpdb->last_error = 'Unknown column';
		$wpdb->shouldReceive( 'insert' )->andReturn( false );
		$wpdb->shouldReceive( 'update' )->andReturn( false );
		$log = tempnam( sys_get_temp_dir(), 'cqc-yo-log' );
		$old = ini_set( 'error_log', $log );

		try {
			$this->assertFalse( CQC_YO_DB::upsert( 9, array( 'status' => 'optimized' ) ) );
			$this->db_row = array( 'post_id' => 9, 'status' => 'optimized', 'content_hash' => 'h' );
			$this->assertFalse( CQC_YO_DB::upsert( 9, array( 'status' => 'applied' ) ) );
		} finally {
			ini_set( 'error_log', (string) $old );
		}

		$this->assertStringContainsString( 'writing to wp_cqc_yo_tracking failed: Unknown column', (string) file_get_contents( $log ) );
		unlink( $log );
	}

	public function test_upsert_counts_failed_attempts_at_the_same_content() {
		$this->make_wpdb();
		$this->options[ CQC_YO_DB::DB_VERSION_OPTION ] = CQC_YO_DB::DB_VERSION;

		CQC_YO_DB::upsert( 9, array( 'status' => 'error', 'content_hash' => 'h' ) );
		$this->assertSame( 1, $this->db_call( 'insert' )[1]['attempts'], 'First failure.' );

		$this->db_row = array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => '2' );
		CQC_YO_DB::upsert( 9, array( 'status' => 'error', 'content_hash' => 'h' ) );
		$this->assertSame( 3, $this->last_update()['attempts'], 'Same content fails again.' );

		CQC_YO_DB::upsert( 9, array( 'status' => 'error', 'message' => 'apply failed' ) );
		$this->assertSame( 3, $this->last_update()['attempts'], 'No hash given: the stored one is meant.' );

		CQC_YO_DB::upsert( 9, array( 'status' => 'error', 'content_hash' => 'new' ) );
		$this->assertSame( 1, $this->last_update()['attempts'], 'New content starts over.' );

		CQC_YO_DB::upsert( 9, array( 'status' => 'optimized', 'content_hash' => 'h' ) );
		$this->assertSame( 0, $this->last_update()['attempts'], 'Success resets the count.' );

		CQC_YO_DB::upsert( 9, array( 'seo_score_after' => 70 ) );
		$this->assertArrayNotHasKey( 'attempts', $this->last_update(), 'A write without a status leaves the count alone.' );
	}

	/**
	 * Data of the latest $wpdb->update() call.
	 *
	 * @return array
	 */
	private function last_update() {
		$data = null;
		foreach ( $this->db_calls as $call ) {
			if ( 'update' === $call[0] ) {
				$data = $call[1][1];
			}
		}
		return $data;
	}

	/**
	 * @dataProvider handled_provider
	 *
	 * @param array|null $row      Stored row.
	 * @param string     $hash     Current hash.
	 * @param bool       $expected Expected result.
	 */
	public function test_already_handled( $row, $hash, $expected ) {
		$this->make_wpdb();
		$this->db_row = $row;

		$this->assertSame( $expected, CQC_YO_DB::already_handled( 1, $hash ) );
	}

	/**
	 * @return array
	 */
	public function handled_provider() {
		return array(
			'no row'                  => array( null, 'h', false ),
			'optimized same hash'     => array( array( 'status' => 'optimized', 'content_hash' => 'h' ), 'h', true ),
			'no_change same hash'     => array( array( 'status' => 'no_change', 'content_hash' => 'h' ), 'h', true ),
			'skipped same hash'       => array( array( 'status' => 'skipped', 'content_hash' => 'h' ), 'h', true ),
			'applied same hash'       => array( array( 'status' => 'applied', 'content_hash' => 'h' ), 'h', true ),
			'content changed'         => array( array( 'status' => 'optimized', 'content_hash' => 'old' ), 'h', false ),
			'error is retried'        => array( array( 'status' => 'error', 'content_hash' => 'h' ), 'h', false ),
			// current_time() is 2026-01-01 00:00:00 in tests.
			'error 1, within 1 h'     => array( array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => 1, 'updated_at' => '2025-12-31 23:30:00' ), 'h', true ),
			'error 1, after 1 h'      => array( array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => 1, 'updated_at' => '2025-12-31 23:00:00' ), 'h', false ),
			'error 3, within 4 h'     => array( array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => 3, 'updated_at' => '2025-12-31 21:00:00' ), 'h', true ),
			'error 3, after 4 h'      => array( array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => 3, 'updated_at' => '2025-12-31 20:00:00' ), 'h', false ),
			'error at the cap'        => array( array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => 5, 'updated_at' => '2020-01-01 00:00:00' ), 'h', true ),
			'error at cap, changed'   => array( array( 'status' => 'error', 'content_hash' => 'old', 'attempts' => 5, 'updated_at' => '2020-01-01 00:00:00' ), 'h', false ),
			'error, no updated_at'    => array( array( 'status' => 'error', 'content_hash' => 'h', 'attempts' => 2, 'updated_at' => null ), 'h', false ),
			'pending is not done'     => array( array( 'status' => 'pending', 'content_hash' => 'h' ), 'h', false ),
		);
	}

	public function test_query_defaults_and_pagination() {
		$this->make_wpdb( array( 'get_var' => '60' ) );

		$res = CQC_YO_DB::query( array( 'page' => 3, 'per_page' => 20 ) );

		$this->assertSame( 60, $res['total'] );
		$this->assertSame( array(), $res['rows'] );
		$rows_sql = $this->prepared( 'SELECT * FROM' );
		$this->assertStringContainsString( 'ORDER BY updated_at DESC LIMIT %d OFFSET %d', $rows_sql[0] );
		$this->assertSame( array( 20, 40 ), array_slice( $rows_sql[1], 0 ) );
	}

	public function test_query_filters_by_status_with_prepared_value() {
		$this->make_wpdb();

		CQC_YO_DB::query( array( 'status' => 'error' ) );

		$count_sql = $this->prepared( 'COUNT(*)' );
		$this->assertStringContainsString( 'status = %s', $count_sql[0] );
		$this->assertSame( array( 'error' ), $count_sql[1] );
	}

	public function test_query_whitelists_orderby_and_order() {
		$this->make_wpdb();

		CQC_YO_DB::query( array( 'orderby' => 'status; DROP TABLE x', 'order' => 'sideways' ) );
		$this->assertStringContainsString( 'ORDER BY updated_at DESC', $this->prepared( 'SELECT * FROM' )[0] );

		$this->db_calls = array();
		CQC_YO_DB::query( array( 'orderby' => 'seo_score_after', 'order' => 'asc' ) );
		$this->assertStringContainsString( 'ORDER BY seo_score_after ASC', $this->prepared( 'SELECT * FROM' )[0] );
	}

	public function test_query_clamps_bad_page_and_per_page() {
		$this->make_wpdb();

		CQC_YO_DB::query( array( 'page' => -4, 'per_page' => 0 ) );

		$this->assertSame( array( 1, 0 ), $this->prepared( 'SELECT * FROM' )[1] );
	}

	public function test_query_returns_rows_from_db() {
		$rows = array( array( 'post_id' => 1 ) );
		$this->make_wpdb( array( 'get_results' => $rows ) );

		$this->assertSame( $rows, CQC_YO_DB::query()['rows'] );
	}

	public function test_status_counts_maps_status_to_int() {
		$this->make_wpdb(
			array(
				'get_results' => array(
					array( 'status' => 'optimized', 'c' => '4' ),
					array( 'status' => 'error', 'c' => '1' ),
				),
			)
		);

		$this->assertSame( array( 'optimized' => 4, 'error' => 1 ), CQC_YO_DB::status_counts() );
	}

	public function test_delete_record_targets_post_id() {
		$this->make_wpdb();

		CQC_YO_DB::delete_record( 8 );

		$this->assertSame( array( 'wp_cqc_yo_tracking', array( 'post_id' => 8 ) ), $this->db_call( 'delete' ) );
	}

	public function test_pending_post_ids_casts_and_caps_limit() {
		$this->make_wpdb( array( 'get_col' => array( '5', '3' ) ) );

		$this->assertSame( array( 5, 3 ), CQC_YO_DB::pending_post_ids( 0 ) );
		$prep = $this->prepared( 'SELECT post_id' );
		$this->assertSame( array( '_cqc_yo_pending', 1 ), array_slice( $prep, 1 ) );
	}

	public function test_count_pending() {
		$this->make_wpdb( array( 'get_var' => '7' ) );

		$this->assertSame( 7, CQC_YO_DB::count_pending() );
		$this->assertSame( '_cqc_yo_pending', $this->prepared( 'COUNT(*)' )[1] );
	}
}
