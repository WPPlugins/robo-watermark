<?php
// Environment check shown in the settings app
if (!defined('WPINC')) {
    exit;
}

// Environment check: GD and image formats, font, directory access, backup protection,
// a test watermark. status: ok | warning (feature limited) | error (critical)
function robo_watermark_check($id, $label, $status, $message) {
    return array('id' => $id, 'label' => $label, 'status' => $status, 'message' => $message);
}

// Writes a real probe file: is_writable() is often wrong on Windows, with ACLs and open_basedir
function robo_watermark_probe_write($dir) {
    if (!$dir || !wp_mkdir_p($dir)) return false;
    $file = trailingslashit($dir) . 'robo-watermark-probe-' . wp_generate_password(8, false) . '.tmp';
    $written = @file_put_contents($file, 'probe') === 5;
    wp_delete_file($file);
    return $written;
}

// Backups are clean originals: if the web server serves them, the watermark is bypassed by changing the URL.
// .htaccess only works on Apache, so this is verified over HTTP with a probe file
function robo_watermark_check_backup_protection($backup_writable) {
    $label = __('Backups are not publicly accessible', 'robo-watermark');
    if (!$backup_writable) {
        return robo_watermark_check('backup_protection', $label, 'warning', __('Not checked: the backup directory is not writable.', 'robo-watermark'));
    }
    $token = wp_generate_password(20, false);
    $name = 'robo-watermark-probe-' . $token . '.txt';
    $file = trailingslashit(robo_watermark_backup_dir()) . $name;
    if (@file_put_contents($file, $token) === false) {
        return robo_watermark_check('backup_protection', $label, 'warning', __('Not checked: could not create a probe file.', 'robo-watermark'));
    }
    $upload = wp_upload_dir(null, false);
    $dir_name = robo_watermark_backup_dir_name();
    $url = trailingslashit($upload['baseurl']) . $dir_name . '/' . $name;
    // Request to our own site with a random token; local sites often use self-signed SSL
    $response = wp_remote_get($url, array('timeout' => 5, 'redirection' => 0, 'sslverify' => false));
    wp_delete_file($file);

    if (is_wp_error($response)) {
        return robo_watermark_check('backup_protection', $label, 'warning', sprintf(
            /* translators: %s: HTTP error message */
            __('Could not verify, the request to the site failed: %s', 'robo-watermark'),
            $response->get_error_message()
        ));
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code === 200 && trim(wp_remote_retrieve_body($response)) === $token) {
        // The prefix rule covers the folder whatever its random suffix is
        $nginx = 'location ^~ ' . untrailingslashit((string) wp_parse_url(trailingslashit($upload['baseurl']), PHP_URL_PATH)) . '/' . ROBO_WATERMARK_BACKUP_PREFIX . ' { deny all; }';
        // Files are served, but the URL contains 32 random characters and cannot be guessed
        return robo_watermark_check('backup_protection', $label, 'warning', sprintf(
            /* translators: %s: nginx config snippet */
            __('The web server serves files from the backup directory. Its name is random, so the clean originals cannot be found from image URLs. For full protection deny access in the web server config, for nginx: %s', 'robo-watermark'),
            $nginx
        ));
    }
    return robo_watermark_check('backup_protection', $label, 'ok', sprintf(
        /* translators: %d: HTTP status code */
        __('The web server denies access (HTTP %d).', 'robo-watermark'),
        $code
    ));
}

