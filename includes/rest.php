<?php
// REST API for the settings page (React app)
if (!defined('WPINC')) {
    exit;
}

// REST API for the settings page (React app)
function robo_watermark_register_rest_routes() {
    register_rest_route('robo-watermark/v1', '/settings', array(
        array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'robo_watermark_rest_get_settings',
            'permission_callback' => 'robo_watermark_rest_permission',
        ),
        array(
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => 'robo_watermark_rest_update_settings',
            'permission_callback' => 'robo_watermark_rest_permission',
            'args' => robo_watermark_rest_args(),
        ),
    ));
    register_rest_route('robo-watermark/v1', '/preview', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'robo_watermark_rest_preview',
        'permission_callback' => 'robo_watermark_rest_permission',
        'args' => robo_watermark_rest_args(),
    ));
    $limit = array('type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 5);
    register_rest_route('robo-watermark/v1', '/process', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'robo_watermark_rest_process',
        'permission_callback' => 'robo_watermark_rest_permission',
        'args' => array(
            'offset' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
            'limit' => $limit,
            'force' => array('type' => 'boolean', 'default' => false),
        ),
    ));
    register_rest_route('robo-watermark/v1', '/restore', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'robo_watermark_rest_restore',
        'permission_callback' => 'robo_watermark_rest_permission',
        'args' => array(
            'last_id' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
            'limit' => $limit,
        ),
    ));
    register_rest_route('robo-watermark/v1', '/logs', array(
        array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'robo_watermark_rest_get_logs',
            'permission_callback' => 'robo_watermark_rest_permission',
            'args' => array(
                'page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                'per_page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50),
                'errors' => array('type' => 'boolean', 'default' => false),
            ),
        ),
        array(
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => 'robo_watermark_rest_clear_logs',
            'permission_callback' => 'robo_watermark_rest_permission',
        ),
    ));
    register_rest_route('robo-watermark/v1', '/system-check', array(
        'methods' => WP_REST_Server::READABLE,
        'callback' => 'robo_watermark_rest_system_check',
        'permission_callback' => 'robo_watermark_rest_permission',
    ));
    $fields = robo_watermark_fields();
    $font = array('type' => 'string', 'enum' => $fields['font']['enum'], 'required' => true);
    register_rest_route('robo-watermark/v1', '/fonts/check', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'robo_watermark_rest_check_font',
        'permission_callback' => 'robo_watermark_rest_permission',
        'args' => array(
            'text' => array('type' => 'string', 'maxLength' => $fields['text']['maxLength'], 'required' => true),
            'font' => $font,
        ),
    ));
    register_rest_route('robo-watermark/v1', '/fonts/download', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'robo_watermark_rest_download_font',
        'permission_callback' => 'robo_watermark_rest_permission',
        'args' => array('font' => $font),
    ));
}

function robo_watermark_rest_permission() {
    return current_user_can('manage_options');
}

// Argument schema is built from robo_watermark_fields(): type, enum, ranges, color format
function robo_watermark_rest_args() {
    $args = array();
    foreach (robo_watermark_fields() as $key => $field) {
        $args[$key] = array_intersect_key($field, array_flip(array('type', 'enum', 'minimum', 'maximum', 'maxLength', 'format')));
        $args[$key]['validate_callback'] = 'rest_validate_request_arg';
    }
    return $args;
}

// Settings passed in the request after sanitization: key => value in storage format
function robo_watermark_request_settings(WP_REST_Request $request) {
    $values = array();
    foreach (array_keys(robo_watermark_fields()) as $key) {
        if ($request->has_param($key)) {
            $values[$key] = robo_watermark_sanitize_field($key, $request->get_param($key));
        }
    }
    return $values;
}

function robo_watermark_rest_get_settings() {
    return rest_ensure_response(array(
        'settings' => robo_watermark_get_settings(),
        'defaults' => robo_watermark_default_settings(),
    ));
}

function robo_watermark_rest_update_settings(WP_REST_Request $request) {
    $values = robo_watermark_request_settings($request);
    // A font that is not downloaded would break every text watermark
    if (isset($values['font']) && !robo_watermark_font_available($values['font'])) {
        return new WP_Error('robo_watermark_font_unavailable', __('The selected font is not downloaded yet.', 'robo-watermark'), array('status' => 400));
    }
    foreach ($values as $key => $value) {
        update_option('robo_watermark_' . $key, $value);
    }
    return robo_watermark_rest_get_settings();
}

