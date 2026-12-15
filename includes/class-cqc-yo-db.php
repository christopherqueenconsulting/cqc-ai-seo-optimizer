<?php
/**
 * Tracking table data layer.
 *
 * One row per post that the plugin has assessed. We store the scores at the time
 * of assessment, a hash of the content we acted on, the outcome, and timestamps.
 * The content hash + status let us skip posts that have not changed and have
 * already been handled, so we never repeat work unnecessarily.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data layer for the plugin's custom tracking table.
 */
class CQC_YO_DB {

	const DB_VERSION_OPTION = 'cqc_yo_db_version';
	const DB_VERSION        = '1.1.0';

	/**
	 * Failed attempts at the same content after which an error row is no longer
	 * retried automatically (a content change or a forced run still retries it).
	 */
	const MAX_ERROR_ATTEMPTS = 5;

	// Status values stored in the `status` column.
	const STATUS_PENDING   = 'pending';   // Queued, not yet processed.
	const STATUS_SKIPPED   = 'skipped';   // Not "ok" rated, nothing to do.
	const STATUS_OPTIMIZED = 'optimized'; // LLM produced a draft revision.
	const STATUS_NOCHANGE  = 'no_change'; // Assessed but LLM suggested nothing.
	const STATUS_ERROR     = 'error';     // Something failed (see message).
	const STATUS_APPLIED   = 'applied';   // Draft revision was published live.

