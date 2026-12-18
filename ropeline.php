<?php
/**
 * Plugin Name:       Ropeline – Stop Card Testing & Login Bots for WooCommerce
 * Plugin URI:        https://getropeline.com
 * Description:       Locks card testers out of your WooCommerce checkout, shows whether your store was already hit in the last 90 days, stops login bots and finds fake accounts.
 * Version:           0.4.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Ropeline
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ropeline
 * WC requires at least: 8.5
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'ROPELINE_VERSION', '0.4.0' );
define( 'ROPELINE_FILE', __FILE__ );
define( 'ROPELINE_DIR', plugin_dir_path( __FILE__ ) );
define( 'ROPELINE_URL', plugin_dir_url( __FILE__ ) );

require_once ROPELINE_DIR . 'includes/class-ropeline-settings.php';
require_once ROPELINE_DIR . 'includes/class-ropeline-log.php';
require_once ROPELINE_DIR . 'includes/class-ropeline-limiter.php';
require_once ROPELINE_DIR . 'includes/class-ropeline-plugin.php';
require_once ROPELINE_DIR . 'includes/class-ropeline-human.php';
require_once ROPELINE_DIR . 'includes/class-ropeline-login-shield.php';
require_once ROPELINE_DIR . 'includes/class-ropeline-glance.php';
require_once ROPELINE_DIR . 'includes/class-ropeline-checkout-lock.php';
if ( is_admin() ) {
	require_once ROPELINE_DIR . 'includes/class-ropeline-admin.php'; // It loads the fake-account check and the card-testing look-back too.
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once ROPELINE_DIR . 'includes/class-ropeline-cli.php'; // wp ropeline unlock.
	Ropeline_CLI::register();
}

register_activation_hook( __FILE__, array( 'Ropeline_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Ropeline_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Ropeline_Plugin', 'boot' ) );

// Ropeline reads and writes orders through WooCommerce's own order methods (the fake-account check
// reads which accounts have orders from whichever order storage WooCommerce uses), so it works with
// WooCommerce's order tables (HPOS) and the checkout block.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ROPELINE_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ROPELINE_FILE, true );
		}
	}
);
