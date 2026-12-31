<?php
/**
 * Mirakl Seller API client.
 *
 * Auth: header "Authorization: <API_KEY>" (no "Bearer"). Optional "shop_id" query parameter.
 * Every method returns the decoded result on success or a WP_Error on failure. The WP_Error
 * data array always contains: status (int), retry_after (int|null), body (string).
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_API_Client {

	/** Import statuses after which polling must stop. */
	const TERMINAL_IMPORT_STATUSES = array( 'COMPLETE', 'FAILED', 'CANCELLED', 'EXPIRED' );

	/** @var string */
	private $base_url;
	/** @var string */
	private $api_key;
	/** @var string */
	private $shop_id;
	/** @var int */
	private $timeout;

	/**
	 * @param array $connection Keys: base_url, api_key, shop_id (optional).
	 * @param int   $timeout    HTTP timeout in seconds.
	 */
	public function __construct( array $connection, $timeout = 30 ) {
		$this->base_url = self::normalize_base_url( isset( $connection['base_url'] ) ? $connection['base_url'] : '' );
		$this->api_key  = isset( $connection['api_key'] ) ? trim( (string) $connection['api_key'] ) : '';
		$this->shop_id  = isset( $connection['shop_id'] ) ? trim( (string) $connection['shop_id'] ) : '';
		$this->timeout  = (int) $timeout;
	}

	/**
	 * "https://x.mirakl.net/api/" and "https://x.mirakl.net" both become "https://x.mirakl.net".
	 * Endpoint paths already include the "/api" prefix.
	 */
	public static function normalize_base_url( $url ) {
		$url = trim( (string) $url );
		$url = rtrim( $url, '/' );
		$url = preg_replace( '#/api$#i', '', $url );
		return rtrim( $url, '/' );
	}

	/** HTTPS is mandatory; plain HTTP is only accepted for loopback hosts (local mock server). */
	public static function is_valid_base_url( $url ) {
		$parts = wp_parse_url( self::normalize_base_url( $url ) );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$host = strtolower( (string) $parts['host'] );
		if ( self::is_blocked_host( $host ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		return 'http' === $parts['scheme'] && in_array( $host, array( 'localhost', '127.0.0.1', '::1', '[::1]' ), true );
	}

	/**
	 * Blocks cloud metadata hosts and private/reserved IP literals, except loopback used by local tests.
	 *
	 * @param string $host Hostname or IP.
	 * @return bool
	 */
	public static function is_blocked_host( $host ) {
		$host = strtolower( trim( (string) $host, '[]' ) );
		if ( in_array( $host, array( 'metadata', 'metadata.google.internal', 'metadata.goog' ), true ) ) {
			return true;
		}
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return false;
		}
		if ( ! filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/* ------------------------------------------------------------------ */
	/* Connection test                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Tests the connection and the permissions that can be verified without writing anything.
	 *
	 * @return array { ok: bool, message: string, shop: array|null, checks: array[] }
	 */
	public function test_connection() {
		$result = array(
			'ok'      => false,
			'message' => '',
			'shop'    => null,
			'checks'  => array(),
		);

		if ( '' === $this->base_url || ! self::is_valid_base_url( $this->base_url ) ) {
			$result['message'] = __( 'Invalid base URL. Use the HTTPS URL of your marketplace, e.g. https://your-marketplace.mirakl.net', 'kairosync-for-mirakl' );
			return $result;
		}
		if ( '' === $this->api_key ) {
			$result['message'] = __( 'The API key is empty.', 'kairosync-for-mirakl' );
			return $result;
		}

		$account = $this->request( 'GET', '/api/account' );
		if ( is_wp_error( $account ) ) {
			$result['checks'][] = $this->check_row( 'account', __( 'Account / API key', 'kairosync-for-mirakl' ), $account );
			$result['message']  = $account->get_error_message();
			return $result;
		}
		$result['checks'][] = $this->check_row( 'account', __( 'Account / API key', 'kairosync-for-mirakl' ), null );
		$result['shop']     = array(
			'shop_id'   => isset( $account['shop_id'] ) ? $account['shop_id'] : null,
			'shop_name' => isset( $account['shop_name'] ) ? $account['shop_name'] : '',
		);

		$orders = $this->request( 'GET', '/api/orders', array( 'max' => 1 ) );
		$result['checks'][] = $this->check_row( 'orders_read', __( 'Read orders (OR11)', 'kairosync-for-mirakl' ), is_wp_error( $orders ) ? $orders : null );

		$offers = $this->request( 'GET', '/api/offers/imports', array( 'limit' => 1 ) );
		$result['checks'][] = $this->check_row( 'offers_read', __( 'Read offer imports (OF04)', 'kairosync-for-mirakl' ), is_wp_error( $offers ) ? $offers : null );

		$failed = array();
		foreach ( $result['checks'] as $check ) {
			if ( ! $check['ok'] ) {
				$failed[] = $check['label'] . ': ' . $check['message'];
			}
		}
		if ( $failed ) {
			$result['message'] = __( 'Connected, but some permissions are missing.', 'kairosync-for-mirakl' ) . ' ' . implode( ' | ', $failed );
		} else {
			$result['ok']      = true;
			$result['message'] = __( 'Connection OK. Read permissions verified; write permissions are confirmed on the first sync.', 'kairosync-for-mirakl' );
		}
		return $result;
	}

	private function check_row( $key, $label, $error ) {
		return array(
			'key'     => $key,
			'label'   => $label,
			'ok'      => null === $error,
			'status'  => null === $error ? 200 : (int) self::error_status( $error ),
			'message' => null === $error ? __( 'OK', 'kairosync-for-mirakl' ) : $error->get_error_message(),
		);
	}

	/* ------------------------------------------------------------------ */
	/* STO01 / PRI01: asynchronous CSV imports                             */
	/* ------------------------------------------------------------------ */

	/** STO01 - POST /api/offers/stock/imports (multipart CSV). Returns the import_id. */
	public function stock_import( $csv ) {
		return $this->csv_import( '/api/offers/stock/imports', $csv, 'stock.csv' );
	}

	/** STO02 - GET /api/offers/stock/imports/{import_id}/status. */
	public function stock_import_status( $import_id ) {
		return $this->request( 'GET', '/api/offers/stock/imports/' . rawurlencode( (string) $import_id ) . '/status' );
	}

	/** Error report (CSV text) of a finished stock import. */
	public function stock_import_error_report( $import_id ) {
		return $this->request( 'GET', '/api/offers/stock/imports/' . rawurlencode( (string) $import_id ) . '/error_report', array(), null, array(), true );
	}

	/** PRI01 - POST /api/offers/pricing/imports (multipart CSV). Returns the import_id. */
	public function pricing_import( $csv ) {
		return $this->csv_import( '/api/offers/pricing/imports', $csv, 'prices.csv' );
	}

	/**
	 * PRI02 - GET /api/offers/pricing/imports?import_id={import_id}.
	 * The response is a page: { data: [ { import_id, status, lines_in_success, lines_in_error, ... } ] }.
	 */
	public function pricing_import_status( $import_id ) {
		$data = $this->request( 'GET', '/api/offers/pricing/imports', array( 'import_id' => (string) $import_id ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$rows = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		foreach ( $rows as $row ) {
			if ( isset( $row['import_id'] ) && (string) $row['import_id'] === (string) $import_id ) {
				return $row;
			}
		}
		return new WP_Error(
			'kairosync_import_missing',
			__( 'The marketplace did not return this price import.', 'kairosync-for-mirakl' ),
			array( 'status' => 404, 'retry_after' => null, 'body' => wp_json_encode( $data ) )
		);
	}

	/** Error report (CSV text) of a finished pricing import. */
	public function pricing_import_error_report( $import_id ) {
		return $this->request( 'GET', '/api/offers/pricing/imports/' . rawurlencode( (string) $import_id ) . '/error_report', array(), null, array(), true );
	}

	public static function is_terminal_import_status( $status ) {
		return in_array( strtoupper( (string) $status ), self::TERMINAL_IMPORT_STATUSES, true );
	}

	private function csv_import( $path, $csv, $filename ) {
		$boundary = 'kairosync' . md5( uniqid( '', true ) );
		$body     = self::build_multipart( 'file', $filename, 'text/csv', $csv, $boundary );
		$data     = $this->request(
			'POST',
			$path,
			array(),
			$body,
			array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary )
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['import_id'] ) ) {
			return new WP_Error(
				'kairosync_bad_response',
				__( 'The marketplace accepted the file but did not return an import_id.', 'kairosync-for-mirakl' ),
				array( 'status' => 0, 'retry_after' => null, 'body' => wp_json_encode( $data ) )
			);
		}
		return (string) $data['import_id'];
	}

	/** Builds a multipart/form-data body with a single file part. */
	public static function build_multipart( $field, $filename, $mime, $contents, $boundary ) {
		return '--' . $boundary . "\r\n"
			. 'Content-Disposition: form-data; name="' . $field . '"; filename="' . $filename . '"' . "\r\n"
			. 'Content-Type: ' . $mime . "\r\n\r\n"
			. $contents . "\r\n"
			. '--' . $boundary . "--\r\n";
	}

	/* ------------------------------------------------------------------ */
	/* Orders: OR11 / OR21 / OR23 / OR24                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * OR11 - GET /api/orders.
	 *
	 * @param array $args order_state_codes (string|array), start_update_date (ISO 8601), max, offset, order_ids.
	 * @return array|WP_Error { orders: array, total_count: int }
	 */
	public function get_orders( array $args = array() ) {
		if ( isset( $args['order_state_codes'] ) && is_array( $args['order_state_codes'] ) ) {
			$args['order_state_codes'] = implode( ',', $args['order_state_codes'] );
		}
		if ( isset( $args['order_ids'] ) && is_array( $args['order_ids'] ) ) {
			$args['order_ids'] = implode( ',', $args['order_ids'] );
		}
		$data = $this->request( 'GET', '/api/orders', $args );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return array(
			'orders'      => isset( $data['orders'] ) && is_array( $data['orders'] ) ? $data['orders'] : array(),
			'total_count' => isset( $data['total_count'] ) ? (int) $data['total_count'] : 0,
		);
	}

	/**
	 * OR21 - PUT /api/orders/{id}/accept. Every order line must be listed.
	 *
	 * @param string $order_id Mirakl order id.
	 * @param array  $lines    List of array( 'id' => order_line_id, 'accepted' => bool ).
	 */
	public function accept_order( $order_id, array $lines ) {
		$payload = array( 'order_lines' => array() );
		foreach ( $lines as $line ) {
			$payload['order_lines'][] = array(
				'id'       => (string) $line['id'],
				'accepted' => (bool) $line['accepted'],
			);
		}
		return $this->request( 'PUT', '/api/orders/' . rawurlencode( (string) $order_id ) . '/accept', array(), wp_json_encode( $payload ), array( 'Content-Type' => 'application/json' ) );
	}

	/**
	 * OR23 - PUT /api/orders/{id}/tracking.
	 *
	 * @param array $tracking Keys: carrier_code, carrier_name, carrier_url, tracking_number.
	 */
	public function set_tracking( $order_id, array $tracking ) {
		$payload = array_filter(
			array(
				'carrier_code'    => isset( $tracking['carrier_code'] ) ? (string) $tracking['carrier_code'] : '',
				'carrier_name'    => isset( $tracking['carrier_name'] ) ? (string) $tracking['carrier_name'] : '',
				'carrier_url'     => isset( $tracking['carrier_url'] ) ? (string) $tracking['carrier_url'] : '',
				'tracking_number' => isset( $tracking['tracking_number'] ) ? (string) $tracking['tracking_number'] : '',
			),
			'strlen'
		);
		return $this->request( 'PUT', '/api/orders/' . rawurlencode( (string) $order_id ) . '/tracking', array(), wp_json_encode( $payload ), array( 'Content-Type' => 'application/json' ) );
	}

	/** OR24 - PUT /api/orders/{id}/ship (empty body, Content-Length: 0). */
	public function ship_order( $order_id ) {
		return $this->request( 'PUT', '/api/orders/' . rawurlencode( (string) $order_id ) . '/ship', array(), '', array( 'Content-Length' => '0' ) );
	}

	/* ------------------------------------------------------------------ */
	/* HTTP layer                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * @param string       $method  HTTP verb.
	 * @param string       $path    Path including "/api".
	 * @param array        $query   Query parameters (shop_id is added automatically).
	 * @param string|null  $body    Raw body.
	 * @param array        $headers Extra headers.
	 * @param bool         $raw     Return the body as text instead of decoding JSON.
	 * @return array|string|WP_Error Decoded JSON (empty array for 204), raw text if $raw.
	 */
	public function request( $method, $path, array $query = array(), $body = null, array $headers = array(), $raw = false ) {
		if ( '' === $this->base_url || ! self::is_valid_base_url( $this->base_url ) ) {
			return new WP_Error( 'kairosync_bad_url', __( 'Invalid base URL. It must be an HTTPS URL.', 'kairosync-for-mirakl' ), array( 'status' => 0, 'retry_after' => null, 'body' => '' ) );
		}
		if ( '' === $this->api_key ) {
			return new WP_Error( 'kairosync_no_key', __( 'The API key is empty.', 'kairosync-for-mirakl' ), array( 'status' => 0, 'retry_after' => null, 'body' => '' ) );
		}

		if ( '' !== $this->shop_id && ! isset( $query['shop_id'] ) ) {
			$query['shop_id'] = $this->shop_id;
		}
		$url = $this->base_url . $path;
		if ( $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		$args = array(
			'method'      => strtoupper( $method ),
			'timeout'     => $this->timeout,
			'redirection' => 0,
			'headers'     => array_merge(
				array(
					'Authorization' => $this->api_key, // Mirakl: raw key, no "Bearer".
					'Accept'        => $raw ? 'text/csv, application/json' : 'application/json',
					'User-Agent'    => 'KairoSync-for-Mirakl/' . ( defined( 'KAIROSYNC_VERSION' ) ? KAIROSYNC_VERSION : 'dev' ),
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'kairosync_network',
				sprintf(
					/* translators: %s: technical error message */
					__( 'Could not reach the marketplace (%s). Check the base URL and your server connectivity.', 'kairosync-for-mirakl' ),
					$response->get_error_message()
				),
				array( 'status' => 0, 'retry_after' => null, 'body' => '' )
			);
		}

		$status      = (int) wp_remote_retrieve_response_code( $response );
		$resp_body   = (string) wp_remote_retrieve_body( $response );
		$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
		$retry_after = ( '' !== $retry_after && is_numeric( $retry_after ) ) ? (int) $retry_after : null;

		if ( $status >= 200 && $status < 300 ) {
			if ( $raw ) {
				return $resp_body;
			}
			if ( '' === trim( $resp_body ) ) {
				return array();
			}
			$data = json_decode( $resp_body, true );
			return is_array( $data ) ? $data : array();
		}

		return new WP_Error(
			'kairosync_http_' . $status,
			self::diagnose( $status, $resp_body, $retry_after ),
			array( 'status' => $status, 'retry_after' => $retry_after, 'body' => $resp_body )
		);
	}

	/** Human readable diagnosis for the seller. */
	public static function diagnose( $status, $body = '', $retry_after = null ) {
		$detail = '';
		$json   = json_decode( (string) $body, true );
		if ( is_array( $json ) && ! empty( $json['message'] ) ) {
			$detail = ' ' . sprintf( /* translators: %s: message returned by the marketplace */ __( 'Marketplace says: "%s"', 'kairosync-for-mirakl' ), wp_strip_all_tags( (string) $json['message'] ) );
		}
		switch ( (int) $status ) {
			case 401:
				return __( 'Authentication failed (401): the API key is wrong, expired or missing. Copy it again from your marketplace seller account and paste it without spaces or "Bearer".', 'kairosync-for-mirakl' ) . $detail;
			case 403:
				return __( 'Access denied (403): the API key is valid but it has no permission for this operation (or this shop_id). Ask the marketplace to enable the API roles for offers and orders.', 'kairosync-for-mirakl' ) . $detail;
			case 404:
				return __( 'Not found (404): check the base URL, the shop_id and that the resource exists.', 'kairosync-for-mirakl' ) . $detail;
			case 409:
				return __( 'Conflict (409): the order is not in a state that allows this action.', 'kairosync-for-mirakl' ) . $detail;
			case 429:
				$wait = null !== $retry_after ? sprintf( /* translators: %d: seconds */ __( ' Retrying automatically in about %d seconds.', 'kairosync-for-mirakl' ), (int) $retry_after ) : __( ' It will be retried automatically.', 'kairosync-for-mirakl' );
				return __( 'Too many requests (429): the marketplace is rate limiting this account.', 'kairosync-for-mirakl' ) . $wait . $detail;
			default:
				if ( $status >= 500 ) {
					return sprintf( /* translators: %d: HTTP status */ __( 'The marketplace had a temporary problem (%d). It will be retried automatically.', 'kairosync-for-mirakl' ), (int) $status ) . $detail;
				}
				return sprintf( /* translators: %d: HTTP status */ __( 'The marketplace rejected the request (%d).', 'kairosync-for-mirakl' ), (int) $status ) . $detail;
		}
	}

	/** HTTP status stored in a client WP_Error (0 when not an HTTP error). */
	public static function error_status( $error ) {
		if ( is_wp_error( $error ) ) {
			$data = $error->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) ) {
				return (int) $data['status'];
			}
		}
		return 0;
	}

	/** Seconds to wait before retrying: Retry-After for 429, 60 for 5xx/network, null if not retryable. */
	public static function retry_delay( $error ) {
		$status = self::error_status( $error );
		$data   = is_wp_error( $error ) ? $error->get_error_data() : array();
		if ( 429 === $status ) {
			return ! empty( $data['retry_after'] ) ? max( 5, (int) $data['retry_after'] ) : 60;
		}
		if ( 0 === $status || $status >= 500 ) {
			return 60;
		}
		return null;
	}
}
