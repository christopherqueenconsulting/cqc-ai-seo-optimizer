<?php
/**
 * Main plugin orchestrator. Wires together the moving parts and exposes a small
 * service locator so the other classes can find each other.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin orchestrator and service locator.
 */
class CQC_YO_Plugin {

	/**
	 * Shared singleton instance.
	 *
	 * @var CQC_YO_Plugin
	 */
	private static $instance = null;

	/**
	 * Optimizer component.
	 *
	 * @var CQC_YO_Optimizer
	 */
	public $optimizer;

	/**
	 * Background run/queue manager.
	 *
	 * @var CQC_YO_Queue
	 */
	public $queue;

	/**
	 * Admin component.
	 *
	 * @var CQC_YO_Admin
	 */
	public $admin;

	/**
	 * Cron component.
	 *
	 * @var CQC_YO_Cron
	 */
	public $cron;

	/**
	 * Return the shared singleton instance.
	 *
	 * @return CQC_YO_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialise components.
	 */
	public function init() {
		// Make sure the table exists even if the plugin was updated by copying
		// files (which skips the activation hook).
		CQC_YO_DB::maybe_upgrade();

		$this->optimizer = new CQC_YO_Optimizer();
		$this->queue     = new CQC_YO_Queue( $this->optimizer );
		$this->queue->register();
		$this->cron = new CQC_YO_Cron( $this->optimizer, $this->queue );
		$this->cron->register();

		if ( is_admin() ) {
			$this->admin = new CQC_YO_Admin( $this->optimizer, $this->queue );
			$this->admin->register();
		}

		add_action( 'init', array( $this, 'load_textdomain' ) );
	}

	/**
	 * Load the plugin text domain for translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'cqc-yoast-optimizer', false, dirname( CQC_YO_BASENAME ) . '/languages' );
	}

	/**
	 * Is Yoast SEO active? Several features only make sense if it is.
	 *
	 * @return bool
	 */
	public static function yoast_active() {
		return defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' );
	}
}
