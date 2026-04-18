<?php
/**
 * Plugin Name: CF7 Database Manager
 * Description: Stores Contact Form 7 submissions in dedicated per-form database tables with a searchable admin UI, CSV export, and entry management tools.
 * Version: 1.0.0
 * Author: Codex
 * Text Domain: cf7-database-manager
 * Requires at least: 6.2
 * Requires PHP: 7.4
 *
 * @package CF7DatabaseManager
 */

if (! defined('ABSPATH')) {
    exit;
}

define('CF7DBM_VERSION', '1.0.0');
define('CF7DBM_FILE', __FILE__);
define('CF7DBM_PATH', plugin_dir_path(__FILE__));
define('CF7DBM_URL', plugin_dir_url(__FILE__));

require_once CF7DBM_PATH . 'includes/class-utils.php';
require_once CF7DBM_PATH . 'includes/class-settings.php';
require_once CF7DBM_PATH . 'includes/class-storage.php';
require_once CF7DBM_PATH . 'includes/class-admin.php';
require_once CF7DBM_PATH . 'includes/class-plugin.php';

register_activation_hook(__FILE__, array('CF7DBM_Plugin', 'activate'));

CF7DBM_Plugin::instance();
