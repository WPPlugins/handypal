<?php
/**
 * HandyPal Admin Settings
 *
 * @package HandyPal_Accessibility
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin settings class
 */
class HandyPal_Admin {

    /**
     * Initialize admin
     */
    public static function init() {
        register_setting('handypal_settings', 'handypal_settings', array(
            'type' => 'array',
            'sanitize_callback' => array(__CLASS__, 'sanitize_settings'),
        ));
    }

    /**
     * Add admin menu
     */
    public static function add_menu() {
        add_options_page(
            __('HandyPal Accessibility', 'handypal'),
            __('HandyPal', 'handypal'),
            'manage_options',
            'handypal',
            array(__CLASS__, 'render_settings_page')
        );
    }

    /**
     * Enqueue admin scripts and styles
     */
    public static function enqueue_scripts($hook) {
        if ($hook !== 'settings_page_handypal') {
            return;
        }

        wp_enqueue_style(
            'handypal-admin',
            HANDYPAL_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            HANDYPAL_VERSION
        );

        wp_enqueue_script(
            'handypal-admin',
            HANDYPAL_PLUGIN_URL . 'assets/js/admin.js',
            array('jquery'),
            HANDYPAL_VERSION,
            true
        );

        wp_localize_script('handypal-admin', 'handypalAdmin', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('handypal_validate'),
            'strings' => array(
                'validating' => __('Validating...', 'handypal'),
                'connected' => __('Connected', 'handypal'),
                'error' => __('Error', 'handypal'),
                'saveFirst' => __('Please save your settings first.', 'handypal'),
            ),
        ));
    }

    /**
     * Sanitize settings
     */
    public static function sanitize_settings($input) {
        $sanitized = array();

        // Token - alphanumeric and underscores only
        if (isset($input['token'])) {
            $sanitized['token'] = preg_replace('/[^a-zA-Z0-9_]/', '', $input['token']);
        }

        // Enabled
        $sanitized['enabled'] = isset($input['enabled']) ? (bool) $input['enabled'] : false;

        // Preserve existing settings
        $existing = get_option('handypal_settings', array());

        // Page filter mode - 'exclude' (default) or 'include'
        if (isset($input['page_filter_mode'])) {
            $sanitized['page_filter_mode'] = in_array($input['page_filter_mode'], array('exclude', 'include'), true)
                ? $input['page_filter_mode']
                : 'exclude';
        } else {
            $sanitized['page_filter_mode'] = isset($existing['page_filter_mode']) ? $existing['page_filter_mode'] : 'exclude';
        }

        // Filtered pages - sanitize as comma-separated list of IDs
        if (isset($input['excluded_pages'])) {
            $pages = array_map('absint', array_filter(array_map('trim', explode(',', $input['excluded_pages']))));
            $sanitized['excluded_pages'] = implode(',', $pages);
        } else {
            $sanitized['excluded_pages'] = isset($existing['excluded_pages']) ? $existing['excluded_pages'] : '';
        }

        // Auto-update setting (default to true for new installs)
        $sanitized['auto_update'] = isset($input['auto_update']) ? (bool) $input['auto_update'] : (isset($existing['auto_update']) ? (bool) $existing['auto_update'] : true);

        // Preserve existing API key and website info if not being updated
        $sanitized['api_key'] = isset($input['api_key']) ? sanitize_text_field($input['api_key']) : (isset($existing['api_key']) ? $existing['api_key'] : '');
        $sanitized['website_id'] = isset($input['website_id']) ? sanitize_text_field($input['website_id']) : (isset($existing['website_id']) ? $existing['website_id'] : '');
        $sanitized['website_name'] = isset($input['website_name']) ? sanitize_text_field($input['website_name']) : (isset($existing['website_name']) ? $existing['website_name'] : '');
        $sanitized['last_validation'] = isset($existing['last_validation']) ? $existing['last_validation'] : 0;
        $sanitized['validation_status'] = isset($existing['validation_status']) ? $existing['validation_status'] : '';
        $sanitized['subscription_status'] = isset($existing['subscription_status']) ? $existing['subscription_status'] : '';

        // Disconnect the previous website before accepting a replacement token.
        $token_changed = isset($sanitized['token']) && $sanitized['token'] !== (isset($existing['token']) ? $existing['token'] : '');
        if ($token_changed) {
            HandyPal_API::clear_cache();
            delete_option('handypal_fallback_cache');
            $sanitized['api_key'] = '';
            $sanitized['website_id'] = '';
            $sanitized['website_name'] = '';
            $sanitized['last_validation'] = time();
            $sanitized['validation_status'] = 'invalid';
            $sanitized['subscription_status'] = '';
        }

        // Validate token on save if it changed.
        if ($token_changed && !empty($sanitized['token'])) {
            $validation = HandyPal_API::validate_token($sanitized['token']);

            if (!empty($validation['valid']) && !empty($validation['authorized'])) {
                $sanitized['api_key'] = isset($validation['website']['apiKey']) ? $validation['website']['apiKey'] : '';
                $sanitized['website_id'] = isset($validation['website']['id']) ? $validation['website']['id'] : '';
                $sanitized['website_name'] = isset($validation['website']['name']) ? $validation['website']['name'] : '';
                $sanitized['last_validation'] = time();
                $sanitized['validation_status'] = 'valid';
                $sanitized['subscription_status'] = isset($validation['subscription']['status']) ? $validation['subscription']['status'] : '';

                add_settings_error(
                    'handypal_settings',
                    'handypal_connected',
                    isset($validation['registered']) && $validation['registered']
                        ? __('Website registered and connected successfully!', 'handypal')
                        : __('Connected to HandyPal successfully!', 'handypal'),
                    'success'
                );
            } else {
                $sanitized['validation_status'] = 'invalid';

                $error_message = isset($validation['message']) ? $validation['message'] : __('Failed to validate token.', 'handypal');
                add_settings_error(
                    'handypal_settings',
                    'handypal_validation_error',
                    $error_message,
                    'error'
                );
            }
        }

        return $sanitized;
    }

    /**
     * AJAX handler for token validation
     */
    public static function ajax_validate_token() {
        // Verify nonce
        if (!check_ajax_referer('handypal_validate', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Security check failed.', 'handypal')));
        }

        // Check permissions
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'handypal')));
        }

        $settings = get_option('handypal_settings', array());
        $token = isset($settings['token']) ? $settings['token'] : '';

        if (empty($token)) {
            wp_send_json_error(array('message' => __('No token configured.', 'handypal')));
        }

        $validation = HandyPal_API::validate_token($token);

        if (!empty($validation['valid']) && !empty($validation['authorized'])) {
            // Update stored data
            $settings['api_key'] = isset($validation['website']['apiKey']) ? $validation['website']['apiKey'] : $settings['api_key'];
            $settings['website_id'] = isset($validation['website']['id']) ? $validation['website']['id'] : $settings['website_id'];
            $settings['website_name'] = isset($validation['website']['name']) ? $validation['website']['name'] : $settings['website_name'];
            $settings['last_validation'] = time();
            $settings['validation_status'] = 'valid';
            $settings['subscription_status'] = isset($validation['subscription']['status']) ? $validation['subscription']['status'] : '';
            update_option('handypal_settings', $settings);

            wp_send_json_success(array(
                'message' => __('Connection verified!', 'handypal'),
                'website' => isset($validation['website']) ? $validation['website'] : null,
                'subscription' => isset($validation['subscription']) ? $validation['subscription'] : null,
                'lastScan' => isset($validation['lastScan']) ? $validation['lastScan'] : null,
            ));
        } else {
            $settings['api_key'] = '';
            $settings['website_id'] = '';
            $settings['website_name'] = '';
            $settings['last_validation'] = time();
            $settings['validation_status'] = 'invalid';
            update_option('handypal_settings', $settings);

            wp_send_json_error(array(
                'message' => isset($validation['message']) ? $validation['message'] : __('Validation failed.', 'handypal'),
                'error' => isset($validation['error']) ? $validation['error'] : 'unknown',
            ));
        }
    }

    /**
     * Render settings page
     */
    public static function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = get_option('handypal_settings', array(
            'enabled' => true,
            'token' => '',
            'api_key' => '',
            'website_id' => '',
            'website_name' => '',
            'last_validation' => 0,
            'validation_status' => '',
            'subscription_status' => '',
            'excluded_pages' => '',
            'page_filter_mode' => 'exclude',
            'auto_update' => true,
        ));

        ?>
        <div class="wrap handypal-admin">
            <h1>
                <span class="handypal-logo">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" fill="#18181b"/>
                        <path d="M9 12l2 2 4-4" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
                <?php echo esc_html__('HandyPal', 'handypal'); ?>
            </h1>

            <div class="handypal-columns">
                <!-- Left Column: Primary Settings -->
                <div class="handypal-column-primary">
                    <form method="post" action="options.php">
                        <?php settings_fields('handypal_settings'); ?>

                        <div class="handypal-card">
                            <h2><?php esc_html_e('Account Token', 'handypal'); ?></h2>
                            <p class="description">
                                <?php esc_html_e('Enter your account token from the HandyPal dashboard.', 'handypal'); ?>
                            </p>

                            <div class="handypal-token-input">
                                <input
                                    type="password"
                                    id="handypal_token"
                                    name="handypal_settings[token]"
                                    value="<?php echo esc_attr($settings['token']); ?>"
                                    class="regular-text"
                                    autocomplete="off"
                                    placeholder="<?php esc_attr_e('Enter your token...', 'handypal'); ?>"
                                />
                                <button type="button" id="handypal-toggle-token" class="button">
                                    <span class="dashicons dashicons-visibility"></span>
                                </button>
                            </div>
                            <p class="description" style="margin-top: 8px;">
                                <?php
                                printf(
                                    /* translators: %s: URL to HandyPal dashboard */
                                    esc_html__('Get your token from %s', 'handypal'),
                                    '<a href="https://www.handypal.net/dashboard/settings" target="_blank">handypal.net/dashboard/settings</a>'
                                );
                                ?>
                            </p>
                        </div>

                        <div class="handypal-card">
                            <h2><?php esc_html_e('Widget Settings', 'handypal'); ?></h2>

                            <div class="handypal-setting-row">
                                <label class="handypal-toggle">
                                    <input
                                        type="checkbox"
                                        name="handypal_settings[enabled]"
                                        value="1"
                                        <?php checked(!empty($settings['enabled'])); ?>
                                    />
                                    <span class="handypal-toggle-slider"></span>
                                </label>
                                <div class="handypal-setting-label">
                                    <strong><?php esc_html_e('Enable Widget', 'handypal'); ?></strong>
                                    <p class="description"><?php esc_html_e('Show the accessibility widget on your site.', 'handypal'); ?></p>
                                </div>
                            </div>
                        </div>

                        <div class="handypal-card">
                            <h2><?php esc_html_e('Page Visibility', 'handypal'); ?></h2>
                            <p class="description">
                                <?php esc_html_e('Control which pages display the widget.', 'handypal'); ?>
                            </p>

                            <?php
                            $page_filter_mode = isset($settings['page_filter_mode']) ? $settings['page_filter_mode'] : 'exclude';
                            $filtered_ids = isset($settings['excluded_pages']) ? array_filter(explode(',', $settings['excluded_pages'])) : array();
                            $pages = get_pages(array('post_status' => 'publish', 'sort_column' => 'post_title'));
                            ?>

                            <div class="handypal-filter-mode" style="margin-bottom: 16px;">
                                <label style="display: inline-flex; align-items: center; margin-right: 20px; cursor: pointer;">
                                    <input
                                        type="radio"
                                        name="handypal_settings[page_filter_mode]"
                                        value="exclude"
                                        <?php checked($page_filter_mode, 'exclude'); ?>
                                        style="margin-right: 6px;"
                                    />
                                    <?php esc_html_e('Show on all pages except:', 'handypal'); ?>
                                </label>
                                <label style="display: inline-flex; align-items: center; cursor: pointer;">
                                    <input
                                        type="radio"
                                        name="handypal_settings[page_filter_mode]"
                                        value="include"
                                        <?php checked($page_filter_mode, 'include'); ?>
                                        style="margin-right: 6px;"
                                    />
                                    <?php esc_html_e('Show only on these pages:', 'handypal'); ?>
                                </label>
                            </div>

                            <div class="handypal-page-selector">
                                <select id="handypal-page-select">
                                    <option value=""><?php esc_html_e('-- Select a page --', 'handypal'); ?></option>
                                    <?php foreach ($pages as $page) : ?>
                                        <?php if (!in_array($page->ID, $filtered_ids)) : ?>
                                            <option value="<?php echo esc_attr($page->ID); ?>"><?php echo esc_html($page->post_title); ?></option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" id="handypal-add-page" class="button">
                                    <?php esc_html_e('Add', 'handypal'); ?>
                                </button>
                            </div>

                            <input type="hidden" name="handypal_settings[excluded_pages]" id="handypal_excluded_pages" value="<?php echo esc_attr($settings['excluded_pages']); ?>" />

                            <ul id="handypal-excluded-list" class="handypal-excluded-list">
                                <?php foreach ($filtered_ids as $page_id) :
                                    $page = get_post($page_id);
                                    if ($page) :
                                ?>
                                    <li data-id="<?php echo esc_attr($page_id); ?>">
                                        <span class="page-title"><?php echo esc_html($page->post_title); ?></span>
                                        <button type="button" class="handypal-remove-page" title="<?php esc_attr_e('Remove', 'handypal'); ?>">
                                            <span class="dashicons dashicons-no-alt"></span>
                                        </button>
                                    </li>
                                <?php endif; endforeach; ?>
                            </ul>

                            <p class="description" id="handypal-filter-hint" style="margin-top: 12px; font-style: italic;">
                                <?php if ($page_filter_mode === 'include') : ?>
                                    <?php esc_html_e('The widget will only appear on the pages listed above.', 'handypal'); ?>
                                <?php else : ?>
                                    <?php esc_html_e('The widget will appear on all pages except those listed above.', 'handypal'); ?>
                                <?php endif; ?>
                            </p>
                        </div>

                        <?php submit_button(__('Save Settings', 'handypal')); ?>
                    </form>
                </div>

                <!-- Right Column: Status & Info -->
                <div class="handypal-column-secondary">
                    <div class="handypal-card">
                        <h2><?php esc_html_e('Connection Status', 'handypal'); ?></h2>
                        <?php self::render_connection_status($settings); ?>
                    </div>

                    <div class="handypal-card handypal-help">
                        <h2><?php esc_html_e('Quick Links', 'handypal'); ?></h2>
                        <ul>
                            <?php
                            $website_id = isset($settings['website_id']) ? $settings['website_id'] : '';
                            if (!empty($website_id)) :
                                $customize_url = 'https://www.handypal.net/dashboard/websites/' . $website_id;
                            ?>
                                <li>
                                    <a href="<?php echo esc_url($customize_url); ?>" target="_blank">
                                        <span class="dashicons dashicons-admin-customizer"></span>
                                        <?php esc_html_e('Customize Widget', 'handypal'); ?>
                                    </a>
                                </li>
                            <?php endif; ?>
                            <li>
                                <a href="https://www.handypal.net/dashboard" target="_blank">
                                    <span class="dashicons dashicons-dashboard"></span>
                                    <?php esc_html_e('HandyPal Dashboard', 'handypal'); ?>
                                </a>
                            </li>
                            <li>
                                <a href="https://www.handypal.net/contact" target="_blank">
                                    <span class="dashicons dashicons-sos"></span>
                                    <?php esc_html_e('Contact Support', 'handypal'); ?>
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render connection status box
     */
    private static function render_connection_status($settings) {
        $has_token = !empty($settings['token']);
        $has_api_key = !empty($settings['api_key']);
        $is_valid = $settings['validation_status'] === 'valid';
        $last_validation = isset($settings['last_validation']) ? $settings['last_validation'] : 0;

        ?>
        <div id="handypal-connection-status" class="handypal-status-box <?php echo $is_valid ? 'status-success' : ($has_token ? 'status-warning' : 'status-info'); ?>">
            <?php if (!$has_token) : ?>
                <div class="handypal-status-icon">
                    <span class="dashicons dashicons-info"></span>
                </div>
                <div class="handypal-status-content">
                    <h3><?php esc_html_e('Not Connected', 'handypal'); ?></h3>
                    <p><?php esc_html_e('Enter your account token above to connect your site.', 'handypal'); ?></p>
                </div>
            <?php elseif ($is_valid && $has_api_key) : ?>
                <div class="handypal-status-icon">
                    <span class="dashicons dashicons-yes-alt"></span>
                </div>
                <div class="handypal-status-content">
                    <h3><?php esc_html_e('Connected', 'handypal'); ?></h3>
                    <?php if (!empty($settings['website_name'])) : ?>
                        <p>
                            <strong><?php esc_html_e('Website:', 'handypal'); ?></strong>
                            <?php echo esc_html($settings['website_name']); ?>
                        </p>
                    <?php endif; ?>
                    <?php if (!empty($settings['subscription_status'])) : ?>
                        <p>
                            <strong><?php esc_html_e('Status:', 'handypal'); ?></strong>
                            <span class="handypal-badge badge-<?php echo esc_attr(strtolower($settings['subscription_status'])); ?>">
                                <?php echo esc_html(ucfirst(strtolower($settings['subscription_status']))); ?>
                            </span>
                        </p>
                    <?php endif; ?>
                    <?php if ($last_validation > 0) : ?>
                        <p class="handypal-last-check">
                            <?php
                            printf(
                                /* translators: %s: Human readable time difference */
                                esc_html__('Last verified: %s ago', 'handypal'),
                                esc_html(human_time_diff($last_validation))
                            );
                            ?>
                        </p>
                    <?php endif; ?>
                </div>
                <div class="handypal-status-action">
                    <button type="button" id="handypal-verify-connection" class="button">
                        <span class="dashicons dashicons-update"></span>
                        <?php esc_html_e('Verify', 'handypal'); ?>
                    </button>
                </div>
            <?php else : ?>
                <div class="handypal-status-icon">
                    <span class="dashicons dashicons-warning"></span>
                </div>
                <div class="handypal-status-content">
                    <h3><?php esc_html_e('Verification Needed', 'handypal'); ?></h3>
                    <p><?php esc_html_e('Save your settings to verify your token.', 'handypal'); ?></p>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

}
