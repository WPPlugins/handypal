<?php
/**
 * HandyPal API Communication
 *
 * @package HandyPal_Accessibility
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * API communication class
 */
class HandyPal_API {

    /**
     * Cache duration in seconds (5 minutes)
     */
    const CACHE_DURATION = 300;

    /**
     * Fallback cache duration in seconds (24 hours)
     */
    const FALLBACK_CACHE_DURATION = 86400;

    /**
     * API request timeout in seconds
     */
    const REQUEST_TIMEOUT = 15;

    /**
     * Rate limit - minimum seconds between API calls
     */
    const RATE_LIMIT = 60;

    /**
     * Validate a token (account token or website API key)
     *
     * @param string $token The token to validate.
     * @return array Validation result.
     */
    public static function validate_token($token) {
        if (empty($token)) {
            return array(
                'valid' => false,
                'error' => 'missing_token',
                'message' => __('Token is required.', 'handypal'),
            );
        }

        // A replacement token must never inherit another account's connection.
        $token_hash = hash('sha256', $token);
        if (get_transient('handypal_validation_token_hash') !== $token_hash) {
            self::clear_cache();
        }

        // Check rate limit
        $last_call = get_transient('handypal_rate_limit');
        if ($last_call && (time() - $last_call) < self::RATE_LIMIT) {
            // Return cached result if available
            $cached = self::get_cached_validation();
            if ($cached) {
                $cached['cached'] = true;
                return $cached;
            }
        }

        // Set rate limit
        set_transient('handypal_rate_limit', time(), self::RATE_LIMIT);

        // Get site info
        $site_url = get_site_url();
        $site_name = get_bloginfo('name');

        // Make API request
        $response = self::make_request('/api/wordpress/validate', array(
            'token' => $token,
            'siteUrl' => $site_url,
            'siteName' => $site_name,
            'autoRegister' => true,
        ));

        if (is_wp_error($response)) {
            // API unreachable - try fallback cache
            $cached = self::get_fallback_cache($token_hash);
            if ($cached) {
                return array_merge($cached, array(
                    'cached' => true,
                    'cache_reason' => 'api_unreachable',
                    'warning' => __('Unable to connect to HandyPal. Using cached settings.', 'handypal'),
                ));
            }

            return array(
                'valid' => false,
                'error' => 'api_unreachable',
                'message' => __('Unable to connect to HandyPal. Please check your internet connection and try again.', 'handypal'),
            );
        }

        $result = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($result)) {
            return array(
                'valid' => false,
                'error' => 'invalid_response',
                'message' => __('Invalid response from HandyPal server.', 'handypal'),
            );
        }

        // Cache successful validation
        if (isset($result['valid']) && $result['valid']) {
            self::set_cache($result);
            set_transient('handypal_validation_token_hash', $token_hash, self::CACHE_DURATION);
            self::set_fallback_cache($result, $token_hash);
        } else {
            self::clear_cache();
            delete_option('handypal_fallback_cache');
        }

