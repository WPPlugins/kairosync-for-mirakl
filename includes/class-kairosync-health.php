<?php
/**
 * Per-connection sync health: last result, consecutive failures, error category,
 * stalled automatic jobs, admin notices and rate-limited email alerts.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Health {

	const OPTION              = 'kairosync_health';
	const EMAIL_COOLDOWN      = 21600; // 6 hours per connection.
	const DEFAULT_THRESHOLD   = 3;
	const STALL_MULTIPLIER    = 2;
	const STALL_MIN_SECONDS   = 1800; // Never flag a stall sooner than 30 minutes.
	const JOBS                = array( 'stock', 'prices', 'orders' );

	public function register() {
		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'render_notices' ) );
			add_action( 'in_admin_header', array( $this, 'render_notices_wc_admin' ), 6 );
		}
	}

	/** @return array<string,array> connection id => health row. */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	public static function get( $connection_id ) {
		$all = self::all();
		return isset( $all[ $connection_id ] ) && is_array( $all[ $connection_id ] ) ? $all[ $connection_id ] : self::empty_row();
	}

	public static function empty_row() {
		$jobs = array();
		foreach ( self::JOBS as $job ) {
			$jobs[ $job ] = array(
				'last_run_at'           => 0,
				'last_success_at'       => 0,
				'last_result'           => '',
				'consecutive_failures'  => 0,
				'category'              => '',
				'http_status'           => 0,
				'message'               => '',
			);
		}
		return array(
			'first_seen_at'  => 0,
			'last_email_at'  => 0,
			'jobs'           => $jobs,
		);
	}

	public static function touch_connection( $connection_id, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$all = self::all();
		if ( ! isset( $all[ $connection_id ] ) ) {
			$row                  = self::empty_row();
			$row['first_seen_at'] = $now;
			$all[ $connection_id ] = $row;
			update_option( self::OPTION, $all, false );
		} elseif ( empty( $all[ $connection_id ]['first_seen_at'] ) ) {
			$all[ $connection_id ]['first_seen_at'] = $now;
			update_option( self::OPTION, $all, false );
		}
	}

	public static function forget_connection( $connection_id ) {
		$all = self::all();
		if ( isset( $all[ $connection_id ] ) ) {
			unset( $all[ $connection_id ] );
			update_option( self::OPTION, $all, false );
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'kairosync_health_email_' . $connection_id );
		}
	}

	/**
	 * Maps an HTTP status / WP_Error to a stable category.
	 *
	 * @param int             $status HTTP status (0 = network).
	 * @param WP_Error|null   $error  Optional client error.
	 * @return string auth|rate_limit|server|network|timeout|other
	 */
	public static function categorize( $status, $error = null ) {
		$status = (int) $status;
		if ( 401 === $status || 403 === $status ) {
			return 'auth';
		}
		if ( 429 === $status ) {
			return 'rate_limit';
		}
		if ( $status >= 500 ) {
			return 'server';
		}
		if ( 0 === $status ) {
			$message = '';
			$code    = '';
			if ( is_wp_error( $error ) ) {
				$message = strtolower( $error->get_error_message() . ' ' . $error->get_error_code() );
				$code    = $error->get_error_code();
			}
			if ( false !== strpos( $message, 'timed out' ) || false !== strpos( $message, 'timeout' ) ) {
				return 'timeout';
			}
			if ( 'kairosync_network' === $code || '' === $code ) {
				return 'network';
			}
			return 'other';
		}
		return 'other';
	}

	public static function record_success( $connection_id, $job, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$job = self::normalize_job( $job );
		self::touch_connection( $connection_id, $now );
		$all = self::all();
		$row = isset( $all[ $connection_id ] ) ? $all[ $connection_id ] : self::empty_row();
		$row['jobs'][ $job ] = array(
			'last_run_at'          => $now,
			'last_success_at'      => $now,
			'last_result'          => 'ok',
			'consecutive_failures' => 0,
			'category'             => '',
			'http_status'          => 0,
			'message'              => '',
		);
		$all[ $connection_id ] = $row;
		update_option( self::OPTION, $all, false );
		self::maybe_clear_email_lock( $connection_id, $now );
	}

	/**
	 * @param string          $connection_id Connection id.
	 * @param string          $job           stock|prices|orders.
	 * @param WP_Error|int    $error         Client error or HTTP status.
	 * @param int|null        $now           Timestamp.
	 */
	public static function record_failure( $connection_id, $job, $error, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$job    = self::normalize_job( $job );
		$status = is_wp_error( $error ) ? KairoSync_API_Client::error_status( $error ) : (int) $error;
		$cat    = self::categorize( $status, is_wp_error( $error ) ? $error : null );
		$msg    = is_wp_error( $error ) ? $error->get_error_message() : '';
		self::touch_connection( $connection_id, $now );
		$all  = self::all();
		$row  = isset( $all[ $connection_id ] ) ? $all[ $connection_id ] : self::empty_row();
		$prev = isset( $row['jobs'][ $job ] ) ? $row['jobs'][ $job ] : self::empty_row()['jobs'][ $job ];
		$row['jobs'][ $job ] = array(
			'last_run_at'          => $now,
			'last_success_at'      => isset( $prev['last_success_at'] ) ? (int) $prev['last_success_at'] : 0,
			'last_result'          => 'error',
			'consecutive_failures' => (int) $prev['consecutive_failures'] + 1,
			'category'             => $cat,
			'http_status'          => $status,
			'message'              => wp_strip_all_tags( (string) $msg ),
		);
		$all[ $connection_id ] = $row;
		update_option( self::OPTION, $all, false );
		self::maybe_alert( $connection_id, $now );
	}

	/** Records a stalled automatic job (WP-Cron / Action Scheduler did not run). */
	public static function record_stall( $connection_id, $job, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$job = self::normalize_job( $job );
		self::touch_connection( $connection_id, $now );
		$all  = self::all();
		$row  = isset( $all[ $connection_id ] ) ? $all[ $connection_id ] : self::empty_row();
		$prev = isset( $row['jobs'][ $job ] ) ? $row['jobs'][ $job ] : self::empty_row()['jobs'][ $job ];
		$checked = isset( $prev['stall_checked_at'] ) ? (int) $prev['stall_checked_at'] : 0;
		if ( 'error' === $prev['last_result'] && 'stalled' === $prev['category'] && $checked > 0 && ( $now - $checked ) < 300 ) {
			return; // Avoid counting the same stall on every admin page load.
		}
		$row['jobs'][ $job ] = array(
			'last_run_at'          => isset( $prev['last_run_at'] ) ? (int) $prev['last_run_at'] : 0,
			'last_success_at'      => isset( $prev['last_success_at'] ) ? (int) $prev['last_success_at'] : 0,
			'last_result'          => 'error',
			'consecutive_failures' => (int) $prev['consecutive_failures'] + 1,
			'category'             => 'stalled',
			'http_status'          => 0,
			'message'              => self::stall_message( $job ),
			'stall_checked_at'     => $now,
		);
		$all[ $connection_id ] = $row;
		update_option( self::OPTION, $all, false );
		self::maybe_alert( $connection_id, $now );
	}

	/**
	 * Evaluates enabled connections for overdue automatic syncs.
	 *
	 * @param int|null $now Timestamp.
	 * @return array[] List of stall findings.
	 */
	public static function detect_stalls( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$found   = array();
		$stock_s = self::stall_after_seconds( (int) KairoSync_Settings::get( 'stock_interval_min' ) );
		$order_s = self::stall_after_seconds( (int) KairoSync_Settings::get( 'orders_interval_min' ) );
		foreach ( KairoSync_Settings::get_active_connections() as $id => $conn ) {
			self::touch_connection( $id, $now );
			$row = self::get( $id );
			foreach ( array( 'stock' => $stock_s, 'orders' => $order_s ) as $job => $after ) {
				$job_row = $row['jobs'][ $job ];
				$anchor  = (int) $job_row['last_run_at'];
				if ( $anchor <= 0 ) {
					$anchor = (int) $row['first_seen_at'];
				}
				if ( $anchor > 0 && ( $now - $anchor ) > $after ) {
					self::record_stall( $id, $job, $now );
					$found[] = array(
						'connection' => $id,
						'job'        => $job,
						'label'      => isset( $conn['label'] ) ? $conn['label'] : $id,
					);
				}
			}
		}
		return $found;
	}

	public static function stall_after_seconds( $interval_min ) {
		$interval = max( 5, (int) $interval_min ) * MINUTE_IN_SECONDS;
		return max( self::STALL_MIN_SECONDS, self::STALL_MULTIPLIER * $interval );
	}

	public static function threshold() {
		$n = (int) KairoSync_Settings::get( 'health_failure_threshold' );
		return $n > 0 ? $n : self::DEFAULT_THRESHOLD;
	}

	public static function alerts_enabled() {
		return (bool) KairoSync_Settings::get( 'health_alerts_enabled' );
	}

	public static function alert_recipient() {
		$custom = trim( (string) KairoSync_Settings::get( 'health_alert_email' ) );
		if ( '' !== $custom && function_exists( 'is_email' ) && is_email( $custom ) ) {
			return $custom;
		}
		if ( '' !== $custom && false !== strpos( $custom, '@' ) ) {
			return $custom;
		}
		return (string) get_bloginfo( 'admin_email' );
	}

	/** Connection is unhealthy when any job reached the failure threshold or is stalled. */
	public static function is_unhealthy( $connection_id, $now = null ) {
		$issues = self::issues_for( $connection_id, $now );
		return ! empty( $issues );
	}

	/**
	 * @return array[] { job, category, http_status, consecutive_failures, message, last_run_at }
	 */
	public static function issues_for( $connection_id, $now = null ) {
		$now       = null === $now ? time() : (int) $now;
		$row       = self::get( $connection_id );
		$threshold = self::threshold();
		$issues    = array();
		$stock_s   = self::stall_after_seconds( (int) KairoSync_Settings::get( 'stock_interval_min' ) );
		$order_s   = self::stall_after_seconds( (int) KairoSync_Settings::get( 'orders_interval_min' ) );
		$stall_for = array( 'stock' => $stock_s, 'prices' => $stock_s, 'orders' => $order_s );

		foreach ( self::JOBS as $job ) {
			$job_row = isset( $row['jobs'][ $job ] ) ? $row['jobs'][ $job ] : self::empty_row()['jobs'][ $job ];
			$fails   = (int) $job_row['consecutive_failures'];
			$stalled = false;
			if ( in_array( $job, array( 'stock', 'orders' ), true ) ) {
				$anchor = (int) $job_row['last_run_at'];
				if ( $anchor <= 0 ) {
					$anchor = (int) $row['first_seen_at'];
				}
				if ( $anchor > 0 && ( $now - $anchor ) > $stall_for[ $job ] ) {
					$stalled = true;
				}
			}
			if ( $fails >= $threshold || $stalled || ( 'stalled' === $job_row['category'] && 'error' === $job_row['last_result'] ) ) {
				$issues[] = array(
					'job'                   => $job,
					'category'              => $stalled ? 'stalled' : (string) $job_row['category'],
					'http_status'           => (int) $job_row['http_status'],
					'consecutive_failures'  => $fails,
					'message'               => (string) $job_row['message'],
					'last_run_at'           => (int) $job_row['last_run_at'],
					'last_result'           => (string) $job_row['last_result'],
				);
			}
		}
		return $issues;
	}

	/** Human-readable cause + fix for a category. */
	public static function explain( $category, $http_status = 0 ) {
		switch ( $category ) {
			case 'auth':
				return array(
					'cause' => sprintf(
						/* translators: %d: HTTP status */
						__( 'The marketplace rejected the API key (HTTP %d). The key is invalid, expired or lacks permission.', 'kairosync-for-mirakl' ),
						$http_status ? (int) $http_status : 401
					),
					'fix'   => __( 'Open Marketplaces, paste a fresh API key from the Mirakl seller account, then use “Test connection and permissions”.', 'kairosync-for-mirakl' ),
				);
			case 'rate_limit':
				return array(
					'cause' => __( 'The marketplace is rate limiting this shop (HTTP 429).', 'kairosync-for-mirakl' ),
					'fix'   => __( 'Wait a few minutes. If it continues, increase the stock and orders intervals in Settings.', 'kairosync-for-mirakl' ),
				);
			case 'server':
				return array(
					'cause' => sprintf(
						/* translators: %d: HTTP status */
						__( 'The marketplace had a temporary server error (HTTP %d).', 'kairosync-for-mirakl' ),
						$http_status ? (int) $http_status : 500
					),
					'fix'   => __( 'KairoSync retries automatically. Check the Log tab; if errors continue, contact the marketplace.', 'kairosync-for-mirakl' ),
				);
			case 'timeout':
				return array(
					'cause' => __( 'The marketplace did not answer in time (network timeout).', 'kairosync-for-mirakl' ),
					'fix'   => __( 'Check the base URL, your server outbound HTTPS, and try “Test connection and permissions”.', 'kairosync-for-mirakl' ),
				);
			case 'network':
				return array(
					'cause' => __( 'The store could not reach the marketplace (network error).', 'kairosync-for-mirakl' ),
					'fix'   => __( 'Check the base URL and that this server can make HTTPS requests, then test the connection.', 'kairosync-for-mirakl' ),
				);
			case 'stalled':
				$cron = ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON )
					? __( ' WP-Cron is disabled on this site (DISABLE_WP_CRON).', 'kairosync-for-mirakl' )
					: '';
				return array(
					'cause' => __( 'An enabled automatic sync has not run for longer than expected. Background jobs (WP-Cron / Action Scheduler) may be stalled.', 'kairosync-for-mirakl' ) . $cron,
					'fix'   => __( 'Confirm WP-Cron or a real cron hits wp-cron.php, then open WooCommerce → Status → Scheduled Actions and run the pending KairoSync jobs. You can also use “Sync stock now”.', 'kairosync-for-mirakl' ),
				);
			default:
				return array(
					'cause' => $http_status
						? sprintf( /* translators: %d: HTTP status */ __( 'The last sync failed (HTTP %d).', 'kairosync-for-mirakl' ), (int) $http_status )
						: __( 'The last sync failed.', 'kairosync-for-mirakl' ),
					'fix'   => __( 'Open the Log tab for the marketplace message, then correct the connection or catalog issue.', 'kairosync-for-mirakl' ),
				);
		}
	}

	public function render_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
		if ( 'woocommerce_page_wc-admin' === $id ) {
			return;
		}
		$this->print_notices( false );
	}

	public function render_notices_wc_admin() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
		if ( 'woocommerce_page_wc-admin' !== $id ) {
			return;
		}
		$this->print_notices( true );
	}

	private function print_notices( $wc_admin ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
		if ( '' !== $id && false === strpos( $id, 'woocommerce' ) && false === strpos( $id, 'kairosync' ) ) {
			return;
		}
		self::detect_stalls();
		$connections = KairoSync_Settings::get_connections();
		foreach ( $connections as $id => $conn ) {
			if ( empty( $conn['enabled'] ) ) {
				continue;
			}
			$issues = self::issues_for( $id );
			if ( ! $issues ) {
				continue;
			}
			$issue   = $issues[0];
			$explain = self::explain( $issue['category'], $issue['http_status'] );
			$label   = isset( $conn['label'] ) ? $conn['label'] : $id;
			$classes = $wc_admin ? 'kairosync-health-notice kairosync-health-notice-wcadmin' : 'notice notice-error kairosync-health-notice';
			echo '<div class="' . esc_attr( $classes ) . '"><p><strong>';
			echo esc_html(
				sprintf(
					/* translators: %s: marketplace name */
					__( 'KairoSync: automatic sync with %s needs attention.', 'kairosync-for-mirakl' ),
					$label
				)
			);
			echo '</strong> ';
			echo esc_html( $explain['cause'] ) . ' ';
			echo esc_html( $explain['fix'] );
			echo '</p><p>';
			printf(
				'<a class="button button-primary" href="%s">%s</a> ',
				esc_url( KairoSync_Admin::tab_url( 'connections' ) ),
				esc_html__( 'Open marketplace settings', 'kairosync-for-mirakl' )
			);
			printf(
				'<a class="button" href="%s">%s</a> ',
				esc_url( KairoSync_Admin::tab_url( 'logs' ) ),
				esc_html__( 'Open the log', 'kairosync-for-mirakl' )
			);
			printf(
				'<a class="button" href="%s">%s</a>',
				esc_url( KairoSync_Admin::tab_url( 'settings' ) ),
				esc_html__( 'Sync settings', 'kairosync-for-mirakl' )
			);
			echo '</p></div>';
		}
	}

	private static function maybe_alert( $connection_id, $now ) {
		if ( ! self::alerts_enabled() ) {
			return;
		}
		if ( ! self::is_unhealthy( $connection_id, $now ) ) {
			return;
		}
		$row  = self::get( $connection_id );
		$last = (int) $row['last_email_at'];
		if ( $last > 0 && ( $now - $last ) < self::EMAIL_COOLDOWN ) {
			return;
		}
		if ( function_exists( 'get_transient' ) && get_transient( 'kairosync_health_email_' . $connection_id ) ) {
			return;
		}
		$conn  = KairoSync_Settings::get_connection( $connection_id );
		$label = ( $conn && ! empty( $conn['label'] ) ) ? $conn['label'] : $connection_id;
		$issue = self::issues_for( $connection_id, $now );
		$first = $issue ? $issue[0] : array( 'category' => 'other', 'http_status' => 0, 'job' => 'stock', 'consecutive_failures' => 0 );
		$explain = self::explain( $first['category'], $first['http_status'] );
		$to      = self::alert_recipient();
		if ( '' === $to ) {
			return;
		}
		$site_name = (string) get_bloginfo( 'name' );
		if ( function_exists( 'wp_specialchars_decode' ) ) {
			$site_name = wp_specialchars_decode( $site_name, ENT_QUOTES );
		}
		$subject = sprintf(
			/* translators: 1: site name, 2: marketplace name */
			__( '[%1$s] KairoSync: sync problem with %2$s', 'kairosync-for-mirakl' ),
			$site_name,
			$label
		);
		$body  = $explain['cause'] . "\n\n" . $explain['fix'] . "\n\n";
		$body .= sprintf(
			/* translators: 1: job name, 2: consecutive failures, 3: category */
			__( 'Job: %1$s. Consecutive failures: %2$d. Category: %3$s.', 'kairosync-for-mirakl' ),
			$first['job'],
			(int) $first['consecutive_failures'],
			$first['category']
		) . "\n";
		if ( function_exists( 'admin_url' ) && class_exists( 'KairoSync_Admin' ) ) {
			$body .= "\n" . KairoSync_Admin::tab_url( 'logs' ) . "\n";
		}
		$sent = false;
		if ( function_exists( 'wp_mail' ) ) {
			$sent = (bool) wp_mail( $to, $subject, $body );
		}
		if ( $sent || ! function_exists( 'wp_mail' ) ) {
			$all = self::all();
			if ( isset( $all[ $connection_id ] ) ) {
				$all[ $connection_id ]['last_email_at'] = $now;
				update_option( self::OPTION, $all, false );
			}
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'kairosync_health_email_' . $connection_id, 1, self::EMAIL_COOLDOWN );
			}
		}
	}

	private static function maybe_clear_email_lock( $connection_id, $now = null ) {
		if ( self::is_unhealthy( $connection_id, $now ) ) {
			return;
		}
		$all = self::all();
		if ( isset( $all[ $connection_id ] ) ) {
			$all[ $connection_id ]['last_email_at'] = 0;
			update_option( self::OPTION, $all, false );
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'kairosync_health_email_' . $connection_id );
		}
	}

	private static function normalize_job( $job ) {
		$job = (string) $job;
		return in_array( $job, self::JOBS, true ) ? $job : 'stock';
	}

	private static function stall_message( $job ) {
		return sprintf(
			/* translators: %s: stock|orders */
			__( 'Automatic %s sync has not run on schedule.', 'kairosync-for-mirakl' ),
			$job
		);
	}
}
