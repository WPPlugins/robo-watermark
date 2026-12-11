<?php
// Settings schema, storage and sanitization
if (!defined('WPINC')) {
    exit;
}

// Settings schema: REST key => type, default value and constraints.
// Stored in robo_watermark_{key} options, booleans as 0/1
function robo_watermark_fields() {
    $positions = array('top-left', 'top-right', 'bottom-left', 'bottom-right', 'center');
    return array(
        // Master switch: when off, uploads are not watermarked and bulk processing is refused
        'enabled' => array('type' => 'boolean', 'default' => true),
        'text' => array('type' => 'string', 'default' => robo_watermark_default_text(), 'maxLength' => 200, 'sanitize' => 'sanitize_text_field'),
        'font' => array('type' => 'string', 'default' => 'roboto', 'enum' => array_keys(robo_watermark_fonts())),
        'image' => array('type' => 'string', 'default' => '', 'maxLength' => 2048, 'sanitize' => 'esc_url_raw'),
        'position' => array('type' => 'string', 'default' => 'bottom-right', 'enum' => $positions),
        'text_position' => array('type' => 'string', 'default' => 'bottom-right', 'enum' => $positions),
        'text_color' => array('type' => 'string', 'default' => '#FFFFFF', 'format' => 'hex-color', 'sanitize' => 'robo_watermark_sanitize_color'),
        'font_size' => array('type' => 'integer', 'default' => 40, 'minimum' => 8, 'maximum' => 100),
        'text_opacity' => array('type' => 'integer', 'default' => 70, 'minimum' => 0, 'maximum' => 100),
        // Background under the text: a brush stroke or a plain highlight box
        'text_background' => array('type' => 'boolean', 'default' => true),
        'text_background_style' => array('type' => 'string', 'default' => 'brush', 'enum' => array('brush', 'highlight')),
        'text_background_color' => array('type' => 'string', 'default' => '#000000', 'format' => 'hex-color', 'sanitize' => 'robo_watermark_sanitize_background_color'),
        'text_background_opacity' => array('type' => 'integer', 'default' => 49, 'minimum' => 0, 'maximum' => 100),
        'opacity' => array('type' => 'integer', 'default' => 70, 'minimum' => 0, 'maximum' => 100),
        // An angle: values outside 0-360 wrap around instead of being clamped (-90 is 270)
        'rotation' => array('type' => 'integer', 'default' => 0, 'minimum' => 0, 'maximum' => 360, 'period' => 360),
        // At least 15 px, so tiled copies never touch or overlap
        'spacing' => array('type' => 'integer', 'default' => 50, 'minimum' => 15, 'maximum' => 500),
        'tiled' => array('type' => 'boolean', 'default' => false),
        'apply_to_thumbs_only' => array('type' => 'boolean', 'default' => false),
        'apply_to_gallery_only' => array('type' => 'boolean', 'default' => false),
    );
}

// Default watermark text: the domain of the WordPress Address (Settings → General) without "www.", e.g. "example.com"
function robo_watermark_default_text() {
    $host = (string) wp_parse_url(site_url(), PHP_URL_HOST);
    return preg_replace('/^www\./i', '', $host);
}

// Default values in storage format: option name => value
function robo_watermark_defaults() {
    static $defaults = null;
    if ($defaults === null) {
        $defaults = array();
        foreach (robo_watermark_fields() as $key => $field) {
            $defaults['robo_watermark_' . $key] = $field['type'] === 'boolean' ? (int) $field['default'] : $field['default'];
        }
    }
    return $defaults;
}

// Stored value of one option as it is in the database, the schema default if it was never saved
function robo_watermark_option($name) {
    $defaults = robo_watermark_defaults();
    return get_option($name, isset($defaults[$name]) ? $defaults[$name] : null);
}

// Casts a value to its schema type (for REST responses)
function robo_watermark_cast_field($field, $value) {
    switch ($field['type']) {
        case 'boolean': return (bool) $value;
        case 'integer': return (int) $value;
        default: return (string) $value;
    }
}

// Settings in REST format: key without prefix => value of the schema type. This is what the
// processing code works with: stored values are sanitized on read too, so they are always within
// the schema ranges. $overrides (key => value) replace stored values, e.g. unsaved preview values
function robo_watermark_get_settings(array $overrides = array()) {
    $settings = array();
    foreach (robo_watermark_fields() as $key => $field) {
        $value = array_key_exists($key, $overrides) ? $overrides[$key] : robo_watermark_option('robo_watermark_' . $key);
        $settings[$key] = robo_watermark_cast_field($field, robo_watermark_sanitize_value($field, $value));
    }
    return $settings;
}

function robo_watermark_default_settings() {
    $settings = array();
    foreach (robo_watermark_fields() as $key => $field) {
        $settings[$key] = robo_watermark_cast_field($field, $field['default']);
    }
    return $settings;
}

function robo_watermark_positions() {
    return array(
        'top-left' => __('Top Left', 'robo-watermark'),
        'top-right' => __('Top Right', 'robo-watermark'),
        'bottom-left' => __('Bottom Left', 'robo-watermark'),
        'bottom-right' => __('Bottom Right', 'robo-watermark'),
        'center' => __('Center', 'robo-watermark')
    );
}

// Processing mode: thumbnails only or the original. $settings: from robo_watermark_get_settings()
function robo_watermark_mode(?array $settings = null) {
    $settings = $settings ?? robo_watermark_get_settings();
    return $settings['apply_to_thumbs_only'] ? 'thumbs' : 'original';
}

// Settings sanitization
function robo_watermark_clamp($value, $min, $max) {
    return max($min, min($max, intval($value)));
}

function robo_watermark_sanitize_color($value) {
    $color = sanitize_hex_color($value);
    return $color ? $color : '#FFFFFF';
}

function robo_watermark_sanitize_background_color($value) {
    $color = sanitize_hex_color($value);
    return $color ? $color : '#000000';
}

// Field value in storage format
function robo_watermark_sanitize_field($key, $value) {
    $fields = robo_watermark_fields();
    return robo_watermark_sanitize_value($fields[$key], $value);
}

function robo_watermark_sanitize_value(array $field, $value) {
    switch ($field['type']) {
        case 'boolean':
            return rest_sanitize_boolean($value) ? 1 : 0;
        case 'integer':
            // Periodic values (angles) out of range are brought back by whole periods
            if (isset($field['period'])) {
                $value = intval($value);
                if ($value >= $field['minimum'] && $value <= $field['maximum']) {
                    return $value;
                }
                return ($value % $field['period'] + $field['period']) % $field['period'];
            }
            return robo_watermark_clamp($value, $field['minimum'], $field['maximum']);
    }
    $value = is_scalar($value) ? (string) $value : '';
    if (isset($field['enum'])) {
        return in_array($value, $field['enum'], true) ? $value : $field['default'];
    }
    $value = call_user_func($field['sanitize'], $value);
    // REST validation already rejects longer values; this also covers direct callers
    return isset($field['maxLength']) ? mb_substr($value, 0, $field['maxLength']) : $value;
}