        return $result;
    }

    /**
     * Get widget configuration
     *
     * @param string $api_key Website API key.
     * @return array|null Widget config or null on error.
     */
    public static function get_widget_config($api_key) {
        if (empty($api_key)) {
            return null;
        }

        // Check cache first
        $cached = get_transient('handypal_widget_config');
        if ($cached !== false) {
            return $cached;
        }

        // Make API request
        $response = self::make_request('/api/widget/' . $api_key, null, 'GET');

        if (is_wp_error($response)) {
            return null;
        }

        $result = json_decode(wp_remote_retrieve_body($response), true);

        if (is_array($result) && isset($result['success']) && $result['success']) {
            // Cache for 5 minutes
            set_transient('handypal_widget_config', $result, self::CACHE_DURATION);
            return $result;
        }

        return null;
    }

    /**
     * Make an API request
     *
     * @param string      $endpoint API endpoint.
     * @param array|null  $body     Request body for POST requests.
     * @param string      $method   HTTP method (GET or POST).
     * @return array|WP_Error Response or error.
     */
    private static function make_request($endpoint, $body = null, $method = 'POST') {
        $url = HANDYPAL_API_URL . $endpoint;

        $args = array(
            'timeout' => self::REQUEST_TIMEOUT,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => 'HandyPal-WordPress/' . HANDYPAL_VERSION,
            ),
        );

        /**
         * SECURITY WARNING: SSL verification bypass for local development only.
         * This should NEVER be enabled in production environments.
         * Requires WP_DEBUG=true, HANDYPAL_DEV_MODE=true, AND local/development environment.
         * Do NOT define HANDYPAL_DEV_MODE in production wp-config.php.
         */
        if (defined('WP_DEBUG') && WP_DEBUG &&
            defined('HANDYPAL_DEV_MODE') && HANDYPAL_DEV_MODE &&
            function_exists('wp_get_environment_type') &&
            in_array(wp_get_environment_type(), array('local', 'development'), true)) {
            $args['sslverify'] = false;
        }

        if ($method === 'POST' && $body) {
            $args['body'] = wp_json_encode($body);
            $response = wp_remote_post($url, $args);
        } else {
            $response = wp_remote_get($url, $args);
        }

        return $response;
    }

    /**
     * Get cached validation result
     *
     * @return array|null Cached result or null.
     */
    private static function get_cached_validation() {
        return get_transient('handypal_validation_cache');
    }

    /**
     * Set validation cache
     *
     * @param array $result Validation result to cache.
     */
    private static function set_cache($result) {
        set_transient('handypal_validation_cache', $result, self::CACHE_DURATION);
    }

    /**
     * Get fallback cache (used when API is unreachable)
     *
     * @return array|null Cached result or null.
     */
    private static function get_fallback_cache($token_hash) {
        $cached = get_option('handypal_fallback_cache');
        if (!is_array($cached) || empty($cached['token_hash']) ||
            !hash_equals($cached['token_hash'], $token_hash) ||
            empty($cached['cached_at']) || $cached['cached_at'] < time() - self::FALLBACK_CACHE_DURATION) {
            return null;
        }
        return $cached;
    }

    /**
     * Set fallback cache
     *
     * @param array $result Validation result to cache.
     */
    private static function set_fallback_cache($result, $token_hash) {
        // Only cache if validation was successful
        if (isset($result['valid']) && $result['valid'] && isset($result['authorized']) && $result['authorized']) {
            update_option('handypal_fallback_cache', array_merge($result, array(
                'cached_at' => time(),
                'token_hash' => $token_hash,
            )));
        }
    }

    /**
     * Clear all caches
     */
    public static function clear_cache() {
        delete_transient('handypal_validation_cache');
        delete_transient('handypal_widget_config');
        delete_transient('handypal_rate_limit');
        delete_transient('handypal_validation_token_hash');
    }

    /**
     * Check if we should inject the widget based on cached state
     *
     * @return bool Whether widget should be injected.
     */
    public static function should_inject_widget() {
        $settings = get_option('handypal_settings', array());

        // Must be enabled
        if (empty($settings['enabled'])) {
            return false;
        }

        // Must have API key
        if (empty($settings['api_key'])) {
            return false;
        }

        // Check subscription status
        $sub_status = isset($settings['subscription_status']) ? $settings['subscription_status'] : '';
        if (!empty($sub_status) && !in_array($sub_status, array('ACTIVE', 'TRIALING'), true)) {
            return false;
        }

        // Check last validation (allow 24 hours without re-validation)
        $last_validation = isset($settings['last_validation']) ? $settings['last_validation'] : 0;
        $validation_status = isset($settings['validation_status']) ? $settings['validation_status'] : '';

        // If validation is invalid and recent, don't inject
        if ($validation_status === 'invalid' && $last_validation > (time() - self::FALLBACK_CACHE_DURATION)) {
            return false;
        }

        return true;
    }
}
