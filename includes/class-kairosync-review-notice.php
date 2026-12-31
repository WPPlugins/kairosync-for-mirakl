<?php
/**
 * Discreet, dismissible WordPress.org review notice.
 * Shown only after the shop has had real successful syncs, never as a popup.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Review_Notice {

	const OPTION_FIRST     = 'kairosync_first_success_at';
	const OPTION_COUNT     = 'kairosync_success_count';
	const META_DISMISSED   = 'kairosync_review_dismissed';
	const META_LATER_UNTIL = 'kairosync_review_later_until';
	const REVIEW_URL       = 'https://wordpress.org/support/plugin/kairosync-for-mirakl/reviews/#new-post';
	const WAIT_DAYS        = 7;
	const LATER_DAYS       = 14;
	const MIN_SUCCESSES    = 3;
	const CAPABILITY       = 'manage_woocommerce';
	const NONCE            = 'kairosync_review_notice';

	public function register() {
		add_action( 'admin_notices', array( $this, 'maybe_render' ) );
		// WooCommerce Admin hides admin_notices; print before its header so the banner stays visible.
		add_action( 'in_admin_header', array( $this, 'maybe_render_wc_admin' ), 5 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_kairosync_review_later', array( $this, 'handle_later' ) );
		add_action( 'admin_post_kairosync_review_dismiss', array( $this, 'handle_dismiss' ) );
	}

	public function assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
		$path   = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::is_allowed_screen( $id, $path ) ) {
			wp_enqueue_style( 'kairosync-admin', KAIROSYNC_URL . 'assets/admin.css', array(), KAIROSYNC_VERSION );
		}
	}

	/** Records a successful stock, price or order sync (no error). */
	public static function record_success( $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$first = (int) get_option( self::OPTION_FIRST, 0 );
		if ( $first <= 0 ) {
			update_option( self::OPTION_FIRST, $now, false );
		}
		update_option( self::OPTION_COUNT, (int) get_option( self::OPTION_COUNT, 0 ) + 1, false );
	}

	/**
	 * Whether the notice is eligible for this user at $now.
	 *
	 * @param int      $user_id User id (0 = current user).
	 * @param int|null $now     Unix timestamp.
	 * @return bool
	 */
	public static function should_show( $user_id = 0, $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$user_id = $user_id ? (int) $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( function_exists( 'current_user_can' ) && ! current_user_can( self::CAPABILITY ) ) {
			return false;
		}
		if ( get_user_meta( $user_id, self::META_DISMISSED, true ) ) {
			return false;
		}
		$later = (int) get_user_meta( $user_id, self::META_LATER_UNTIL, true );
		if ( $later > $now ) {
			return false;
		}
		$first = (int) get_option( self::OPTION_FIRST, 0 );
		if ( $first <= 0 || ( $now - $first ) < ( self::WAIT_DAYS * DAY_IN_SECONDS ) ) {
			return false;
		}
		return (int) get_option( self::OPTION_COUNT, 0 ) >= self::MIN_SUCCESSES;
	}

	/**
	 * Screens where the notice may appear: KairoSync pages only, so the notice never
	 * occupies the rest of the WordPress dashboard.
	 *
	 * @param string      $screen_id Current screen id.
	 * @param string|null $wc_path   wc-admin path query arg; null skips the Home-only check (unit tests).
	 */
	public static function is_allowed_screen( $screen_id, $wc_path = null ) {
		$screen_id = (string) $screen_id;
		if ( '' === $screen_id ) {
			return false;
		}
		unset( $wc_path );
		return false !== strpos( $screen_id, 'kairosync' );
	}

	public static function remind_later( $user_id, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		update_user_meta( (int) $user_id, self::META_LATER_UNTIL, $now + ( self::LATER_DAYS * DAY_IN_SECONDS ) );
	}

	public static function dismiss_forever( $user_id ) {
		update_user_meta( (int) $user_id, self::META_DISMISSED, 1 );
		delete_user_meta( (int) $user_id, self::META_LATER_UNTIL );
	}

	public function maybe_render() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
		if ( 'woocommerce_page_wc-admin' === $id ) {
			return; // Rendered in in_admin_header so WooCommerce Admin does not hide it.
		}
		$this->render_if_eligible( '' );
	}

	/** Visible banner on the WooCommerce Home dashboard (wc-admin swallows admin_notices). */
	public function maybe_render_wc_admin() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
		if ( 'woocommerce_page_wc-admin' !== $id ) {
			return;
		}
		$this->render_if_eligible( ' kairosync-review-notice-wcadmin' );
	}

	private function render_if_eligible( $extra_class ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
		$path   = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! self::is_allowed_screen( $id, $path ) || ! self::should_show() ) {
			return;
		}
		$later_url   = wp_nonce_url( admin_url( 'admin-post.php?action=kairosync_review_later' ), self::NONCE );
		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=kairosync_review_dismiss' ), self::NONCE );
		// On wc-admin, omit the core "notice" class: WordPress relocates .notice nodes into a hidden wrapper.
		$classes = ( false !== strpos( $extra_class, 'wcadmin' ) ) ? 'kairosync-review-notice' . $extra_class : 'notice notice-info kairosync-review-notice' . $extra_class;
		echo '<div class="' . esc_attr( $classes ) . '"><p>';
		echo esc_html__( 'If KairoSync is helping you keep Mirakl stock in sync, a short review on WordPress.org helps other shops find it.', 'kairosync-for-mirakl' );
		echo '</p><p>';
		printf(
			'<a class="button button-primary" href="%s" target="_blank" rel="noopener noreferrer">%s</a> ',
			esc_url( self::REVIEW_URL ),
			esc_html__( 'Leave a review', 'kairosync-for-mirakl' )
		);
		printf( '<a class="button" href="%s">%s</a> ', esc_url( $later_url ), esc_html__( 'Remind me later', 'kairosync-for-mirakl' ) );
		printf( '<a class="button" href="%s">%s</a>', esc_url( $dismiss_url ), esc_html__( 'Do not show again', 'kairosync-for-mirakl' ) );
		echo '</p></div>';
	}

	public function handle_later() {
		$this->guard();
		self::remind_later( get_current_user_id() );
		$this->redirect_back();
	}

	public function handle_dismiss() {
		$this->guard();
		self::dismiss_forever( get_current_user_id() );
		$this->redirect_back();
	}

	private function guard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'kairosync-for-mirakl' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
	}

	private function redirect_back() {
		$fallback = admin_url( 'admin.php?page=kairosync' );
		$target   = wp_get_referer() ? wp_get_referer() : $fallback;
		wp_safe_redirect( $target );
		exit;
	}
}
