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
			'Yoast Optimizer',
			'Yoast Optimizer',
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-search',
			81
		);
		add_submenu_page( self::MENU_SLUG, 'Dashboard & Status', 'Dashboard', self::CAPABILITY, self::MENU_SLUG, array( $this, 'render_dashboard' ) );
		add_submenu_page( self::MENU_SLUG, 'Bulk Update', 'Bulk Update', self::CAPABILITY, self::MENU_SLUG . '-bulk', array( $this, 'render_bulk' ) );
		add_submenu_page( self::MENU_SLUG, 'Settings', 'Settings', self::CAPABILITY, self::MENU_SLUG . '-settings', array( $this, 'render_settings' ) );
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
		wp_enqueue_script( 'cqc-yo-admin', CQC_YO_URL . 'assets/admin.js', array( 'jquery' ), CQC_YO_VERSION, true );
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
		echo '<div class="notice notice-warning"><p><strong>CQC Yoast Optimizer:</strong> Yoast SEO does not appear to be active. The plugin reads Yoast scores and meta — install/activate Yoast SEO for full functionality.</p></div>';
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
		?>
		<div class="wrap cqc-yo">
			<h1>Yoast Optimizer — Dashboard</h1>

			<div class="cqc-yo-cards">
				<?php
				$labels = array(
					CQC_YO_DB::STATUS_OPTIMIZED => 'Optimized (pending review)',
					CQC_YO_DB::STATUS_APPLIED   => 'Applied live',
					CQC_YO_DB::STATUS_NOCHANGE  => 'No change needed',
					CQC_YO_DB::STATUS_SKIPPED   => 'Skipped',
					CQC_YO_DB::STATUS_ERROR     => 'Errors',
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
				<p class="description">Last cron sweep: <?php echo esc_html( $last_cron['time'] ); ?> — processed <?php echo (int) $last_cron['processed']; ?> of <?php echo (int) $last_cron['found']; ?> found.</p>
			<?php endif; ?>

			<?php
			$pending = CQC_YO_DB::count_pending();
			?>
			<div class="cqc-yo-pending-bar" id="cqc-yo-pending-bar" style="<?php echo $pending ? '' : 'display:none;'; ?>margin:16px 0;padding:12px 16px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;">
				<strong>Review queue:</strong> <span id="cqc-yo-pending-count"><?php echo (int) $pending; ?></span> post(s) have optimized changes awaiting approval. While the AI-style phrase guard is on, <em>Apply all</em> skips any with AI-style phrases flagged; apply those one at a time after you check the wording.
				<span style="margin-left:8px;">
					<button class="button button-primary cqc-yo-run-apply-all" data-type="apply_pending">Apply all</button>
					<button class="button cqc-yo-run-apply-all" data-type="discard_pending">Discard all</button>
				</span>
				<p class="description" style="margin:6px 0 0;">Applies (or discards) every pending change in the background — you can close this tab.</p>
			</div>

			<?php $this->render_run_panel(); ?>

			<h2 style="margin-top:20px;">History</h2>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>">
				<label>Filter:
					<select name="fstatus" onchange="this.form.submit()">
						<option value="">All</option>
						<?php foreach ( $labels as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</form>

			<table class="widefat striped cqc-yo-table">
				<thead>
					<tr>
						<th>Post</th>
						<th>Status</th>
						<th>SEO score</th>
						<th>Keyphrase</th>
						<th>Provider</th>
						<th>Detail</th>
						<th>Updated</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="8">No records yet. Run a bulk update or save a post to get started.</td></tr>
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
									<a href="<?php echo esc_url( $edit ); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- escaped with esc_url/esc_html; rule does not recognise WP escapers. ?>"><?php echo esc_html( $title ? $title : '(no title) #' . $pid ); ?></a>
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
									<button class="button button-small cqc-yo-review" data-post="<?php echo esc_attr( $pid ); ?>">Review</button>
								<?php elseif ( ! empty( $changes ) ) : ?>
									<button class="button button-small cqc-yo-review" data-post="<?php echo esc_attr( $pid ); ?>">View</button>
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
			echo '<p>No stored change detail.</p></div>';
			return;
		}

		$rows = array(
			'seo_title'        => array( 'SEO title', $meta['seo_title'] ),
			'meta_description' => array( 'Meta description', $meta['meta_description'] ),
			'focus_keyphrase'  => array( 'Focus keyphrase', $meta['focus_keyphrase'] ),
		);
		foreach ( $rows as $key => $info ) {
			if ( ! isset( $changes[ $key ] ) ) {
				continue;
			}
			echo '<div class="cqc-yo-diff"><strong>' . esc_html( $info[0] ) . '</strong>';
			echo '<div class="cqc-yo-before"><em>Before:</em> ' . esc_html( '' !== $info[1] ? $info[1] : '(empty)' ) . '</div>';
			echo '<div class="cqc-yo-after"><em>After:</em> ' . esc_html( $changes[ $key ] ) . '</div></div>';
		}

		if ( isset( $changes['image_alts'] ) && is_array( $changes['image_alts'] ) ) {
			echo '<div class="cqc-yo-diff"><strong>Image alt text</strong>';
			foreach ( $changes['image_alts'] as $src => $alt ) {
				echo '<div class="cqc-yo-after"><code>' . esc_html( basename( (string) $src ) ) . '</code> → ' . esc_html( $alt ) . '</div>';
			}
			echo '</div>';
		}

		if ( isset( $changes['body_html'] ) ) {
			echo '<div class="cqc-yo-diff"><strong>Body content</strong> <span class="description">(revised — restore from the post\'s Revisions screen, or apply below)</span></div>';
		}

		if ( ! empty( $changes['notes'] ) ) {
			echo '<p class="description">Model notes: ' . esc_html( $changes['notes'] ) . '</p>';
		}

		if ( ! empty( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ) ) {
			echo CQC_YO_Slop_Guard::notice_html( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside notice_html().
		}

		if ( $is_pending ) {
			echo '<p class="cqc-yo-actions">';
			echo '<button class="button button-primary cqc-yo-apply" data-post="' . esc_attr( $pid ) . '">Apply to live post</button> ';
			echo '<button class="button cqc-yo-discard" data-post="' . esc_attr( $pid ) . '">Discard</button>';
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
		$ready    = CQC_YO_Settings::provider_ready( $settings['default_provider'] );
		?>
		<div class="wrap cqc-yo">
			<h1>Bulk Update</h1>
			<p>This scans published posts whose Yoast SEO score is in the "ok" range
			(<?php echo (int) $settings['min_score']; ?>–<?php echo (int) $settings['max_score']; ?>),
			then uses <strong><?php echo esc_html( $settings['default_provider'] ); ?></strong> to generate improvements.
			Apply mode is <strong><?php echo 'auto' === $settings['apply_mode'] ? 'Auto (writes live)' : 'Draft (pending review)'; ?></strong>.</p>

			<?php if ( ! $ready ) : ?>
				<div class="notice notice-error inline"><p>The default provider has no API key set. Add one under <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings' ) ); ?>">Settings</a> first.</p></div>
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
				<h2 style="margin-top:0;">Preview a single post</h2>
				<p class="description">Dry run one post — see exactly what would change. <strong>Nothing is written</strong> to the post or database, but the post's text and SEO fields are sent to your LLM provider, as in a real run (a flagged post can cost a second call). Use this to test before running bulk or enabling Auto mode.</p>
				<p class="description">The list below holds the same <strong>candidates</strong> bulk would process: posts scoring <?php echo (int) $settings['min_score']; ?>–<?php echo (int) $settings['max_score']; ?> ("ok")<?php echo ( ! empty( $settings['fix_focus_kw'] ) && ! empty( $settings['include_no_keyphrase'] ) ) ? ', plus posts with no focus keyphrase' : ''; ?><?php echo ( ! empty( $settings['polylang_default_only'] ) && function_exists( 'pll_default_language' ) ) ? ' — default language (' . esc_html( (string) pll_default_language( 'slug' ) ) . ') only' : ''; ?>. To preview any other published, public post without a password, type its ID. Drafts, scheduled, private and password-protected posts are never sent.</p>
				<p>
					<select id="cqc-yo-preview-select" style="min-width:320px;max-width:100%;">
						<option value="">— choose a candidate post —</option>
						<?php foreach ( $preview_candidates as $cid ) : ?>
							<option value="<?php echo esc_attr( $cid ); ?>"><?php echo esc_html( ( get_the_title( $cid ) ? get_the_title( $cid ) : '(no title)' ) . ' (#' . $cid . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
					<span style="margin:0 6px;">or post ID</span>
					<input type="number" id="cqc-yo-preview-id" min="1" style="width:110px;" placeholder="e.g. 123">
					<button class="button button-secondary" id="cqc-yo-preview-btn" <?php disabled( ! $ready ); ?>>Preview</button>
					<span class="spinner" id="cqc-yo-preview-spinner" style="float:none;"></span>
				</p>
				<div id="cqc-yo-preview-result"></div>
			</div>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Apply mode for this run</th>
					<td>
						<label><input type="radio" name="cqc-yo-apply-mode" value="inherit" checked> Use my Settings default
							(<strong><?php echo 'auto' === $settings['apply_mode'] ? 'Auto — writes live' : 'Draft — pending review'; ?></strong>)</label><br>
						<label><input type="radio" name="cqc-yo-apply-mode" value="draft"> Draft / review — never touch the live post</label><br>
						<label><input type="radio" name="cqc-yo-apply-mode" value="auto"> Auto — write changes to live posts immediately</label>
					</td>
				</tr>
				<tr>
					<th scope="row">Options</th>
					<td><label><input type="checkbox" id="cqc-yo-force"> Re-process posts even if already handled</label></td>
				</tr>
			</table>

			<p>
				<button class="button button-primary button-hero" id="cqc-yo-run-optimize" <?php disabled( ! $ready ); ?>>Queue full optimization (background)</button>
			</p>
			<p class="description" style="max-width:760px;">
				Finds <strong>every</strong> "ok" candidate and processes them on the server in small batches —
				you can close this tab and it keeps going.
				<?php if ( function_exists( 'as_enqueue_async_action' ) ) : ?>
					Using <strong>Action Scheduler</strong> to drain the queue.
				<?php else : ?>
					Using <strong>WP-Cron + loopback</strong> to drain the queue.
				<?php endif; ?>
			</p>

			<?php $this->render_run_panel(); ?>

			<hr style="margin:24px 0;">

			<h2>Run now (live progress)</h2>
			<p class="description">Process candidates one by one in this tab with a live log. Good for a quick batch or testing — keep the tab open until it finishes.</p>
			<p>
				<button class="button button-secondary" id="cqc-yo-start" <?php disabled( ! $ready ); ?>>Find candidates &amp; start</button>
				<button class="button" id="cqc-yo-stop" style="display:none;">Stop</button>
			</p>

			<div id="cqc-yo-progress" style="display:none;">
				<div class="cqc-yo-bar"><div class="cqc-yo-bar-fill" id="cqc-yo-bar-fill"></div></div>
				<p id="cqc-yo-progress-text"></p>
			</div>

			<table class="widefat striped cqc-yo-table" id="cqc-yo-log" style="display:none;">
				<thead><tr><th>Post</th><th>Result</th><th>Detail</th></tr></thead>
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
			<p style="margin:0 0 8px;"><strong id="cqc-yo-run-title">Background run</strong> — <span id="cqc-yo-run-state"></span></p>
			<div class="cqc-yo-bar"><div class="cqc-yo-bar-fill" id="cqc-yo-run-fill"></div></div>
			<p id="cqc-yo-run-text" style="margin:8px 0;"></p>
			<p id="cqc-yo-run-counts" class="description" style="margin:0 0 8px;"></p>
			<p style="margin:0;">
				<button class="button cqc-yo-run-ctl" data-control="pause">Pause</button>
				<button class="button cqc-yo-run-ctl" data-control="resume">Resume</button>
				<button class="button cqc-yo-run-ctl" data-control="cancel">Cancel</button>
			</p>
		</div>
		<?php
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
		$has_key      = array(
			'openai'     => CQC_YO_Settings::provider_ready( 'openai' ),
			'openrouter' => CQC_YO_Settings::provider_ready( 'openrouter' ),
			'anthropic'  => CQC_YO_Settings::provider_ready( 'anthropic' ),
		);
		?>
		<div class="wrap cqc-yo">
			<h1>Yoast Optimizer — Settings</h1>
			<?php if ( $saved_notice ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cqc_yo_save_settings">
				<?php wp_nonce_field( 'cqc_yo_settings_save', 'cqc_yo_settings_nonce' ); ?>

				<h2 class="title">LLM providers</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Default provider</th>
						<td>
							<select name="default_provider">
								<option value="openai" <?php selected( $s['default_provider'], 'openai' ); ?>>OpenAI (ChatGPT)</option>
								<option value="openrouter" <?php selected( $s['default_provider'], 'openrouter' ); ?>>OpenRouter</option>
								<option value="anthropic" <?php selected( $s['default_provider'], 'anthropic' ); ?>>Anthropic (Claude)</option>
							</select>
						</td>
					</tr>

					<tr>
						<th scope="row">OpenAI API key</th>
						<td>
							<input type="password" name="openai_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_key['openai'] ? '******** (saved — leave blank to keep)' : 'sk-...'; ?>">
							<br><input type="text" name="openai_model" class="regular-text" value="<?php echo esc_attr( $s['openai_model'] ); ?>">
							<p class="description">Model, e.g. <code>gpt-4o-mini</code>, <code>gpt-4o</code>.</p>
							<button type="button" class="button cqc-yo-test" data-provider="openai">Test</button> <span class="cqc-yo-test-result" data-provider="openai"></span>
						</td>
					</tr>

					<tr>
						<th scope="row">OpenRouter API key</th>
						<td>
							<input type="password" name="openrouter_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_key['openrouter'] ? '******** (saved — leave blank to keep)' : 'sk-or-...'; ?>">
							<br><input type="text" name="openrouter_model" class="regular-text" value="<?php echo esc_attr( $s['openrouter_model'] ); ?>">
							<p class="description">Model, e.g. <code>openai/gpt-4o-mini</code>, <code>anthropic/claude-3.5-sonnet</code>.</p>
							<button type="button" class="button cqc-yo-test" data-provider="openrouter">Test</button> <span class="cqc-yo-test-result" data-provider="openrouter"></span>
						</td>
					</tr>

					<tr>
						<th scope="row">Anthropic API key</th>
						<td>
							<input type="password" name="anthropic_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_key['anthropic'] ? '******** (saved — leave blank to keep)' : 'sk-ant-...'; ?>">
							<br><input type="text" name="anthropic_model" class="regular-text" value="<?php echo esc_attr( $s['anthropic_model'] ); ?>">
							<p class="description">Model, e.g. <code>claude-3-5-sonnet-latest</code>, <code>claude-3-5-haiku-latest</code>.</p>
							<button type="button" class="button cqc-yo-test" data-provider="anthropic">Test</button> <span class="cqc-yo-test-result" data-provider="anthropic"></span>
						</td>
					</tr>
				</table>

				<h2 class="title">What to fix</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Allowed changes</th>
						<td>
							<label><input type="checkbox" name="fix_meta_desc" value="1" <?php checked( $s['fix_meta_desc'] ); ?>> Meta description</label><br>
							<label><input type="checkbox" name="fix_seo_title" value="1" <?php checked( $s['fix_seo_title'] ); ?>> SEO title</label><br>
							<label><input type="checkbox" name="fix_focus_kw" value="1" <?php checked( $s['fix_focus_kw'] ); ?>> Focus keyphrase (suggest when missing)</label><br>
							<label><input type="checkbox" name="fix_alt_text" value="1" <?php checked( $s['fix_alt_text'] ); ?>> Image alt text</label><br>
							<label><input type="checkbox" name="fix_body" value="1" <?php checked( $s['fix_body'] ); ?>> Body content tweaks</label>
						</td>
					</tr>
				</table>

				<h2 class="title">Scope &amp; behaviour</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Post types</th>
						<td>
							<?php foreach ( $post_types as $pt ) : ?>
								<label style="margin-right:12px;"><input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, (array) $s['post_types'], true ) ); ?>> <?php echo esc_html( $pt->labels->singular_name ); ?></label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">"OK" score window</th>
						<td>
							<input type="number" name="min_score" min="1" max="100" value="<?php echo esc_attr( $s['min_score'] ); ?>" style="width:80px;"> to
							<input type="number" name="max_score" min="1" max="100" value="<?php echo esc_attr( $s['max_score'] ); ?>" style="width:80px;">
							<p class="description">Yoast rates 41–70 as "ok". Posts with an SEO score in this range are targeted.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Missing keyphrases</th>
						<td>
							<label><input type="checkbox" name="include_no_keyphrase" value="1" <?php checked( $s['include_no_keyphrase'] ); ?>> Also target posts with <strong>no focus keyphrase</strong> set</label>
							<p class="description">Such posts usually score 0 and fall outside the "ok" window. With this on, the LLM suggests a keyphrase so a later pass can optimise the rest. Requires "Focus keyphrase" under <em>What to fix</em>.</p>
						</td>
					</tr>
					<?php if ( function_exists( 'pll_default_language' ) ) : ?>
					<tr>
						<th scope="row">Language (Polylang)</th>
						<td>
							<input type="hidden" name="rendered_rows[]" value="polylang_default_only">
							<label><input type="checkbox" name="polylang_default_only" value="1" <?php checked( $s['polylang_default_only'] ); ?>> Only target posts in the <strong>default language</strong> (<code><?php echo esc_html( (string) pll_default_language( 'slug' ) ); ?></code>)</label>
							<p class="description">Polylang is active. With this on, posts in other languages are skipped by the preview list, bulk update, cron sweep, and on-save processing.</p>
						</td>
					</tr>
					<?php endif; ?>
					<?php if ( class_exists( 'CQ_Auto_Featured_Image_AI_Translate' ) ) : ?>
					<tr>
						<th scope="row">Re-translate on apply</th>
						<td>
							<input type="hidden" name="rendered_rows[]" value="retranslate_on_apply">
							<label><input type="checkbox" name="retranslate_on_apply" value="1" <?php checked( $s['retranslate_on_apply'] ); ?>> When a change is written to the <strong>live</strong> post, refresh the other-language versions</label>
							<p class="description">Detected <strong>CQ Auto Featured Image + AI Translate</strong>. After the optimizer applies changes live (Auto mode, or the Dashboard "Apply to live" button), it asks that plugin to re-translate the existing translations of this post. Runs in the background; no effect in Draft mode (nothing is live yet).</p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row">Apply mode</th>
						<td>
							<label><input type="radio" name="apply_mode" value="draft" <?php checked( $s['apply_mode'], 'draft' ); ?>> Draft / revision — never touch the live post; changes wait for review</label><br>
							<label><input type="radio" name="apply_mode" value="auto" <?php checked( $s['apply_mode'], 'auto' ); ?>> Auto — write changes to the live post immediately</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Yoast dashboard score</th>
						<td>
							<label><input type="checkbox" name="update_yoast_score" value="1" <?php checked( $s['update_yoast_score'] ); ?>> After writing changes <strong>live</strong>, update Yoast's stored SEO score so the dashboard / Posts Overview reflect the improvement</label>
							<p class="description">Yoast only recomputes its score in the editor, so programmatic edits never move the dashboard on their own. With this on, the plugin writes an <strong>estimated</strong> score from the enabled checks (only "good" when no major issues remain; it can also be ok, bad or 0) to Yoast's postmeta and indexable. Yoast reconciles the exact score the next time the post is opened in the editor. No effect in Draft mode (nothing is written live).</p>
						</td>
					</tr>
					<tr>
						<th scope="row">AI-style phrase guard</th>
						<td>
							<label><input type="checkbox" name="slop_guard" value="1" <?php checked( $s['slop_guard'] ); ?>> Ask the model to avoid AI-sounding wording, check the text it adds, and never apply flagged changes automatically</label>
							<p class="description">Only text the model added is checked, never the author's own wording. If something is flagged the model gets one retry; anything still flagged is saved as a draft for review, even in Auto mode, and is skipped by <em>Apply all</em>. Flags are stored with each pending change. If you switch the guard off, <em>Apply all</em> applies flagged changes too, as it does for any others. Posts changed before this guard existed were never scanned.</p>
							<p><label for="cqc-yo-slop-extra">Extra phrases to flag (one per line)</label><br>
							<textarea id="cqc-yo-slop-extra" name="slop_extra_phrases" rows="4" class="large-text code"><?php echo esc_textarea( $s['slop_extra_phrases'] ); ?></textarea></p>
							<p><label for="cqc-yo-slop-allow">Phrases to allow (one per line)</label><br>
							<textarea id="cqc-yo-slop-allow" name="slop_allow_phrases" rows="3" class="large-text code"><?php echo esc_textarea( $s['slop_allow_phrases'] ); ?></textarea></p>
							<p class="description">Allowed phrases are removed from the built-in and extra lists, so they are neither flagged nor named in the prompt. Matching ignores case.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">On save</th>
						<td><label><input type="checkbox" name="run_on_save" value="1" <?php checked( $s['run_on_save'] ); ?>> Assess a post shortly after it is saved</label></td>
					</tr>
					<tr>
						<th scope="row">Cron sweep</th>
						<td>
							<select name="cron_recurrence">
								<option value="hourly" <?php selected( $s['cron_recurrence'], 'hourly' ); ?>>Hourly</option>
								<option value="twicedaily" <?php selected( $s['cron_recurrence'], 'twicedaily' ); ?>>Twice daily</option>
								<option value="daily" <?php selected( $s['cron_recurrence'], 'daily' ); ?>>Daily</option>
							</select>
							batch of <input type="number" name="cron_batch_size" min="1" max="100" value="<?php echo esc_attr( $s['cron_batch_size'] ); ?>" style="width:70px;"> posts per run
							<p class="description">Catches posts that changed or were missed since the last run.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Logging</th>
						<td><label><input type="checkbox" name="enable_logging" value="1" <?php checked( $s['enable_logging'] ); ?>> Record cron run summaries</label></td>
					</tr>
				</table>

				<?php submit_button( 'Save settings' ); ?>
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
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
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
			wp_send_json_error( array( 'message' => 'Missing post_id.' ) );
		}
		$res   = $this->optimizer->process_post( $post_id, $force, $apply_mode );
		$title = get_the_title( $post_id );
		wp_send_json_success(
			array(
				'post_id' => $post_id,
				'title'   => $title ? $title : '#' . $post_id,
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
			wp_send_json_error( array( 'message' => 'Choose a post (or enter a post ID) to preview.' ) );
		}
		$res = $this->optimizer->preview_post( $post_id );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res );
		}
		$res['title'] = get_the_title( $post_id ) ? get_the_title( $post_id ) : '#' . $post_id;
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

		echo '<p class="description">Rank: <strong>' . esc_html( $res['rank'] ?? '' ) . '</strong> (SEO score ' . (int) ( $res['score'] ?? 0 ) . ').';
		if ( isset( $res['in_scope'] ) && ! $res['in_scope'] ) {
			echo ' <em>Note: this post type is outside your configured scope, so bulk/cron will not pick it up.</em>';
		}
		if ( isset( $res['default_lang'] ) && ! $res['default_lang'] ) {
			echo ' <em>Note: this post is not in the default language (Polylang), so bulk/cron will skip it.</em>';
		}
		echo '</p>';

		if ( ! empty( $issues ) ) {
			echo '<div class="cqc-yo-diff"><strong>Detected issues</strong><ul style="margin:6px 0 0 18px;list-style:disc;">';
			foreach ( $issues as $i ) {
				echo '<li>' . esc_html( $i['message'] ) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( empty( $changes ) ) {
			echo '<p>No proposed changes.</p></div>';
			return ob_get_clean();
		}

		$rows = array(
			'seo_title'        => array( 'SEO title', $meta['seo_title'] ),
			'meta_description' => array( 'Meta description', $meta['meta_description'] ),
			'focus_keyphrase'  => array( 'Focus keyphrase', $meta['focus_keyphrase'] ),
		);
		foreach ( $rows as $key => $info ) {
			if ( ! isset( $changes[ $key ] ) ) {
				continue;
			}
			echo '<div class="cqc-yo-diff"><strong>' . esc_html( $info[0] ) . '</strong>';
			echo '<div class="cqc-yo-before"><em>Before:</em> ' . esc_html( '' !== $info[1] ? $info[1] : '(empty)' ) . '</div>';
			echo '<div class="cqc-yo-after"><em>After:</em> ' . esc_html( $changes[ $key ] ) . '</div></div>';
		}

		if ( isset( $changes['image_alts'] ) && is_array( $changes['image_alts'] ) ) {
			echo '<div class="cqc-yo-diff"><strong>Image alt text</strong>';
			foreach ( $changes['image_alts'] as $src => $alt ) {
				echo '<div class="cqc-yo-after"><code>' . esc_html( basename( (string) $src ) ) . '</code> → ' . esc_html( $alt ) . '</div>';
			}
			echo '</div>';
		}

		if ( isset( $changes['body_html'] ) ) {
			$excerpt = wp_strip_all_tags( $changes['body_html'] );
			$excerpt = function_exists( 'mb_substr' ) ? mb_substr( $excerpt, 0, 400 ) : substr( $excerpt, 0, 400 );
			echo '<div class="cqc-yo-diff"><strong>Body content</strong> <span class="description">(would be saved as a revision in draft mode)</span>';
			echo '<div class="cqc-yo-after"><em>Preview:</em> ' . esc_html( $excerpt ) . '…</div></div>';
		}

		if ( ! empty( $changes['notes'] ) ) {
			echo '<p class="description">Model notes: ' . esc_html( $changes['notes'] ) . '</p>';
		}

		if ( ! empty( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ) ) {
			echo CQC_YO_Slop_Guard::notice_html( $changes[ CQC_YO_Slop_Guard::FLAGS_KEY ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside notice_html().
		}

		echo '<p class="description"><strong>This was a preview — nothing was written to the post or database.</strong></p>';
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
		$res     = $this->optimizer->apply_pending( $post_id );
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
		$res     = $this->optimizer->discard_pending( $post_id );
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
			wp_die( 'You do not have permission to access this page.' );
		}
	}
}