	/**
	 * Fully-qualified table name including WP prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . CQC_YO_TABLE;
	}

	/**
	 * Create / upgrade the table. Safe to call repeatedly (dbDelta).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT(20) UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			seo_score_before SMALLINT NULL,
			seo_score_after SMALLINT NULL,
			readability_score_before SMALLINT NULL,
			content_hash CHAR(40) NULL,
			focus_keyphrase VARCHAR(191) NULL,
			issues_json LONGTEXT NULL,
			changes_json LONGTEXT NULL,
			revision_id BIGINT(20) UNSIGNED NULL,
			provider VARCHAR(20) NULL,
			model VARCHAR(100) NULL,
			message TEXT NULL,
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			assessed_at DATETIME NULL,
			updated_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY post_id (post_id),
			KEY status (status)
		) {$charset_collate};";

		dbDelta( $sql );

		// Record the new version only once the newest column exists, so a failed
		// ALTER (for example a database user without ALTER rights) is retried on
		// the next request instead of being taken for done.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema check on the plugin's own table; not cacheable. Table name is a trusted $wpdb identifier.
		if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'attempts' ) ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A failed schema upgrade must leave a trace for the site owner.
			error_log( sprintf( 'CQC AI SEO Optimizer: could not add the attempts column to %s; the upgrade is retried on the next request.', $table ) );
			return;
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Run install() if the stored DB version is behind the code.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Drop the table (used by uninstall.php).
	 */
	public static function uninstall() {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direct schema change on the plugin's own custom table; not cacheable. Table name is a trusted $wpdb identifier; placeholders cannot bind identifiers.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Fetch the tracking row for a post, or null.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function get_record( $post_id ) {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direct query on the plugin's own custom table; not cacheable. Table name is a trusted $wpdb identifier; placeholders cannot bind identifiers.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d", $post_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Insert or update the tracking row for a post.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    Column => value pairs.
	 * @return int|false Row id on insert, true on update, false on failure.
	 */
	public static function upsert( $post_id, array $data ) {
		global $wpdb;
		$table = self::table();

		$data['post_id']    = $post_id;
		$data['updated_at'] = current_time( 'mysql' );

		$existing = self::get_record( $post_id );

		// Count failed attempts at the same content; any other outcome resets it.
		// Until the table upgrade has run, the column is missing: write without it.
		if ( isset( $data['status'] ) && self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			$data['attempts'] = 0;
			if ( self::STATUS_ERROR === $data['status'] ) {
				$same_error       = $existing
					&& self::STATUS_ERROR === $existing['status']
					&& ( ! isset( $data['content_hash'] ) || $data['content_hash'] === $existing['content_hash'] );
				$data['attempts'] = $same_error ? (int) ( isset( $existing['attempts'] ) ? $existing['attempts'] : 0 ) + 1 : 1;
			}
		}

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on the plugin's own custom table; not cacheable.
			$ok = $wpdb->update( $table, $data, array( 'post_id' => $post_id ) );
			return false === $ok ? self::write_failed( $table ) : true;
		}

		if ( empty( $data['assessed_at'] ) ) {
			$data['assessed_at'] = current_time( 'mysql' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on the plugin's own custom table; not cacheable.
		$ok = $wpdb->insert( $table, $data );
		return false === $ok ? self::write_failed( $table ) : $wpdb->insert_id;
	}

	/**
	 * Log a failed write to the tracking table.
	 *
	 * @param string $table Table name.
	 * @return false
	 */
	private static function write_failed( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A lost tracking row means repeated model calls; it must leave a trace.
		error_log( sprintf( 'CQC AI SEO Optimizer: writing to %s failed: %s', $table, $wpdb->last_error ) );
		return false;
	}

	/**
	 * Has this post already been handled for its current content?
	 *
	 * Returns true when we have a row whose content_hash matches the supplied
	 * hash AND whose status is a "done" state. That means the post has not
	 * changed since we last acted, so we can safely skip it. An error row at the
	 * same hash counts as handled while it waits out its retry backoff, and for
	 * good once it has failed MAX_ERROR_ATTEMPTS times.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $hash    Current content hash.
	 * @return bool
	 */
	public static function already_handled( $post_id, $hash ) {
		$row = self::get_record( $post_id );
		if ( ! $row ) {
			return false;
		}
		if ( $row['content_hash'] !== $hash ) {
			return false;
		}
		if ( self::STATUS_ERROR === $row['status'] ) {
			return ! self::retry_due( $row );
		}
		$done = array( self::STATUS_OPTIMIZED, self::STATUS_NOCHANGE, self::STATUS_SKIPPED, self::STATUS_APPLIED );
		return in_array( $row['status'], $done, true );
	}

	/**
	 * Is an error row due for another automatic attempt?
	 *
	 * Backoff after the Nth failure at the same content: 2^(N-1) hours (1, 2, 4,
	 * 8). After MAX_ERROR_ATTEMPTS failures it is not retried automatically.
	 *
	 * @param array $row Tracking row.
	 * @return bool
	 */
	private static function retry_due( array $row ) {
		$attempts = isset( $row['attempts'] ) ? (int) $row['attempts'] : 0;
		if ( $attempts < 1 ) {
			return true;
		}
		if ( $attempts >= self::MAX_ERROR_ATTEMPTS ) {
			return false;
		}
		$last = empty( $row['updated_at'] ) ? false : strtotime( $row['updated_at'] );
		if ( false === $last ) {
			return true;
		}
		$wait = HOUR_IN_SECONDS * ( 2 ** ( $attempts - 1 ) );
		return strtotime( current_time( 'mysql' ) ) - $last >= $wait;
	}

	/**
	 * Paginated history for the admin status table.
	 *
	 * @param array $args status, per_page, page, orderby, order.
	 * @return array{rows: array, total: int}
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table = esc_sql( self::table() );

		$defaults = array(
			'status'   => '',
			'per_page' => 25,
			'page'     => 1,
			'orderby'  => 'updated_at',
			'order'    => 'DESC',
		);
		$args     = wp_parse_args( $args, $defaults );

		$allowed_orderby = array( 'updated_at', 'assessed_at', 'seo_score_before', 'seo_score_after', 'post_id', 'status' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'updated_at';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';
		// Both values come from fixed allow-lists above; escaped as well for the sniffs.
		$orderby = esc_sql( $orderby );
		$order   = esc_sql( $order );

		$where  = '1=1';
		$params = array();
		if ( ! empty( $args['status'] ) ) {
			$where   .= ' AND status = %s';
			$params[] = $args['status'];
		}

		$per_page = max( 1, (int) $args['per_page'] );
		$offset   = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		// Total count.
		// phpcs:ignore WordPress.DB.PreparedSQL
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total     = $params
			? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) // phpcs:ignore
			: (int) $wpdb->get_var( $count_sql ); // phpcs:ignore

		// Rows.
		$sql        = "SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$params_all = array_merge( $params, array( $per_page, $offset ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on the plugin's own custom table; not cacheable. The SQL is built only from the escaped table name, a fixed WHERE fragment with a %s placeholder, and allow-listed ORDER BY values; every value is bound through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params_all ), ARRAY_A );

		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Aggregate counts by status for the dashboard summary.
	 *
	 * @return array status => count
	 */
	public static function status_counts() {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on the plugin's own custom table; not cacheable.
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$table} GROUP BY status", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['status'] ] = (int) $r['c'];
		}
		return $out;
	}

	/**
	 * Delete the tracking row for a post (e.g. when a post is deleted).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function delete_record( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on the plugin's own custom table; not cacheable.
		$wpdb->delete( self::table(), array( 'post_id' => $post_id ) );
	}

	/**
	 * Post IDs that currently have a pending (awaiting-review) change set.
	 *
	 * The `_cqc_yo_pending` post meta is the source of truth for the review queue
	 * (it holds the change set the Apply button consumes), so we read it directly
	 * rather than inferring from the tracking table's status column.
	 *
	 * @param int $limit Maximum IDs to return (safety cap for huge sites).
	 * @return int[] Newest first.
	 */
	public static function pending_post_ids( $limit = 5000 ) {
		global $wpdb;
		$limit = max( 1, (int) $limit );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off admin queue build over core postmeta; not cacheable.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id DESC LIMIT %d",
				CQC_YO_Optimizer::PENDING_META,
				$limit
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Count of posts with a pending (awaiting-review) change set.
	 *
	 * @return int
	 */
	public static function count_pending() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight admin badge count over core postmeta; not cacheable.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s",
				CQC_YO_Optimizer::PENDING_META
			)
		);
	}
}
