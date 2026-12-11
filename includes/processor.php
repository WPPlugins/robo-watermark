<?php
// Watermarking and restoring attachments: one at a time, in batches and on upload
if (!defined('WPINC')) {
    exit;
}

// Files of an attachment by role.
// 'full': the full-size file WordPress uses (first) and, for a big upload it scaled down to
// "<name>-scaled.<ext>", the uploaded original it keeps next to it: public, at the address of the
// scaled file without "-scaled", so it is watermarked together with the full size.
// 'thumbs': the generated sizes
function robo_watermark_attachment_file_groups($attachment_id, $metadata = null) {
    $file_path = get_attached_file($attachment_id);
    if (!$file_path) return array('full' => array(), 'thumbs' => array());
    if ($metadata === null) {
        $metadata = wp_get_attachment_metadata($attachment_id);
    }
    $dir = dirname($file_path);
    $full = array($file_path);
    if (!empty($metadata['original_image']) && is_string($metadata['original_image'])) {
        $full[] = path_join($dir, wp_basename($metadata['original_image']));
    }
    $thumbs = array();
    if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
        foreach ($metadata['sizes'] as $size_info) {
            if (!empty($size_info['file'])) {
                $thumbs[] = path_join($dir, wp_basename($size_info['file']));
            }
        }
    }
    // Different sizes may point to the same file
    $full = array_values(array_unique($full));
    return array('full' => $full, 'thumbs' => array_values(array_diff(array_unique($thumbs), $full)));
}

// All files of an attachment: the original (first), the uploaded original of a scaled image, the thumbnails
function robo_watermark_attachment_files($attachment_id, $metadata = null) {
    $groups = robo_watermark_attachment_file_groups($attachment_id, $metadata);
    return array_merge($groups['full'], $groups['thumbs']);
}

// Files of earlier versions of an image edited in Media → Edit image: WordPress keeps them (listed in
// _wp_attachment_backup_sizes) for its "Restore image", so their backups are kept and restored too
function robo_watermark_previous_version_files($attachment_id) {
    $file_path = get_attached_file($attachment_id);
    $versions = get_post_meta($attachment_id, '_wp_attachment_backup_sizes', true);
    if (!$file_path || !is_array($versions)) return array();
    $files = array();
    foreach ($versions as $version) {
        if (is_array($version) && !empty($version['file']) && is_string($version['file'])) {
            $files[] = path_join(dirname($file_path), wp_basename($version['file']));
        }
    }
    return array_values(array_unique($files));
}

// Whether every file the mode covers already has the watermark from a backup. An image marked as
// done can still have files without a backup, e.g. those of an edit made while the watermark was off
function robo_watermark_is_done($attachment_id, $mode) {
    if (get_post_meta($attachment_id, ROBO_WATERMARK_META_KEY, true) !== $mode) {
        return false;
    }
    $groups = robo_watermark_attachment_file_groups($attachment_id);
    foreach ($mode === 'thumbs' ? $groups['thumbs'] : $groups['full'] as $file) {
        $backup = robo_watermark_backup_path($file);
        if (file_exists($file) && (!$backup || !file_exists($backup))) {
            return false;
        }
    }
    return true;
}

// Collects image IDs from Robo Gallery galleries
function robo_get_gallery_image_ids() {
    $gallery_ids = get_posts(array(
        'post_type' => 'robo_gallery_table',
        'posts_per_page' => -1,
        'post_status' => 'publish',
        'fields' => 'ids',
        'no_found_rows' => true,
    ));
    $image_ids = [];
    foreach ($gallery_ids as $gallery_id) {
        // get_post_meta already unserializes the value; another maybe_unserialize() on data
        // written by gallery editors would be PHP Object Injection. A double-serialized
        // string is unpacked without instantiating objects
        $meta_value = get_post_meta($gallery_id, 'rsg_galleryImages', true);
        if (is_string($meta_value) && is_serialized($meta_value)) {
            $meta_value = @unserialize($meta_value, array('allowed_classes' => false));
        }
        if (!is_array($meta_value)) {
            // A "1,2,3" string or a single ID
            $meta_value = is_scalar($meta_value) && $meta_value !== '' ? explode(',', (string) $meta_value) : array();
        }
        // Scalars only: unpacked data may contain __PHP_Incomplete_Class or nested arrays
        $image_ids = array_merge($image_ids, array_map('intval', array_filter($meta_value, 'is_scalar')));
    }
    return array_values(array_unique(array_filter($image_ids)));
}