// Every shipped font, so a missing file is found before someone picks it, and the selected font:
// a downloadable one that is not downloaded (or was deleted from uploads) breaks every text watermark
function robo_watermark_check_fonts() {
    $label = __('Watermark fonts', 'robo-watermark');
    $fonts = robo_watermark_fonts();
    $selected = robo_watermark_get_settings()['font'];
    if (!robo_watermark_font_available($selected)) {
        return robo_watermark_check('font', $label, 'error', sprintf(
            /* translators: %s: font name */
            __('The selected font %s is not on the server: text watermarks fail. Download it again or choose another font.', 'robo-watermark'),
            $fonts[$selected]['label']
        ));
    }
    $missing = array();
    $available = 0;
    foreach ($fonts as $value => $font) {
        if (robo_watermark_font_available($value)) {
            $available++;
        } elseif (empty($font['download'])) {
            $missing[] = $font['label'];
        }
    }
    if ($missing) {
        return robo_watermark_check('font', $label, 'warning', sprintf(
            /* translators: %s: comma-separated font names */
            __('Font files are missing: %s. Text watermarks with these fonts will fail.', 'robo-watermark'),
            implode(', ', $missing)
        ));
    }
    return robo_watermark_check('font', $label, 'ok', sprintf(
        /* translators: 1: number of fonts, 2: font name */
        __('%1$d fonts available, selected: %2$s.', 'robo-watermark'),
        $available,
        $fonts[$selected]['label']
    ));
}

// Memory limit for image processing and the approximate maximum megapixels
function robo_watermark_check_memory() {
    $label = __('Memory for image processing', 'robo-watermark');
    // Raised the way processing raises it, then read back: a host that forbids ini_set() keeps
    // the lower limit, and that is what the images get
    wp_raise_memory_limit('image');
    $limit = (string) ini_get('memory_limit');
    if ($limit === '-1') {
        return robo_watermark_check('memory', $label, 'ok', __('Unlimited.', 'robo-watermark'));
    }
    $bytes = wp_convert_hr_to_bytes($limit);
    // A truecolor image in GD takes about 5 bytes per pixel
    $megapixels = (int) floor($bytes / 5 / 1000000);
    return robo_watermark_check('memory', $label, $bytes >= 128 * 1024 * 1024 ? 'ok' : 'warning', sprintf(
        /* translators: 1: memory limit in MB, 2: megapixels */
        __('%1$d MB, enough for images up to about %2$d megapixels.', 'robo-watermark'),
        (int) round($bytes / 1024 / 1024),
        $megapixels
    ));
}

// Applies the current settings to a copy of the test image in the temporary directory
function robo_watermark_check_render($temp_writable) {
    $label = __('Test watermark with current settings', 'robo-watermark');
    $settings = robo_watermark_get_settings();
    if ($settings['text'] === '' && $settings['image'] === '') {
        return robo_watermark_check('render', $label, 'warning', __('No watermark text or image is configured yet.', 'robo-watermark'));
    }
    if (!$temp_writable || !is_readable(ROBO_WATERMARK_TEST_IMAGE)) {
        return robo_watermark_check('render', $label, 'warning', __('Not checked: the test image or the temporary directory is unavailable.', 'robo-watermark'));
    }
    $tmp_file = trailingslashit(get_temp_dir()) . 'robo-watermark-check-' . wp_generate_password(8, false) . '.jpg';
    if (!@copy(ROBO_WATERMARK_TEST_IMAGE, $tmp_file)) {
        return robo_watermark_check('render', $label, 'warning', __('Not checked: could not copy the test image.', 'robo-watermark'));
    }
    $result = robo_apply_watermark($tmp_file, $settings);
    wp_delete_file($tmp_file);
    return $result === true
        ? robo_watermark_check('render', $label, 'ok', __('The watermark was applied successfully.', 'robo-watermark'))
        : robo_watermark_check('render', $label, 'error', $result);
}

