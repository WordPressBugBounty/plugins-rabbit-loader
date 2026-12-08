<?php
/**
 * Plugin Name: RabbitLoader
 * Plugin URI: https://rabbitloader.com/
 * Description: Image CDN, lazy loading and font optimisation for WordPress, powered by RabbitLoader.
 * Version: 5.0.2
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Yogi Network
 * Author URI: https://rabbitloader.com/
 * License: GPLv2 or later
 * Text Domain: rabbitloader
 */

if (!defined('ABSPATH')) {
    exit;
}

define('RL6_VERSION', '5.0.2');
define('RL6_FILE', __FILE__);
define('RL6_DIR', plugin_dir_path(__FILE__));
define('RL6_URL', plugin_dir_url(__FILE__));

require_once RL6_DIR . 'inc/class-settings.php';
require_once RL6_DIR . 'inc/class-activity.php';
require_once RL6_DIR . 'inc/class-api.php';
require_once RL6_DIR . 'inc/class-status.php';
require_once RL6_DIR . 'inc/class-migrate.php';
require_once RL6_DIR . 'inc/class-sync.php';
require_once RL6_DIR . 'inc/class-remote-sync.php';
require_once RL6_DIR . 'inc/class-html.php';
require_once RL6_DIR . 'inc/class-assets.php';
require_once RL6_DIR . 'inc/class-analysis.php';
require_once RL6_DIR . 'inc/class-static-cdn.php';
require_once RL6_DIR . 'inc/class-page-cache.php';
require_once RL6_DIR . 'inc/class-browser-cache.php';
require_once RL6_DIR . 'inc/class-pages.php';
require_once RL6_DIR . 'inc/class-css.php';
require_once RL6_DIR . 'inc/class-js-delivery.php';
require_once RL6_DIR . 'inc/class-css-delivery.php';
require_once RL6_DIR . 'inc/class-optimization-delivery.php';
require_once RL6_DIR . 'inc/class-frontend.php';
require_once RL6_DIR . 'inc/class-beacon.php';
require_once RL6_DIR . 'inc/class-heartbeat.php';
require_once RL6_DIR . 'inc/class-admin.php';
require_once RL6_DIR . 'inc/class-performance.php';
require_once RL6_DIR . 'inc/class-plugin.php';

add_filter('cron_schedules', ['RL6_Plugin', 'cron_schedules']);
add_action('plugins_loaded', ['RL6_Plugin', 'init']);

register_activation_hook(__FILE__, ['RL6_Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['RL6_Plugin', 'deactivate']);
