<?php
/**
 * Admin interface: menus, settings page, bulk-update screen, status/history table
 * with a pending-changes review/apply flow, plus the AJAX endpoints behind them.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the admin UI (menus, settings, bulk and status screens) and the
 * AJAX endpoints that drive the optimizer's review/apply workflow.
 */
class CQC_YO_Admin {

	const MENU_SLUG  = 'cqc-yo';
	const CAPABILITY = 'manage_options';
	const NONCE      = 'cqc_yo_nonce';

	/**
	 * Optimizer service used to find candidates and process posts.
	 *
	 * @var CQC_YO_Optimizer
	 */
	private $optimizer;

	/**
	 * Background run/queue manager.
	 *
	 * @var CQC_YO_Queue
	 */
	private $queue;

	/**
	 * Constructor.
	 *
	 * @param CQC_YO_Optimizer $optimizer Optimizer service instance.
	 * @param CQC_YO_Queue     $queue     Background run/queue manager.
	 */
	public function __construct( CQC_YO_Optimizer $optimizer, CQC_YO_Queue $queue ) {
		$this->optimizer = $optimizer;
		$this->queue     = $queue;
	}

	/**
	 * Hook admin menus, asset loading, the settings handler, and AJAX endpoints.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_cqc_yo_save_settings', array( $this, 'handle_save_settings' ) );

		// AJAX.
		add_action( 'wp_ajax_cqc_yo_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_cqc_yo_collect_candidates', array( $this, 'ajax_collect_candidates' ) );
		add_action( 'wp_ajax_cqc_yo_preview_one', array( $this, 'ajax_preview_one' ) );
		add_action( 'wp_ajax_cqc_yo_process_one', array( $this, 'ajax_process_one' ) );
		add_action( 'wp_ajax_cqc_yo_apply_pending', array( $this, 'ajax_apply_pending' ) );
		add_action( 'wp_ajax_cqc_yo_discard_pending', array( $this, 'ajax_discard_pending' ) );

		// Background run controls.
		add_action( 'wp_ajax_cqc_yo_run_start', array( $this, 'ajax_run_start' ) );
		add_action( 'wp_ajax_cqc_yo_run_status', array( $this, 'ajax_run_status' ) );
		add_action( 'wp_ajax_cqc_yo_run_control', array( $this, 'ajax_run_control' ) );

		// Notice if Yoast missing.
		add_action( 'admin_notices', array( $this, 'maybe_yoast_notice' ) );
	}

	/**
	 * Register the top-level menu and its Dashboard, Bulk Update, and Settings submenus.
	 *
	 * @return void
	 */
	public function menu() {
		add_menu_page(
			__( 'CQC AI SEO Optimizer — Dashboard', 'cqc-ai-seo-optimizer' ),
			__( 'CQC AI SEO', 'cqc-ai-seo-optimizer' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-search',
			81
		);
		add_submenu_page( self::MENU_SLUG, __( 'CQC AI SEO Optimizer — Dashboard', 'cqc-ai-seo-optimizer' ), __( 'Dashboard', 'cqc-ai-seo-optimizer' ), self::CAPABILITY, self::MENU_SLUG, array( $this, 'render_dashboard' ) );
		add_submenu_page( self::MENU_SLUG, __( 'CQC AI SEO Optimizer — Bulk Update', 'cqc-ai-seo-optimizer' ), __( 'Bulk Update', 'cqc-ai-seo-optimizer' ), self::CAPABILITY, self::MENU_SLUG . '-bulk', array( $this, 'render_bulk' ) );
		add_submenu_page( self::MENU_SLUG, __( 'CQC AI SEO Optimizer — Settings', 'cqc-ai-seo-optimizer' ), __( 'Settings', 'cqc-ai-seo-optimizer' ), self::CAPABILITY, self::MENU_SLUG . '-settings', array( $this, 'render_settings' ) );
	}

	/**
	 * Enqueue admin CSS/JS and localize AJAX settings on this plugin's screens.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( false === strpos( $hook, self::MENU_SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'cqc-yo-admin', CQC_YO_URL . 'assets/admin.css', array(), CQC_YO_VERSION );
		wp_enqueue_script( 'cqc-yo-admin', CQC_YO_URL . 'assets/admin.js', array( 'jquery', 'wp-i18n' ), CQC_YO_VERSION, true );
		wp_set_script_translations( 'cqc-yo-admin', 'cqc-ai-seo-optimizer' );
		wp_localize_script(
			'cqc-yo-admin',
			'CQC_YO',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
			)
		);
	}

	/**
	 * Show an admin notice on plugin screens when Yoast SEO is not active.
	 *
	 * @return void
	 */
	public function maybe_yoast_notice() {
		if ( CQC_YO_Plugin::yoast_active() ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( $screen->id, self::MENU_SLUG ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'CQC AI SEO Optimizer:', 'cqc-ai-seo-optimizer' ),
			esc_html__( 'Yoast SEO does not appear to be active. The plugin reads Yoast scores and meta — install/activate Yoast SEO for full functionality.', 'cqc-ai-seo-optimizer' )
		);
	}

	/**
	 * Render the Dashboard / Status screen with counts, history table, and pagination.
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore View rendering only; excluded from unit-test coverage.
	 */
	public function render_dashboard() {
		$this->guard();
		$counts    = CQC_YO_DB::status_counts();
		$paged     = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$status    = isset( $_GET['fstatus'] ) ? sanitize_key( $_GET['fstatus'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$per_page  = 25;
		$result    = CQC_YO_DB::query(
			array(
				'status'   => $status,
				'page'     => $paged,
				'per_page' => $per_page,
			)
		);
		$rows      = $result['rows'];
		$total     = $result['total'];
		$pages     = max( 1, (int) ceil( $total / $per_page ) );
		$last_cron = get_option( 'cqc_yo_last_cron' );
		$allowed   = array(
			'em'     => array(),
			'strong' => array(),
			'span'   => array( 'id' => array() ),
		);
		?>
		<div class="wrap cqc-yo">
			<h1><?php esc_html_e( 'CQC AI SEO Optimizer — Dashboard', 'cqc-ai-seo-optimizer' ); ?></h1>

			<div class="cqc-yo-cards">
				<?php
				$labels = array(
					CQC_YO_DB::STATUS_OPTIMIZED => __( 'Optimized (pending review)', 'cqc-ai-seo-optimizer' ),
					CQC_YO_DB::STATUS_APPLIED   => __( 'Applied live', 'cqc-ai-seo-optimizer' ),
					CQC_YO_DB::STATUS_NOCHANGE  => __( 'No change needed', 'cqc-ai-seo-optimizer' ),
					CQC_YO_DB::STATUS_SKIPPED   => __( 'Skipped', 'cqc-ai-seo-optimizer' ),
					CQC_YO_DB::STATUS_ERROR     => __( 'Errors', 'cqc-ai-seo-optimizer' ),
				);
				foreach ( $labels as $key => $label ) :
					?>
					<div class="cqc-yo-card cqc-yo-<?php echo esc_attr( $key ); ?>">
						<span class="cqc-yo-num"><?php echo (int) ( $counts[ $key ] ?? 0 ); ?></span>
						<span class="cqc-yo-label"><?php echo esc_html( $label ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>

			<?php if ( $last_cron ) : ?>
				<p class="description">
					<?php
					printf(
						/* translators: 1: date and time of the last cron sweep, 2: number of posts processed, 3: number of posts found. */
						esc_html__( 'Last cron sweep: %1$s — processed %2$d of %3$d found.', 'cqc-ai-seo-optimizer' ),
						esc_html( $last_cron['time'] ),
						(int) $last_cron['processed'],
						(int) $last_cron['found']
					);
					?>
				</p>
			<?php endif; ?>

			<?php
			$pending = CQC_YO_DB::count_pending();
			?>
			<div class="cqc-yo-pending-bar" id="cqc-yo-pending-bar" style="<?php echo $pending ? '' : 'display:none;'; ?>margin:16px 0;padding:12px 16px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;">
				<strong><?php esc_html_e( 'Review queue:', 'cqc-ai-seo-optimizer' ); ?></strong>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: number of pending posts, in a span element. */
						__( '%s post(s) have optimized changes awaiting approval. While the AI-style phrase guard is on, <em>Apply all</em> skips any with AI-style phrases flagged; apply those one at a time after you check the wording.', 'cqc-ai-seo-optimizer' ),
						'<span id="cqc-yo-pending-count">' . (int) $pending . '</span>'
					),
					$allowed
				);
				?>
				<span style="margin-left:8px;">
					<button class="button button-primary cqc-yo-run-apply-all" data-type="apply_pending"><?php esc_html_e( 'Apply all', 'cqc-ai-seo-optimizer' ); ?></button>
					<button class="button cqc-yo-run-apply-all" data-type="discard_pending"><?php esc_html_e( 'Discard all', 'cqc-ai-seo-optimizer' ); ?></button>
				</span>
				<p class="description" style="margin:6px 0 0;"><?php esc_html_e( 'Applies (or discards) every pending change in the background — you can close this tab.', 'cqc-ai-seo-optimizer' ); ?></p>
			</div>

			<?php $this->render_run_panel(); ?>

			<h2 style="margin-top:20px;"><?php esc_html_e( 'History', 'cqc-ai-seo-optimizer' ); ?></h2>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>">
				<label><?php esc_html_e( 'Filter:', 'cqc-ai-seo-optimizer' ); ?>
					<select name="fstatus" onchange="this.form.submit()">
						<option value=""><?php esc_html_e( 'All', 'cqc-ai-seo-optimizer' ); ?></option>
						<?php foreach ( $labels as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</form>

			<table class="widefat striped cqc-yo-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post', 'cqc-ai-seo-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Status', 'cqc-ai-seo-optimizer' ); ?></th>
						<th><?php esc_html_e( 'SEO score', 'cqc-ai-seo-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Keyphrase', 'cqc-ai-seo-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Provider', 'cqc-ai-seo-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Detail', 'cqc-ai-seo-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Updated', 'cqc-ai-seo-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'cqc-ai-seo-optimizer' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="8"><?php esc_html_e( 'No records yet. Run a bulk update or save a post to get started.', 'cqc-ai-seo-optimizer' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$pid     = (int) $row['post_id'];
						$title   = get_the_title( $pid );
						$edit    = get_edit_post_link( $pid );
						$pending = get_post_meta( $pid, CQC_YO_Optimizer::PENDING_META, true );
						$changes = $row['changes_json'] ? json_decode( $row['changes_json'], true ) : array();
						?>
						<tr>
							<td>
								<?php if ( $edit ) : ?>
									<a href="<?php echo esc_url( $edit ); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- escaped with esc_url/esc_html; rule does not recognise WP escapers. ?>"><?php echo esc_html( $title ? $title : sprintf( /* translators: %d: post ID. */ __( '(no title) #%d', 'cqc-ai-seo-optimizer' ), $pid ) ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $title ? $title : '#' . $pid ); ?>
								<?php endif; ?>
							</td>
							<td><span class="cqc-yo-badge cqc-yo-<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status'] ); ?></span></td>
							<td><?php echo esc_html( (string) $row['seo_score_before'] ); ?></td>
							<td><?php echo esc_html( (string) $row['focus_keyphrase'] ); ?></td>
							<td><?php echo esc_html( (string) $row['provider'] ); ?></td>
							<td class="cqc-yo-detail"><?php echo esc_html( (string) $row['message'] ); ?></td>
							<td><?php echo esc_html( (string) $row['updated_at'] ); ?></td>
							<td>
								<?php if ( ! empty( $pending ) && is_array( $pending ) ) : ?>
									<button class="button button-small cqc-yo-review" data-post="<?php echo esc_attr( $pid ); ?>"><?php esc_html_e( 'Review', 'cqc-ai-seo-optimizer' ); ?></button>
								<?php elseif ( ! empty( $changes ) ) : ?>
									<button class="button button-small cqc-yo-review" data-post="<?php echo esc_attr( $pid ); ?>"><?php esc_html_e( 'View', 'cqc-ai-seo-optimizer' ); ?></button>
								<?php endif; ?>
							</td>
						</tr>
						<tr class="cqc-yo-review-row" id="cqc-yo-review-<?php echo esc_attr( $pid ); ?>" style="display:none;">
							<td colspan="8">
								<?php $this->render_changes_block( $pid, $changes, ! empty( $pending ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					$base = add_query_arg(
						array(
							'page'    => self::MENU_SLUG,
							'fstatus' => $status,
							'paged'   => '%#%',
						),
						admin_url( 'admin.php' )
					);
					echo wp_kses_post( // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- paged is int-cast, status is sanitize_key, output is wp_kses_post.
						paginate_links(
							array(
								'base'    => $base,
								'format'  => '',
								'current' => $paged,
								'total'   => $pages,
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render a before/after change block for one post.
	 *
	 * @param int   $pid       Post ID.
	 * @param array $changes   Change set.
	 * @param bool  $is_pending Whether changes are pending (show Apply/Discard).
	 *
	 * @codeCoverageIgnore View rendering only; excluded from unit-test coverage.
	 */
	private function render_changes_block( $pid, $changes, $is_pending ) {
		$meta = CQC_YO_Yoast_Reader::get_meta( $pid );
		echo '<div class="cqc-yo-changes">';

		if ( empty( $changes ) ) {
			echo '<p>' . esc_html__( 'No stored change detail.', 'cqc-ai-seo-optimizer' ) . '</p></div>';
			return;
		}

		$rows = array(
			'seo_title'        => array( __( 'SEO title', 'cqc-ai-seo-optimizer' ), $meta['seo_title'] ),
			'meta_description' => array( __( 'Meta description', 'cqc-ai-seo-optimizer' ), $meta['meta_description'] ),
			'focus_keyphrase'  => array( __( 'Focus keyphrase', 'cqc-ai-seo-optimizer' ), $meta['focus_keyphrase'] ),
		);
		foreach ( $rows as $key => $info ) {
			if ( ! isset( $changes[ $key ] ) ) {
				continue;
			}
			echo '<div class="cqc-yo-diff"><strong>' . esc_html( $info[0] ) . '</strong>';
			echo '<div class="cqc-yo-before"><em>' . esc_html__( 'Before:', 'cqc-ai-seo-optimizer' ) . '</em> ' . esc_html( '' !== $info[1] ? $info[1] : __( '(empty)', 'cqc-ai-seo-optimizer' ) ) . '</div>';
			echo '<div class="cqc-yo-after"><em>' . esc_html__( 'After:', 'cqc-ai-seo-optimizer' ) . '</em> ' . esc_html( $changes[ $key ] ) . '</div></div>';
		}

		if ( isset( $changes['image_alts'] ) && is_array( $changes['image_alts'] ) ) {
			echo '<div class="cqc-yo-diff"><strong>' . esc_html__( 'Image alt text', 'cqc-ai-seo-optimizer' ) . '</strong>';
			foreach ( $changes['image_alts'] as $src => $alt ) {
				echo '<div class="cqc-yo-after"><code>' . esc_html( basename( (string) $src ) ) . '</code> → ' . esc_html( $alt ) . '</div>';
			}
			echo '</div>';
		}

		if ( isset( $changes['body_html'] ) ) {
			echo '<div class="cqc-yo-diff"><strong>' . esc_html__( 'Body content', 'cqc-ai-seo-optimizer' ) . '</strong> <span class="description">' . esc_html__( '(revised — restore from the post\'s Revisions screen, or apply below)', 'cqc-ai-seo-optimizer' ) . '</span></div>';
		}

		if ( ! empty( $changes['notes'] ) ) {
			echo '<p class="description">' . esc_html__( 'Model notes:', 'cqc-ai-seo-optimizer' ) . ' ' . esc_html( $changes['notes'] ) . '</p>';
		}

		if ( ! empty( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ) ) {
			echo CQC_YO_Slop_Guard::notice_html( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside notice_html().
		}

		if ( $is_pending ) {
			echo '<p class="cqc-yo-actions">';
			echo '<button class="button button-primary cqc-yo-apply" data-post="' . esc_attr( $pid ) . '">' . esc_html__( 'Apply to live post', 'cqc-ai-seo-optimizer' ) . '</button> ';
			echo '<button class="button cqc-yo-discard" data-post="' . esc_attr( $pid ) . '">' . esc_html__( 'Discard', 'cqc-ai-seo-optimizer' ) . '</button>';
			echo ' <span class="cqc-yo-action-result"></span>';
			echo '</p>';
		}

		echo '</div>';
	}

	/**
	 * Render the Bulk Update screen, including the single-post preview tool.
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore View rendering only; excluded from unit-test coverage.
	 */
	public function render_bulk() {
		$this->guard();
		$settings = CQC_YO_Settings::get();
		$client   = new CQC_YO_LLM_Client( $settings['default_provider'] );
		$ready    = $client->is_ready();
		$allowed  = array(
			'em'     => array(),
			'strong' => array(),
			'code'   => array(),
		);
		?>
		<div class="wrap cqc-yo">
			<h1><?php esc_html_e( 'CQC AI SEO Optimizer — Bulk Update', 'cqc-ai-seo-optimizer' ); ?></h1>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: lowest score of the "ok" window, 2: highest score of the "ok" window, 3: provider name, 4: apply mode. */
						__( 'This scans published posts whose Yoast SEO score is in the "ok" range (%1$d–%2$d), then uses %3$s to generate improvements. Apply mode is %4$s.', 'cqc-ai-seo-optimizer' ),
						(int) $settings['min_score'],
						(int) $settings['max_score'],
						'<strong>' . esc_html( $settings['default_provider'] ) . '</strong>',
						'<strong>' . ( 'auto' === $settings['apply_mode'] ? esc_html__( 'Auto (writes live)', 'cqc-ai-seo-optimizer' ) : esc_html__( 'Draft (pending review)', 'cqc-ai-seo-optimizer' ) ) . '</strong>'
					),
					$allowed
				);
				?>
			</p>

			<?php if ( ! $ready && CQC_YO_LLM_Client::PROVIDER_WORDPRESS === $settings['default_provider'] ) : ?>
				<div class="notice notice-error inline"><p>
					<?php echo esc_html( $client->not_ready_message() ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings' ) ); ?>"><?php esc_html_e( 'Settings', 'cqc-ai-seo-optimizer' ); ?></a>
				</p></div>
			<?php elseif ( ! $ready ) : ?>
				<div class="notice notice-error inline"><p>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: link to the Settings page. */
							__( 'The default provider has no API key set. Add one under %s first.', 'cqc-ai-seo-optimizer' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings' ) ) . '">' . esc_html__( 'Settings', 'cqc-ai-seo-optimizer' ) . '</a>'
						),
						array( 'a' => array( 'href' => array() ) )
					);
					?>
				</p></div>
			<?php endif; ?>

			<?php
			// Candidates to preview, newest first. only_unhandled=false so
			// already-handled posts can still be previewed for testing. We request a
			// larger pool because the SQL limit is applied before the Polylang
			// language filter; over-fetching keeps the default-language list from
			// being sparse on multilingual sites (e.g. 11 languages).
			$preview_candidates = array_slice( $this->optimizer->find_candidates( $settings, 200, false ), 0, 50 );
			?>
			<div class="cqc-yo-preview-box card" style="max-width:none;padding:12px 16px;margin-bottom:16px;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Preview a single post', 'cqc-ai-seo-optimizer' ); ?></h2>
				<p class="description"><?php echo wp_kses( __( 'Dry run one post — see exactly what would change. <strong>Nothing is written</strong> to the post or database, but the post\'s text and SEO fields are sent to your LLM provider, as in a real run (a flagged post can cost a second call). Use this to test before running bulk or enabling Auto mode.', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
				<p class="description">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: 1: lowest score of the "ok" window, 2: highest score of the "ok" window. */
								__( 'The list below holds the same <strong>candidates</strong> bulk would process: posts scoring %1$d–%2$d ("ok")', 'cqc-ai-seo-optimizer' ),
								(int) $settings['min_score'],
								(int) $settings['max_score']
							),
							$allowed
						);
						if ( ! empty( $settings['fix_focus_kw'] ) && ! empty( $settings['include_no_keyphrase'] ) ) {
							echo esc_html__( ', plus posts with no focus keyphrase', 'cqc-ai-seo-optimizer' );
						}
						if ( ! empty( $settings['polylang_default_only'] ) && function_exists( 'pll_default_language' ) ) {
							echo esc_html(
								sprintf(
									/* translators: %s: language code of the site's default language. */
									__( ' — default language (%s) only', 'cqc-ai-seo-optimizer' ),
									(string) pll_default_language( 'slug' )
								)
							);
						}
						echo esc_html__( '. To preview any other published, public post without a password, type its ID. Drafts, scheduled, private and password-protected posts are never sent.', 'cqc-ai-seo-optimizer' );
						?>
					</p>
				<p>
					<select id="cqc-yo-preview-select" style="min-width:320px;max-width:100%;">
						<option value=""><?php esc_html_e( '— choose a candidate post —', 'cqc-ai-seo-optimizer' ); ?></option>
						<?php foreach ( $preview_candidates as $cid ) : ?>
							<option value="<?php echo esc_attr( $cid ); ?>"><?php echo esc_html( ( get_the_title( $cid ) ? get_the_title( $cid ) : __( '(no title)', 'cqc-ai-seo-optimizer' ) ) . ' (#' . $cid . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
					<span style="margin:0 6px;"><?php esc_html_e( 'or post ID', 'cqc-ai-seo-optimizer' ); ?></span>
					<input type="number" id="cqc-yo-preview-id" min="1" style="width:110px;" placeholder="<?php echo esc_attr_x( 'e.g. 123', 'example post ID', 'cqc-ai-seo-optimizer' ); ?>">
					<button class="button button-secondary" id="cqc-yo-preview-btn" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Preview', 'cqc-ai-seo-optimizer' ); ?></button>
					<span class="spinner" id="cqc-yo-preview-spinner" style="float:none;"></span>
				</p>
				<div id="cqc-yo-preview-result"></div>
			</div>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Apply mode for this run', 'cqc-ai-seo-optimizer' ); ?></th>
					<td>
						<label><input type="radio" name="cqc-yo-apply-mode" value="inherit" checked>
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: the apply mode set in Settings (Auto or Draft), in bold. */
										__( 'Use my Settings default (%s)', 'cqc-ai-seo-optimizer' ),
										'<strong>' . ( 'auto' === $settings['apply_mode'] ? esc_html__( 'Auto — writes live', 'cqc-ai-seo-optimizer' ) : esc_html__( 'Draft — pending review', 'cqc-ai-seo-optimizer' ) ) . '</strong>'
									),
									$allowed
								);
								?>
							</label><br>
							<label><input type="radio" name="cqc-yo-apply-mode" value="draft"> <?php esc_html_e( 'Draft / review — never touch the live post', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<label><input type="radio" name="cqc-yo-apply-mode" value="auto"> <?php esc_html_e( 'Auto — write changes to live posts immediately', 'cqc-ai-seo-optimizer' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Options', 'cqc-ai-seo-optimizer' ); ?></th>
					<td><label><input type="checkbox" id="cqc-yo-force"> <?php esc_html_e( 'Re-process posts even if already handled', 'cqc-ai-seo-optimizer' ); ?></label></td>
				</tr>
			</table>

			<p>
				<button class="button button-primary button-hero" id="cqc-yo-run-optimize" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Queue full optimization (background)', 'cqc-ai-seo-optimizer' ); ?></button>
			</p>
			<p class="description" style="max-width:760px;">
				<?php echo wp_kses( __( 'Finds <strong>every</strong> "ok" candidate and processes them on the server in small batches — you can close this tab and it keeps going.', 'cqc-ai-seo-optimizer' ), $allowed ); ?>
				<?php if ( function_exists( 'as_enqueue_async_action' ) ) : ?>
					<?php echo wp_kses( __( 'Using <strong>Action Scheduler</strong> to drain the queue.', 'cqc-ai-seo-optimizer' ), $allowed ); ?>
				<?php else : ?>
					<?php echo wp_kses( __( 'Using <strong>WP-Cron + loopback</strong> to drain the queue.', 'cqc-ai-seo-optimizer' ), $allowed ); ?>
				<?php endif; ?>
			</p>

			<?php $this->render_run_panel(); ?>

			<hr style="margin:24px 0;">

			<h2><?php esc_html_e( 'Run now (live progress)', 'cqc-ai-seo-optimizer' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Process candidates one by one in this tab with a live log. Good for a quick batch or testing — keep the tab open until it finishes.', 'cqc-ai-seo-optimizer' ); ?></p>
			<p>
				<button class="button button-secondary" id="cqc-yo-start" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Find candidates & start', 'cqc-ai-seo-optimizer' ); ?></button>
				<button class="button" id="cqc-yo-stop" style="display:none;"><?php esc_html_e( 'Stop', 'cqc-ai-seo-optimizer' ); ?></button>
			</p>

			<div id="cqc-yo-progress" style="display:none;">
				<div class="cqc-yo-bar"><div class="cqc-yo-bar-fill" id="cqc-yo-bar-fill"></div></div>
				<p id="cqc-yo-progress-text"></p>
			</div>

			<table class="widefat striped cqc-yo-table" id="cqc-yo-log" style="display:none;">
				<thead><tr><th><?php esc_html_e( 'Post', 'cqc-ai-seo-optimizer' ); ?></th><th><?php esc_html_e( 'Result', 'cqc-ai-seo-optimizer' ); ?></th><th><?php esc_html_e( 'Detail', 'cqc-ai-seo-optimizer' ); ?></th></tr></thead>
				<tbody></tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the shared background-run status panel (progress bar, counts, and
	 * Pause/Resume/Cancel controls). Populated and updated by admin.js polling.
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore View rendering only; excluded from unit-test coverage.
	 */
	private function render_run_panel() {
		?>
		<div id="cqc-yo-run-panel" class="cqc-yo-run-panel" style="display:none;margin:16px 0;padding:14px 18px;background:#fff;border:1px solid #dcdcde;border-radius:4px;">
			<p style="margin:0 0 8px;"><strong id="cqc-yo-run-title"><?php esc_html_e( 'Background run', 'cqc-ai-seo-optimizer' ); ?></strong> — <span id="cqc-yo-run-state"></span></p>
			<div class="cqc-yo-bar"><div class="cqc-yo-bar-fill" id="cqc-yo-run-fill"></div></div>
			<p id="cqc-yo-run-text" style="margin:8px 0;"></p>
			<p id="cqc-yo-run-counts" class="description" style="margin:0 0 8px;"></p>
			<p style="margin:0;">
				<button class="button cqc-yo-run-ctl" data-control="pause"><?php esc_html_e( 'Pause', 'cqc-ai-seo-optimizer' ); ?></button>
				<button class="button cqc-yo-run-ctl" data-control="resume"><?php esc_html_e( 'Resume', 'cqc-ai-seo-optimizer' ); ?></button>
				<button class="button cqc-yo-run-ctl" data-control="cancel"><?php esc_html_e( 'Cancel', 'cqc-ai-seo-optimizer' ); ?></button>
			</p>
		</div>
		<?php
	}

	/**
	 * Notice shown before the first save while WordPress AI is the selected
	 * provider: saving is what starts automatic sending to the site's connector.
	 *
	 * Empty once the settings have been saved, when another provider is
	 * selected, or when the WordPress AI Client is not available.
	 *
	 * @return string HTML built from escaped parts, or ''.
	 */
	public static function first_save_notice() {
		$settings = CQC_YO_Settings::get();
		if ( CQC_YO_Settings::has_saved()
			|| CQC_YO_LLM_Client::PROVIDER_WORDPRESS !== $settings['default_provider']
			|| ! CQC_YO_Settings::wordpress_ai_available() ) {
			return '';
		}

		$connectors = '<a href="' . esc_url( admin_url( 'options-connectors.php' ) ) . '">' . esc_html__( 'Settings > Connectors', 'cqc-ai-seo-optimizer' ) . '</a>';

		return '<div class="notice notice-warning inline"><p><strong>'
			. esc_html__( 'Nothing has been sent yet. Saving these settings with WordPress AI selected starts automatic sending.', 'cqc-ai-seo-optimizer' )
			. '</strong> '
			. sprintf(
				/* translators: %s: link to the Settings > Connectors screen. */
				esc_html__( 'From then on, published posts are sent to the AI provider set up under %s on their own: about a minute after each post is saved (while "On save" is on), and on each cron sweep, the first about 5 minutes after you save.', 'cqc-ai-seo-optimizer' ),
				$connectors
			)
			. '</p><p>'
			. esc_html__( 'What is sent for each post: its title, its Yoast SEO fields, the issues found, image URLs and alt text (while the alt text fix is on), and the body (up to 18,000 bytes). Only published, public posts without a password are sent. The External services section of the plugin\'s readme.txt has the full list.', 'cqc-ai-seo-optimizer' )
			. '</p></div>';
	}

	/**
	 * Render the Settings screen form for providers, scope, and behaviour options.
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore View rendering only; excluded from unit-test coverage.
	 */
	public function render_settings() {
		$this->guard();
		$s            = CQC_YO_Settings::get();
		$post_types   = get_post_types( array( 'public' => true ), 'objects' );
		$saved_notice = isset( $_GET['updated'] ) ? true : false; // phpcs:ignore WordPress.Security.NonceVerification
		$allowed      = array(
			'em'     => array(),
			'strong' => array(),
			'code'   => array(),
		);
		$wp_ai        = CQC_YO_Settings::wordpress_ai_available();
		$wp_client    = new CQC_YO_LLM_Client( CQC_YO_LLM_Client::PROVIDER_WORDPRESS );
		$has_key      = array(
			'openai'     => CQC_YO_Settings::provider_ready( 'openai' ),
			'openrouter' => CQC_YO_Settings::provider_ready( 'openrouter' ),
			'anthropic'  => CQC_YO_Settings::provider_ready( 'anthropic' ),
		);
		?>
		<div class="wrap cqc-yo">
			<h1><?php esc_html_e( 'CQC AI SEO Optimizer — Settings', 'cqc-ai-seo-optimizer' ); ?></h1>
			<?php if ( $saved_notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'cqc-ai-seo-optimizer' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cqc_yo_save_settings">
				<?php wp_nonce_field( 'cqc_yo_settings_save', 'cqc_yo_settings_nonce' ); ?>

				<h2 class="title"><?php esc_html_e( 'LLM providers', 'cqc-ai-seo-optimizer' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Default provider', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<select name="default_provider">
								<option value="<?php echo esc_attr( CQC_YO_LLM_Client::PROVIDER_WORDPRESS ); ?>" <?php selected( $s['default_provider'], CQC_YO_LLM_Client::PROVIDER_WORDPRESS ); ?> <?php disabled( ! $wp_ai ); ?>>
									<?php
									echo esc_html(
										$wp_ai
											? __( 'WordPress AI (Connectors)', 'cqc-ai-seo-optimizer' )
											: __( 'WordPress AI (Connectors) — not available on this site', 'cqc-ai-seo-optimizer' )
									);
									?>
								</option>
								<option value="openai" <?php selected( $s['default_provider'], 'openai' ); ?>><?php esc_html_e( 'OpenAI (ChatGPT)', 'cqc-ai-seo-optimizer' ); ?></option>
								<option value="openrouter" <?php selected( $s['default_provider'], 'openrouter' ); ?>>OpenRouter</option>
								<option value="anthropic" <?php selected( $s['default_provider'], 'anthropic' ); ?>><?php esc_html_e( 'Anthropic (Claude)', 'cqc-ai-seo-optimizer' ); ?></option>
							</select>
							<?php
							echo wp_kses(
								self::first_save_notice(),
								array(
									'div'    => array( 'class' => array() ),
									'p'      => array(),
									'strong' => array(),
									'a'      => array( 'href' => array() ),
								)
							);
							?>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'WordPress AI (Connectors)', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<?php if ( $wp_ai ) : ?>
								<p class="description">
									<?php
									echo wp_kses(
										sprintf(
											/* translators: %s: link to the Settings > Connectors screen. */
											__( 'Uses the AI provider set up for the whole site under %s. No API key is needed here: install an AI provider plugin (for example for OpenAI, Anthropic or Google) and add its key there. Posts are sent to that provider.', 'cqc-ai-seo-optimizer' ),
											'<a href="' . esc_url( admin_url( 'options-connectors.php' ) ) . '">' . esc_html__( 'Settings > Connectors', 'cqc-ai-seo-optimizer' ) . '</a>'
										),
										array( 'a' => array( 'href' => array() ) )
									);
									?>
								</p>
								<input type="text" name="wordpress_model" class="regular-text" value="<?php echo esc_attr( $s['wordpress_model'] ); ?>" placeholder="<?php esc_attr_e( '(let WordPress choose)', 'cqc-ai-seo-optimizer' ); ?>">
								<p class="description"><?php esc_html_e( 'Optional preferred model ID. WordPress uses it when a connector offers it, and otherwise picks a model that supports the request. Leave blank to let WordPress choose.', 'cqc-ai-seo-optimizer' ); ?></p>
								<?php if ( CQC_YO_LLM_Client::PROVIDER_WORDPRESS === $s['default_provider'] && CQC_YO_Settings::has_saved() && ! $wp_client->is_ready() ) : ?>
									<p class="description"><strong><?php esc_html_e( 'Unavailable:', 'cqc-ai-seo-optimizer' ); ?></strong> <?php echo esc_html( $wp_client->not_ready_message() ); ?></p>
								<?php endif; ?>
								<button type="button" class="button cqc-yo-test" data-provider="<?php echo esc_attr( CQC_YO_LLM_Client::PROVIDER_WORDPRESS ); ?>"><?php esc_html_e( 'Test', 'cqc-ai-seo-optimizer' ); ?></button> <span class="cqc-yo-test-result" data-provider="<?php echo esc_attr( CQC_YO_LLM_Client::PROVIDER_WORDPRESS ); ?>"></span>
							<?php else : ?>
								<input type="hidden" name="wordpress_model" value="<?php echo esc_attr( $s['wordpress_model'] ); ?>">
								<p class="description"><?php esc_html_e( 'Not available on this site. This option uses the WordPress AI Client, which needs WordPress 7.0 or later with AI features enabled. Use one of the providers below with your own API key instead.', 'cqc-ai-seo-optimizer' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>

					<tr>
						<th scope="row">
								<?php
								/* translators: %s: provider name (OpenAI, OpenRouter or Anthropic). */
								echo esc_html( sprintf( __( '%s API key', 'cqc-ai-seo-optimizer' ), 'OpenAI' ) );
								?>
							</th>
						<td>
							<input type="password" name="openai_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_key['openai'] ? __( '******** (saved — leave blank to keep)', 'cqc-ai-seo-optimizer' ) : 'sk-...' ); ?>">
							<br><input type="text" name="openai_model" class="regular-text" value="<?php echo esc_attr( $s['openai_model'] ); ?>">
							<p class="description"><?php echo wp_kses( __( 'Model, e.g. <code>gpt-4o-mini</code>, <code>gpt-4o</code>.', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
							<button type="button" class="button cqc-yo-test" data-provider="openai"><?php esc_html_e( 'Test', 'cqc-ai-seo-optimizer' ); ?></button> <span class="cqc-yo-test-result" data-provider="openai"></span>
						</td>
					</tr>

					<tr>
						<th scope="row">
								<?php
								/* translators: %s: provider name (OpenAI, OpenRouter or Anthropic). */
								echo esc_html( sprintf( __( '%s API key', 'cqc-ai-seo-optimizer' ), 'OpenRouter' ) );
								?>
							</th>
						<td>
							<input type="password" name="openrouter_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_key['openrouter'] ? __( '******** (saved — leave blank to keep)', 'cqc-ai-seo-optimizer' ) : 'sk-or-...' ); ?>">
							<br><input type="text" name="openrouter_model" class="regular-text" value="<?php echo esc_attr( $s['openrouter_model'] ); ?>">
							<p class="description"><?php echo wp_kses( __( 'Model, e.g. <code>openai/gpt-4o-mini</code>, <code>anthropic/claude-3.5-sonnet</code>.', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
							<button type="button" class="button cqc-yo-test" data-provider="openrouter"><?php esc_html_e( 'Test', 'cqc-ai-seo-optimizer' ); ?></button> <span class="cqc-yo-test-result" data-provider="openrouter"></span>
						</td>
					</tr>

					<tr>
						<th scope="row">
								<?php
								/* translators: %s: provider name (OpenAI, OpenRouter or Anthropic). */
								echo esc_html( sprintf( __( '%s API key', 'cqc-ai-seo-optimizer' ), 'Anthropic' ) );
								?>
							</th>
						<td>
							<input type="password" name="anthropic_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_key['anthropic'] ? __( '******** (saved — leave blank to keep)', 'cqc-ai-seo-optimizer' ) : 'sk-ant-...' ); ?>">
							<br><input type="text" name="anthropic_model" class="regular-text" value="<?php echo esc_attr( $s['anthropic_model'] ); ?>">
							<p class="description"><?php echo wp_kses( __( 'Model, e.g. <code>claude-3-5-sonnet-latest</code>, <code>claude-3-5-haiku-latest</code>.', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
							<button type="button" class="button cqc-yo-test" data-provider="anthropic"><?php esc_html_e( 'Test', 'cqc-ai-seo-optimizer' ); ?></button> <span class="cqc-yo-test-result" data-provider="anthropic"></span>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'What to fix', 'cqc-ai-seo-optimizer' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Allowed changes', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<label><input type="checkbox" name="fix_meta_desc" value="1" <?php checked( $s['fix_meta_desc'] ); ?>> <?php esc_html_e( 'Meta description', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<label><input type="checkbox" name="fix_seo_title" value="1" <?php checked( $s['fix_seo_title'] ); ?>> <?php esc_html_e( 'SEO title', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<label><input type="checkbox" name="fix_focus_kw" value="1" <?php checked( $s['fix_focus_kw'] ); ?>> <?php esc_html_e( 'Focus keyphrase (suggest when missing)', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<label><input type="checkbox" name="fix_alt_text" value="1" <?php checked( $s['fix_alt_text'] ); ?>> <?php esc_html_e( 'Image alt text', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<label><input type="checkbox" name="fix_body" value="1" <?php checked( $s['fix_body'] ); ?>> <?php esc_html_e( 'Body content tweaks', 'cqc-ai-seo-optimizer' ); ?></label>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'Scope & behaviour', 'cqc-ai-seo-optimizer' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Post types', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<?php foreach ( $post_types as $pt ) : ?>
								<label style="margin-right:12px;"><input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, (array) $s['post_types'], true ) ); ?>> <?php echo esc_html( $pt->labels->singular_name ); ?></label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( '"OK" score window', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<input type="number" name="min_score" min="1" max="100" value="<?php echo esc_attr( $s['min_score'] ); ?>" style="width:80px;"> <?php esc_html_e( 'to', 'cqc-ai-seo-optimizer' ); ?>
							<input type="number" name="max_score" min="1" max="100" value="<?php echo esc_attr( $s['max_score'] ); ?>" style="width:80px;">
							<p class="description"><?php esc_html_e( 'Yoast rates 41–70 as "ok". Posts with an SEO score in this range are targeted.', 'cqc-ai-seo-optimizer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Missing keyphrases', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<label><input type="checkbox" name="include_no_keyphrase" value="1" <?php checked( $s['include_no_keyphrase'] ); ?>> <?php echo wp_kses( __( 'Also target posts with <strong>no focus keyphrase</strong> set', 'cqc-ai-seo-optimizer' ), $allowed ); ?></label>
							<p class="description"><?php echo wp_kses( __( 'Such posts usually score 0 and fall outside the "ok" window. With this on, the LLM suggests a keyphrase so a later pass can optimise the rest. Requires "Focus keyphrase" under <em>What to fix</em>.', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
						</td>
					</tr>
					<?php if ( function_exists( 'pll_default_language' ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Language (Polylang)', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<input type="hidden" name="rendered_rows[]" value="polylang_default_only">
							<label><input type="checkbox" name="polylang_default_only" value="1" <?php checked( $s['polylang_default_only'] ); ?>> 
							<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: language code of the site's default language, in a code element. */
										__( 'Only target posts in the <strong>default language</strong> (%s)', 'cqc-ai-seo-optimizer' ),
										'<code>' . esc_html( (string) pll_default_language( 'slug' ) ) . '</code>'
									),
									$allowed
								);
							?>
								</label>
							<p class="description"><?php esc_html_e( 'Polylang is active. With this on, posts in other languages are skipped by the preview list, bulk update, cron sweep, and on-save processing.', 'cqc-ai-seo-optimizer' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<?php if ( class_exists( 'CQ_Auto_Featured_Image_AI_Translate' ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Re-translate on apply', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<input type="hidden" name="rendered_rows[]" value="retranslate_on_apply">
							<label><input type="checkbox" name="retranslate_on_apply" value="1" <?php checked( $s['retranslate_on_apply'] ); ?>> <?php echo wp_kses( __( 'When a change is written to the <strong>live</strong> post, refresh the other-language versions', 'cqc-ai-seo-optimizer' ), $allowed ); ?></label>
							<p class="description"><?php echo wp_kses( __( 'Detected <strong>CQ Auto Featured Image + AI Translate</strong>. After the optimizer applies changes live (Auto mode, or the Dashboard "Apply to live" button), it asks that plugin to re-translate the existing translations of this post. Runs in the background; no effect in Draft mode (nothing is live yet).', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Apply mode', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<label><input type="radio" name="apply_mode" value="draft" <?php checked( $s['apply_mode'], 'draft' ); ?>> <?php esc_html_e( 'Draft / revision — never touch the live post; changes wait for review', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<label><input type="radio" name="apply_mode" value="auto" <?php checked( $s['apply_mode'], 'auto' ); ?>> <?php esc_html_e( 'Auto — write changes to the live post immediately', 'cqc-ai-seo-optimizer' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Yoast dashboard score', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<label><input type="checkbox" name="update_yoast_score" value="1" <?php checked( $s['update_yoast_score'] ); ?>> <?php echo wp_kses( __( 'After writing changes <strong>live</strong>, update Yoast\'s stored SEO score so the dashboard / Posts Overview reflect the improvement', 'cqc-ai-seo-optimizer' ), $allowed ); ?></label>
							<p class="description"><?php echo wp_kses( __( 'Yoast only recomputes its score in the editor, so programmatic edits never move the dashboard on their own. With this on, the plugin writes an <strong>estimated</strong> score from the enabled checks (only "good" when no major issues remain; it can also be ok, bad or 0) to Yoast\'s postmeta and indexable. Yoast reconciles the exact score the next time the post is opened in the editor. No effect in Draft mode (nothing is written live).', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'AI-style phrase guard', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<label><input type="checkbox" name="slop_guard" value="1" <?php checked( $s['slop_guard'] ); ?>> <?php esc_html_e( 'Ask the model to avoid AI-sounding wording, check the text it adds, and never apply flagged changes automatically', 'cqc-ai-seo-optimizer' ); ?></label>
							<p class="description"><?php echo wp_kses( __( 'Only text the model added is checked, never the author\'s own wording. If something is flagged the model gets one retry; anything still flagged is saved as a draft for review, even in Auto mode, and is skipped by <em>Apply all</em>. Flags are stored with each pending change. If you switch the guard off, <em>Apply all</em> applies flagged changes too, as it does for any others. Posts changed before this guard existed were never scanned.', 'cqc-ai-seo-optimizer' ), $allowed ); ?></p>
							<p><label for="cqc-yo-slop-extra"><?php esc_html_e( 'Extra phrases to flag (one per line)', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<textarea id="cqc-yo-slop-extra" name="slop_extra_phrases" rows="4" class="large-text code"><?php echo esc_textarea( $s['slop_extra_phrases'] ); ?></textarea></p>
							<p><label for="cqc-yo-slop-allow"><?php esc_html_e( 'Phrases to allow (one per line)', 'cqc-ai-seo-optimizer' ); ?></label><br>
							<textarea id="cqc-yo-slop-allow" name="slop_allow_phrases" rows="3" class="large-text code"><?php echo esc_textarea( $s['slop_allow_phrases'] ); ?></textarea></p>
							<p class="description"><?php esc_html_e( 'Allowed phrases are removed from the built-in and extra lists, so they are neither flagged nor named in the prompt. Matching ignores case.', 'cqc-ai-seo-optimizer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On save', 'cqc-ai-seo-optimizer' ); ?></th>
						<td><label><input type="checkbox" name="run_on_save" value="1" <?php checked( $s['run_on_save'] ); ?>> <?php esc_html_e( 'Assess a post shortly after it is saved', 'cqc-ai-seo-optimizer' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cron sweep', 'cqc-ai-seo-optimizer' ); ?></th>
						<td>
							<select name="cron_recurrence">
								<option value="hourly" <?php selected( $s['cron_recurrence'], 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'cqc-ai-seo-optimizer' ); ?></option>
								<option value="twicedaily" <?php selected( $s['cron_recurrence'], 'twicedaily' ); ?>><?php esc_html_e( 'Twice daily', 'cqc-ai-seo-optimizer' ); ?></option>
								<option value="daily" <?php selected( $s['cron_recurrence'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'cqc-ai-seo-optimizer' ); ?></option>
							</select>
							<?php esc_html_e( 'batch of', 'cqc-ai-seo-optimizer' ); ?> <input type="number" name="cron_batch_size" min="1" max="100" value="<?php echo esc_attr( $s['cron_batch_size'] ); ?>" style="width:70px;"> <?php esc_html_e( 'posts per run', 'cqc-ai-seo-optimizer' ); ?>
							<p class="description"><?php esc_html_e( 'Catches posts that changed or were missed since the last run.', 'cqc-ai-seo-optimizer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Logging', 'cqc-ai-seo-optimizer' ); ?></th>
						<td><label><input type="checkbox" name="enable_logging" value="1" <?php checked( $s['enable_logging'] ); ?>> <?php esc_html_e( 'Record cron run summaries, and write errors raised by other plugins\' save and update hooks to the PHP error log', 'cqc-ai-seo-optimizer' ); ?></label></td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'cqc-ai-seo-optimizer' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Validate the settings form nonce, persist the submitted values, and redirect back.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		$this->guard();
		check_admin_referer( 'cqc_yo_settings_save', 'cqc_yo_settings_nonce' );
		CQC_YO_Settings::save( wp_unslash( $_POST ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings&updated=1' ) );
		exit;
	}

	/**
	 * Guard an AJAX request: require the manage capability and a valid nonce.
	 *
	 * @return void
	 */
	private function verify_ajax() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'cqc-ai-seo-optimizer' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/**
	 * Guard a per-post AJAX request: the user must also be allowed to edit the post.
	 *
	 * @param int $post_id Post ID (0 is left to the endpoint's own check).
	 * @return void
	 */
	private function verify_can_edit( $post_id ) {
		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to edit this post.', 'cqc-ai-seo-optimizer' ) ), 403 );
		}
	}

	/**
	 * AJAX: test connectivity to the selected LLM provider and return the result.
	 *
	 * @return void
	 */
	public function ajax_test_connection() {
		$this->verify_ajax();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$provider = isset( $_POST['provider'] ) ? sanitize_key( $_POST['provider'] ) : '';
		$client   = new CQC_YO_LLM_Client( $provider );
		$res      = $client->test_connection();
		if ( $res['ok'] ) {
			wp_send_json_success( $res );
		}
		wp_send_json_error( $res );
	}

	/**
	 * AJAX: collect candidate post IDs for a bulk run and return them with a total.
	 *
	 * @return void
	 */
	public function ajax_collect_candidates() {
		$this->verify_ajax();
		$settings = CQC_YO_Settings::get();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$force = ! empty( $_POST['force'] );
		$ids   = $this->optimizer->find_candidates( $settings, 1000, ! $force );
		wp_send_json_success(
			array(
				'ids'   => array_values( $ids ),
				'total' => count( $ids ),
			)
		);
	}

	/**
	 * AJAX: process a single post (optionally forced) and return its result row.
	 *
	 * @return void
	 */
	public function ajax_process_one() {
		$this->verify_ajax();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$force = ! empty( $_POST['force'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$apply_mode = isset( $_POST['apply_mode'] ) ? sanitize_key( wp_unslash( $_POST['apply_mode'] ) ) : '';
		$apply_mode = in_array( $apply_mode, array( 'draft', 'auto' ), true ) ? $apply_mode : null;
		if ( ! $post_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing post_id.', 'cqc-ai-seo-optimizer' ) ) );
		}
		$this->verify_can_edit( $post_id );
		$res = $this->optimizer->process_post( $post_id, $force, $apply_mode );
		// Plain text for the bulk log: tags stripped, entities decoded, so the browser shows it with .text().
		$title = html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' );
		wp_send_json_success(
			array(
				'post_id' => $post_id,
				'title'   => '' !== $title ? $title : '#' . $post_id,
				'edit'    => get_edit_post_link( $post_id, '' ),
				'status'  => $res['status'],
				'message' => $res['message'],
			)
		);
	}

	/**
	 * AJAX: dry-run a single post and return the rendered before/after preview HTML.
	 *
	 * @return void
	 */
	public function ajax_preview_one() {
		$this->verify_ajax();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		if ( ! $post_id ) {
			wp_send_json_error( array( 'message' => __( 'Choose a post (or enter a post ID) to preview.', 'cqc-ai-seo-optimizer' ) ) );
		}
		$this->verify_can_edit( $post_id );
		$res = $this->optimizer->preview_post( $post_id );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res );
		}
		// Plain text, like the bulk log: tags stripped, entities decoded.
		$title        = html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' );
		$res['title'] = '' !== $title ? $title : '#' . $post_id;
		$res['edit']  = get_edit_post_link( $post_id, '' );
		$res['html']  = $this->render_preview_html( $post_id, $res );
		wp_send_json_success( $res );
	}

	/**
	 * Build the before/after HTML shown for a dry-run preview. Mirrors the
	 * dashboard review block but renders from the preview payload (nothing is
	 * stored) and never shows Apply/Discard buttons.
	 *
	 * @param int   $pid Post ID.
	 * @param array $res Preview result from CQC_YO_Optimizer::preview_post().
	 * @return string
	 */
	private function render_preview_html( $pid, array $res ) {
		$meta    = isset( $res['meta'] ) ? $res['meta'] : CQC_YO_Yoast_Reader::get_meta( $pid );
		$changes = isset( $res['changes'] ) ? $res['changes'] : array();
		$issues  = isset( $res['issues'] ) ? $res['issues'] : array();

		ob_start();
		echo '<div class="cqc-yo-changes">';

		echo '<p class="description">' . wp_kses(
			sprintf(
				/* translators: 1: Yoast rank label, in bold; 2: SEO score. */
				__( 'Rank: %1$s (SEO score %2$d).', 'cqc-ai-seo-optimizer' ),
				'<strong>' . esc_html( $res['rank'] ?? '' ) . '</strong>',
				(int) ( $res['score'] ?? 0 )
			),
			array( 'strong' => array() )
		);
		if ( isset( $res['in_scope'] ) && ! $res['in_scope'] ) {
			echo ' <em>' . esc_html__( 'Note: this post type is outside your configured scope, so bulk/cron will not pick it up.', 'cqc-ai-seo-optimizer' ) . '</em>';
		}
		if ( isset( $res['default_lang'] ) && ! $res['default_lang'] ) {
			echo ' <em>' . esc_html__( 'Note: this post is not in the default language (Polylang), so bulk/cron will skip it.', 'cqc-ai-seo-optimizer' ) . '</em>';
		}
		echo '</p>';

		if ( ! empty( $issues ) ) {
			echo '<div class="cqc-yo-diff"><strong>' . esc_html__( 'Detected issues', 'cqc-ai-seo-optimizer' ) . '</strong><ul style="margin:6px 0 0 18px;list-style:disc;">';
			foreach ( $issues as $i ) {
				echo '<li>' . esc_html( $i['message'] ) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( empty( $changes ) ) {
			echo '<p>' . esc_html__( 'No proposed changes.', 'cqc-ai-seo-optimizer' ) . '</p></div>';
			return ob_get_clean();
		}

		$rows = array(
			'seo_title'        => array( __( 'SEO title', 'cqc-ai-seo-optimizer' ), $meta['seo_title'] ),
			'meta_description' => array( __( 'Meta description', 'cqc-ai-seo-optimizer' ), $meta['meta_description'] ),
			'focus_keyphrase'  => array( __( 'Focus keyphrase', 'cqc-ai-seo-optimizer' ), $meta['focus_keyphrase'] ),
		);
		foreach ( $rows as $key => $info ) {
			if ( ! isset( $changes[ $key ] ) ) {
				continue;
			}
			echo '<div class="cqc-yo-diff"><strong>' . esc_html( $info[0] ) . '</strong>';
			echo '<div class="cqc-yo-before"><em>' . esc_html__( 'Before:', 'cqc-ai-seo-optimizer' ) . '</em> ' . esc_html( '' !== $info[1] ? $info[1] : __( '(empty)', 'cqc-ai-seo-optimizer' ) ) . '</div>';
			echo '<div class="cqc-yo-after"><em>' . esc_html__( 'After:', 'cqc-ai-seo-optimizer' ) . '</em> ' . esc_html( $changes[ $key ] ) . '</div></div>';
		}

		if ( isset( $changes['image_alts'] ) && is_array( $changes['image_alts'] ) ) {
			echo '<div class="cqc-yo-diff"><strong>' . esc_html__( 'Image alt text', 'cqc-ai-seo-optimizer' ) . '</strong>';
			foreach ( $changes['image_alts'] as $src => $alt ) {
				echo '<div class="cqc-yo-after"><code>' . esc_html( basename( (string) $src ) ) . '</code> → ' . esc_html( $alt ) . '</div>';
			}
			echo '</div>';
		}

		if ( isset( $changes['body_html'] ) ) {
			$excerpt = wp_strip_all_tags( $changes['body_html'] );
			$excerpt = function_exists( 'mb_substr' ) ? mb_substr( $excerpt, 0, 400 ) : substr( $excerpt, 0, 400 );
			echo '<div class="cqc-yo-diff"><strong>' . esc_html__( 'Body content', 'cqc-ai-seo-optimizer' ) . '</strong> <span class="description">' . esc_html__( '(would be saved as a revision in draft mode)', 'cqc-ai-seo-optimizer' ) . '</span>';
			echo '<div class="cqc-yo-after"><em>' . esc_html__( 'Preview:', 'cqc-ai-seo-optimizer' ) . '</em> ' . esc_html( $excerpt ) . '…</div></div>';
		}

		if ( ! empty( $changes['notes'] ) ) {
			echo '<p class="description">' . esc_html__( 'Model notes:', 'cqc-ai-seo-optimizer' ) . ' ' . esc_html( $changes['notes'] ) . '</p>';
		}

		if ( ! empty( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ) ) {
			echo CQC_YO_Slop_Guard::notice_html( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside notice_html().
		}

		echo '<p class="description"><strong>' . esc_html__( 'This was a preview — nothing was written to the post or database.', 'cqc-ai-seo-optimizer' ) . '</strong></p>';
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * AJAX: apply a post's pending changes to the live post and return the result.
	 *
	 * @return void
	 */
	public function ajax_apply_pending() {
		$this->verify_ajax();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$this->verify_can_edit( $post_id );
		$res = $this->optimizer->apply_pending( $post_id );
		$res['ok'] ? wp_send_json_success( $res ) : wp_send_json_error( $res );
	}

	/**
	 * AJAX: discard a post's pending changes and return the result.
	 *
	 * @return void
	 */
	public function ajax_discard_pending() {
		$this->verify_ajax();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$this->verify_can_edit( $post_id );
		$res = $this->optimizer->discard_pending( $post_id );
		$res['ok'] ? wp_send_json_success( $res ) : wp_send_json_error( $res );
	}

	/**
	 * AJAX: start a background run (optimize everything, or apply/discard the queue).
	 *
	 * @return void
	 */
	public function ajax_run_start() {
		$this->verify_ajax();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$apply_mode = isset( $_POST['apply_mode'] ) ? sanitize_key( wp_unslash( $_POST['apply_mode'] ) ) : 'inherit';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$force = ! empty( $_POST['force'] );

		$res = $this->queue->start(
			$type,
			array(
				'apply_mode' => $apply_mode,
				'force'      => $force,
			)
		);
		$res['ok'] ? wp_send_json_success( $res ) : wp_send_json_error( $res );
	}

	/**
	 * AJAX: return the current background run snapshot for progress polling.
	 *
	 * @return void
	 */
	public function ajax_run_status() {
		$this->verify_ajax();
		wp_send_json_success(
			array(
				'run'     => $this->queue->snapshot(),
				'pending' => CQC_YO_DB::count_pending(),
			)
		);
	}

	/**
	 * AJAX: pause, resume, or cancel the active background run.
	 *
	 * @return void
	 */
	public function ajax_run_control() {
		$this->verify_ajax();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax() before this point.
		$action = isset( $_POST['control'] ) ? sanitize_key( wp_unslash( $_POST['control'] ) ) : '';
		$res    = $this->queue->control( $action );
		$res['ok'] ? wp_send_json_success( $res ) : wp_send_json_error( $res );
	}

	/**
	 * Stop request processing unless the current user has the manage capability.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'cqc-ai-seo-optimizer' ) );
		}
	}
}