function robo_watermark_system_check() {
    $checks = array();

    $checks[] = robo_watermark_check('php', __('PHP version', 'robo-watermark'),
        version_compare(PHP_VERSION, '7.4', '>=') ? 'ok' : 'error', 'PHP ' . PHP_VERSION);

    $gd = extension_loaded('gd') && function_exists('gd_info');
    $gd_info = $gd ? gd_info() : array();
    $checks[] = robo_watermark_check('gd', __('GD library', 'robo-watermark'), $gd ? 'ok' : 'error',
        $gd ? $gd_info['GD Version'] : __('The GD extension is required to process images.', 'robo-watermark'));

    $freetype = $gd && !empty($gd_info['FreeType Support']) && function_exists('imagettftext');
    if ($freetype) {
        $freetype_message = __('Text watermarks are available.', 'robo-watermark');
    } elseif ($gd) {
        $freetype_message = __('GD is built without FreeType: only image watermarks will work.', 'robo-watermark');
    } else {
        $freetype_message = __('Requires the GD extension.', 'robo-watermark');
    }
    $checks[] = robo_watermark_check('freetype', __('FreeType for text watermarks', 'robo-watermark'), $freetype ? 'ok' : 'warning', $freetype_message);

    // JPEG and PNG are the main media library formats, the plugin is useless without them
    $types = $gd ? imagetypes() : 0;
    $formats = array(
        'jpeg' => array('JPEG', 'IMG_JPG', 'error'),
        'png' => array('PNG', 'IMG_PNG', 'error'),
        'gif' => array('GIF', 'IMG_GIF', 'warning'),
        'webp' => array('WebP', 'IMG_WEBP', 'warning'),
    );
    foreach ($formats as $id => $format) {
        list($name, $constant, $severity) = $format;
        $supported = $types && defined($constant) && ($types & constant($constant));
        $checks[] = robo_watermark_check('format_' . $id,
            /* translators: %s: image format */
            sprintf(__('%s support', 'robo-watermark'), $name),
            $supported ? 'ok' : $severity,
            /* translators: %s: image format */
            sprintf($supported ? __('%s images can be processed.', 'robo-watermark') : __('%s images cannot be processed.', 'robo-watermark'), $name));
    }

    $checks[] = robo_watermark_check_fonts();

    $test_image = is_readable(ROBO_WATERMARK_TEST_IMAGE);
    $checks[] = robo_watermark_check('test_image', __('Preview image', 'robo-watermark'), $test_image ? 'ok' : 'warning',
        $test_image ? wp_basename(ROBO_WATERMARK_TEST_IMAGE) : __('The test image is missing: live preview will not work.', 'robo-watermark'));

    $upload = wp_upload_dir(null, false);
    $uploads = empty($upload['error']) && robo_watermark_probe_write($upload['basedir']);
    $checks[] = robo_watermark_check('uploads_dir', __('Uploads directory is writable', 'robo-watermark'), $uploads ? 'ok' : 'error',
        $uploads ? $upload['basedir'] : (empty($upload['error']) ? $upload['basedir'] : $upload['error']));

    $backup_dir = robo_watermark_backup_dir();
    $backup = robo_watermark_ensure_backup_dir() && robo_watermark_probe_write($backup_dir);
    $checks[] = robo_watermark_check('backup_dir', __('Backup directory is writable', 'robo-watermark'), $backup ? 'ok' : 'error', $backup_dir);

    $checks[] = robo_watermark_check_backup_protection($backup);

    $temp = robo_watermark_probe_write(get_temp_dir());
    $checks[] = robo_watermark_check('temp_dir', __('Temporary directory is writable', 'robo-watermark'), $temp ? 'ok' : 'warning',
        $temp ? get_temp_dir() : __('Preview and external watermark images will not work.', 'robo-watermark'));

    $checks[] = robo_watermark_check_memory();

    if (robo_watermark_get_settings()['apply_to_gallery_only']) {
        $gallery = post_type_exists('robo_gallery_table');
        $checks[] = robo_watermark_check('robo_gallery', __('Robo Gallery plugin', 'robo-watermark'), $gallery ? 'ok' : 'warning',
            $gallery ? __('Gallery images will be detected.', 'robo-watermark') : __('Robo Gallery is not active, but "Robo Gallery images only" is on: nothing will be watermarked.', 'robo-watermark'));
    }

    if ($gd) {
        $checks[] = robo_watermark_check_render($temp);
    }

    $summary = array('ok' => 0, 'warning' => 0, 'error' => 0);
    foreach ($checks as $check) {
        $summary[$check['status']]++;
    }
    return array('checks' => $checks, 'summary' => $summary);
}
