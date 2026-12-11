<?php
// Removes plugin data on uninstall
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// WordPress runs this file without loading the plugin: the schema and the table name come from the
// same code the plugin uses, so a new setting is removed here without listing it twice
require_once __DIR__ . '/includes/fonts.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/log.php';

global $wpdb;

foreach (array_keys(robo_watermark_fields()) as $robo_watermark_key) {
    delete_option('robo_watermark_' . $robo_watermark_key);
}
delete_option('robo_watermark_db_version');

wp_clear_scheduled_hook('robo_watermark_cleanup_log');
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own table
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', robo_watermark_log_table()));
delete_post_meta_by_key('_robo_watermarked');

// Downloaded fonts (uploads/robo-watermark-fonts): they can be downloaded again. Only the files the
// plugin itself put there are deleted, so the folder is removed only if nothing else is in it
$robo_watermark_fonts_dir = robo_watermark_fonts_upload_dir();
foreach (robo_watermark_fonts() as $robo_watermark_font) {
    if (!empty($robo_watermark_font['download'])) {
        wp_delete_file($robo_watermark_fonts_dir . '/' . $robo_watermark_font['file']);
    }
}
wp_delete_file($robo_watermark_fonts_dir . '/index.php');
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty folder of the plugin's own
@rmdir($robo_watermark_fonts_dir);

// Backups of the originals (uploads/robo-watermark-backup-<random>), the robo_watermark_backup_dir
// option with that folder name and the _robo_watermark_backup meta are kept on purpose: otherwise
// the clean images could never be restored. After reinstalling the plugin they can be restored
// with the "Restore originals" button.
