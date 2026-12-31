<?php
/**
 * Bootstrap: loads modules, schedules Action Scheduler jobs.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Plugin {

	/** @var KairoSync_Plugin|null */
	private static $instance = null;

	/** @var KairoSync_Sync_Stock */
	public $stock;
	/** @var KairoSync_Sync_Orders */
	public $orders;
	/** @var KairoSync_Admin|null */
	public $admin = null;
	/** @var KairoSync_Review_Notice|null */
	public $review = null;
	/** @var KairoSync_Health|null */
	public $health = null;
	/** @var KairoSync_Remote_Monitor|null */
	public $monitor = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->load_files();

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		$this->stock  = new KairoSync_Sync_Stock();
		$this->orders = new KairoSync_Sync_Orders();
		$this->health = new KairoSync_Health();
		$this->monitor = new KairoSync_Remote_Monitor();
		$this->stock->register();
		$this->orders->register();
		$this->health->register();
		$this->monitor->register();

		if ( is_admin() ) {
			$this->admin = new KairoSync_Admin( $this );
			$this->admin->register();
			$this->review = new KairoSync_Review_Notice();
			$this->review->register();
		}

		// Action Scheduler's data store is ready after init.
		add_action( 'init', array( $this, 'ensure_schedules' ), 30 );
	}

	private function load_files() {
		$dir = KAIROSYNC_DIR . 'includes/';
		require_once $dir . 'class-kairosync-logger.php';
		require_once $dir . 'class-kairosync-settings.php';
		require_once $dir . 'class-kairosync-api-client.php';
		require_once $dir . 'class-kairosync-sync-stock.php';
		require_once $dir . 'class-kairosync-sync-orders.php';
		require_once $dir . 'class-kairosync-health.php';
		require_once $dir . 'class-kairosync-remote-monitor.php';
		require_once $dir . 'class-kairosync-review-notice.php';
		require_once $dir . 'class-kairosync-admin.php';
	}

	public function notice_missing_woocommerce() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'KairoSync for Mirakl needs WooCommerce to be installed and active.', 'kairosync-for-mirakl' ) . '</p></div>';
	}

	/* ---------------- Action Scheduler helpers ---------------- */

	/**
	 * Queues a one-off background job. NOTE: $unique must stay false for hooks that also have a
	 * recurring schedule (stock, prices, orders): Action Scheduler would otherwise treat the pending
	 * recurring action as a duplicate and silently refuse to queue the manual run or the retry.
	 */
	public static function enqueue_async( $hook, array $args, $unique = false ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			return as_enqueue_async_action( $hook, $args, KairoSync_Sync_Stock::GROUP, $unique );
		}
		return 0;
	}

	public static function schedule_single( $timestamp, $hook, array $args, $unique = false ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return as_schedule_single_action( $timestamp, $hook, $args, KairoSync_Sync_Stock::GROUP, $unique );
		}
		return 0;
	}

	/** Recurring jobs per enabled connection (stock and orders). Idempotent. */
	public function ensure_schedules() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$stock_every  = max( 5, (int) KairoSync_Settings::get( 'stock_interval_min' ) ) * MINUTE_IN_SECONDS;
		$orders_every = max( 5, (int) KairoSync_Settings::get( 'orders_interval_min' ) ) * MINUTE_IN_SECONDS;

		foreach ( array_keys( KairoSync_Settings::get_active_connections() ) as $id ) {
			if ( ! as_has_scheduled_action( KairoSync_Sync_Stock::HOOK_STOCK, array( $id ), KairoSync_Sync_Stock::GROUP ) ) {
				as_schedule_recurring_action( time() + 60, $stock_every, KairoSync_Sync_Stock::HOOK_STOCK, array( $id ), KairoSync_Sync_Stock::GROUP );
			}
			if ( ! as_has_scheduled_action( KairoSync_Sync_Orders::HOOK_POLL, array( $id ), KairoSync_Sync_Stock::GROUP ) ) {
				as_schedule_recurring_action( time() + 90, $orders_every, KairoSync_Sync_Orders::HOOK_POLL, array( $id ), KairoSync_Sync_Stock::GROUP );
			}
		}
	}

	/** Removes every recurring job (e.g. intervals changed, connection deleted) and recreates them. */
	public static function reschedule( $connection_ids = null ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			$ids = null === $connection_ids ? array_keys( KairoSync_Settings::get_connections() ) : (array) $connection_ids;
			foreach ( $ids as $id ) {
				as_unschedule_all_actions( KairoSync_Sync_Stock::HOOK_STOCK, array( $id ), KairoSync_Sync_Stock::GROUP );
				as_unschedule_all_actions( KairoSync_Sync_Stock::HOOK_PRICES, array( $id ), KairoSync_Sync_Stock::GROUP );
				as_unschedule_all_actions( KairoSync_Sync_Orders::HOOK_POLL, array( $id ), KairoSync_Sync_Stock::GROUP );
			}
		}
		if ( null !== self::$instance ) {
			self::$instance->ensure_schedules();
		}
	}

	/* ---------------- Lifecycle ---------------- */

	public static function activate() {
		// Nothing heavy: schedules are created on the first request after activation (ensure_schedules).
		add_option( 'kairosync_version', KAIROSYNC_VERSION, '', false );
	}

	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( KairoSync_Sync_Stock::HOOK_STOCK, KairoSync_Sync_Stock::HOOK_PRICES, KairoSync_Sync_Stock::HOOK_CHECK, KairoSync_Sync_Orders::HOOK_POLL, KairoSync_Sync_Orders::HOOK_SHIP, KairoSync_Remote_Monitor::HOOK ) as $hook ) {
				as_unschedule_all_actions( $hook, null, KairoSync_Sync_Stock::GROUP );
			}
		}
		if ( class_exists( 'KairoSync_Remote_Monitor' ) ) {
			KairoSync_Remote_Monitor::stop();
		}
	}
}