// Applies the watermark to an attachment (thumbnails or original) with a backup and a log entry.
// $fresh_sizes = true: WordPress has just generated the thumbnails, so they are clean.
// $settings: from robo_watermark_get_settings(), the saved settings when omitted
function robo_watermark_attachment($attachment_id, $metadata = null, $fresh_sizes = false, ?array $settings = null) {
    $messages = [];
    $groups = robo_watermark_attachment_file_groups($attachment_id, $metadata);
    if (empty($groups['full']) || !file_exists($groups['full'][0])) {
        return $messages;
    }
    $settings = $settings ?? robo_watermark_get_settings();
    $mode = robo_watermark_mode($settings);
    $targets = $mode === 'thumbs' ? $groups['thumbs'] : $groups['full'];

    $has_errors = false;
    $processed = 0;
    foreach (array_merge($groups['full'], $groups['thumbs']) as $file) {
        if (!file_exists($file)) continue;
        $is_full = in_array($file, $groups['full'], true);
        $label = $is_full ? 'original' : 'thumb';
        $fresh = $fresh_sizes && !$is_full;

        // The file must not be watermarked with the current settings, so restore it from the backup
        if (!in_array($file, $targets, true)) {
            $restored = robo_watermark_restore_file($file, $fresh);
            if ($restored === true) {
                $messages[] = robo_watermark_log_entry('restored', "↩ Restored $label (not covered by current mode): " . wp_basename($file));
            } elseif (is_string($restored)) {
                $has_errors = true;
                $messages[] = robo_watermark_log_entry('error', "❌ Error restoring $label: " . wp_basename($file) . " - $restored");
            }
            continue;
        }

        $result = robo_watermark_prepare_file($file, $fresh);
        if ($result === true) {
            $result = robo_apply_watermark($file, $settings);
        }
        if ($result === true) {
            $processed++;
            $messages[] = robo_watermark_log_entry('success', "✅ Watermark added to $label: " . wp_basename($file));
        } else {
            $has_errors = true;
            $messages[] = robo_watermark_log_entry('error', "❌ Error adding watermark to $label: " . wp_basename($file) . " - $result");
        }
    }
    if ($processed > 0) {
        update_post_meta($attachment_id, ROBO_WATERMARK_BACKUP_META_KEY, 1);
    }
    if (!$has_errors && $processed > 0) {
        update_post_meta($attachment_id, ROBO_WATERMARK_META_KEY, $mode);
    }
    return $messages;
}

// Restores all files of an attachment from their backups, the earlier versions of an edited image too
function robo_watermark_restore_attachment($attachment_id) {
    $messages = [];
    $has_errors = false;
    $files = array_unique(array_merge(robo_watermark_attachment_files($attachment_id), robo_watermark_previous_version_files($attachment_id)));
    foreach ($files as $file) {
        $result = robo_watermark_restore_file($file);
        if ($result === true) {
            $messages[] = robo_watermark_log_entry('restored', "↩ Original restored: " . wp_basename($file));
        } elseif (is_string($result)) {
            $has_errors = true;
            $messages[] = robo_watermark_log_entry('error', "❌ Error restoring: " . wp_basename($file) . " - $result");
        }
    }
    if (!$has_errors) {
        delete_post_meta($attachment_id, ROBO_WATERMARK_BACKUP_META_KEY);
        delete_post_meta($attachment_id, ROBO_WATERMARK_META_KEY);
    }
    return $messages;
}

// Applies the watermark to existing images in batches
// $force: process already processed images again (safe: files are taken from the backup)
function robo_watermark_process_batch($offset, $limit, $force) {
    $settings = robo_watermark_get_settings();
    if (!$settings['enabled']) {
        return array(
            'entries' => array(array('status' => 'skipped', 'message' => 'The watermark is turned off.')),
            'done' => 0,
            'total' => 0,
            'more' => false,
        );
    }
    $mode = robo_watermark_mode($settings);
    $args = array(
        'post_type' => 'attachment',
        'post_mime_type' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
        'post_status' => 'inherit',
        'posts_per_page' => $limit,
        'offset' => $offset,
        'orderby' => 'ID',
        'order' => 'ASC',
        'fields' => 'ids',
    );
    if ($settings['apply_to_gallery_only']) {
        $gallery_image_ids = robo_get_gallery_image_ids();
        if (empty($gallery_image_ids)) {
            return array(
                'entries' => array(array('status' => 'skipped', 'message' => 'No Robo Gallery images found.')),
                'done' => 0,
                'total' => 0,
                'more' => false,
            );
        }
        $args['post__in'] = $gallery_image_ids;
    }
    $query = new WP_Query($args);
    $entries = array();
    foreach ($query->posts as $image_id) {
        if (!$force && robo_watermark_is_done($image_id, $mode)) {
            $entries[] = array('status' => 'skipped', 'message' => "⏭ Already watermarked, skipped: " . wp_basename((string) get_attached_file($image_id)));
            continue;
        }
        $entries = array_merge($entries, robo_watermark_attachment($image_id, null, false, $settings));
    }
    return array(
        'entries' => $entries,
        'done' => $offset + count($query->posts),
        'total' => (int) $query->found_posts,
        'more' => count($query->posts) === $limit,
    );
}

