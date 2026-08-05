<?php
/**
 * Plugin Name: Selective Proxy & HTTP Logger
 * Description: Route selected WordPress HTTP API domains through a configurable proxy and log whether proxy routing was applied, bypassed, or failed.
 * Version: 1.0.0
 * Author: Arvin Loripour
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: selective-proxy-logger
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SPL_PROXY_VERSION', '1.0.0');
define('SPL_PROXY_FILE', __FILE__);
define('SPL_PROXY_DIR', plugin_dir_path(__FILE__));

require_once SPL_PROXY_DIR . 'includes/class-selective-proxy-logger.php';

register_activation_hook(__FILE__, array('Selective_Proxy_Logger', 'activate'));
register_uninstall_hook(__FILE__, array('Selective_Proxy_Logger', 'uninstall'));

Selective_Proxy_Logger::instance();
