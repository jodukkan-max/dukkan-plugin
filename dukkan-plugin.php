<?php

/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              https://dukkanjo.com
 * @since             1.0.0
 * @package           Dukkan_Plugin
 *
 * @wordpress-plugin
 * Plugin Name:       Dukkan
 * Plugin URI:        https://dukkanjo.com
 * Description:       WooCommerce companion plugin — REST APIs, product add-ons, dynamic pricing (simple, bulk, BOGO), loyalty points, AI chatbot, TranslatePress integration.
 * Version:           1.0.84
 * Author:            Dukkan Ecommerce LLC
 * Author URI:        https://dukkanjo.com/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       dukkan-plugin
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Currently plugin version.
 * Start at version 1.0.0 and use SemVer - https://semver.org
 * Rename this for your plugin and update it as you release new versions.
 */
define( 'DUKKAN_PLUGIN_VERSION', '1.0.84' );

define( 'DUKKAN_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'DUKKAN_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DUKKAN_WOO_EXTENDED_STATIC_API_KEY', 'yuwqeq436473h4h3rh557448384' );

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-dukkan-plugin-activator.php
 */
function activate_dukkan_plugin() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-activator.php';
	Dukkan_Plugin_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-dukkan-plugin-deactivator.php
 */
function deactivate_dukkan_plugin() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-deactivator.php';
	Dukkan_Plugin_Deactivator::deactivate();
}

register_activation_hook( __FILE__, 'activate_dukkan_plugin' );
register_deactivation_hook( __FILE__, 'deactivate_dukkan_plugin' );

/**
 * Idempotent status migration: appends any missing default (LogesTechs-aligned)
 * order statuses to existing installs without removing user-created statuses.
 *
 * @since 1.0.46
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-activator.php';
add_action( 'plugins_loaded', array( 'Dukkan_Plugin_Activator', 'maybe_migrate_statuses' ) );

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since    1.0.0
 */
function run_dukkan_plugin() {

	$plugin = new Dukkan_Plugin();
	$plugin->run();

}
add_action( 'plugins_loaded', 'run_dukkan_plugin' );

/**
 * Register the self-update mechanism powered by a GitHub-
 * hosted version.json file. No wordpress.org listing needed.
 *
 * @since 1.0.2
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-updater.php';
new Dukkan_Plugin_Updater( __FILE__, DUKKAN_PLUGIN_VERSION );

/**
 * Warn the site owner when file ownership makes self-updates impossible.
 *
 * WordPress reports this only as "some files could not be copied ... due to
 * inconsistent file permissions", which does not say what to fix. This surfaces
 * the exact `chown` command instead.
 *
 * @since 1.0.67
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-health.php';
new Dukkan_Plugin_Health();

/**
 * Media offload to Cloudflare R2 (replaces the Advanced Media Offloader
 * plugin; same wp-config constants and post meta). Idle while that plugin is
 * active or when the ADVMO_CLOUDFLARE_R2_* constants are missing.
 *
 * @since 1.0.69
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-media-offload.php';
Dukkan_Media_Offload::boot();

/**
 * Checkout fields (replaces the Checkout Field Editor for WooCommerce plugin;
 * same saved settings). Idle while that plugin is active.
 *
 * @since 1.0.70
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-checkout-fields.php';
Dukkan_Checkout_Fields::boot();
if ( is_admin() ) {
	require_once plugin_dir_path( __FILE__ ) . 'admin/class-dukkan-plugin-checkout-fields-admin.php';
	new Dukkan_Checkout_Fields_Admin();
}

/**
 * Dukkan > WhatsApp Number tab: a switch and a number. When both are set, a
 * WhatsApp button shows on the website's home page.
 *
 * @since 1.0.78
 */
require_once plugin_dir_path( __FILE__ ) . 'admin/class-dukkan-plugin-whatsapp-button.php';
new Dukkan_WhatsApp_Button();

/**
 * Low stock alerts for the app (products and variations, the store's thresholds).
 * @since 1.0.83
 */
require_once plugin_dir_path( __FILE__ ) . 'api/class-dukkan-plugin-stock-alerts.php';
new Dukkan_Stock_Alerts();

/**
 * Update control and update log (replaces the Easy Updates Manager plugin;
 * same settings and log table). Idle while that plugin is active.
 *
 * @since 1.0.71
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/class-dukkan-plugin-updates.php';
Dukkan_Updates::boot();
if ( is_admin() ) {
	require_once plugin_dir_path( __FILE__ ) . 'admin/class-dukkan-plugin-updates-admin.php';
	new Dukkan_Updates_Admin();
}

/**
 * "Generate with AI" on the product editor: product name, description and
 * short description, and product photos (same prompts and flow as the app).
 *
 * @since 1.0.74
 */
if ( is_admin() ) {
	require_once plugin_dir_path( __FILE__ ) . 'admin/class-dukkan-plugin-product-ai-admin.php';
	new Dukkan_Product_AI_Admin();
	require_once plugin_dir_path( __FILE__ ) . 'admin/class-dukkan-plugin-product-photo-ai.php';
	new Dukkan_Product_Photo_AI();
}
