<?php
/**
 * Admin UI: WooCommerce > KairoSync (connections, settings, logs, plan) + order box.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Admin {

	const PAGE       = 'kairosync';
	const CAPABILITY = 'manage_woocommerce';
	const NONCE      = 'kairosync_admin';

	/** @var KairoSync_Plugin */
	private $plugin;

	public function __construct( KairoSync_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_kairosync_save_connection', array( $this, 'handle_save_connection' ) );
		add_action( 'admin_post_kairosync_delete_connection', array( $this, 'handle_delete_connection' ) );
		add_action( 'admin_post_kairosync_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_kairosync_run_sync', array( $this, 'handle_run_sync' ) );
		add_action( 'admin_post_kairosync_simulate_stock', array( $this, 'handle_simulate_stock' ) );
		add_action( 'admin_post_kairosync_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'wp_ajax_kairosync_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_kairosync_simulate_stock', array( $this, 'ajax_simulate_stock' ) );

		// Order screen (works with HPOS and legacy storage).
		add_action( 'add_meta_boxes', array( $this, 'add_order_meta_box' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order_meta_box' ), 40 );
		add_filter( 'woocommerce_order_actions', array( $this, 'order_actions' ) );
		add_action( 'woocommerce_order_action_kairosync_accept', array( $this, 'order_action_accept' ) );
		add_action( 'woocommerce_order_action_kairosync_ship', array( $this, 'order_action_ship' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Menu & assets                                                       */
	/* ------------------------------------------------------------------ */

	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'KairoSync for Mirakl', 'kairosync-for-mirakl' ),
			__( 'KairoSync', 'kairosync-for-mirakl' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	public function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'kairosync-admin', KAIROSYNC_URL . 'assets/admin.css', array(), KAIROSYNC_VERSION );
		wp_enqueue_script( 'kairosync-admin', KAIROSYNC_URL . 'assets/admin.js', array(), KAIROSYNC_VERSION, true );
		wp_localize_script(
			'kairosync-admin',
			'kairosyncAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => array(
					'testing'    => __( 'Testing…', 'kairosync-for-mirakl' ),
					'simulating' => __( 'Simulating…', 'kairosync-for-mirakl' ),
					'error'      => __( 'Unexpected error while testing the connection.', 'kairosync-for-mirakl' ),
					'simError'   => __( 'Unexpected error while simulating the stock sync.', 'kairosync-for-mirakl' ),
					'empty'      => __( 'Nothing to send: no published products with SKU and a usable stock.', 'kairosync-for-mirakl' ),
					'sku'        => __( 'SKU', 'kairosync-for-mirakl' ),
					'name'       => __( 'Product', 'kairosync-for-mirakl' ),
					'stockWc'    => __( 'WooCommerce stock', 'kairosync-for-mirakl' ),
					'stockCalc'  => __( 'Stock after safety buffer', 'kairosync-for-mirakl' ),
					'price'      => __( 'Price that would be sent', 'kairosync-for-mirakl' ),
					'warnings'   => __( 'Catalog warnings (nothing was sent to Mirakl)', 'kairosync-for-mirakl' ),
					'emptySku'   => __( 'Empty SKU', 'kairosync-for-mirakl' ),
					'dupSku'     => __( 'Duplicate SKU', 'kairosync-for-mirakl' ),
					'grouped'    => __( 'Grouped parent skipped', 'kairosync-for-mirakl' ),
					'groupedChild' => __( 'Grouped child without SKU', 'kairosync-for-mirakl' ),
				),
				'presets' => KairoSync_Settings::operator_presets(),
			)
		);
	}

	/** Admin URL of a KairoSync tab (also used by add-ons). */
	public static function tab_url( $tab = 'connections', array $extra = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $extra ), admin_url( 'admin.php' ) );
	}

	private function url( $tab = 'connections', array $extra = array() ) {
		return self::tab_url( $tab, $extra );
	}

	/* ------------------------------------------------------------------ */
	/* Notices                                                             */
	/* ------------------------------------------------------------------ */

	/** Queues a notice shown at the top of the next KairoSync page load (also used by add-ons). */
	public static function add_notice( $type, $message ) {
		set_transient( 'kairosync_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 60 );
	}

	private function flash( $type, $message ) {
		self::add_notice( $type, $message );
	}

	private function redirect( $tab, $extra = array() ) {
		wp_safe_redirect( $this->url( $tab, $extra ) );
		exit;
	}

	private function guard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'kairosync-for-mirakl' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connections'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'connections'  => __( 'Marketplaces', 'kairosync-for-mirakl' ),
			'settings'     => __( 'Settings', 'kairosync-for-mirakl' ),
			'diagnostics'  => __( 'Diagnostics', 'kairosync-for-mirakl' ),
			'logs'         => __( 'Log', 'kairosync-for-mirakl' ),
		);
		/**
		 * Lets add-ons register extra settings tabs (slug => label). Render them with the
		 * 'kairosync_render_tab_{slug}' action.
		 */
		$tabs = (array) apply_filters( 'kairosync_admin_tabs', $tabs );
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'connections';
		}

		echo '<div class="wrap kairosync-wrap"><h1>' . esc_html__( 'KairoSync for Mirakl', 'kairosync-for-mirakl' ) . '</h1>';

		$notice = get_transient( 'kairosync_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'kairosync_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( 'error' === $notice['type'] ? 'error' : 'success' ), esc_html( $notice['message'] ) );
		}

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( $this->url( $key ) ), $key === $tab ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		$method = 'render_tab_' . $tab;
		if ( method_exists( $this, $method ) ) {
			$this->$method();
		} else {
			do_action( 'kairosync_render_tab_' . $tab );
		}
		echo '</div>';
	}

	private function render_tab_connections() {
		$connections = KairoSync_Settings::get_connections();
		$edit_id     = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$editing     = ( '' !== $edit_id && isset( $connections[ $edit_id ] ) ) ? $connections[ $edit_id ] : null;

		echo '<h2>' . esc_html__( 'Connected marketplaces', 'kairosync-for-mirakl' ) . '</h2>';
		if ( ! $connections ) {
			echo '<p>' . esc_html__( 'No marketplace connected yet. Add one below.', 'kairosync-for-mirakl' ) . '</p>';
		} else {
			echo '<table class="widefat striped kairosync-table"><thead><tr>';
			foreach ( array( __( 'Marketplace', 'kairosync-for-mirakl' ), __( 'Base URL', 'kairosync-for-mirakl' ), 'shop_id', __( 'API key', 'kairosync-for-mirakl' ), __( 'Status', 'kairosync-for-mirakl' ), __( 'Sync health', 'kairosync-for-mirakl' ), __( 'Actions', 'kairosync-for-mirakl' ) ) as $h ) {
				echo '<th>' . esc_html( $h ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $connections as $id => $c ) {
				echo '<tr>';
				echo '<td><strong>' . esc_html( $c['label'] ) . '</strong></td>';
				echo '<td>' . esc_html( $c['base_url'] ) . '</td>';
				echo '<td>' . esc_html( $c['shop_id'] ? $c['shop_id'] : '—' ) . '</td>';
				echo '<td><code>' . esc_html( KairoSync_Settings::mask_key( $c['api_key'] ) ) . '</code></td>';
				echo '<td>' . ( empty( $c['enabled'] ) ? esc_html__( 'Paused', 'kairosync-for-mirakl' ) : esc_html__( 'Active', 'kairosync-for-mirakl' ) ) . '</td>';
				echo '<td>' . $this->health_cell( $id, $c ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside health_cell().
				echo '<td>';
				echo '<button type="button" class="button kairosync-test-saved" data-connection="' . esc_attr( $id ) . '">' . esc_html__( 'Test connection and permissions', 'kairosync-for-mirakl' ) . '</button> ';
				echo '<a class="button" href="' . esc_url( $this->url( 'connections', array( 'edit' => $id ) ) ) . '">' . esc_html__( 'Edit', 'kairosync-for-mirakl' ) . '</a> ';
				echo $this->action_button( 'kairosync_run_sync', __( 'Sync stock now', 'kairosync-for-mirakl' ), array( 'job' => 'stock', 'connection_id' => $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo $this->action_button( 'kairosync_run_sync', __( 'Sync prices now', 'kairosync-for-mirakl' ), array( 'job' => 'prices', 'connection_id' => $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo $this->action_button( 'kairosync_run_sync', __( 'Fetch orders now', 'kairosync-for-mirakl' ), array( 'job' => 'orders', 'connection_id' => $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo $this->action_button( 'kairosync_delete_connection', __( 'Delete', 'kairosync-for-mirakl' ), array( 'connection_id' => $id ), true ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<div class="kairosync-result" data-for="' . esc_attr( $id ) . '"></div>';
				echo '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'Manual syncs are queued and run in the background within about a minute (Action Scheduler).', 'kairosync-for-mirakl' ) . '</p>';
		}

		echo '<h2>' . esc_html( $editing ? __( 'Edit marketplace', 'kairosync-for-mirakl' ) : __( 'Add marketplace', 'kairosync-for-mirakl' ) ) . '</h2>';

		$v = wp_parse_args(
			$editing ? $editing : array(),
			array(
				'marketplace'          => 'custom',
				'label'                => '',
				'base_url'             => '',
				'api_key'              => '',
				'shop_id'              => '',
				'enabled'              => 1,
				'price_adjust_percent' => 0,
			)
		);
		$presets = KairoSync_Settings::operator_presets();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="kairosync-connection-form" class="kairosync-form">
			<input type="hidden" name="action" value="kairosync_save_connection" />
			<input type="hidden" name="connection_id" value="<?php echo esc_attr( $editing ? $editing['id'] : '' ); ?>" />
			<?php wp_nonce_field( self::NONCE ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="ks-marketplace"><?php esc_html_e( 'Mirakl operator (preset)', 'kairosync-for-mirakl' ); ?></label></th>
					<td>
						<select name="marketplace" id="ks-marketplace">
							<?php foreach ( $presets as $slug => $preset ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" data-url="<?php echo esc_attr( $preset['url'] ); ?>" data-label="<?php echo esc_attr( $preset['label'] ); ?>" <?php selected( $v['marketplace'], $slug ); ?>><?php echo esc_html( $preset['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Optional. Choosing an operator fills the name and a commonly used production URL. You can always edit the URL (sandbox, pre-production or a different subdomain).', 'kairosync-for-mirakl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="ks-label"><?php esc_html_e( 'Name (optional)', 'kairosync-for-mirakl' ); ?></label></th>
					<td><input type="text" class="regular-text" name="label" id="ks-label" value="<?php echo esc_attr( $v['label'] ); ?>" /></td>
				</tr>
				<tr>
					<th><label for="ks-base-url"><?php esc_html_e( 'Base URL', 'kairosync-for-mirakl' ); ?></label></th>
					<td>
						<input type="url" class="regular-text" name="base_url" id="ks-base-url" placeholder="https://your-marketplace.mirakl.net" value="<?php echo esc_attr( $v['base_url'] ); ?>" required />
						<p class="description"><?php esc_html_e( 'The API URL and key are provided by the marketplace in your seller account (Mirakl back office).', 'kairosync-for-mirakl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="ks-api-key"><?php esc_html_e( 'API key', 'kairosync-for-mirakl' ); ?></label></th>
					<td>
						<input type="password" class="regular-text" name="api_key" id="ks-api-key" autocomplete="off" value="" placeholder="<?php echo esc_attr( $editing ? KairoSync_Settings::mask_key( $v['api_key'] ) : '' ); ?>" <?php echo $editing ? '' : 'required'; ?> />
						<?php if ( $editing ) : ?>
							<p class="description"><?php esc_html_e( 'Leave empty to keep the saved key.', 'kairosync-for-mirakl' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th><label for="ks-shop-id">shop_id</label></th>
					<td>
						<input type="text" class="regular-text" name="shop_id" id="ks-shop-id" value="<?php echo esc_attr( $v['shop_id'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Optional but recommended if your key can access several shops: it prevents writing stock to the wrong shop.', 'kairosync-for-mirakl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Price adjustment (%)', 'kairosync-for-mirakl' ); ?></th>
					<td>
						<input type="number" step="0.1" name="price_adjust_percent" value="<?php echo esc_attr( $v['price_adjust_percent'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Applied to the prices sent to this marketplace (e.g. 12 to cover its commission).', 'kairosync-for-mirakl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Active', 'kairosync-for-mirakl' ); ?></th>
					<td><label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $v['enabled'] ) ); ?> /> <?php esc_html_e( 'Sync this marketplace automatically', 'kairosync-for-mirakl' ); ?></label></td>
				</tr>
			</table>
			<p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save marketplace', 'kairosync-for-mirakl' ); ?></button>
				<button type="button" class="button" id="kairosync-test-form"><?php esc_html_e( 'Test connection and permissions', 'kairosync-for-mirakl' ); ?></button>
			</p>
			<div class="kairosync-result" data-for="form"></div>
		</form>
		<?php
	}

	private function action_button( $action, $label, array $fields, $danger = false ) {
		$html = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="kairosync-inline">';
		$html .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		foreach ( $fields as $k => $val ) {
			$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $val ) . '" />';
		}
		$html .= wp_nonce_field( self::NONCE, '_wpnonce', true, false );
		$onclick = $danger ? ' onclick="return confirm(\'' . esc_js( __( 'Delete this marketplace connection?', 'kairosync-for-mirakl' ) ) . '\');"' : '';
		$html .= '<button type="submit" class="button' . ( $danger ? ' button-link-delete' : '' ) . '"' . $onclick . '>' . esc_html( $label ) . '</button></form> ';
		return $html;
	}

	private function render_tab_settings() {
		$s = KairoSync_Settings::get_settings();
		?>
		<h2><?php esc_html_e( 'Synchronisation settings', 'kairosync-for-mirakl' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="kairosync_save_settings" />
			<?php wp_nonce_field( self::NONCE ); ?>
			<table class="form-table" role="presentation">
				<tr><th><?php esc_html_e( 'Stock sync every (minutes)', 'kairosync-for-mirakl' ); ?></th>
					<td><input type="number" min="5" name="stock_interval_min" value="<?php echo esc_attr( $s['stock_interval_min'] ); ?>" /></td></tr>
				<tr><th><?php esc_html_e( 'Orders check every (minutes)', 'kairosync-for-mirakl' ); ?></th>
					<td><input type="number" min="5" name="orders_interval_min" value="<?php echo esc_attr( $s['orders_interval_min'] ); ?>" /></td></tr>
				<tr><th><?php esc_html_e( 'Safety stock', 'kairosync-for-mirakl' ); ?></th>
					<td><input type="number" min="0" name="stock_buffer" value="<?php echo esc_attr( $s['stock_buffer'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Units kept back from every product to avoid overselling.', 'kairosync-for-mirakl' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Send prices too', 'kairosync-for-mirakl' ); ?></th>
					<td><label><input type="checkbox" name="sync_prices" value="1" <?php checked( ! empty( $s['sync_prices'] ) ); ?> /> <?php esc_html_e( 'Send WooCommerce prices (PRI01) after every stock sync', 'kairosync-for-mirakl' ); ?></label></td></tr>
				<tr><th><?php esc_html_e( 'Auto-accept orders', 'kairosync-for-mirakl' ); ?></th>
					<td><label><input type="checkbox" name="auto_accept" value="1" <?php checked( ! empty( $s['auto_accept'] ) ); ?> /> <?php esc_html_e( 'Accept orders automatically when every SKU exists in WooCommerce and has stock', 'kairosync-for-mirakl' ); ?></label>
					<p class="description"><?php esc_html_e( 'Without this, accept each order manually from the WooCommerce order screen (Order actions).', 'kairosync-for-mirakl' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Send tracking automatically', 'kairosync-for-mirakl' ); ?></th>
					<td><label><input type="checkbox" name="auto_tracking" value="1" <?php checked( ! empty( $s['auto_tracking'] ) ); ?> /> <?php esc_html_e( 'When the WooCommerce order is marked Completed, send tracking and confirm the shipment', 'kairosync-for-mirakl' ); ?></label></td></tr>
				<tr><th><?php esc_html_e( 'Default carrier code', 'kairosync-for-mirakl' ); ?></th>
					<td><input type="text" name="default_carrier_code" value="<?php echo esc_attr( $s['default_carrier_code'] ); ?>" placeholder="CORREOS" />
					<input type="text" name="default_carrier_name" value="<?php echo esc_attr( $s['default_carrier_name'] ); ?>" placeholder="Correos" />
					<p class="description"><?php esc_html_e( 'Used when an order has no carrier. The carrier code must exist in your marketplace.', 'kairosync-for-mirakl' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Sync failure emails', 'kairosync-for-mirakl' ); ?></th>
					<td>
						<input type="hidden" name="health_alerts_enabled" value="0" />
						<label><input type="checkbox" name="health_alerts_enabled" value="1" <?php checked( ! empty( $s['health_alerts_enabled'] ) ); ?> /> <?php esc_html_e( 'Email the site administrator when automatic sync keeps failing', 'kairosync-for-mirakl' ); ?></label>
						<p class="description"><?php esc_html_e( 'Default: on. Emails are sent at most once every 6 hours per marketplace and stop when sync recovers.', 'kairosync-for-mirakl' ); ?></p>
					</td></tr>
				<tr><th><label for="ks-health-email"><?php esc_html_e( 'Alert email recipient', 'kairosync-for-mirakl' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" name="health_alert_email" id="ks-health-email" value="<?php echo esc_attr( $s['health_alert_email'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'admin_email' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Leave empty to use the site admin email.', 'kairosync-for-mirakl' ); ?></p>
					</td></tr>
				<tr><th><label for="ks-health-threshold"><?php esc_html_e( 'Failures before alert', 'kairosync-for-mirakl' ); ?></label></th>
					<td>
						<input type="number" min="1" max="20" name="health_failure_threshold" id="ks-health-threshold" value="<?php echo esc_attr( $s['health_failure_threshold'] ); ?>" />
						<p class="description"><?php esc_html_e( 'How many consecutive sync failures trigger the admin notice and email. Default: 3.', 'kairosync-for-mirakl' ); ?></p>
					</td></tr>
				<tr><th><?php esc_html_e( 'External downtime monitor', 'kairosync-for-mirakl' ); ?></th>
					<td>
						<input type="hidden" name="remote_monitor_enabled" value="0" />
						<label><input type="checkbox" name="remote_monitor_enabled" value="1" <?php checked( ! empty( $s['remote_monitor_enabled'] ) ); ?> /> <?php esc_html_e( 'Also alert me if WordPress or WP-Cron stops completely', 'kairosync-for-mirakl' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off by default. If you enable it, this site contacts the KairoSync monitoring service with the site URL, plugin version, heartbeat time, the alert email, and the monitor site identifier, secret and request signature. No Mirakl API keys, orders, products or customer data are sent. Local notices and emails keep working without this option. After the site proves ownership, the monitoring service emails a confirmation link; only that link can verify the address.', 'kairosync-for-mirakl' ); ?></p>
						<?php
						$mon = KairoSync_Remote_Monitor::state();
						if ( ! empty( $s['remote_monitor_enabled'] ) ) {
							if ( empty( $mon['email_verified'] ) ) {
								echo '<p class="description">' . esc_html__( 'Waiting for email confirmation. Check the alert inbox.', 'kairosync-for-mirakl' ) . '</p>';
							} else {
								echo '<p class="description">' . esc_html__( 'Alert email confirmed. External monitoring is active.', 'kairosync-for-mirakl' ) . '</p>';
							}
							if ( isset( $mon['mail_configured'] ) && empty( $mon['mail_configured'] ) ) {
								echo '<p class="description">' . esc_html__( 'The monitoring service cannot send downtime emails until its mail provider is configured. Local alerts still work.', 'kairosync-for-mirakl' ) . '</p>';
							}
						}
						?>
					</td></tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	private function render_tab_diagnostics() {
		$connections = KairoSync_Settings::get_connections();
		$preview     = get_transient( 'kairosync_preview_' . get_current_user_id() );
		if ( $preview ) {
			delete_transient( 'kairosync_preview_' . get_current_user_id() );
		}

		echo '<h2>' . esc_html__( 'Simulate stock sync', 'kairosync-for-mirakl' ) . '</h2>';
		echo '<p>' . esc_html__( 'Read-only preview of the SKUs, quantities and prices that a real sync would send. Nothing is posted to Mirakl (STO01 is not called).', 'kairosync-for-mirakl' ) . '</p>';

		if ( ! $connections ) {
			echo '<p>' . esc_html__( 'Connect a marketplace first, then run the simulation.', 'kairosync-for-mirakl' ) . '</p>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="kairosync-simulate-form" class="kairosync-form">';
		echo '<input type="hidden" name="action" value="kairosync_simulate_stock" />';
		wp_nonce_field( self::NONCE );
		echo '<p><label for="ks-simulate-connection">' . esc_html__( 'Marketplace', 'kairosync-for-mirakl' ) . '</label> ';
		echo '<select name="connection_id" id="ks-simulate-connection">';
		foreach ( $connections as $id => $c ) {
			printf( '<option value="%s">%s</option>', esc_attr( $id ), esc_html( $c['label'] ) );
		}
		echo '</select> ';
		echo '<button type="submit" class="button button-primary" id="kairosync-simulate-stock">' . esc_html__( 'Simulate stock sync', 'kairosync-for-mirakl' ) . '</button></p>';
		echo '</form>';
		echo '<div class="kairosync-result" data-for="simulate" id="kairosync-simulate-result">';
		if ( is_array( $preview ) ) {
			$this->render_preview_table( $preview );
		}
		echo '</div>';
	}

	/** Compact dry-run table (already escaped). */
	private function render_preview_table( array $preview ) {
		$rows = isset( $preview['rows'] ) && is_array( $preview['rows'] ) ? $preview['rows'] : array();
		$this->render_preview_warnings( $preview );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing to send: no published products with SKU and a usable stock.', 'kairosync-for-mirakl' ) . '</p>';
			return;
		}
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: number of SKUs that would be sent, 2: safety stock */
					__( 'This simulation would send %1$d SKU(s). Safety stock: %2$d. No data was sent to Mirakl.', 'kairosync-for-mirakl' ),
					(int) $preview['total'],
					(int) $preview['buffer']
				)
			)
		);
		if ( (int) $preview['total'] > count( $rows ) ) {
			echo '<p class="description">' . esc_html__( 'The table shows at most 20 rows.', 'kairosync-for-mirakl' ) . '</p>';
		}
		echo '<table class="widefat striped kairosync-table kairosync-preview"><thead><tr>';
		foreach ( array( __( 'SKU', 'kairosync-for-mirakl' ), __( 'Product', 'kairosync-for-mirakl' ), __( 'WooCommerce stock', 'kairosync-for-mirakl' ), __( 'Stock after safety buffer', 'kairosync-for-mirakl' ), __( 'Price that would be sent', 'kairosync-for-mirakl' ) ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			printf(
				'<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $row['sku'] ),
				esc_html( $row['name'] ),
				esc_html( (string) $row['stock_wc'] ),
				esc_html( (string) $row['stock_calculated'] ),
				esc_html( '' !== $row['price'] ? $row['price'] : '—' )
			);
		}
		echo '</tbody></table>';
	}

	private function render_preview_warnings( array $preview ) {
		$warnings = isset( $preview['warnings'] ) && is_array( $preview['warnings'] ) ? $preview['warnings'] : array();
		$blocks   = array(
			'empty_sku'               => __( 'Products or variations with an empty SKU (skipped)', 'kairosync-for-mirakl' ),
			'duplicate_sku'           => __( 'Duplicate SKUs (only the first product is sent)', 'kairosync-for-mirakl' ),
			'grouped_parents'         => __( 'Grouped parents skipped (children with a SKU are synced)', 'kairosync-for-mirakl' ),
			'grouped_children_no_sku' => __( 'Grouped child products without a SKU', 'kairosync-for-mirakl' ),
		);
		$any = false;
		foreach ( $blocks as $key => $label ) {
			if ( ! empty( $warnings[ $key ] ) ) {
				$any = true;
				break;
			}
		}
		if ( ! $any ) {
			return;
		}
		echo '<div class="notice notice-warning inline kairosync-catalog-warnings"><p><strong>' . esc_html__( 'Catalog warnings (nothing was sent to Mirakl)', 'kairosync-for-mirakl' ) . '</strong></p><ul>';
		foreach ( $blocks as $key => $label ) {
			if ( empty( $warnings[ $key ] ) || ! is_array( $warnings[ $key ] ) ) {
				continue;
			}
			echo '<li>' . esc_html( $label ) . ': ';
			$bits = array();
			foreach ( array_slice( $warnings[ $key ], 0, 12 ) as $row ) {
				if ( ! empty( $row['sku'] ) ) {
					$bits[] = $row['sku'] . ( ! empty( $row['name'] ) ? ' (' . $row['name'] . ')' : '' );
				} else {
					$bits[] = ! empty( $row['name'] ) ? $row['name'] : ( '#' . ( isset( $row['id'] ) ? $row['id'] : '' ) );
				}
			}
			echo esc_html( implode( ', ', $bits ) );
			if ( count( $warnings[ $key ] ) > 12 ) {
				echo ' …';
			}
			echo '</li>';
		}
		echo '</ul></div>';
	}

	private function health_cell( $id, array $connection ) {
		if ( empty( $connection['enabled'] ) ) {
			return esc_html__( 'Paused', 'kairosync-for-mirakl' );
		}
		$issues = KairoSync_Health::issues_for( $id );
		if ( ! $issues ) {
			$row  = KairoSync_Health::get( $id );
			$last = 0;
			foreach ( KairoSync_Health::JOBS as $job ) {
				$last = max( $last, (int) $row['jobs'][ $job ]['last_success_at'] );
			}
			if ( $last > 0 ) {
				return esc_html(
					sprintf(
						/* translators: %s: date and time */
						__( 'OK · last success %s', 'kairosync-for-mirakl' ),
						wp_date( 'Y-m-d H:i', $last )
					)
				);
			}
			return esc_html__( 'Waiting for the first automatic sync', 'kairosync-for-mirakl' );
		}
		$explain = KairoSync_Health::explain( $issues[0]['category'], $issues[0]['http_status'] );
		return '<span class="ks-fail">' . esc_html( $explain['cause'] ) . '</span>';
	}

	private function render_tab_logs() {
		$entries = KairoSync_Logger::get_recent( 100 );
		echo '<h2>' . esc_html__( 'Recent activity', 'kairosync-for-mirakl' ) . '</h2>';
		echo $this->action_button( 'kairosync_clear_log', __( 'Clear log', 'kairosync-for-mirakl' ), array() ); // phpcs:ignore WordPress.Security.EscapeOutput
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'Nothing logged yet.', 'kairosync-for-mirakl' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped kairosync-table"><thead><tr>';
		foreach ( array( __( 'Date', 'kairosync-for-mirakl' ), __( 'Level', 'kairosync-for-mirakl' ), __( 'Marketplace', 'kairosync-for-mirakl' ), __( 'Endpoint', 'kairosync-for-mirakl' ), __( 'Reference', 'kairosync-for-mirakl' ), __( 'Message', 'kairosync-for-mirakl' ) ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $e ) {
			$ref = array();
			if ( $e['import_id'] ) {
				$ref[] = 'import #' . $e['import_id'];
			}
			if ( $e['order_id'] ) {
				$ref[] = 'order ' . $e['order_id'];
			}
			if ( $e['http_status'] ) {
				$ref[] = 'HTTP ' . $e['http_status'];
			}
			printf(
				'<tr class="kairosync-%1$s"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td><code>%5$s</code></td><td>%6$s</td><td>%7$s</td></tr>',
				esc_attr( $e['level'] ),
				esc_html( wp_date( 'Y-m-d H:i:s', (int) $e['ts'] ) ),
				esc_html( strtoupper( $e['level'] ) ),
				esc_html( $e['connection'] ),
				esc_html( $e['endpoint'] ),
				esc_html( implode( ' · ', $ref ) ),
				esc_html( $e['message'] )
			);
		}
		echo '</tbody></table>';
	}


	/* ------------------------------------------------------------------ */
	/* Handlers                                                            */
	/* ------------------------------------------------------------------ */

	/** Reads only the connection fields this plugin owns. */
	private function posted_connection() {
		$this->guard();
		$keys = array( 'marketplace', 'label', 'base_url', 'api_key', 'shop_id', 'enabled', 'price_adjust_percent' );
		$out  = array();
		foreach ( $keys as $key ) {
			if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() already checked the nonce.
				$out[ $key ] = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- sanitized in save_connection().
			}
		}
		return $out;
	}

	/** Reads only the settings fields this plugin owns. */
	private function posted_settings() {
		$this->guard();
		$keys = array(
			'auto_accept',
			'stock_buffer',
			'stock_interval_min',
			'orders_interval_min',
			'sync_prices',
			'default_carrier_code',
			'default_carrier_name',
			'auto_tracking',
			'health_alerts_enabled',
			'health_alert_email',
			'health_failure_threshold',
			'remote_monitor_enabled',
		);
		$out = array();
		foreach ( $keys as $key ) {
			if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() already checked the nonce.
				$out[ $key ] = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- sanitized in sanitize_settings().
			}
		}
		return $out;
	}

	public function handle_save_connection() {
		$this->guard();
		$id  = isset( $_POST['connection_id'] ) ? sanitize_key( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() already checked the nonce.
		$res = KairoSync_Settings::save_connection( $this->posted_connection(), $id );
		if ( is_wp_error( $res ) ) {
			$this->flash( 'error', $res->get_error_message() );
			$this->redirect( 'connections', $id ? array( 'edit' => $id ) : array() );
		}
		KairoSync_Plugin::reschedule( array( $res ) );
		$this->flash( 'success', __( 'Marketplace saved. Use "Test connection and permissions" to verify it.', 'kairosync-for-mirakl' ) );
		$this->redirect( 'connections' );
	}

	public function handle_delete_connection() {
		$this->guard();
		$id = isset( $_POST['connection_id'] ) ? sanitize_key( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() already checked the nonce.
		KairoSync_Plugin::reschedule( array( $id ) ); // Unschedules (connection still listed) ...
		KairoSync_Settings::delete_connection( $id );
		if ( function_exists( 'as_unschedule_all_actions' ) ) { // ... and make sure nothing is recreated.
			as_unschedule_all_actions( KairoSync_Sync_Stock::HOOK_STOCK, array( $id ), KairoSync_Sync_Stock::GROUP );
			as_unschedule_all_actions( KairoSync_Sync_Orders::HOOK_POLL, array( $id ), KairoSync_Sync_Stock::GROUP );
		}
		$this->flash( 'success', __( 'Marketplace deleted.', 'kairosync-for-mirakl' ) );
		$this->redirect( 'connections' );
	}

	public function handle_save_settings() {
		$this->guard();
		KairoSync_Settings::save_settings( $this->posted_settings() );
		KairoSync_Remote_Monitor::sync_from_settings();
		KairoSync_Plugin::reschedule();
		$this->flash( 'success', __( 'Settings saved.', 'kairosync-for-mirakl' ) );
		$this->redirect( 'settings' );
	}

	public function handle_run_sync() {
		$this->guard();
		$id  = isset( $_POST['connection_id'] ) ? sanitize_key( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() already checked the nonce.
		$job = isset( $_POST['job'] ) ? sanitize_key( wp_unslash( $_POST['job'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() already checked the nonce.
		$map = array(
			'stock'  => KairoSync_Sync_Stock::HOOK_STOCK,
			'prices' => KairoSync_Sync_Stock::HOOK_PRICES,
			'orders' => KairoSync_Sync_Orders::HOOK_POLL,
		);
		if ( ! KairoSync_Settings::get_connection( $id ) || ! isset( $map[ $job ] ) ) {
			$this->flash( 'error', __( 'Unknown marketplace or job.', 'kairosync-for-mirakl' ) );
		} else {
			KairoSync_Plugin::enqueue_async( $map[ $job ], array( $id ) );
			$this->flash( 'success', __( 'Sync queued. Check the Log tab in a minute.', 'kairosync-for-mirakl' ) );
		}
		$this->redirect( 'connections' );
	}

	public function handle_simulate_stock() {
		$this->guard();
		$id   = isset( $_POST['connection_id'] ) ? sanitize_key( wp_unslash( $_POST['connection_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() already checked the nonce.
		$conn = KairoSync_Settings::get_connection( $id );
		if ( ! $conn ) {
			$this->flash( 'error', __( 'Unknown marketplace or job.', 'kairosync-for-mirakl' ) );
			$this->redirect( 'diagnostics' );
		}
		$preview = $this->plugin->stock->preview_stock( $conn );
		set_transient( 'kairosync_preview_' . get_current_user_id(), $preview, 120 );
		$this->redirect( 'diagnostics' );
	}

	public function handle_clear_log() {
		$this->guard();
		KairoSync_Logger::clear();
		$this->redirect( 'logs' );
	}

	/** AJAX: test either a saved connection or the (unsaved) form values. */
	public function ajax_test_connection() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'kairosync-for-mirakl' ) ), 403 );
		}
		$id   = isset( $_POST['connection_id'] ) ? sanitize_key( wp_unslash( $_POST['connection_id'] ) ) : '';
		$conn = $id ? KairoSync_Settings::get_connection( $id ) : null;
		if ( ! $conn ) {
			$conn = array(
				'base_url' => isset( $_POST['base_url'] ) ? esc_url_raw( wp_unslash( $_POST['base_url'] ) ) : '',
				'api_key'  => isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '',
				'shop_id'  => isset( $_POST['shop_id'] ) ? sanitize_text_field( wp_unslash( $_POST['shop_id'] ) ) : '',
			);
			// Editing an existing connection with an empty key field: reuse the stored key.
			$existing = isset( $_POST['edit_id'] ) ? KairoSync_Settings::get_connection( sanitize_key( wp_unslash( $_POST['edit_id'] ) ) ) : null;
			if ( '' === $conn['api_key'] && $existing ) {
				$conn['api_key'] = $existing['api_key'];
			}
		}
		$client = new KairoSync_API_Client( $conn );
		$result = $client->test_connection();
		KairoSync_Logger::log(
			$result['ok'] ? 'info' : 'warning',
			__( 'Connection test:', 'kairosync-for-mirakl' ) . ' ' . $result['message'],
			array( 'connection' => $id, 'endpoint' => 'GET /api/account' )
		);
		wp_send_json_success( $result );
	}

	/** AJAX dry-run: same read-only preview as the Diagnostics form. Never calls STO01. */
	public function ajax_simulate_stock() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'kairosync-for-mirakl' ) ), 403 );
		}
		$id   = isset( $_POST['connection_id'] ) ? sanitize_key( wp_unslash( $_POST['connection_id'] ) ) : '';
		$conn = KairoSync_Settings::get_connection( $id );
		if ( ! $conn ) {
			wp_send_json_error( array( 'message' => __( 'Unknown marketplace or job.', 'kairosync-for-mirakl' ) ), 400 );
		}
		wp_send_json_success( $this->plugin->stock->preview_stock( $conn ) );
	}

	/* ------------------------------------------------------------------ */
	/* Order screen                                                        */
	/* ------------------------------------------------------------------ */

	private function order_from_screen_object( $post_or_order ) {
		if ( $post_or_order instanceof WC_Order ) {
			return $post_or_order;
		}
		$id = is_object( $post_or_order ) && isset( $post_or_order->ID ) ? $post_or_order->ID : 0;
		return $id ? wc_get_order( $id ) : false;
	}

	public function add_order_meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'kairosync_order', __( 'KairoSync / Marketplace', 'kairosync-for-mirakl' ), array( $this, 'render_order_meta_box' ), $screen, 'side', 'default' );
	}

	public function render_order_meta_box( $post_or_order ) {
		$order = $this->order_from_screen_object( $post_or_order );
		if ( ! $order || '' === (string) $order->get_meta( KairoSync_Sync_Orders::META_ORDER_ID ) ) {
			echo '<p>' . esc_html__( 'Not a marketplace order.', 'kairosync-for-mirakl' ) . '</p>';
			return;
		}
		wp_nonce_field( 'kairosync_order_box', 'kairosync_order_nonce' );
		$data = $this->plugin->orders->get_tracking_data( $order );
		printf( '<p><strong>%s</strong> %s<br /><strong>%s</strong> %s</p>', esc_html__( 'Mirakl order:', 'kairosync-for-mirakl' ), esc_html( $order->get_meta( KairoSync_Sync_Orders::META_ORDER_ID ) ), esc_html__( 'Marketplace status:', 'kairosync-for-mirakl' ), esc_html( $order->get_meta( KairoSync_Sync_Orders::META_STATE ) ) );
		echo '<p><label>' . esc_html__( 'Carrier code', 'kairosync-for-mirakl' ) . '<br /><input type="text" class="widefat" name="kairosync_carrier_code" value="' . esc_attr( $data['carrier_code'] ) . '" /></label></p>';
		echo '<p><label>' . esc_html__( 'Carrier name', 'kairosync-for-mirakl' ) . '<br /><input type="text" class="widefat" name="kairosync_carrier_name" value="' . esc_attr( $data['carrier_name'] ) . '" /></label></p>';
		echo '<p><label>' . esc_html__( 'Tracking number', 'kairosync-for-mirakl' ) . '<br /><input type="text" class="widefat" name="kairosync_tracking_number" value="' . esc_attr( $data['tracking_number'] ) . '" /></label></p>';
		echo '<p class="description">' . esc_html__( 'Save the order, then choose "Send tracking and confirm shipment" in Order actions.', 'kairosync-for-mirakl' ) . '</p>';
	}

	public function save_order_meta_box( $order_id ) {
		if ( ! isset( $_POST['kairosync_order_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kairosync_order_nonce'] ) ), 'kairosync_order_box' ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$fields = array(
			'kairosync_carrier_code'    => KairoSync_Sync_Orders::META_CARRIER,
			'kairosync_carrier_name'    => KairoSync_Sync_Orders::META_CARRIER_N,
			'kairosync_tracking_number' => KairoSync_Sync_Orders::META_TRACKING,
		);
		foreach ( $fields as $field => $meta ) {
			if ( isset( $_POST[ $field ] ) ) {
				$order->update_meta_data( $meta, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
			}
		}
		$order->save();
	}

	public function order_actions( $actions ) {
		global $theorder;
		if ( $theorder instanceof WC_Order && '' !== (string) $theorder->get_meta( KairoSync_Sync_Orders::META_ORDER_ID ) ) {
			if ( 'WAITING_ACCEPTANCE' === $theorder->get_meta( KairoSync_Sync_Orders::META_STATE ) ) {
				$actions['kairosync_accept'] = __( 'Accept order in marketplace (Mirakl)', 'kairosync-for-mirakl' );
			}
			if ( 'SHIPPING' === $theorder->get_meta( KairoSync_Sync_Orders::META_STATE ) ) {
				$actions['kairosync_ship'] = __( 'Send tracking and confirm shipment (Mirakl)', 'kairosync-for-mirakl' );
			}
		}
		return $actions;
	}

	public function order_action_accept( $order ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$this->plugin->orders->accept_order( $order ); // Result is recorded as an order note and in the log.
	}

	public function order_action_ship( $order ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$this->plugin->orders->push_shipment( $order );
	}
}
