<?php
// Processing log: the plugin's own table, writing, reading and the weekly cleanup
if (!defined('WPINC')) {
    exit;
}

// Log table of the current site. A function, not a constant: on multisite $wpdb->prefix
// changes with switch_to_blog(), and a value fixed at load time would point at another site's table
function robo_watermark_log_table() {
    global $wpdb;
    return $wpdb->prefix . 'robo_watermark_logs';
}

// Creates the log table
function robo_create_log_table() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE " . robo_watermark_log_table() . " (
        id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        timestamp datetime DEFAULT CURRENT_TIMESTAMP,
        status varchar(20) NOT NULL DEFAULT '',
        message text NOT NULL,
        PRIMARY KEY  (id),
        KEY status (status)
    ) $charset_collate;";
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
    update_option('robo_watermark_db_version', ROBO_WATERMARK_DB_VERSION);
}

// Creates or updates the table when the stored version differs, without reactivating the plugin
// (e.g. after an update, or a multisite site that missed activation)
function robo_watermark_maybe_upgrade_db() {
    if (get_option('robo_watermark_db_version') !== ROBO_WATERMARK_DB_VERSION) {
        robo_create_log_table();
    }
}

// Writes a message to the log table; status: success | error | restored | skipped
function robo_log($message, $status = '') {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, WordPress has no API for it
    $wpdb->insert(
        robo_watermark_log_table(),
        array(
            'timestamp' => current_time('mysql'),
            'status' => $status,
            'message' => $message
        ),
        array('%s', '%s', '%s')
    );
}

// Keeps only the latest ROBO_WATERMARK_LOG_LIMIT entries; returns the number of deleted rows
function robo_watermark_trim_log() {
    global $wpdb;
    // ID of the oldest entry that stays; null when the log is within the limit
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a cached ID would delete the wrong entries
    $oldest_kept = $wpdb->get_var($wpdb->prepare(
        'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d',
        robo_watermark_log_table(),
        ROBO_WATERMARK_LOG_LIMIT - 1
    ));
    if ($oldest_kept === null) {
        return 0;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above
    return (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id < %d', robo_watermark_log_table(), (int) $oldest_kept));
}

// Removes all log entries
function robo_watermark_clear_log() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- empties the plugin's own table
    $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', robo_watermark_log_table()));
}

// Weekly log cleanup via WP-Cron. Also scheduled on init, so sites that already had
// the plugin active get the event without reactivating it
function robo_watermark_schedule_cleanup() {
    if (!wp_next_scheduled(ROBO_WATERMARK_CLEANUP_HOOK)) {
        wp_schedule_event(time(), 'weekly', ROBO_WATERMARK_CLEANUP_HOOK);
    }
}

function robo_watermark_unschedule_cleanup() {
    wp_clear_scheduled_hook(ROBO_WATERMARK_CLEANUP_HOOK);
}

// Writes a result to the log: status is success | error | restored | skipped
function robo_watermark_log_entry($status, $message) {
    robo_log($message, $status);
    return array('status' => $status, 'message' => $message);
}

// A page of the log, newest first; errors = true returns only error entries
function robo_watermark_get_logs($page, $per_page, $errors) {
    global $wpdb;
    $table = robo_watermark_log_table();
    // Each variant is a whole query through prepare(), no SQL fragment is pasted into another.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, written by every processed image: a cache would show an old log
    $total = (int) ($errors
        ? $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status = %s', $table, 'error'))
        : $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)));
    $pages = max(1, (int) ceil($total / $per_page));
    // A page past the end (e.g. after the weekly cleanup) shows the last one
    $page = min(max(1, $page), $pages);
    $offset = ($page - 1) * $per_page;
    $rows = $errors
        ? $wpdb->get_results($wpdb->prepare(
            'SELECT id, timestamp, status, message FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d',
            $table, 'error', $per_page, $offset
        ), ARRAY_A)
        : $wpdb->get_results($wpdb->prepare(
            'SELECT id, timestamp, status, message FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
            $table, $per_page, $offset
        ), ARRAY_A);
    // phpcs:enable
    $logs = array();
    foreach ((array) $rows as $row) {
        $logs[] = array(
            'id' => (int) $row['id'],
            'timestamp' => $row['timestamp'],
            'status' => $row['status'],
            'message' => $row['message'],
        );
    }
    return array('logs' => $logs, 'total' => $total, 'page' => $page, 'per_page' => $per_page, 'pages' => $pages);
}
