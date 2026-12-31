<?php
/**
 * Structured log stored in a single non-autoloaded option (ring buffer).
 * Never receives API keys: callers only pass endpoint, ids and readable messages.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Logger {

	const OPTION = 'kairosync_log';
	const MAX    = 300;

	/**
	 * @param string $level   info|warning|error.
	 * @param string $message Seller-readable message.
	 * @param array  $context connection, endpoint, import_id, order_id, http_status.
	 */
	public static function log( $level, $message, array $context = array() ) {
		$level   = in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $level : 'info';
		$entries = get_option( self::OPTION, array() );
		if ( ! is_array( $entries ) ) {
			$entries = array();
		}
		$entries[] = array(
			'ts'          => time(),
			'level'       => $level,
			'connection'  => isset( $context['connection'] ) ? (string) $context['connection'] : '',
			'endpoint'    => isset( $context['endpoint'] ) ? (string) $context['endpoint'] : '',
			'import_id'   => isset( $context['import_id'] ) ? (string) $context['import_id'] : '',
			'order_id'    => isset( $context['order_id'] ) ? (string) $context['order_id'] : '',
			'http_status' => isset( $context['http_status'] ) ? (int) $context['http_status'] : 0,
			'message'     => self::redact( wp_strip_all_tags( (string) $message ) ),
		);
		if ( count( $entries ) > self::MAX ) {
			$entries = array_slice( $entries, -self::MAX );
		}
		update_option( self::OPTION, $entries, false );
	}

	public static function info( $message, array $context = array() ) {
		self::log( 'info', $message, $context );
	}

	public static function warning( $message, array $context = array() ) {
		self::log( 'warning', $message, $context );
	}

	public static function error( $message, array $context = array() ) {
		self::log( 'error', $message, $context );
	}

	/** Logs a client WP_Error with its endpoint and HTTP status. */
	public static function api_error( $error, $endpoint, array $context = array() ) {
		$context['endpoint']    = $endpoint;
		$context['http_status'] = KairoSync_API_Client::error_status( $error );
		self::log( 'error', $error->get_error_message(), $context );
	}

	/** Newest first. */
	public static function get_recent( $limit = 50, $level = '' ) {
		$entries = get_option( self::OPTION, array() );
		if ( ! is_array( $entries ) ) {
			return array();
		}
		$entries = array_reverse( $entries );
		if ( '' !== $level ) {
			$entries = array_values(
				array_filter(
					$entries,
					static function ( $e ) use ( $level ) {
						return $e['level'] === $level;
					}
				)
			);
		}
		return array_slice( $entries, 0, max( 1, (int) $limit ) );
	}

	public static function clear() {
		delete_option( self::OPTION );
	}

	/** Removes stored API keys from a log line if a caller ever passed one by mistake. */
	public static function redact( $message ) {
		$message = (string) $message;
		if ( ! class_exists( 'KairoSync_Settings' ) ) {
			return $message;
		}
		foreach ( KairoSync_Settings::get_connections() as $conn ) {
			$key = isset( $conn['api_key'] ) ? (string) $conn['api_key'] : '';
			if ( strlen( $key ) >= 6 ) {
				$message = str_replace( $key, KairoSync_Settings::mask_key( $key ), $message );
			}
		}
		return $message;
	}
}
