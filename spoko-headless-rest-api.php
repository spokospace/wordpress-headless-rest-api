<?php
/**
 * Plugin Name: Spoko Headless REST API
 * Plugin URI: https://spoko.space/wordpress-headless-rest-api/
 * Description: Extends WordPress REST API with additional fields, optimizations and GA4 Popular Posts integration for headless WordPress
 * Version: 2.0.0
 * Author: spoko.space
 * Author URI: https://spoko.space
 * Text Domain: spoko-headless-rest-api
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI;

if (!defined('ABSPATH')) {
    exit;
}

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

spl_autoload_register(function ($className) {
    $prefix = 'Spoko\\EnhancedRestAPI\\';
    $base_dir = plugin_dir_path(__FILE__) . 'src/';

    $len = strlen($prefix);
    if (strncmp($prefix, $className, $len) !== 0) {
        return;
    }

    $relative_class = substr($className, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    if (file_exists($file)) {
        require $file;
    }
});

use Spoko\EnhancedRestAPI\Core\Plugin;

// Settings stay when the plugin is deactivated; uninstall.php removes them when it is deleted.
register_activation_hook(__FILE__, function() {
    add_option('spoko_rest_related_posts_enabled', '1');
});

function initEnhancedWPRestAPI(): Plugin
{
    return Plugin::getInstance();
}

add_action('init', 'Spoko\EnhancedRestAPI\initEnhancedWPRestAPI');

// GitHub build only: begin
// The GitHub build updates itself from GitHub releases. bin/release.sh leaves this block out of the
// WordPress.org build, which gets its updates from WordPress.org.
if (is_readable(__DIR__ . '/updater.php')) {
    require_once __DIR__ . '/updater.php';
    Updater::init(__FILE__);
}
// GitHub build only: end