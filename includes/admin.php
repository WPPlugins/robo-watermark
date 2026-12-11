<?php
// Admin menu and the settings page that hosts the React app
if (!defined('WPINC')) {
    exit;
}

// Menu item: a single page for settings, processing, restoring and the log
function robo_watermark_add_admin_menu() {
    add_menu_page(
        __('Robo Watermark', 'robo-watermark'),
        __('Robo Watermark', 'robo-watermark'),
        'manage_options',
        'robo-watermark',
        'robo_watermark_settings_page',
        'dashicons-images-alt2'
    );
}

// Enqueues the React settings app
function robo_watermark_enqueue_settings_app($hook_suffix) {
    $script = 'build/settings.js';
    if ($hook_suffix !== 'toplevel_page_robo-watermark' || !file_exists(ROBO_WATERMARK_PLUGIN_DIR . $script)) {
        return;
    }
    wp_enqueue_media();
    wp_enqueue_script(
        'robo-watermark-settings',
        ROBO_WATERMARK_PLUGIN_URL . $script,
        // React comes from core (not bundled), see vite.config.ts
        array('react', 'react-dom', 'react-jsx-runtime', 'wp-element', 'wp-i18n'),
        filemtime(ROBO_WATERMARK_PLUGIN_DIR . $script),
        true
    );
    wp_add_inline_script('robo-watermark-settings', 'window.roboWatermarkSettings = ' . wp_json_encode(array(
        'restUrl' => esc_url_raw(rest_url('robo-watermark/v1/')),
        'nonce' => wp_create_nonce('wp_rest'),
        'positions' => robo_watermark_positions(),
        'fonts' => robo_watermark_font_options(),
        'roboGallery' => robo_watermark_robo_gallery_info(),
    )) . ';', 'before');
    wp_set_script_translations('robo-watermark-settings', 'robo-watermark');
}

// Robo Gallery for the "Only images used in Robo Gallery" mode: whether it is active, and whether
// the current user may install or activate it. The app does that through the core REST API
// (/wp/v2/plugins), which checks the same capabilities again and honours DISALLOW_FILE_MODS
function robo_watermark_robo_gallery_info() {
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    // The folder of the wordpress.org plugin; its main file is robogallery.php, but it is not
    // assumed, so a renamed main file is still found
    $plugin = null;
    foreach (array_keys(get_plugins()) as $file) {
        if (dirname($file) === ROBO_WATERMARK_ROBO_GALLERY_SLUG) {
            $plugin = $file;
            break;
        }
    }
    // The post type also covers a copy installed under another folder name
    if (post_type_exists('robo_gallery_table') || ($plugin && is_plugin_active($plugin))) {
        $status = 'active';
    } else {
        $status = $plugin ? 'inactive' : 'not-installed';
    }
    return array(
        'status' => $status,
        // The core REST API addresses a plugin by its main file without ".php"
        'plugin' => $plugin ? preg_replace('/\.php$/', '', $plugin) : null,
        'slug' => ROBO_WATERMARK_ROBO_GALLERY_SLUG,
        'canInstall' => current_user_can('install_plugins'),
        'canActivate' => current_user_can('activate_plugins'),
        'pluginsUrl' => esc_url_raw(rest_url('wp/v2/plugins')),
    );
}

// Settings page: container for the React app (rendered into a Shadow DOM)
function robo_watermark_settings_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <hr class="wp-header-end">
        <?php if (!file_exists(ROBO_WATERMARK_PLUGIN_DIR . 'build/settings.js')): ?>
            <div class="notice notice-error"><p><?php esc_html_e('The settings app is not built. Run "npm install && npm run build" in the plugin folder.', 'robo-watermark'); ?></p></div>
        <?php endif; ?>
        <div id="robo-watermark-settings"></div>
    </div>
    <?php
}