// Preview of unsaved settings on the test image; the result is returned as a data URL,
// no files are left on disk
function robo_watermark_rest_preview(WP_REST_Request $request) {
    $source_file = ROBO_WATERMARK_TEST_IMAGE;
    if (!file_exists($source_file)) {
        return new WP_Error('robo_watermark_no_test_image', __('Test image not found.', 'robo-watermark'), array('status' => 500));
    }
    if (!function_exists('wp_tempnam')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    $tmp_file = wp_tempnam('robo-watermark-preview.jpg');
    if (!$tmp_file || !copy($source_file, $tmp_file)) {
        return new WP_Error('robo_watermark_preview_failed', __('Failed to create a temporary file.', 'robo-watermark'), array('status' => 500));
    }

    $result = robo_apply_watermark($tmp_file, robo_watermark_get_settings(robo_watermark_request_settings($request)));
    $data = $result === true ? file_get_contents($tmp_file) : false;
    wp_delete_file($tmp_file);
    if ($result !== true) {
        return new WP_Error('robo_watermark_preview_failed', $result, array('status' => 400));
    }
    return rest_ensure_response(array(
        'image' => 'data:image/jpeg;base64,' . base64_encode($data),
    ));
}

// A batch may process large files, so give it more time than the default 30 seconds
function robo_watermark_extend_time_limit() {
    if (function_exists('set_time_limit')) {
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- WordPress has no API for it; core raises the limit the same way for its updates
        @set_time_limit(120);
    }
}

function robo_watermark_rest_process(WP_REST_Request $request) {
    robo_watermark_extend_time_limit();
    return rest_ensure_response(robo_watermark_process_batch(
        absint($request['offset']),
        robo_watermark_clamp($request['limit'], 1, 20),
        (bool) $request['force']
    ));
}

function robo_watermark_rest_restore(WP_REST_Request $request) {
    robo_watermark_extend_time_limit();
    return rest_ensure_response(robo_watermark_restore_batch(
        absint($request['last_id']),
        robo_watermark_clamp($request['limit'], 1, 20)
    ));
}

function robo_watermark_rest_get_logs(WP_REST_Request $request) {
    return rest_ensure_response(robo_watermark_get_logs(
        (int) $request['page'],
        robo_watermark_clamp($request['per_page'], 1, 200),
        (bool) $request['errors']
    ));
}

function robo_watermark_rest_clear_logs() {
    robo_watermark_clear_log();
    return rest_ensure_response(array('logs' => array(), 'total' => 0, 'page' => 1, 'per_page' => 50, 'pages' => 1));
}

function robo_watermark_rest_system_check() {
    return rest_ensure_response(robo_watermark_system_check());
}

// Characters of the text that the font does not have, and a font that has them (already available
// or downloadable), so the app can offer to switch. The text is the unsaved one from the form
function robo_watermark_rest_check_font(WP_REST_Request $request) {
    $font = (string) $request['font'];
    $missing = robo_watermark_missing_chars((string) $request['text'], $font);
    $suggestion = robo_watermark_suggest_font($missing, $font);
    $option = null;
    foreach (robo_watermark_font_options() as $candidate) {
        if ($candidate['value'] === $suggestion) {
            $option = $candidate;
        }
    }
    return rest_ensure_response(array(
        // A long text with many unknown characters: enough to show which ones
        'missing' => array_slice($missing, 0, 20),
        'suggestion' => $option,
    ));
}

// Downloads one of the CJK fonts (several megabytes) into uploads; returns the updated font list
function robo_watermark_rest_download_font(WP_REST_Request $request) {
    $fonts = robo_watermark_fonts();
    if (empty($fonts[$request['font']]['download'])) {
        return new WP_Error('robo_watermark_font_not_downloadable', __('This font is shipped with the plugin and is not downloaded.', 'robo-watermark'), array('status' => 400));
    }
    robo_watermark_extend_time_limit();
    $result = robo_watermark_download_font((string) $request['font']);
    if ($result !== true) {
        return new WP_Error('robo_watermark_font_download_failed', $result, array('status' => 500));
    }
    return rest_ensure_response(array('fonts' => robo_watermark_font_options()));
}
