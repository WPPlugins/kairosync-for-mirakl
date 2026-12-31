<?php
/**
 * Connections (one per Mirakl marketplace) and global settings.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Settings {

	const OPTION_CONNECTIONS = 'kairosync_connections';
	const OPTION_SETTINGS    = 'kairosync_settings';

	/**
	 * Optional Mirakl operator presets: slug => label + commonly used production base URL.
	 * The URL field stays editable so a seller can paste a sandbox host or a newer subdomain.
	 *
	 * @return array<string,array{label:string,url:string}>
	 */
	public static function operator_presets() {
		return array(
			'leroymerlin'    => array(
				'label' => __( 'Leroy Merlin (Spain / Europe)', 'kairosync-for-mirakl' ),
				'url'   => 'https://adeo-marketplace.mirakl.net',
			),
			'pccomponentes'  => array(
				'label' => 'PcComponentes',
				'url'   => 'https://pccomponentes-prod.mirakl.net',
			),
			'decathlon'      => array(
				'label' => __( 'Decathlon (Spain / Europe)', 'kairosync-for-mirakl' ),
				'url'   => 'https://marketplace-decathlon-eu.mirakl.net',
			),
			'carrefour'      => array(
				'label' => __( 'Carrefour (Spain)', 'kairosync-for-mirakl' ),
				'url'   => 'https://carrefoures-prod.mirakl.net',
			),
			'carrefourfr'    => array(
				'label' => __( 'Carrefour (France)', 'kairosync-for-mirakl' ),
				'url'   => 'https://carrefourfr.mirakl.net',
			),
			'mediamarkt'     => array(
				'label' => 'MediaMarkt / Saturn',
				'url'   => 'https://mediamarktsaturn.mirakl.net',
			),
			'elcorteingles'  => array(
				'label' => 'El Corte Inglés',
				'url'   => 'https://marketplace.elcorteingles.es',
			),
			'worten'         => array(
				'label' => 'Worten',
				'url'   => 'https://marketplace.worten.pt',
			),
			'bq'             => array(
				'label' => __( 'B&Q (UK)', 'kairosync-for-mirakl' ),
				'url'   => 'https://bandquk-prod.mirakl.net',
			),
			'maisonsdumonde' => array(
				'label' => 'Maisons du Monde',
				'url'   => 'https://maisonsdumonde-prod.mirakl.net',
			),
			'bestbuy'        => array(
				'label' => 'Best Buy Marketplace',
				'url'   => 'https://bestbuyus-prod.mirakl.net',
			),
			'hornbach'       => array(
				'label' => 'Hornbach',
				'url'   => 'https://hornbach-mp.mirakl.net',
			),
			'custom'         => array(
				'label' => __( 'Other Mirakl operator (custom URL)', 'kairosync-for-mirakl' ),
				'url'   => '',
			),
		);
	}

	/** Mirakl-based marketplaces. The base URL is given by each marketplace when you onboard as a seller. */
	public static function marketplaces() {
		$out = array();
		foreach ( self::operator_presets() as $slug => $preset ) {
			$out[ $slug ] = $preset['label'];
		}
		return $out;
	}

	/** Production base URL of a preset, or empty for a custom operator. */
	public static function preset_url( $slug ) {
		$presets = self::operator_presets();
		$slug    = sanitize_key( $slug );
		return isset( $presets[ $slug ]['url'] ) ? (string) $presets[ $slug ]['url'] : '';
	}

	public static function default_settings() {
		return array(
			'auto_accept'          => 0,   // Accept automatically.
			'stock_buffer'         => 0,   // Units kept back from every SKU.
			'stock_interval_min'   => 15,
			'orders_interval_min'  => 10,
			'sync_prices'          => 0,   // Send PRI01 together with stock.
			'default_carrier_code' => '',
			'default_carrier_name' => '',
			'auto_tracking'        => 0,   // Push tracking when the WC order is completed.
			'health_alerts_enabled'=> 1,   // Email the site admin after repeated sync failures.
			'health_alert_email'   => '',  // Empty = site admin email.
			'health_failure_threshold' => 3,
			'remote_monitor_enabled' => 0, // Opt-in external downtime monitor. Off by default.
		);
	}

	public static function get_settings() {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );
	}

	public static function get( $key ) {
		$s = self::get_settings();
		return isset( $s[ $key ] ) ? $s[ $key ] : null;
	}

	public static function sanitize_settings( array $in ) {
		return array(
			'auto_accept'          => empty( $in['auto_accept'] ) ? 0 : 1,
			'stock_buffer'         => max( 0, (int) ( isset( $in['stock_buffer'] ) ? $in['stock_buffer'] : 0 ) ),
			'stock_interval_min'   => max( 5, (int) ( isset( $in['stock_interval_min'] ) ? $in['stock_interval_min'] : 15 ) ),
			'orders_interval_min'  => max( 5, (int) ( isset( $in['orders_interval_min'] ) ? $in['orders_interval_min'] : 10 ) ),
			'sync_prices'          => empty( $in['sync_prices'] ) ? 0 : 1,
			'default_carrier_code' => sanitize_text_field( isset( $in['default_carrier_code'] ) ? $in['default_carrier_code'] : '' ),
			'default_carrier_name' => sanitize_text_field( isset( $in['default_carrier_name'] ) ? $in['default_carrier_name'] : '' ),
			'auto_tracking'        => empty( $in['auto_tracking'] ) ? 0 : 1,
			'health_alerts_enabled'=> array_key_exists( 'health_alerts_enabled', $in ) ? ( empty( $in['health_alerts_enabled'] ) ? 0 : 1 ) : 1,
			'health_alert_email'   => self::sanitize_alert_email( isset( $in['health_alert_email'] ) ? $in['health_alert_email'] : '' ),
			'health_failure_threshold' => max( 1, min( 20, (int) ( isset( $in['health_failure_threshold'] ) ? $in['health_failure_threshold'] : 3 ) ) ),
			'remote_monitor_enabled' => array_key_exists( 'remote_monitor_enabled', $in ) ? ( empty( $in['remote_monitor_enabled'] ) ? 0 : 1 ) : 0,
		);
	}

	private static function sanitize_alert_email( $email ) {
		$email = trim( sanitize_text_field( (string) $email ) );
		if ( '' === $email ) {
			return '';
		}
		if ( function_exists( 'sanitize_email' ) ) {
			$email = sanitize_email( $email );
		}
		if ( function_exists( 'is_email' ) ) {
			return is_email( $email ) ? $email : '';
		}
		return ( false !== strpos( $email, '@' ) ) ? $email : '';
	}

	public static function save_settings( array $in ) {
		update_option( self::OPTION_SETTINGS, self::sanitize_settings( $in ), false );
	}

	/* ---------------- Connections ---------------- */

	/** @return array<string,array> id => connection. */
	public static function get_connections() {
		$c = get_option( self::OPTION_CONNECTIONS, array() );
		return is_array( $c ) ? $c : array();
	}

	public static function get_connection( $id ) {
		$all = self::get_connections();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/** Enabled connections. Every enabled marketplace is synced. */
	public static function get_active_connections() {
		$active = array();
		foreach ( self::get_connections() as $id => $conn ) {
			if ( ! empty( $conn['enabled'] ) ) {
				$active[ $id ] = $conn;
			}
		}
		return $active;
	}

	/**
	 * Validates and stores a connection.
	 *
	 * @param array  $in          Raw input (e.g. from $_POST, already unslashed).
	 * @param string $existing_id Id when editing.
	 * @return string|WP_Error Connection id.
	 */
	public static function save_connection( array $in, $existing_id = '' ) {
		$all         = self::get_connections();
		$marketplace = isset( $in['marketplace'] ) ? sanitize_key( $in['marketplace'] ) : 'custom';
		if ( ! isset( self::marketplaces()[ $marketplace ] ) ) {
			$marketplace = 'custom';
		}
		$base_url = KairoSync_API_Client::normalize_base_url( esc_url_raw( isset( $in['base_url'] ) ? $in['base_url'] : '' ) );
		if ( ! KairoSync_API_Client::is_valid_base_url( $base_url ) ) {
			return new WP_Error( 'kairosync_bad_url', __( 'The base URL must be a valid HTTPS URL.', 'kairosync-for-mirakl' ) );
		}

		$id = $existing_id;
		if ( '' === $id ) {
			$id = $marketplace;
			$n  = 2;
			while ( isset( $all[ $id ] ) ) {
				$id = $marketplace . '-' . $n++;
			}
		} elseif ( ! isset( $all[ $id ] ) ) {
			return new WP_Error( 'kairosync_unknown', __( 'Unknown connection.', 'kairosync-for-mirakl' ) );
		}

		$api_key = isset( $in['api_key'] ) ? trim( sanitize_text_field( $in['api_key'] ) ) : '';
		if ( '' === $api_key && isset( $all[ $id ]['api_key'] ) ) {
			$api_key = $all[ $id ]['api_key']; // Blank field when editing keeps the stored key.
		}
		if ( '' === $api_key ) {
			return new WP_Error( 'kairosync_no_key', __( 'The API key is required.', 'kairosync-for-mirakl' ) );
		}

		$label = isset( $in['label'] ) ? sanitize_text_field( $in['label'] ) : '';
		if ( '' === $label ) {
			$label = self::marketplaces()[ $marketplace ];
		}
		$price_adjust = isset( $in['price_adjust_percent'] ) ? (float) $in['price_adjust_percent'] : 0.0;

		$all[ $id ] = array(
			'id'                   => $id,
			'marketplace'          => $marketplace,
			'label'                => $label,
			'base_url'             => $base_url,
			'api_key'              => $api_key,
			'shop_id'              => preg_replace( '/[^A-Za-z0-9_\-]/', '', isset( $in['shop_id'] ) ? (string) $in['shop_id'] : '' ),
			'enabled'              => empty( $in['enabled'] ) ? 0 : 1,
			'price_adjust_percent' => max( -90.0, min( 500.0, $price_adjust ) ), // Per-channel price rule.
		);
		update_option( self::OPTION_CONNECTIONS, $all, false );
		if ( class_exists( 'KairoSync_Health' ) ) {
			KairoSync_Health::touch_connection( $id );
		}
		return $id;
	}

	public static function delete_connection( $id ) {
		$all = self::get_connections();
		if ( isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			update_option( self::OPTION_CONNECTIONS, $all, false );
			delete_option( 'kairosync_last_poll_' . $id );
			if ( class_exists( 'KairoSync_Health' ) ) {
				KairoSync_Health::forget_connection( $id );
			}
			return true;
		}
		return false;
	}

	/** Masks an API key for display: "abcd••••wxyz". */
	public static function mask_key( $key ) {
		$key = (string) $key;
		if ( strlen( $key ) <= 8 ) {
			return str_repeat( '•', strlen( $key ) );
		}
		return substr( $key, 0, 4 ) . str_repeat( '•', 8 ) . substr( $key, -4 );
	}
}
