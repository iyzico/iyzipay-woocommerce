<?php

/**
 * iyzipay WooCommerce
 *
 * @package iyzico WooCommerce
 * @author iyzico
 * @copyright 2024 iyzico
 * @license LGPL-3.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name: iyzico for WooCommerce
 * Plugin URI: https://wordpress.org/plugins/iyzico-woocommerce
 * Description: iyzico Payment Gateway for WooCommerce.
 * Version: 3.6.2
 * Requires at least: 6.6.2
 * WC requires at least: 9.3.3
 * Requires PHP: 8.2
 * Author: iyzico
 * Author URI: https://iyzico.com
 * Text Domain: iyzico-woocommerce
 * Domain Path: /i18n/languages/
 * License: LGPL v3 or later
 * License URI: http://www.gnu.org/licenses/lgpl-3.0.txt
 * Update URI: https://wordpress.org/plugins/iyzico-woocommerce
 * Requires Plugins: woocommerce
 *
 * WC tested up to: 11.2
 */

defined('ABSPATH') || exit;

/**
 * Constants
 *
 * These constants are used to define the plugin version, base file, path, url and language path.
 */
const IYZICO_PLUGIN_VERSION = '3.6.2';
// Schema version, independent of the plugin version: bump it only when the tables change.
const IYZICO_DB_VERSION = '3.6.0';
const IYZICO_PLUGIN_BASEFILE = __FILE__;

define('IYZICO_PLUGIN_PATH', untrailingslashit(plugin_dir_path(IYZICO_PLUGIN_BASEFILE)));
define('IYZICO_PLUGIN_URL', untrailingslashit(plugin_dir_url(IYZICO_PLUGIN_BASEFILE)));
define('IYZICO_PLUGIN_LANG_PATH', plugin_basename(dirname(IYZICO_PLUGIN_BASEFILE)).'/i18n/languages/');
define('IYZICO_PLUGIN_ASSETS_DIR_URL', plugin_dir_url(__FILE__).'assets');
define('IYZICO_PLUGIN_DIR_PATH', plugin_dir_path(__FILE__));

/*
 * WordPress blocks activation below "Requires PHP", but an already active copy replaced by
 * hand (or a PHP downgrade) would reach Composer's platform check, which halts every request.
 * Stay inactive with an admin notice instead.
 */
if (PHP_VERSION_ID < 80200) {
    add_action('admin_notices', function () {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        // Plugin::loadTextDomain() never runs here; without this, WordPress before 6.7 does not look in the bundled catalogs.
        load_plugin_textdomain('iyzico-woocommerce', false, IYZICO_PLUGIN_LANG_PATH); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- bundled catalogs in i18n/languages

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: 1: required PHP version, 2: current PHP version */
                __('iyzico WooCommerce requires PHP %1$s or newer and is inactive on this site (PHP %2$s). Payments are not being processed.', 'iyzico-woocommerce'),
                '8.2',
                PHP_VERSION
            ))
        );
    });

    return;
}

/**
 * Composer Autoload
 * This is used to autoload the classes.
 */
if (file_exists(IYZICO_PLUGIN_PATH.'/vendor/autoload.php')) {
    require_once IYZICO_PLUGIN_PATH.'/vendor/autoload.php';
}

/**
 * Plugin Activation and Deactivation
 */
register_activation_hook(IYZICO_PLUGIN_BASEFILE, ['\Iyzico\IyzipayWoocommerce\Core\Plugin', 'activate']);
register_deactivation_hook(IYZICO_PLUGIN_BASEFILE, ['\Iyzico\IyzipayWoocommerce\Core\Plugin', 'deactivate']);

/**
 * Handle plugin updates
 */
add_action('upgrader_process_complete', ['\Iyzico\IyzipayWoocommerce\Common\Helpers\PluginUpdateHandler', 'handlePluginUpdate'], 10, 2);

/**
 * Initialize the plugin
 */
add_action('plugins_loaded', ['\Iyzico\IyzipayWoocommerce\Core\Plugin', 'init']);
