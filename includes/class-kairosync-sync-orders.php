<?php
/**
 * Mirakl orders <-> WooCommerce orders (HPOS compatible: only the WC order CRUD API, never direct post meta).
 *
 * Flow: OR11 polling -> WC order (on-hold) -> OR21 accept (manual or auto) -> shipped in WC ->
 *       OR23 tracking -> OR24 confirm shipment.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Sync_Orders {

	const HOOK_POLL = 'kairosync_poll_orders';
	const HOOK_SHIP = 'kairosync_push_shipment';
	const GROUP     = 'kairosync';

	const META_ORDER_ID   = '_kairosync_mirakl_order_id';
	const META_CONNECTION = '_kairosync_connection_id';
	const META_STATE      = '_kairosync_mirakl_state';
	const META_LINES      = '_kairosync_order_lines';
	const META_ACCEPTED   = '_kairosync_accepted';
	const META_TRACK_SENT = '_kairosync_tracking_sent';
	const META_SHIPPED    = '_kairosync_shipped';
	const META_CARRIER    = '_kairosync_carrier_code';
	const META_CARRIER_N  = '_kairosync_carrier_name';
	const META_TRACKING   = '_kairosync_tracking_number';
	const META_UNMAPPED   = '_kairosync_unmapped_skus';

	/** @var int Orders auto-accepted during the current poll. */
	private $accepted_count = 0;

	const PAGE_SIZE = 100;
	/** Overlap (seconds) between polls so late updates are never missed. */
	const POLL_OVERLAP = 300;

	public function register() {
		add_action( self::HOOK_POLL, array( $this, 'poll' ), 10, 1 );
		add_action( self::HOOK_SHIP, array( $this, 'push_shipment_action' ), 10, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'maybe_auto_push_shipment' ), 20, 1 );
	}

	/* ------------------------------------------------------------------ */
	/* OR11 polling                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array|WP_Error|null { created, updated, accepted }
	 */
	public function poll( $connection_id ) {
		$connection = KairoSync_Settings::get_connection( $connection_id );
		if ( ! $connection || empty( $connection['enabled'] ) ) {
			return null;
		}
		if ( ! isset( KairoSync_Settings::get_active_connections()[ $connection_id ] ) ) {
			return null;
		}

		$endpoint   = 'GET /api/orders';
		$client     = new KairoSync_API_Client( $connection );
		$poll_start = time();
		$last       = (int) get_option( 'kairosync_last_poll_' . $connection_id, 0 );
		$args       = array(
			'order_state_codes' => array( 'WAITING_ACCEPTANCE', 'SHIPPING', 'SHIPPED', 'CANCELED', 'REFUSED' ),
			'max'               => self::PAGE_SIZE,
			'offset'            => 0,
		);
		if ( $last > 0 ) {
			$args['start_update_date'] = gmdate( 'Y-m-d\TH:i:s\Z', max( 0, $last - self::POLL_OVERLAP ) );
		}

		$summary              = array( 'created' => 0, 'updated' => 0, 'accepted' => 0 );
		$this->accepted_count = 0;
		do {
			$page = $client->get_orders( $args );
			if ( is_wp_error( $page ) ) {
				KairoSync_Logger::api_error( $page, $endpoint, array( 'connection' => $connection_id ) );
				KairoSync_Health::record_failure( $connection_id, 'orders', $page );
				$delay = KairoSync_API_Client::retry_delay( $page );
				if ( null !== $delay ) {
					KairoSync_Plugin::schedule_single( time() + $delay, self::HOOK_POLL, array( $connection_id ) );
				}
				return $page;
			}
			foreach ( $page['orders'] as $mirakl_order ) {
				$result = $this->import_order( $connection, $mirakl_order );
				if ( isset( $summary[ $result ] ) ) {
					$summary[ $result ]++;
				}
			}
			$args['offset'] += self::PAGE_SIZE;
		} while ( $args['offset'] < $page['total_count'] );

		$summary['accepted'] = $this->accepted_count;

		update_option( 'kairosync_last_poll_' . $connection_id, $poll_start, false );
		if ( $summary['created'] || $summary['updated'] ) {
			KairoSync_Logger::info(
				/* translators: 1: new orders, 2: updated orders */
				sprintf( __( 'Orders synced: %1$d new, %2$d updated.', 'kairosync-for-mirakl' ), $summary['created'], $summary['updated'] ),
				array( 'connection' => $connection_id, 'endpoint' => $endpoint )
			);
		}
		if ( class_exists( 'KairoSync_Review_Notice' ) ) {
			KairoSync_Review_Notice::record_success();
		}
		KairoSync_Health::record_success( $connection_id, 'orders' );
		return $summary;
	}

	/**
	 * Creates or updates a WooCommerce order from a Mirakl order.
	 *
	 * @return string created|updated|none
	 */
	public function import_order( array $connection, array $mo ) {
		if ( empty( $mo['order_id'] ) ) {
			return 'none';
		}
		$mirakl_id = (string) $mo['order_id'];
		$conn_id   = $connection['id'];
		$existing  = $this->find_wc_order( $conn_id, $mirakl_id );

		if ( $existing ) {
			return $this->update_existing( $existing, $mo ) ? 'updated' : 'none';
		}

		// Do not create orders that are already closed on the marketplace side.
		$state = isset( $mo['order_state'] ) ? (string) $mo['order_state'] : '';
		if ( in_array( $state, array( 'CANCELED', 'REFUSED' ), true ) ) {
			return 'none';
		}
		$order = wc_create_order( array( 'status' => 'pending', 'created_via' => 'kairosync' ) );
		if ( is_wp_error( $order ) || ! $order ) {
			KairoSync_Logger::error( __( 'WooCommerce could not create the order.', 'kairosync-for-mirakl' ), array( 'connection' => $conn_id, 'order_id' => $mirakl_id ) );
			return 'none';
		}

		// Meta first, so a crash after this point can never lead to a duplicate on the next poll.
		$order->update_meta_data( self::META_ORDER_ID, $mirakl_id );
		$order->update_meta_data( self::META_CONNECTION, $conn_id );
		$order->save();

		$this->fill_order( $order, $connection, $mo );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: marketplace label, 2: Mirakl order id */
				__( 'Order imported from %1$s (Mirakl order %2$s).', 'kairosync-for-mirakl' ),
				$connection['label'],
				$mirakl_id
			)
		);
		KairoSync_Logger::info(
			/* translators: 1: Mirakl order id, 2: WooCommerce order number */
			sprintf( __( 'New order %1$s imported as WooCommerce order #%2$s.', 'kairosync-for-mirakl' ), $mirakl_id, $order->get_id() ),
			array( 'connection' => $conn_id, 'order_id' => $mirakl_id, 'endpoint' => 'GET /api/orders' )
		);

		$this->apply_state( $order, $state );
		if ( 'WAITING_ACCEPTANCE' === $state && $this->should_auto_accept( $order ) ) {
			if ( ! is_wp_error( $this->accept_order( $order ) ) ) {
				$this->accepted_count++;
			}
		}
		return 'created';
	}

	private function find_wc_order( $conn_id, $mirakl_id ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'meta_query' => array(
					'relation' => 'AND',
					array( 'key' => self::META_ORDER_ID, 'value' => $mirakl_id ),
					array( 'key' => self::META_CONNECTION, 'value' => $conn_id ),
				),
			)
		);
		return $orders ? reset( $orders ) : null;
	}

	/** Public lookup used by tests and the admin. */
	public function get_wc_order( $conn_id, $mirakl_id ) {
		return $this->find_wc_order( $conn_id, $mirakl_id );
	}

	private function fill_order( $order, array $connection, array $mo ) {
		$unmapped = array();
		$lines    = array();
		$items    = isset( $mo['order_lines'] ) && is_array( $mo['order_lines'] ) ? $mo['order_lines'] : array();

		foreach ( $items as $line ) {
			$sku        = isset( $line['offer_sku'] ) ? (string) $line['offer_sku'] : '';
			$product_id = $sku ? wc_get_product_id_by_sku( $sku ) : 0;
			$product    = $product_id ? wc_get_product( $product_id ) : false;
			$qty        = isset( $line['quantity'] ) ? max( 1, (int) $line['quantity'] ) : 1;
			$total      = isset( $line['total_price'] ) ? (float) $line['total_price'] : 0.0;

			$item = new WC_Order_Item_Product();
			if ( $product ) {
				$item->set_product( $product );
			} else {
				$unmapped[] = $sku;
				$item->set_name( isset( $line['product_title'] ) ? (string) $line['product_title'] : $sku );
			}
			$item->set_quantity( $qty );
			$item->set_subtotal( $total );
			$item->set_total( $total );
			if ( $sku ) {
				$item->add_meta_data( '_kairosync_sku', $sku, true );
			}
			$order->add_item( $item );
			if ( isset( $line['order_line_id'] ) ) {
				$lines[] = (string) $line['order_line_id'];
			}
		}

		$shipping = isset( $mo['shipping_price'] ) ? (float) $mo['shipping_price'] : 0.0;
		if ( $shipping > 0 ) {
			$ship = new WC_Order_Item_Shipping();
			$ship->set_method_title( __( 'Marketplace shipping', 'kairosync-for-mirakl' ) );
			$ship->set_total( $shipping );
			$order->add_item( $ship );
		}

		$customer = isset( $mo['customer'] ) && is_array( $mo['customer'] ) ? $mo['customer'] : array();
		$billing  = isset( $customer['billing_address'] ) && is_array( $customer['billing_address'] ) ? $customer['billing_address'] : array();
		$shipto   = isset( $customer['shipping_address'] ) && is_array( $customer['shipping_address'] ) ? $customer['shipping_address'] : $billing;
		$email    = isset( $mo['customer_notification_email'] ) ? (string) $mo['customer_notification_email'] : '';

		$order->set_address( $this->wc_address( $billing, $customer, $email ), 'billing' );
		$order->set_address( $this->wc_address( $shipto, $customer, '' ), 'shipping' );
		$order->set_currency( isset( $mo['currency_iso_code'] ) ? (string) $mo['currency_iso_code'] : 'EUR' );
		$order->set_payment_method_title( $connection['label'] );
		// Taxes are settled by the marketplace: totals are taken exactly as Mirakl reports them.
		$order->set_total( isset( $mo['total_price'] ) ? (float) $mo['total_price'] : 0.0 );

		$order->update_meta_data( self::META_LINES, wp_json_encode( $lines ) );
		if ( $unmapped ) {
			$order->update_meta_data( self::META_UNMAPPED, implode( ',', $unmapped ) );
			$order->add_order_note(
				sprintf(
					/* translators: %s: SKUs */
					__( 'Warning: these marketplace SKUs do not exist in WooCommerce: %s. Auto-accept is disabled for this order.', 'kairosync-for-mirakl' ),
					implode( ', ', $unmapped )
				)
			);
		}
	}

	private function wc_address( array $a, array $customer, $email ) {
		$first = isset( $a['firstname'] ) ? $a['firstname'] : ( isset( $customer['firstname'] ) ? $customer['firstname'] : '' );
		$last  = isset( $a['lastname'] ) ? $a['lastname'] : ( isset( $customer['lastname'] ) ? $customer['lastname'] : '' );
		$addr  = array(
			'first_name' => $first,
			'last_name'  => $last,
			'company'    => isset( $a['company'] ) ? $a['company'] : '',
			'address_1'  => isset( $a['street_1'] ) ? $a['street_1'] : '',
			'address_2'  => isset( $a['street_2'] ) ? $a['street_2'] : '',
			'postcode'   => isset( $a['zip_code'] ) ? $a['zip_code'] : '',
			'city'       => isset( $a['city'] ) ? $a['city'] : '',
			'state'      => isset( $a['state'] ) ? $a['state'] : '',
			'country'    => isset( $a['country'] ) ? $a['country'] : ( isset( $a['country_iso_code'] ) ? $a['country_iso_code'] : '' ),
			'phone'      => isset( $a['phone'] ) ? $a['phone'] : '',
		);
		if ( '' !== $email ) {
			$addr['email'] = $email;
		}
		return array_map( 'sanitize_text_field', $addr );
	}

	/** Maps the Mirakl state to a WooCommerce status and stores the Mirakl state. */
	private function apply_state( $order, $state ) {
		$map = array(
			'WAITING_ACCEPTANCE' => 'on-hold',
			'WAITING_DEBIT'      => 'on-hold',
			'WAITING_DEBIT_PAYMENT' => 'on-hold',
			'SHIPPING'           => 'processing',
			'SHIPPED'            => 'completed',
			'TO_COLLECT'         => 'processing',
			'RECEIVED'           => 'completed',
			'CLOSED'             => 'completed',
			'CANCELED'           => 'cancelled',
			'REFUSED'            => 'cancelled',
		);
		$order->update_meta_data( self::META_STATE, $state );
		if ( isset( $map[ $state ] ) ) {
			$target = $map[ $state ];
			if ( $order->get_status() !== $target ) {
				$order->set_status( $target, __( 'Marketplace status:', 'kairosync-for-mirakl' ) . ' ' . $state . '.', false );
			}
		}
		$order->save();
	}

	private function update_existing( $order, array $mo ) {
		$state = isset( $mo['order_state'] ) ? (string) $mo['order_state'] : '';
		if ( '' === $state || $order->get_meta( self::META_STATE ) === $state ) {
			return false;
		}
		// Shipped from WooCommerce side: the status is already "completed" and OR24 was pushed by us.
		$this->apply_state( $order, $state );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* OR21 accept                                                         */
	/* ------------------------------------------------------------------ */

	public function should_auto_accept( $order ) {
		if ( ! KairoSync_Settings::get( 'auto_accept' ) ) {
			return false;
		}
		if ( $order->get_meta( self::META_UNMAPPED ) ) {
			return false;
		}
		// Only accept if WooCommerce still has the stock (on-hold orders already reserved it, so compare >= 0).
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( ! $product ) {
				return false;
			}
			if ( $product->managing_stock() && null !== $product->get_stock_quantity() && (int) $product->get_stock_quantity() < 0 ) {
				return false;
			}
			if ( ! $product->managing_stock() && 'outofstock' === $product->get_stock_status() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Accepts every line of the order in Mirakl (OR21).
	 *
	 * @return true|WP_Error
	 */
	public function accept_order( $order ) {
		$mirakl_id = (string) $order->get_meta( self::META_ORDER_ID );
		$conn_id   = (string) $order->get_meta( self::META_CONNECTION );
		$conn      = KairoSync_Settings::get_connection( $conn_id );
		$ctx       = array( 'connection' => $conn_id, 'order_id' => $mirakl_id, 'endpoint' => 'PUT /api/orders/' . $mirakl_id . '/accept' );
		if ( '' === $mirakl_id || ! $conn ) {
			return new WP_Error( 'kairosync_not_mirakl', __( 'This is not a marketplace order or its connection no longer exists.', 'kairosync-for-mirakl' ) );
		}
		if ( 'WAITING_ACCEPTANCE' !== $order->get_meta( self::META_STATE ) ) {
			return new WP_Error( 'kairosync_state', __( 'The order is not waiting for acceptance.', 'kairosync-for-mirakl' ) );
		}
		$line_ids = json_decode( (string) $order->get_meta( self::META_LINES ), true );
		if ( ! is_array( $line_ids ) || ! $line_ids ) {
			return new WP_Error( 'kairosync_no_lines', __( 'The order has no marketplace order lines stored.', 'kairosync-for-mirakl' ) );
		}
		$lines = array();
		foreach ( $line_ids as $id ) {
			$lines[] = array( 'id' => $id, 'accepted' => true );
		}

		$client = new KairoSync_API_Client( $conn );
		$res    = $client->accept_order( $mirakl_id, $lines );
		if ( is_wp_error( $res ) ) {
			KairoSync_Logger::api_error( $res, $ctx['endpoint'], $ctx );
			$order->add_order_note( __( 'Mirakl acceptance failed:', 'kairosync-for-mirakl' ) . ' ' . $res->get_error_message() );
			return $res;
		}
		$order->update_meta_data( self::META_ACCEPTED, 1 );
		$this->apply_state( $order, 'SHIPPING' );
		$order->add_order_note( __( 'Order accepted in the marketplace (OR21).', 'kairosync-for-mirakl' ) );
		KairoSync_Logger::info( sprintf( /* translators: %s: Mirakl order id */ __( 'Order %s accepted in the marketplace.', 'kairosync-for-mirakl' ), $mirakl_id ), $ctx );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* OR23 tracking + OR24 ship                                           */
	/* ------------------------------------------------------------------ */

	/** Tracking data: KairoSync meta first, then the "WooCommerce Shipment Tracking" plugin. */
	public function get_tracking_data( $order ) {
		$number  = (string) $order->get_meta( self::META_TRACKING );
		$code    = (string) $order->get_meta( self::META_CARRIER );
		$name    = (string) $order->get_meta( self::META_CARRIER_N );
		$url     = '';
		if ( '' === $number ) {
			$items = $order->get_meta( '_wc_shipment_tracking_items' );
			if ( is_array( $items ) && $items ) {
				$first  = reset( $items );
				$number = isset( $first['tracking_number'] ) ? (string) $first['tracking_number'] : '';
				$name   = isset( $first['tracking_provider'] ) ? (string) $first['tracking_provider'] : ( isset( $first['custom_tracking_provider'] ) ? (string) $first['custom_tracking_provider'] : '' );
				$url    = isset( $first['custom_tracking_link'] ) ? (string) $first['custom_tracking_link'] : '';
			}
		}
		if ( '' === $code ) {
			$code = (string) KairoSync_Settings::get( 'default_carrier_code' );
		}
		if ( '' === $name ) {
			$name = (string) KairoSync_Settings::get( 'default_carrier_name' );
		}
		return array(
			'tracking_number' => $number,
			'carrier_code'    => $code,
			'carrier_name'    => $name,
			'carrier_url'     => $url,
		);
	}

	public function maybe_auto_push_shipment( $order_id ) {
		if ( ! KairoSync_Settings::get( 'auto_tracking' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || '' === (string) $order->get_meta( self::META_ORDER_ID ) ) {
			return;
		}
		KairoSync_Plugin::enqueue_async( self::HOOK_SHIP, array( (int) $order_id ), true ); // Unique: Completed can fire twice.
	}

	public function push_shipment_action( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$res = $this->push_shipment( $order );
			if ( is_wp_error( $res ) ) {
				$delay = KairoSync_API_Client::retry_delay( $res );
				if ( null !== $delay ) {
					KairoSync_Plugin::schedule_single( time() + $delay, self::HOOK_SHIP, array( (int) $order_id ) );
				}
			}
		}
	}

	/**
	 * Sends tracking (OR23) and confirms the shipment (OR24). Idempotent: each step runs once.
	 *
	 * @return true|WP_Error
	 */
	public function push_shipment( $order ) {
		$mirakl_id = (string) $order->get_meta( self::META_ORDER_ID );
		$conn_id   = (string) $order->get_meta( self::META_CONNECTION );
		$conn      = KairoSync_Settings::get_connection( $conn_id );
		if ( '' === $mirakl_id || ! $conn ) {
			return new WP_Error( 'kairosync_not_mirakl', __( 'This is not a marketplace order or its connection no longer exists.', 'kairosync-for-mirakl' ) );
		}
		if ( $order->get_meta( self::META_SHIPPED ) ) {
			return true;
		}
		if ( 'SHIPPING' !== $order->get_meta( self::META_STATE ) ) {
			return new WP_Error( 'kairosync_state', __( 'The order must be accepted in the marketplace (status SHIPPING) before it can be shipped.', 'kairosync-for-mirakl' ) );
		}

		$client = new KairoSync_API_Client( $conn );
		$base   = array( 'connection' => $conn_id, 'order_id' => $mirakl_id );

		if ( ! $order->get_meta( self::META_TRACK_SENT ) ) {
			$tracking = $this->get_tracking_data( $order );
			if ( '' === $tracking['tracking_number'] || ( '' === $tracking['carrier_code'] && '' === $tracking['carrier_name'] ) ) {
				$msg = __( 'Tracking not sent: enter the carrier and the tracking number in the "KairoSync / Marketplace" box of the order.', 'kairosync-for-mirakl' );
				$order->add_order_note( $msg );
				KairoSync_Logger::warning( $msg, $base + array( 'endpoint' => 'PUT /api/orders/' . $mirakl_id . '/tracking' ) );
				return new WP_Error( 'kairosync_no_tracking', $msg );
			}
			$ep  = 'PUT /api/orders/' . $mirakl_id . '/tracking';
			$res = $client->set_tracking( $mirakl_id, $tracking );
			if ( is_wp_error( $res ) ) {
				KairoSync_Logger::api_error( $res, $ep, $base );
				$order->add_order_note( __( 'Mirakl tracking failed:', 'kairosync-for-mirakl' ) . ' ' . $res->get_error_message() );
				return $res;
			}
			$order->update_meta_data( self::META_TRACK_SENT, 1 );
			$order->save();
			KairoSync_Logger::info( sprintf( /* translators: %s: tracking number */ __( 'Tracking %s sent to the marketplace.', 'kairosync-for-mirakl' ), $tracking['tracking_number'] ), $base + array( 'endpoint' => $ep ) );
		}

		$ep  = 'PUT /api/orders/' . $mirakl_id . '/ship';
		$res = $client->ship_order( $mirakl_id );
		if ( is_wp_error( $res ) ) {
			KairoSync_Logger::api_error( $res, $ep, $base );
			$order->add_order_note( __( 'Mirakl shipment confirmation failed:', 'kairosync-for-mirakl' ) . ' ' . $res->get_error_message() );
			return $res;
		}
		$order->update_meta_data( self::META_SHIPPED, 1 );
		$order->update_meta_data( self::META_STATE, 'SHIPPED' );
		$order->add_order_note( __( 'Shipment confirmed in the marketplace (OR23 + OR24).', 'kairosync-for-mirakl' ) );
		$order->save();
		KairoSync_Logger::info( sprintf( /* translators: %s: Mirakl order id */ __( 'Order %s marked as shipped in the marketplace.', 'kairosync-for-mirakl' ), $mirakl_id ), $base + array( 'endpoint' => $ep ) );
		return true;
	}
}
