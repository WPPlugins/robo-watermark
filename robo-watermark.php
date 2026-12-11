<?php
/*
Plugin Name: Robo Watermark
Plugin URI: https://www.robogallery.co/robo-watermark/
Description: Text and image watermarks for your gallery images, with live preview, automatic backups and one-click restore of the originals.
Version: 2.4.0
Requires at least: 6.6
Requires PHP: 7.4
Author: Robosoft
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: robo-watermark
*/
if (!defined('WPINC')) {
    exit;
}

define('ROBO_WATERMARK_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('ROBO_WATERMARK_PLUGIN_URL', plugin_dir_url(__FILE__));
define('ROBO_WATERMARK_DB_VERSION', '1.3');
define('ROBO_WATERMARK_META_KEY', '_robo_watermarked');
define('ROBO_WATERMARK_BACKUP_META_KEY', '_robo_watermark_backup');
define('ROBO_WATERMARK_BACKUP_PREFIX', 'robo-watermark-backup');
define('ROBO_WATERMARK_FONTS_DIR', ROBO_WATERMARK_PLUGIN_DIR . 'fonts/');
define('ROBO_WATERMARK_TEST_IMAGE', ROBO_WATERMARK_PLUGIN_DIR . 'for_test.jpg');
// Limits against decompression bombs and hangs on huge files
define('ROBO_WATERMARK_MAX_PIXELS', 60000000);
define('ROBO_WATERMARK_MAX_WATERMARK_PIXELS', 16000000);
define('ROBO_WATERMARK_MAX_WATERMARK_BYTES', 10 * 1024 * 1024);
// Most copies of the watermark one tiled image gets; past it the spacing grows
define('ROBO_WATERMARK_MAX_TILES', 1000);
// The weekly cleanup keeps only this many latest log entries
define('ROBO_WATERMARK_LOG_LIMIT', 1000);
define('ROBO_WATERMARK_CLEANUP_HOOK', 'robo_watermark_cleanup_log');
// wordpress.org slug of Robo Gallery, offered for install in the "Robo Gallery images only" mode
define('ROBO_WATERMARK_ROBO_GALLERY_SLUG', 'robo-gallery');

require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/fonts.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/settings.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/backup.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/log.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/renderer.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/processor.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/system-check.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/rest.php';
require_once ROBO_WATERMARK_PLUGIN_DIR . 'includes/admin.php';

// The backup folder name is created on activation, before parallel uploads can race for it
function robo_watermark_activate() {
    robo_watermark_backup_dir_name();
    robo_create_log_table();
    robo_watermark_schedule_cleanup();
}
register_activation_hook(__FILE__, 'robo_watermark_activate');
register_deactivation_hook(__FILE__, 'robo_watermark_unschedule_cleanup');

// Log table updates and the weekly cleanup. The cleanup is also scheduled on init, so a lost
// event is restored without reactivating the plugin
add_action('plugins_loaded', 'robo_watermark_maybe_upgrade_db');
add_action('init', 'robo_watermark_schedule_cleanup');
add_action(ROBO_WATERMARK_CLEANUP_HOOK, 'robo_watermark_trim_log');

// Media library
add_filter('wp_generate_attachment_metadata', 'robo_auto_watermark_on_upload', 10, 2);
add_action('delete_attachment', 'robo_watermark_delete_backups');
// Image editing: Media → Edit image and the block editor start from the clean copy
add_filter('load_image_to_edit_path', 'robo_watermark_clean_image_to_edit', 10, 3);
add_filter('wp_update_attachment_metadata', 'robo_watermark_after_image_edit', 10, 2);
add_filter('rest_request_before_callbacks', 'robo_watermark_rest_edit_from_clean', 10, 3);

// Admin page and its REST API
add_action('admin_menu', 'robo_watermark_add_admin_menu');
add_action('admin_enqueue_scripts', 'robo_watermark_enqueue_settings_app');
add_action('rest_api_init', 'robo_watermark_register_rest_routes');
