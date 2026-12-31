<?php
/**
 * Opt-in external downtime monitor. Disabled by default.
 * Sends only site URL, plugin version, heartbeat time, the alert email,
 * and the monitor site identifier, secret and request signature.
 * Never sends Mirakl API keys, orders, products or customer data.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Remote_Monitor {

	const OPTION          = 'kairosync_remote_monitor';
	const HOOK            = 'kairosync_monitor_heartbeat';
	const DEFAULT_API_URL = 'https://licenses.kairostudiolab.com';
	const INTERVAL        = 600;

	public function register() {
		add_action( 'init', array( $this, 'maybe_answer_challenge' ), 0 );
		add_action( self::HOOK, array( $this, 'heartbeat' ) );
		add_action( 'init', array( $this, 'maybe_schedule' ), 40 );
	}

	public static function api_url() {
		$url = self::DEFAULT_API_URL;
		if ( defined( 'KAIROSYNC_MONITOR_API_URL' ) && KAIROSYNC_MONITOR_API_URL ) {
			$url = (string) KAIROSYNC_MONITOR_API_URL;
		}
		$url   = untrailingslashit( (string) apply_filters( 'kairosync_monitor_api_url', $url ) );
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$ok    = ! empty( $parts['scheme'] ) && '' !== $host && ! KairoSync_API_Client::is_blocked_host( $host );
		if ( $ok && 'https' === $parts['scheme'] ) {
			return $url;
		}
		if ( $ok && 'http' === $parts['scheme'] && in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return $url;
		}
		return self::DEFAULT_API_URL;
	}

	public static function enabled() {
		return (bool) KairoSync_Settings::get( 'remote_monitor_enabled' );
	}

	public static function state() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	public static function save_state( array $state ) {
		update_option( self::OPTION, $state, false );
	}

	public function maybe_answer_challenge() {
		if ( empty( $_GET['kairosync_monitor_challenge'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$challenge = sanitize_text_field( wp_unslash( $_GET['kairosync_monitor_challenge'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$state     = self::state();
		$secret    = isset( $state['site_secret'] ) ? (string) $state['site_secret'] : '';
		if ( '' === $secret || '' === $challenge ) {
			status_header( 404 );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo hash_hmac( 'sha256', $challenge, $secret ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public function maybe_schedule() {
		if ( ! self::enabled() ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK, array(), KairoSync_Sync_Stock::GROUP ) ) {
				as_schedule_recurring_action( time() + 60, self::INTERVAL, self::HOOK, array(), KairoSync_Sync_Stock::GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::HOOK );
		}
		$state = self::state();
		$last  = isset( $state['last_heartbeat'] ) ? (int) $state['last_heartbeat'] : 0;
		if ( $last < time() - self::INTERVAL ) {
			$this->heartbeat();
		}
	}

	public static function sync_from_settings() {
		if ( self::enabled() ) {
			self::start();
		} else {
			self::stop();
		}
	}

	public static function start() {
		$email = KairoSync_Health::alert_recipient();
		$state = self::state();
		$body  = array(
			'site_url'       => home_url( '/' ),
			'alert_email'    => $email,
			'plugin_version' => KAIROSYNC_VERSION,
		);
		if ( ! empty( $state['site_secret'] ) ) {
			$body['site_secret'] = $state['site_secret'];
		}
		$res = self::request( '/api/monitor/register', $body );
		if ( is_wp_error( $res ) || empty( $res['site_id'] ) || empty( $res['site_secret'] ) ) {
			return $res;
		}
		self::save_state(
			array(
				'site_id'         => (string) $res['site_id'],
				'site_secret'     => (string) $res['site_secret'],
				'challenge'       => isset( $res['challenge'] ) ? (string) $res['challenge'] : '',
				'email'           => $email,
				'email_verified'  => 0,
				'mail_configured' => ! empty( $res['mail_configured'] ) ? 1 : 0,
				'last_heartbeat'  => 0,
			)
		);
		self::confirm_site();
		return $res;
	}

	public static function confirm_site() {
		$state = self::state();
		if ( empty( $state['site_id'] ) || empty( $state['site_secret'] ) ) {
			return false;
		}
		$res = self::request(
			'/api/monitor/confirm',
			array(
				'site_id'     => $state['site_id'],
				'site_secret' => $state['site_secret'],
			)
		);
		return ! is_wp_error( $res );
	}

	public function heartbeat() {
		if ( ! self::enabled() ) {
			return;
		}
		$state = self::state();
		if ( empty( $state['site_id'] ) || empty( $state['site_secret'] ) ) {
			self::start();
			$state = self::state();
		}
		if ( empty( $state['site_id'] ) ) {
			return;
		}
		$res = self::signed_request(
			'/api/monitor/heartbeat',
			array(
				'plugin_version' => KAIROSYNC_VERSION,
			)
		);
		if ( ! is_wp_error( $res ) ) {
			$state['last_heartbeat']  = time();
			$state['mail_configured'] = ! empty( $res['mail_configured'] ) ? 1 : 0;
			if ( ! empty( $res['email_verified'] ) ) {
				$state['email_verified'] = 1;
			}
			self::save_state( $state );
		}
	}

	public static function stop() {
		$state = self::state();
		if ( ! empty( $state['site_id'] ) && ! empty( $state['site_secret'] ) ) {
			self::request(
				'/api/monitor/unregister',
				array(
					'site_id'     => $state['site_id'],
					'site_secret' => $state['site_secret'],
				)
			);
		}
		delete_option( self::OPTION );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), KairoSync_Sync_Stock::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	private static function signed_request( $path, array $extra ) {
		$state = self::state();
		$ts    = time();
		$ver   = isset( $extra['plugin_version'] ) ? (string) $extra['plugin_version'] : '';
		// Sign with 0 in the older HMAC slot so the current licensing server still accepts the heartbeat.
		$body  = array_merge(
			$extra,
			array(
				'site_id'     => $state['site_id'],
				'site_secret' => $state['site_secret'],
				'ts'          => $ts,
				'signature'   => hash_hmac( 'sha256', $state['site_id'] . '.' . $ts . '.0.' . $ver, $state['site_secret'] ),
			)
		);
		return self::request( $path, $body );
	}

	private static function request( $path, array $body ) {
		if ( ! self::enabled() && '/api/monitor/unregister' !== $path ) {
			return new WP_Error( 'kairosync_monitor_disabled', 'monitor_disabled' );
		}
		$url = self::api_url() . $path;
		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'kairosync_monitor_http', isset( $data['message'] ) ? (string) $data['message'] : 'monitor_error', array( 'status' => $code ) );
		}
		return $data;
	}
}
