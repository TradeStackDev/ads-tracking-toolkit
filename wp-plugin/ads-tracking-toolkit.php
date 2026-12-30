<?php
/**
 * Plugin Name:       Ads Tracking Toolkit
 * Plugin URI:        https://github.com/TradeStackDev/ads-tracking-toolkit
 * Description:       Server-side conversion tracking for Meta Conversions API and Google Ads Enhanced Conversions, with WooCommerce events, event_id deduplication, and delivery logs.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Adam Johnson
 * Author URI:        https://tradestackdev.com
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       ads-tracking-toolkit
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ATT_VERSION', '1.0.0' );
define( 'ATT_PLUGIN_FILE', __FILE__ );
define( 'ATT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ATT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Support Composer autoloading when `composer install` has been run.
$att_autoloader = ATT_PLUGIN_DIR . 'vendor/autoload.php';
if ( file_exists( $att_autoloader ) ) {
	require_once $att_autoloader;
}

require_once ATT_PLUGIN_DIR . 'includes/class-att-hasher.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-settings.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-log.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-client.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-rest.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-woocommerce.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-frontend.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-admin-log.php';
require_once ATT_PLUGIN_DIR . 'includes/class-att-plugin.php';

register_activation_hook( __FILE__, array( 'ATT_Log', 'install' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		ATT_Plugin::instance()->init();
	}
);
