<?php
/**
 * Stock (STO01) and price (PRI01) synchronisation through Action Scheduler.
 * Both Mirakl endpoints are asynchronous: HTTP 201 only means "file received", so the
 * import_id is stored in the log and checked later by KairoSync_Sync_Stock::check_import().
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

class KairoSync_Sync_Stock {

	const HOOK_STOCK  = 'kairosync_sync_stock';
	const HOOK_PRICES = 'kairosync_sync_prices';
	const HOOK_CHECK  = 'kairosync_check_import';
	const GROUP       = 'kairosync';

	const MAX_CHECK_ATTEMPTS = 12;
	const BATCH              = 200;
	const PREVIEW_ROWS       = 20;

	public function register() {
		add_action( self::HOOK_STOCK, array( $this, 'run_stock_sync' ), 10, 1 );
		add_action( self::HOOK_PRICES, array( $this, 'run_price_sync' ), 10, 1 );
		add_action( self::HOOK_CHECK, array( $this, 'check_import' ), 10, 4 );
	}

	/* ---------------- Collecting products ---------------- */

	/**
	 * @param array  $connection Connection (for price rules).
	 * @param string $mode       'stock' or 'prices'.
	 * @return array { items: array[], skipped: int, truncated: bool, warnings: array }
	 */
	public function collect_items( array $connection, $mode ) {
		$scan = $this->scan_catalog( $connection, $mode, false );
		return array(
			'items'     => $scan['items'],
			'skipped'   => $scan['skipped'],
			'truncated' => $scan['truncated'],
			'warnings'  => $scan['warnings'],
		);
	}

	/**
	 * Read-only preview of the stock (and price) that a real STO01/PRI01 run would send.
	 * Never talks to Mirakl.
	 *
	 * @param array $connection Connection (price adjustment).
	 * @return array { rows: array[], total: int, truncated: bool, skipped: int, buffer: int, warnings: array }
	 */
	public function preview_stock( array $connection ) {
		$scan = $this->scan_catalog( $connection, 'stock', true );
		return array(
			'rows'      => $scan['rows'],
			'total'     => count( $scan['items'] ),
			'truncated' => false,
			'skipped'   => $scan['skipped'],
			'buffer'    => (int) KairoSync_Settings::get( 'stock_buffer' ),
			'warnings'  => $scan['warnings'],
		);
	}

	/**
	 * Walks the published catalog once: grouped parents are never offers; children with a
	 * valid unique SKU are. Duplicate SKUs keep the first product (lowest ID).
	 *
	 * @param array  $connection Connection.
	 * @param string $mode       stock|prices.
	 * @param bool   $with_rows  Collect preview rows.
	 * @return array { items, rows, skipped, truncated, warnings }
	 */
	public function scan_catalog( array $connection, $mode, $with_rows = false ) {
		$buffer    = (int) KairoSync_Settings::get( 'stock_buffer' );
		$adjust    = ! empty( $connection['price_adjust_percent'] ) ? (float) $connection['price_adjust_percent'] : 0.0;
		$items     = array();
		$rows      = array();
		$skipped   = 0;
		$page      = 1;
		$seen      = array();
		$warnings  = array(
			'empty_sku'                => array(),
			'duplicate_sku'            => array(),
			'grouped_parents'          => array(),
			'grouped_children_no_sku'  => array(),
		);

		$this->collect_grouped_warnings( $warnings );

		do {
			$products = wc_get_products(
				array(
					'status'  => 'publish',
					'type'    => array( 'simple', 'variation' ),
					'limit'   => self::BATCH,
					'page'    => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'objects',
				)
			);
			foreach ( $products as $product ) {
				$type = $this->product_type( $product );
				$name = method_exists( $product, 'get_name' ) ? (string) $product->get_name() : (string) $product->get_id();
				$id   = (int) $product->get_id();

				if ( 'grouped' === $type ) {
					$warnings['grouped_parents'][] = array(
						'id'   => $id,
						'name' => $name,
						'sku'  => trim( (string) $product->get_sku() ),
					);
					$this->warn_grouped_children( $product, $warnings );
					continue; // Never send a grouped parent as a Mirakl offer.
				}
				if ( ! in_array( $type, array( 'simple', 'variation' ), true ) ) {
					continue; // Variable parents, external products, etc. are not offers.
				}

				$sku = trim( (string) $product->get_sku() );
				if ( '' === $sku ) {
					$warnings['empty_sku'][] = array( 'id' => $id, 'name' => $name, 'type' => $type );
					if ( $this->is_grouped_child( $product ) ) {
						$warnings['grouped_children_no_sku'][] = array( 'id' => $id, 'name' => $name );
					}
					continue;
				}
				if ( isset( $seen[ $sku ] ) ) {
					$warnings['duplicate_sku'][] = array(
						'sku'      => $sku,
						'id'       => $id,
						'name'     => $name,
						'kept_id'  => $seen[ $sku ],
					);
					continue;
				}

				$value = $this->product_value( $product, $mode, $buffer, $adjust );
				if ( null === $value ) {
					$skipped++;
					$seen[ $sku ] = $id; // SKU is taken even if this product has no usable stock/price.
					continue;
				}
				$seen[ $sku ] = $id;
				$items[]      = array( 'sku' => $sku, 'value' => $value );
				if ( $with_rows && count( $rows ) < self::PREVIEW_ROWS ) {
					$price = $this->product_value( $product, 'prices', $buffer, $adjust );
					$wc    = $product->managing_stock() ? (int) $product->get_stock_quantity() : 0;
					if ( ! $product->managing_stock() ) {
						$status = $product->get_stock_status();
						$wc     = ( 'outofstock' === $status || 'onbackorder' === $status ) ? 0 : $wc;
					}
					$rows[] = array(
						'sku'              => $sku,
						'name'             => $name,
						'stock_wc'         => $wc,
						'stock_calculated' => (int) $value,
						'price'            => null === $price ? '' : (string) $price,
					);
				}
			}
			$page++;
		} while ( count( $products ) === self::BATCH );

		$warnings['grouped_children_no_sku'] = $this->unique_warning_rows( $warnings['grouped_children_no_sku'] );

		return array(
			'items'     => $items,
			'rows'      => $rows,
			'skipped'   => $skipped,
			'truncated' => false,
			'warnings'  => $warnings,
		);
	}

	private function product_type( $product ) {
		if ( method_exists( $product, 'get_type' ) ) {
			return (string) $product->get_type();
		}
		return 'simple';
	}

	private function is_grouped_child( $product ) {
		if ( ! method_exists( $product, 'get_parent_id' ) ) {
			return false;
		}
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id <= 0 ) {
			return false;
		}
		$parent = wc_get_product( $parent_id );
		return $parent && 'grouped' === $this->product_type( $parent );
	}

	/** Lists grouped parents (never offers) and children that lack a SKU. */
	private function collect_grouped_warnings( array &$warnings ) {
		$page = 1;
		do {
			$products = wc_get_products(
				array(
					'status'  => 'publish',
					'type'    => array( 'grouped' ),
					'limit'   => self::BATCH,
					'page'    => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'objects',
				)
			);
			foreach ( $products as $product ) {
				if ( 'grouped' !== $this->product_type( $product ) ) {
					continue;
				}
				$warnings['grouped_parents'][] = array(
					'id'   => (int) $product->get_id(),
					'name' => method_exists( $product, 'get_name' ) ? (string) $product->get_name() : (string) $product->get_id(),
					'sku'  => trim( (string) $product->get_sku() ),
				);
				$this->warn_grouped_children( $product, $warnings );
			}
			$page++;
		} while ( count( $products ) === self::BATCH );
	}

	private function warn_grouped_children( $product, array &$warnings ) {
		$children = method_exists( $product, 'get_children' ) ? (array) $product->get_children() : array();
		foreach ( $children as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child ) {
				continue;
			}
			if ( '' === trim( (string) $child->get_sku() ) ) {
				$warnings['grouped_children_no_sku'][] = array(
					'id'   => (int) $child->get_id(),
					'name' => method_exists( $child, 'get_name' ) ? (string) $child->get_name() : (string) $child->get_id(),
				);
			}
		}
	}

	private function unique_warning_rows( array $rows ) {
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = $row;
		}
		return $out;
	}

	/** @return int|string|null Value to send, or null to skip the product. */
	private function product_value( $product, $mode, $buffer, $adjust ) {
		if ( 'prices' === $mode ) {
			$price = $product->get_price();
			if ( '' === $price || (float) $price <= 0 ) {
				return null;
			}
			$price = (float) $price * ( 1 + $adjust / 100 );
			return number_format( round( $price, 2 ), 2, '.', '' );
		}
		if ( $product->managing_stock() ) {
			return max( 0, (int) $product->get_stock_quantity() - $buffer );
		}
		$status = $product->get_stock_status();
		if ( 'outofstock' === $status || 'onbackorder' === $status ) {
			return 0;
		}
		return null; // "In stock" without managed quantity: no safe number to send.
	}

	/* ---------------- CSV ---------------- */

	/** Builds a semicolon separated CSV (Mirakl default). */
	public static function build_csv( array $header, array $rows ) {
		$lines = array( implode( ';', $header ) );
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				$cell = (string) $cell;
				if ( preg_match( '/[;"\r\n]/', $cell ) ) {
					$cell = '"' . str_replace( '"', '""', $cell ) . '"';
				}
				$cells[] = $cell;
			}
			$lines[] = implode( ';', $cells );
		}
		return implode( "\n", $lines ) . "\n";
	}

	public static function stock_csv( array $items ) {
		$rows = array();
		foreach ( $items as $i ) {
			$rows[] = array( $i['sku'], $i['value'] );
		}
		return self::build_csv( array( 'offer-sku', 'quantity' ), $rows );
	}

	public static function price_csv( array $items ) {
		$rows = array();
		foreach ( $items as $i ) {
			$rows[] = array( $i['sku'], $i['value'] );
		}
		return self::build_csv( array( 'offer-sku', 'price' ), $rows );
	}

	/* ---------------- Runners (Action Scheduler callbacks) ---------------- */

	public function run_stock_sync( $connection_id ) {
		return $this->run_sync( $connection_id, 'stock' );
	}

	public function run_price_sync( $connection_id ) {
		return $this->run_sync( $connection_id, 'prices' );
	}

	/**
	 * @return array|WP_Error|null Summary ({ import_id, sent }) for tests and manual runs.
	 */
	private function run_sync( $connection_id, $type ) {
		$connection = KairoSync_Settings::get_connection( $connection_id );
		if ( ! $connection || empty( $connection['enabled'] ) ) {
			return null;
		}
		if ( ! isset( KairoSync_Settings::get_active_connections()[ $connection_id ] ) ) {
			return null;
		}

		$is_stock = ( 'stock' === $type );
		$endpoint = $is_stock ? 'POST /api/offers/stock/imports' : 'POST /api/offers/pricing/imports';
		$ctx      = array( 'connection' => $connection_id, 'endpoint' => $endpoint );
		$data     = $this->collect_items( $connection, $type );
		$this->log_catalog_warnings( $data, $ctx );

		if ( ! $data['items'] ) {
			KairoSync_Logger::info( __( 'Nothing to send: no published products with SKU and a usable stock/price.', 'kairosync-for-mirakl' ), $ctx );
			KairoSync_Health::record_success( $connection_id, $is_stock ? 'stock' : 'prices' );
			return array( 'import_id' => null, 'sent' => 0 );
		}

		$client = new KairoSync_API_Client( $connection );
		if ( $is_stock ) {
			$import_id = $client->stock_import( self::stock_csv( $data['items'] ) );
		} else {
			$import_id = $client->pricing_import( self::price_csv( $data['items'] ) );
		}
		if ( is_wp_error( $import_id ) ) {
			KairoSync_Logger::api_error( $import_id, $endpoint, array( 'connection' => $connection_id ) );
			KairoSync_Health::record_failure( $connection_id, $is_stock ? 'stock' : 'prices', $import_id );
			$this->maybe_retry( $import_id, $is_stock ? self::HOOK_STOCK : self::HOOK_PRICES, array( $connection_id ) );
			return $import_id;
		}

		$ctx['import_id'] = $import_id;
		KairoSync_Logger::info(
			sprintf(
				/* translators: 1: number of SKUs, 2: stock|prices, 3: import id */
				__( 'File with %1$d SKUs (%2$s) sent to the marketplace. Import #%3$s is being processed.', 'kairosync-for-mirakl' ),
				count( $data['items'] ),
				$is_stock ? __( 'stock', 'kairosync-for-mirakl' ) : __( 'prices', 'kairosync-for-mirakl' ),
				$import_id
			),
			$ctx
		);
		KairoSync_Plugin::schedule_single( time() + 30, self::HOOK_CHECK, array( $connection_id, $type, $import_id ) );
		KairoSync_Health::record_success( $connection_id, $is_stock ? 'stock' : 'prices' );

		// Prices ride along with the stock run when enabled.
		if ( $is_stock && KairoSync_Settings::get( 'sync_prices' ) ) {
			KairoSync_Plugin::enqueue_async( self::HOOK_PRICES, array( $connection_id ) );
		}
		return array( 'import_id' => $import_id, 'sent' => count( $data['items'] ) );
	}

	/** Writes catalog safety warnings (empty/duplicate SKUs, grouped parents) to the log. */
	private function log_catalog_warnings( array $data, array $ctx ) {
		$warnings = isset( $data['warnings'] ) && is_array( $data['warnings'] ) ? $data['warnings'] : array();
		if ( ! empty( $warnings['grouped_parents'] ) ) {
			KairoSync_Logger::warning(
				sprintf(
					/* translators: %d: number of grouped products */
					__( 'Skipped %d grouped product(s): grouped parents are not sent as Mirakl offers. Child products with a valid SKU are synced instead.', 'kairosync-for-mirakl' ),
					count( $warnings['grouped_parents'] )
				),
				$ctx
			);
		}
		if ( ! empty( $warnings['empty_sku'] ) ) {
			KairoSync_Logger::warning(
				sprintf(
					/* translators: %d: number of products */
					__( '%d published product(s) or variation(s) have an empty SKU and were skipped.', 'kairosync-for-mirakl' ),
					count( $warnings['empty_sku'] )
				),
				$ctx
			);
		}
		if ( ! empty( $warnings['duplicate_sku'] ) ) {
			$skus = array();
			foreach ( $warnings['duplicate_sku'] as $row ) {
				$skus[] = $row['sku'];
			}
			KairoSync_Logger::warning(
				sprintf(
					/* translators: %s: SKU list */
					__( 'Duplicate SKUs were skipped so each offer is sent once: %s', 'kairosync-for-mirakl' ),
					implode( ', ', array_unique( $skus ) )
				),
				$ctx
			);
		}
		if ( ! empty( $warnings['grouped_children_no_sku'] ) ) {
			KairoSync_Logger::warning(
				sprintf(
					/* translators: %d: number of child products */
					__( '%d grouped child product(s) have no SKU and cannot be synced.', 'kairosync-for-mirakl' ),
					count( $warnings['grouped_children_no_sku'] )
				),
				$ctx
			);
		}
	}

	/**
	 * Polls an import. Re-schedules itself while the marketplace is still processing.
	 * Action Scheduler passes a fourth argument (attempt) that is stored in the args array.
	 *
	 * @return array|WP_Error|null { status, lines_in_error, ... }
	 */
	public function check_import( $connection_id, $type, $import_id, $attempt = 1 ) {
		$connection = KairoSync_Settings::get_connection( $connection_id );
		if ( ! $connection ) {
			return null;
		}
		$is_stock = ( 'stock' === $type );
		$endpoint = $is_stock ? 'GET /api/offers/stock/imports/' . $import_id . '/status' : 'GET /api/offers/pricing/imports?import_id=' . $import_id;
		$ctx      = array( 'connection' => $connection_id, 'endpoint' => $endpoint, 'import_id' => $import_id );
		$client   = new KairoSync_API_Client( $connection );
		$status   = $is_stock ? $client->stock_import_status( $import_id ) : $client->pricing_import_status( $import_id );

		if ( is_wp_error( $status ) ) {
			KairoSync_Logger::api_error( $status, $endpoint, array( 'connection' => $connection_id, 'import_id' => $import_id ) );
			KairoSync_Health::record_failure( $connection_id, $is_stock ? 'stock' : 'prices', $status );
			$delay = KairoSync_API_Client::retry_delay( $status );
			if ( null !== $delay && $attempt < self::MAX_CHECK_ATTEMPTS ) {
				KairoSync_Plugin::schedule_single( time() + $delay, self::HOOK_CHECK, array( $connection_id, $type, $import_id, $attempt + 1 ) );
			}
			return $status;
		}

		$state = isset( $status['status'] ) ? strtoupper( (string) $status['status'] ) : 'UNKNOWN';
		if ( ! KairoSync_API_Client::is_terminal_import_status( $state ) ) {
			if ( $attempt >= self::MAX_CHECK_ATTEMPTS ) {
				KairoSync_Logger::warning(
					/* translators: %s: import id */
					sprintf( __( 'Import #%s is still being processed by the marketplace. KairoSync stopped checking; look at it in your marketplace back office.', 'kairosync-for-mirakl' ), $import_id ),
					$ctx
				);
			} else {
				KairoSync_Plugin::schedule_single( time() + min( 600, 30 * $attempt ), self::HOOK_CHECK, array( $connection_id, $type, $import_id, $attempt + 1 ) );
			}
			return array( 'status' => $state, 'pending' => true );
		}

		$errors = isset( $status['lines_in_error'] ) ? (int) $status['lines_in_error'] : 0;
		$ok     = isset( $status['lines_in_success'] ) ? (int) $status['lines_in_success'] : 0;

		if ( 'COMPLETE' !== $state ) {
			KairoSync_Logger::error(
				/* translators: 1: import id, 2: status */
				sprintf( __( 'Import #%1$s ended with status %2$s. Nothing was updated.', 'kairosync-for-mirakl' ), $import_id, $state ),
				$ctx
			);
			KairoSync_Health::record_failure(
				$connection_id,
				$is_stock ? 'stock' : 'prices',
				new WP_Error( 'kairosync_import_failed', sprintf( /* translators: %s: import status */ __( 'Import ended with status %s.', 'kairosync-for-mirakl' ), $state ) )
			);
		} elseif ( $errors > 0 ) {
			$examples = $this->error_examples( $client, $type, $import_id );
			KairoSync_Logger::warning(
				sprintf(
					/* translators: 1: import id, 2: ok lines, 3: rejected lines, 4: examples */
					__( 'Import #%1$s finished: %2$d lines updated, %3$d rejected by the marketplace.%4$s', 'kairosync-for-mirakl' ),
					$import_id,
					$ok,
					$errors,
					$examples ? ' ' . sprintf( /* translators: %s: examples */ __( 'Examples: %s', 'kairosync-for-mirakl' ), $examples ) : ''
				),
				$ctx
			);
		} else {
			KairoSync_Logger::info(
				/* translators: 1: import id, 2: ok lines */
				sprintf( __( 'Import #%1$s finished correctly: %2$d lines updated.', 'kairosync-for-mirakl' ), $import_id, $ok ),
				$ctx
			);
			if ( class_exists( 'KairoSync_Review_Notice' ) ) {
				KairoSync_Review_Notice::record_success();
			}
			KairoSync_Health::record_success( $connection_id, $is_stock ? 'stock' : 'prices' );
		}
		if ( 'COMPLETE' === $state && $errors > 0 ) {
			KairoSync_Health::record_success( $connection_id, $is_stock ? 'stock' : 'prices' );
		}
		return array( 'status' => $state, 'lines_in_success' => $ok, 'lines_in_error' => $errors, 'pending' => false );
	}

	/** First rejected lines of the error report as "SKU: reason; SKU: reason". */
	private function error_examples( KairoSync_API_Client $client, $type, $import_id ) {
		$csv = ( 'stock' === $type ) ? $client->stock_import_error_report( $import_id ) : $client->pricing_import_error_report( $import_id );
		if ( is_wp_error( $csv ) || ! is_string( $csv ) ) {
			return '';
		}
		$lines  = preg_split( '/\r\n|\n|\r/', trim( $csv ) );
		$header = str_getcsv( (string) array_shift( $lines ), ';' );
		$header = array_map( 'strtolower', array_map( 'trim', $header ) );
		$i_sku  = array_search( 'offer-sku', $header, true );
		if ( false === $i_sku ) {
			$i_sku = array_search( 'sku', $header, true );
		}
		$i_err = array_search( 'error-message', $header, true );
		if ( false === $i_err ) {
			$i_err = array_search( 'error-reason', $header, true );
		}
		if ( false === $i_err && isset( $header[1] ) ) {
			$i_err = 1; // STO03 / PRI03: second column is the error reason.
		}
		if ( false === $i_sku ) {
			$i_sku = 0;
		}
		if ( false === $i_err ) {
			return '';
		}
		$out = array();
		foreach ( array_slice( $lines, 0, 3 ) as $line ) {
			$cells = str_getcsv( $line, ';' );
			if ( isset( $cells[ $i_sku ], $cells[ $i_err ] ) ) {
				$out[] = $cells[ $i_sku ] . ': ' . $cells[ $i_err ];
			}
		}
		return implode( '; ', $out );
	}

	private function maybe_retry( $error, $hook, array $args ) {
		$delay = KairoSync_API_Client::retry_delay( $error );
		if ( null !== $delay ) {
			KairoSync_Plugin::schedule_single( time() + $delay, $hook, $args );
		}
	}
}
