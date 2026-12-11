<?php
// Backups of the clean originals in uploads/robo-watermark-backup-<random>
if (!defined('WPINC')) {
    exit;
}

// Backup folder name with a random suffix. Servers that ignore .htaccess (nginx) would serve
// the clean originals, and with a fixed name they could be found by editing a thumbnail URL.
// Stored in an option that is kept on uninstall, together with the backups
function robo_watermark_backup_dir_name() {
    $pattern = '/^' . ROBO_WATERMARK_BACKUP_PREFIX . '-[a-f0-9]{32}$/';
    // Validated, so a tampered option can never point the backups elsewhere
    $name = get_option('robo_watermark_backup_dir');
    if (is_string($name) && preg_match($pattern, $name)) {
        return $name;
    }
    $basedir = trailingslashit(wp_upload_dir(null, false)['basedir']);

    // The option was lost, but the folder is still there (e.g. after reinstalling)
    foreach (glob($basedir . ROBO_WATERMARK_BACKUP_PREFIX . '-*', GLOB_ONLYDIR) ?: array() as $dir) {
        if (preg_match($pattern, basename($dir))) {
            update_option('robo_watermark_backup_dir', basename($dir));
            return basename($dir);
        }
    }

    $name = ROBO_WATERMARK_BACKUP_PREFIX . '-' . bin2hex(random_bytes(16));
    // Parallel requests (e.g. several files uploaded at once) can get here together. add_option()
    // is an INSERT only one of them wins; the others take the winner's name straight from the
    // database, so no backups end up in a folder the option does not point to
    if (!add_option('robo_watermark_backup_dir', $name)) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() would answer from this request's cache, not with the winner's name
        $stored = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            'robo_watermark_backup_dir'
        ));
        if (is_string($stored) && preg_match($pattern, $stored)) {
            return $stored;
        }
        // The stored value is not a valid name (tampered): replace it
        update_option('robo_watermark_backup_dir', $name);
    }
    return $name;
}

// Files in uploads are handled by PHP itself, the way WordPress writes uploads. WP_Filesystem() may
// pick FTP or SSH, which needs credentials an upload hook or a REST request does not have
function robo_watermark_filesystem() {
    static $filesystem = null;
    if ($filesystem === null) {
        if (!class_exists('WP_Filesystem_Direct', false)) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        }
        $filesystem = new WP_Filesystem_Direct(null);
    }
    return $filesystem;
}

// Directory for backups of the originals (mirrors the uploads structure)
function robo_watermark_backup_dir() {
    $upload = wp_upload_dir(null, false);
    return trailingslashit($upload['basedir']) . robo_watermark_backup_dir_name();
}

// Backup path for a file from uploads, false if the file is outside uploads.
// "../" is rejected: otherwise the string prefix check would let a path escape uploads
function robo_watermark_backup_path($file_path) {
    $upload = wp_upload_dir(null, false);
    $basedir = trailingslashit(wp_normalize_path($upload['basedir']));
    $file_path = wp_normalize_path((string) $file_path);
    if (strpos($file_path, $basedir) !== 0 || preg_match('#(^|/)\.\.(/|$)#', $file_path)) {
        return false;
    }
    $relative = substr($file_path, strlen($basedir));
    // Never process files inside a backup directory
    if ($relative === '' || strpos($relative, ROBO_WATERMARK_BACKUP_PREFIX) === 0) {
        return false;
    }
    return trailingslashit(robo_watermark_backup_dir()) . $relative;
}

// Creates the backup directory and denies direct web access to it
// No static cache: if the directory is removed mid-request, the protection is recreated
function robo_watermark_ensure_backup_dir() {
    $dir = robo_watermark_backup_dir();
    if (!wp_mkdir_p($dir)) return false;
    if (!file_exists($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    if (!file_exists($dir . '/index.php')) {
        @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
    }
    return true;
}

// Prepares a file before applying the watermark:
// if a backup exists, the clean file is restored from it (the watermark never doubles),
// otherwise, or if WordPress has just created the file ($fresh), the current file is backed up
function robo_watermark_prepare_file($file_path, $fresh = false) {
    $backup = robo_watermark_backup_path($file_path);
    if (!$backup) return 'File is outside the uploads directory';
    // Only images are backed up, never arbitrary files
    if (!@getimagesize($file_path)) return 'Invalid image';
    if (!$fresh && file_exists($backup)) {
        return copy($backup, $file_path) ? true : 'Failed to restore file from backup';
    }
    if (!robo_watermark_ensure_backup_dir() || !wp_mkdir_p(dirname($backup))) {
        return 'Failed to create backup directory';
    }
    // Copied under a temporary name, checked and renamed: an interrupted copy (full disk, killed
    // process) never leaves a truncated backup that a later restore would write over the original
    $tmp = $backup . '.tmp';
    $copied = @copy($file_path, $tmp);
    clearstatcache(true, $tmp);
    if (!$copied || filesize($tmp) !== filesize($file_path) || !robo_watermark_filesystem()->move($tmp, $backup, true)) {
        wp_delete_file($tmp);
        return 'Failed to create backup';
    }
    return true;
}

// Restores a file from its backup. null: no backup, true: restored, string: error.
// $discard = true: the current file is already clean, the backup is just removed
function robo_watermark_restore_file($file_path, $discard = false) {
    $backup = robo_watermark_backup_path($file_path);
    if (!$backup || !file_exists($backup)) return null;
    if (!$discard && !copy($backup, $file_path)) {
        return 'Failed to restore file from backup';
    }
    wp_delete_file($backup);
    return $discard ? null : true;
}

// Removes the backups together with the attachment, those of earlier versions of an edited image too
function robo_watermark_delete_backups($attachment_id) {
    $files = array_unique(array_merge(robo_watermark_attachment_files($attachment_id), robo_watermark_previous_version_files($attachment_id)));
    foreach ($files as $file) {
        $backup = robo_watermark_backup_path($file);
        if ($backup && file_exists($backup)) {
            wp_delete_file($backup);
        }
    }
}
