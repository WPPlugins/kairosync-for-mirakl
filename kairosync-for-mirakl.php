<?php
/**
 * Plugin Name:       KairoSync for Mirakl
 * Plugin URI:        https://kairostudiolab.com/kairosync-for-mirakl
 * Description:       Connect WooCommerce with Mirakl-based marketplaces (Carrefour, El Corte Inglés, PcComponentes, Leroy Merlin, Decathlon, MediaMarkt, Worten): stock, prices, orders and tracking.
 * Version:           0.3.4
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 * Author:            Kairo Studio
 * Author URI:        https://kairostudiolab.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kairosync-for-mirakl
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'ABSPATH' ) || exit;

define( 'KAIROSYNC_VERSION', '0.3.4' );
define( 'KAIROSYNC_FILE', __FILE__ );
define( 'KAIROSYNC_DIR', plugin_dir_path( __FILE__ ) );
define( 'KAIROSYNC_URL', plugin_dir_url( __FILE__ ) );

// Declare compatibility with High-Performance Order Storage (custom order tables).
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

require_once KAIROSYNC_DIR . 'includes/class-kairosync-plugin.php';

register_activation_hook( __FILE__, array( 'KairoSync_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'KairoSync_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'KairoSync_Plugin', 'instance' ), 20 );
