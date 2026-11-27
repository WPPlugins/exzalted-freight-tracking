<?php
/**
 * Plugin Name:       ExZalted Freight Tracking & Quotes
 * Plugin URI:        https://exzalted.com/product/exzalted-freight-tracking/
 * Description:       Shipment tracking, multi-step freight quote requests, a lead inbox and customer status emails for logistics websites. Standalone: no WooCommerce required.
 * Version:           1.0.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            ExZalted
 * Author URI:        https://exzalted.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       exzalted-freight-tracking
 * Domain Path:       /languages
 *
 * @package ExZalted_Freight_Tracking
 */

defined( 'ABSPATH' ) || exit;

define( 'CONSIGNLY_VERSION', '1.0.1' );
define( 'CONSIGNLY_DB_VERSION', '3' );

// Bump when the extension hooks (schema/estimate filters) change incompatibly. Add-ons can check this.
define( 'CONSIGNLY_INTEGRATION_API', '1' );
define( 'CONSIGNLY_FILE', __FILE__ );
define( 'CONSIGNLY_DIR', plugin_dir_path( __FILE__ ) );
define( 'CONSIGNLY_URL', plugin_dir_url( __FILE__ ) );

require_once CONSIGNLY_DIR . 'includes/class-consignly-settings.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-security.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-db.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-mailer.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-form.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-estimator.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-tracking.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-quotes.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-portal.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-flow.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-blocks.php';
require_once CONSIGNLY_DIR . 'includes/class-consignly-privacy.php';

register_activation_hook( __FILE__, array( 'Consignly_DB', 'install' ) );

/**
 * Boot the plugin.
 */
function consignly_boot() {
	Consignly_DB::maybe_upgrade();
	Consignly_Settings::init();
	Consignly_Estimator::init();
	Consignly_Tracking::init();
	Consignly_Quotes::init();
	Consignly_Blocks::init();
	Consignly_Portal::init();
	Consignly_Flow::init();
	Consignly_Privacy::init();

	if ( is_admin() ) {
		require_once CONSIGNLY_DIR . 'includes/class-consignly-admin.php';
		Consignly_Admin::init();
		require_once CONSIGNLY_DIR . 'includes/class-consignly-promo.php';
		Consignly_Promo::init();
	}

	/**
	 * Fires once the plugin is fully loaded. Add-ons should hook here (or on plugins_loaded priority 20+).
	 */
	do_action( 'consignly_loaded' );
}
add_action( 'plugins_loaded', 'consignly_boot' );