// Restores originals from backups in batches.
// Paged by ID, not offset: restoring removes the meta, which would shift an offset-based query
function robo_watermark_restore_batch($last_id, $limit) {
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query cannot page by "ID greater than"; every batch removes the meta, so a cached answer would be stale
    $image_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d",
        ROBO_WATERMARK_BACKUP_META_KEY,
        $last_id,
        $limit
    ));
    // How many are left (including the current batch), for the progress bar
    $remaining = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d",
        ROBO_WATERMARK_BACKUP_META_KEY,
        $last_id
    ));
    // phpcs:enable
    $entries = array();
    foreach ($image_ids as $image_id) {
        $entries = array_merge($entries, robo_watermark_restore_attachment((int) $image_id));
    }
    if (empty($image_ids) && $last_id === 0) {
        $entries[] = array('status' => 'skipped', 'message' => 'No backups found.');
    }
    return array(
        'entries' => $entries,
        'count' => count($image_ids),
        'remaining' => $remaining,
        'last_id' => empty($image_ids) ? $last_id : (int) end($image_ids),
        'more' => count($image_ids) === $limit,
    );
}

// Automatic processing on upload
function robo_auto_watermark_on_upload($metadata, $attachment_id) {
    if (!is_array($metadata) || !wp_attachment_is_image($attachment_id)) {
        return $metadata;
    }
    $settings = robo_watermark_get_settings();
    if (!$settings['enabled']) {
        return $metadata;
    }
    if ($settings['apply_to_gallery_only']) {
        if (!in_array((int) $attachment_id, robo_get_gallery_image_ids(), true)) return $metadata;
    }
    // Thumbnails are always freshly created here; on regeneration the original is taken from the backup
    robo_watermark_attachment($attachment_id, $metadata, true, $settings);
    return $metadata;
}

// The clean copy of a file in place of the watermarked one, when there is a backup
function robo_watermark_clean_source($filepath) {
    if (!is_string($filepath) || $filepath === '') return $filepath;
    $backup = robo_watermark_backup_path($filepath);
    return $backup && file_exists($backup) ? $backup : $filepath;
}

// Media → Edit image starts from the clean image (filter load_image_to_edit_path): an edit never bakes
// the watermark into the new files, and the edited image can be restored clean. The editor's preview
// shows the clean image as well; it is visible only to users who may edit the image
function robo_watermark_clean_image_to_edit($filepath, $attachment_id = 0, $size = 'full') {
    return robo_watermark_clean_source($filepath);
}

// Saving in Media → Edit image writes new files ("<name>-e<time>", new sizes) and only updates the
// metadata (wp_update_attachment_metadata), so the upload filter does not see them. An image that
// had the watermark gets it on the new files too; they are clean, made from the clean image above
function robo_watermark_after_image_edit($metadata, $attachment_id) {
    if (!is_array($metadata) || !doing_action('wp_ajax_image-editor')) {
        return $metadata;
    }
    if (!get_post_meta($attachment_id, ROBO_WATERMARK_BACKUP_META_KEY, true)) {
        return $metadata;
    }
    $settings = robo_watermark_get_settings();
    if ($settings['enabled']) {
        robo_watermark_attachment($attachment_id, $metadata, false, $settings);
    }
    return $metadata;
}

// The block editor edits (crop, rotate) through POST /wp/v2/media/<id>/edit: WordPress reads the image
// from wp_get_original_image_path() and saves the result as a new attachment, which the upload filter
// then watermarks. Only for that request the clean copy is read, so the watermark is not doubled
function robo_watermark_rest_edit_from_clean($response, $handler, $request) {
    if ($request instanceof WP_REST_Request && preg_match('#^/wp/v2/media/\d+/edit$#', $request->get_route())) {
        add_filter('wp_get_original_image_path', 'robo_watermark_clean_source');
        add_filter('wp_update_attachment_metadata', 'robo_watermark_unmask_parent_image');
    }
    return $response;
}

// WordPress records where the edited copy was read from (parent_image in its metadata, public in
// /wp/v2/media): the image's own path, never the backup's, whose folder name is kept secret
function robo_watermark_unmask_parent_image($metadata) {
    if (!is_array($metadata) || empty($metadata['parent_image']['file']) || !is_string($metadata['parent_image']['file'])) {
        return $metadata;
    }
    $file = $metadata['parent_image']['file'];
    $prefix = robo_watermark_backup_dir_name() . '/';
    if (strpos($file, $prefix) === 0) {
        $metadata['parent_image']['file'] = substr($file, strlen($prefix));
    }
    return $metadata;
}
