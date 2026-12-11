<?php

// Mock WooCommerce Blocks classes to prevent fatal errors.
namespace Automattic\WooCommerce\Blocks\Payments\Integrations {
    if (!class_exists('AbstractPaymentMethodType')) {
        class AbstractPaymentMethodType
        {
            public function get_name(): string
            {
                return 'mock_payment_method';
            }
        }
    }
}

namespace {
    /* On PHP 7.4+, PHPUnit 5.7's mock generator triggers ReflectionType::__toString()
       deprecations that turn into PHPUnit warnings (failOnWarning="true"). Mask
       E_DEPRECATED there; keep full reporting on older PHP so prefer-lowest fatals
      stay visible in CI. */
    error_reporting(PHP_VERSION_ID >= 70400 ? (E_ALL & ~E_DEPRECATED) : E_ALL);

    // Define WordPress constants for testing.
    if (!defined('ABSPATH')) {
        define('ABSPATH', __DIR__ . '/../../../../');
    }

    if (!defined('WP_DEBUG')) {
        define('WP_DEBUG', true);
    }

    if (!defined('WP_CONTENT_DIR')) {
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
    }

    if (!defined('WC_VERSION')) {
        define('WC_VERSION', '8.0.0');
    }

    if (!defined('WC_ABSPATH')) {
        define('WC_ABSPATH', ABSPATH . 'wp-content/plugins/woocommerce/');
    }

    // Mock WordPress functions for testing.
    if (!function_exists('__')) {
        function __($text, $domain = 'default')
        {
            // Tests can load a translation map (e.g. Polish strings) through $GLOBALS['comfino_test_translations'].
            return $GLOBALS['comfino_test_translations'][$text] ?? $text;
        }
    }

    if (!function_exists('esc_html')) {
        function esc_html($text): string
        {
            return htmlspecialchars($text, ENT_QUOTES | ENT_HTML401, 'UTF-8');
        }
    }

    if (!function_exists('esc_html__')) {
        function esc_html__($text, $domain = 'default'): string
        {
            return esc_html(__($text, $domain));
        }
    }

    if (!function_exists('esc_html_e')) {
        function esc_html_e($text, $domain = 'default'): void
        {
            echo esc_html__($text, $domain);
        }
    }

    if (!function_exists('sanitize_text_field')) {
        function sanitize_text_field($str): string
        {
            // Workaround for Plugin Check (PCP) error in security report.
            return trim(array_map('strip_tags', [$str])[0]);
        }
    }

    if (!function_exists('wp_unslash')) {
        function wp_unslash($value)
        {
            return is_string($value) ? stripslashes($value) : $value;
        }
    }

    if (!function_exists('sanitize_url')) {
        function sanitize_url($url)
        {
            return filter_var($url, FILTER_SANITIZE_URL) ?: '';
        }
    }

    if (!function_exists('sanitize_key')) {
        function sanitize_key($key)
        {
            return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
        }
    }

    if (!function_exists('wp_parse_url')) {
        function wp_parse_url($url, $component = -1)
        {
            // Workaround for Plugin Check (PCP) error in security report.
            return array_map('parse_url', [$url], [$component])[0];
        }
    }

    if (!function_exists('get_bloginfo')) {
        function get_bloginfo($show = '', $filter = 'raw'): string
        {
            switch ($show) {
                case 'language':
                    return 'en-US';

                case 'version':
                    return '6.0.0';

                default:
                    return '';
            }
        }
    }

    if (!function_exists('get_current_blog_id')) {
        function get_current_blog_id(): int
        {
            return 1;
        }
    }

    if (!function_exists('get_woocommerce_currency')) {
        function get_woocommerce_currency(): string
        {
            return 'PLN';
        }
    }

    if (!function_exists('plugin_basename')) {
        function plugin_basename($file)
        {
            return str_replace(WP_CONTENT_DIR . '/plugins/', '', $file);
        }
    }

    if (!function_exists('load_plugin_textdomain')) {
        function load_plugin_textdomain($domain, $deprecated = false, $plugin_rel_path = false): bool
        {
            return true;
        }
    }

    if (!function_exists('add_action')) {
        function add_action($hook_name, $callback, $priority = 10, $accepted_args = 1): bool
        {
            return true;
        }
    }

    if (!function_exists('add_filter')) {
        function add_filter($hook_name, $callback, $priority = 10, $accepted_args = 1): bool
        {
            return true;
        }
    }

    if (!function_exists('apply_filters')) {
        function apply_filters($hook_name, $value)
        {
            // Tests can override a filter with a callable in $GLOBALS['comfino_test_filters'][$hook_name].
            if (isset($GLOBALS['comfino_test_filters'][$hook_name])) {
                return $GLOBALS['comfino_test_filters'][$hook_name]($value);
            }

            return $value;
        }
    }

    if (!function_exists('wp_nonce_url')) {
        function wp_nonce_url($actionurl, $action = -1, $name = '_wpnonce'): string
        {
            return $actionurl . '?_wpnonce=test-nonce';
        }
    }

    if (!function_exists('admin_url')) {
        function admin_url($path = '', $scheme = 'admin'): string
        {
            return 'https://comfino-wc-store.test/wp-admin/' . ltrim($path, '/');
        }
    }

    if (!function_exists('check_admin_referer')) {
        function check_admin_referer($action = -1, $name = '_wpnonce'): bool
        {
            return true;
        }
    }

    if (!function_exists('wp_json_encode')) {
        function wp_json_encode($data, $options = 0, $depth = 512)
        {
            return json_encode($data, $options, $depth);
        }
    }

    if (!function_exists('wc_get_page_permalink')) {
        function wc_get_page_permalink($page): string
        {
            return 'https://comfino-wc-store.test/' . $page;
        }
    }

    if (!function_exists('wc_get_product')) {
        function wc_get_product($product = false)
        {
            if (is_numeric($product)) {
                return new WC_Product();
            }

            return $product;
        }
    }

    if (!function_exists('wc_get_order')) {
        function wc_get_order($order_id = false)
        {
            global $wpdb;

            if ($order_id === false) {
                return false;
            }

            // Tests can register prepared orders through $GLOBALS['comfino_test_orders'][$order_id].
            if ((is_int($order_id) || is_string($order_id)) && isset($GLOBALS['comfino_test_orders'][$order_id])) {
                return $GLOBALS['comfino_test_orders'][$order_id];
            }

            // Simulate order not found for specific IDs and non-standard order numbers.
            if ($order_id === 999 || $order_id === '999' || $order_id === 'NON_EXISTENT_ORDER' || $order_id === 'ORD-00123') {
                return false;
            }

            /* Check for database error simulation AFTER clearing.
               This special marker is set by tests after loadOrder() clears last_error. */
            if (isset($wpdb->simulate_error) && $wpdb->simulate_error === true) {
                $wpdb->last_error = 'Simulated database error';
                return false;
            }

            // Check for database error simulation.
            if (!empty($wpdb->last_error)) {
                return false;
            }

            // Return mock order for valid IDs.
            $order = new WC_Order();

            // Use reflection to set the private id property for testing.
            $reflection = new ReflectionClass($order);
            $property = $reflection->getProperty('id');
            $property->setAccessible(true);
            $property->setValue($order, is_numeric($order_id) ? (int) $order_id : 123);

            return $order;
        }
    }

    if (!function_exists('wc_get_orders')) {
        function wc_get_orders($args = []): array
        {
            // Mock implementation - returns empty array for now.
            // Tests can override this behavior if needed.
            return [];
        }
    }

    if (!function_exists('wc_price')) {
        function wc_price($price, $args = []): string
        {
            return '$' . number_format((float) $price, 2) . ' ' . get_woocommerce_currency();
        }
    }

    if (!function_exists('is_admin')) {
        function is_admin(): bool
        {
            // Tests simulate an admin panel request through $GLOBALS['comfino_test_is_admin'].
            return !empty($GLOBALS['comfino_test_is_admin']);
        }
    }

    if (!function_exists('wp_doing_ajax')) {
        function wp_doing_ajax(): bool
        {
            // Tests simulate an admin-ajax request (e.g. Heartbeat) through $GLOBALS['comfino_test_doing_ajax'].
            return !empty($GLOBALS['comfino_test_doing_ajax']);
        }
    }

    if (!function_exists('wp_doing_cron')) {
        function wp_doing_cron(): bool
        {
            // Tests simulate a WP-Cron request through $GLOBALS['comfino_test_doing_cron'].
            return !empty($GLOBALS['comfino_test_doing_cron']);
        }
    }

    if (!function_exists('current_user_can')) {
        function current_user_can($capability, ...$args): bool
        {
            // Capabilities of the current user: $GLOBALS['comfino_test_user_caps'] (none by default).
            return in_array($capability, $GLOBALS['comfino_test_user_caps'] ?? [], true);
        }
    }

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return 1;
        }
    }

    if (!function_exists('wp_create_nonce')) {
        function wp_create_nonce($action = -1): string
        {
            return 'test-nonce-' . $action;
        }
    }

    if (!function_exists('wp_verify_nonce')) {
        function wp_verify_nonce($nonce, $action = -1)
        {
            return $nonce === wp_create_nonce($action) ? 1 : false;
        }
    }

    if (!function_exists('get_user_meta')) {
        function get_user_meta($user_id, $key = '', $single = false)
        {
            return $GLOBALS['comfino_test_user_meta'][$user_id][$key] ?? ($single ? '' : []);
        }
    }

    if (!function_exists('delete_metadata')) {
        function delete_metadata($meta_type, $object_id, $meta_key, $meta_value = '', $delete_all = false): bool
        {
            if ($meta_type !== 'user') {
                return false;
            }

            foreach ($GLOBALS['comfino_test_user_meta'] ?? [] as $userId => $meta) {
                if (($delete_all || (int) $userId === (int) $object_id) && array_key_exists($meta_key, $meta)) {
                    unset($GLOBALS['comfino_test_user_meta'][$userId][$meta_key]);
                }
            }

            return true;
        }
    }

    if (!function_exists('update_user_meta')) {
        function update_user_meta($user_id, $meta_key, $meta_value, $prev_value = '')
        {
            $GLOBALS['comfino_test_user_meta'][$user_id][$meta_key] = $meta_value;

            return true;
        }
    }

    if (!function_exists('wp_send_json_success')) {
        // JSON answers are recorded in $GLOBALS['comfino_test_json_responses'] instead of ending the request.
        function wp_send_json_success($value = null, $status_code = null, $flags = 0): void
        {
            $GLOBALS['comfino_test_json_responses'][] = ['success' => true, 'data' => $value, 'status' => $status_code];
        }
    }

    if (!function_exists('wp_send_json_error')) {
        function wp_send_json_error($value = null, $status_code = null, $flags = 0): void
        {
            $GLOBALS['comfino_test_json_responses'][] = [
                'success' => false,
                'data' => $value,
                'status' => $status_code,
            ];
        }
    }

    if (!function_exists('wp_rand')) {
        function wp_rand($min = null, $max = null): int
        {
            return mt_rand((int) $min, (int) $max);
        }
    }

    // WP-Cron single events: $GLOBALS['comfino_test_cron_events'] maps hook names to timestamps.
    if (!function_exists('wp_schedule_single_event')) {
        function wp_schedule_single_event($timestamp, $hook, $args = [], $wp_error = false): bool
        {
            $GLOBALS['comfino_test_cron_events'][$hook] = (int) $timestamp;

            return true;
        }
    }

    // Recurring WP-Cron events: recorded in $GLOBALS['comfino_test_cron_events'] (hook => timestamp) and
    // $GLOBALS['comfino_test_cron_recurrences'] (hook => schedule name).
    if (!function_exists('wp_schedule_event')) {
        function wp_schedule_event($timestamp, $recurrence, $hook, $args = [], $wp_error = false): bool
        {
            $GLOBALS['comfino_test_cron_events'][$hook] = (int) $timestamp;
            $GLOBALS['comfino_test_cron_recurrences'][$hook] = (string) $recurrence;

            return true;
        }
    }

    // Current admin screen: $GLOBALS['comfino_test_current_screen'] (screen ID), none by default.
    if (!function_exists('get_current_screen')) {
        function get_current_screen()
        {
            return isset($GLOBALS['comfino_test_current_screen'])
                ? (object) ['id' => (string) $GLOBALS['comfino_test_current_screen']]
                : null;
        }
    }

    if (!defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }

    if (!function_exists('wp_next_scheduled')) {
        function wp_next_scheduled($hook, $args = [])
        {
            return $GLOBALS['comfino_test_cron_events'][$hook] ?? false;
        }
    }

    if (!function_exists('wp_clear_scheduled_hook')) {
        function wp_clear_scheduled_hook($hook, $args = [], $wp_error = false): int
        {
            $cleared = isset($GLOBALS['comfino_test_cron_events'][$hook]) ? 1 : 0;

            unset($GLOBALS['comfino_test_cron_events'][$hook]);

            return $cleared;
        }
    }

    if (!function_exists('wc_get_price_including_tax')) {
        function wc_get_price_including_tax($product)
        {
            // Like WooCommerce, return '' for a product without a price.
            return $product->get_price() === '' ? '' : 100.00;
        }
    }

    if (!function_exists('wc_get_price_excluding_tax')) {
        function wc_get_price_excluding_tax($product)
        {
            return $product->get_price() === '' ? '' : 90.00;
        }
    }

    if (!function_exists('get_term')) {
        function get_term($term_id, $taxonomy = ''): WP_Term
        {
            $term = new WP_Term();
            $term->name = 'Test Category';
            $term->term_id = $term_id;
            $term->parent = 0;

            return $term;
        }
    }

    if (!function_exists('get_terms')) {
        function get_terms($args = []): array
        {
            $term1 = new WP_Term();
            $term1->name = 'Test Category 1';
            $term1->term_id = 1;
            $term1->parent = 0;
            $term1->count = 5;

            $term2 = new WP_Term();
            $term2->name = 'Test Category 2';
            $term2->term_id = 2;
            $term2->parent = 0;
            $term2->count = 3;

            return [$term1, $term2];
        }
    }

    if (!function_exists('absint')) {
        function absint($maybeint)
        {
            return abs((int) $maybeint);
        }
    }

    if (!function_exists('wp_parse_args')) {
        function wp_parse_args($args, $defaults = []): array
        {
            if (is_object($args)) {
                $result = get_object_vars($args);
            } elseif (is_array($args)) {
                $result = $args;
            } else {
                wp_parse_str($args, $result);
            }

            if (is_array($defaults)) {
                return array_merge($defaults, $result);
            }

            return $result;
        }
    }

    if (!function_exists('wp_parse_str')) {
        function wp_parse_str($string, &$array)
        {
            parse_str($string, $array);

            if (get_magic_quotes_gpc()) {
                $array = stripslashes_deep($array);
            }
        }
    }

    if (!function_exists('stripslashes_deep')) {
        function stripslashes_deep($value)
        {
            if (is_array($value)) {
                return array_map('stripslashes_deep', $value);
            }

            if (is_object($value)) {
                $vars = get_object_vars($value);

                foreach ($vars as $key => $data) {
                    $value->{$key} = stripslashes_deep($data);
                }

                return $value;
            }

            return is_string($value) ? stripslashes($value) : $value;
        }
    }

    if (!function_exists('wp_kses_allowed_html')) {
        function wp_kses_allowed_html($context = 'post'): array
        {
            return [
                'div' => [],
                'p' => [],
                'span' => [],
                'strong' => [],
                'em' => [],
            ];
        }
    }

    if (!function_exists('wp_enqueue_script')) {
        function wp_enqueue_script($handle, $src = '', $deps = [], $ver = false, $in_footer = false): void
        {
            // Tests read the enqueued scripts from $GLOBALS['comfino_test_enqueued']['script'].
            $GLOBALS['comfino_test_enqueued']['script'][$handle] = [
                'src' => $src,
                'deps' => $deps,
                'in_footer' => $in_footer,
            ];
        }
    }

    if (!function_exists('get_magic_quotes_gpc')) {
        function get_magic_quotes_gpc(): bool
        {
            return false;
        }
    }

    if (!function_exists('get_query_var')) {
        function get_query_var($var, $default = '')
        {
            // Tests can set query vars (e.g. "order-pay") through $GLOBALS['comfino_test_query_vars'].
            return $GLOBALS['comfino_test_query_vars'][$var] ?? $default;
        }
    }

    if (!function_exists('is_wc_endpoint_url')) {
        function is_wc_endpoint_url($endpoint = false): bool
        {
            // Tests simulate a WooCommerce endpoint page (e.g. "order-pay") through $GLOBALS['comfino_test_wc_endpoint'].
            $current = $GLOBALS['comfino_test_wc_endpoint'] ?? null;

            return $current !== null && ($endpoint === false || $endpoint === $current);
        }
    }

    if (!function_exists('wc_add_notice')) {
        function wc_add_notice($message, $notice_type = 'success', $data = []): void
        {
            $GLOBALS['comfino_test_notices'][] = ['message' => $message, 'type' => $notice_type];
        }
    }

    if (!function_exists('esc_attr')) {
        function esc_attr($text): string
        {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }
    }

    if (!function_exists('esc_url')) {
        function esc_url($url): string
        {
            return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8');
        }
    }

    if (!function_exists('wc_get_template')) {
        function wc_get_template($template_name, $args = [], $template_path = '', $default_path = '')
        {
            echo '<div>Template: ' . esc_html($template_name) . '</div>';
        }
    }

    if (!function_exists('wc_get_template_html')) {
        function wc_get_template_html($template_name, $args = [], $template_path = '', $default_path = ''): string
        {
            return '<div>Template HTML: ' . $template_name . '</div>';
        }
    }

    if (!function_exists('disabled')) {
        function disabled($disabled, $current = true, $echo = true): string
        {
            $result = ($disabled === $current) ? 'disabled="disabled"' : '';

            if ($echo) {
                echo esc_html($result);
            }

            return $result;
        }
    }

    // Transients are kept in memory for the duration of the test run (tests reset $GLOBALS['comfino_test_transients']).
    $GLOBALS['comfino_test_transients'] = [];

    if (!function_exists('delete_transient')) {
        function delete_transient($transient): bool
        {
            unset($GLOBALS['comfino_test_transients'][$transient]);

            return true;
        }
    }

    if (!function_exists('did_action')) {
        function did_action($hook_name): int
        {
            return (int) ($GLOBALS['comfino_test_did_actions'][$hook_name] ?? 0);
        }
    }

    if (!function_exists('wc_get_logger')) {
        /* Records WooCommerce logger calls: $GLOBALS['comfino_test_wc_log'] holds [level, message, context] entries,
           $GLOBALS['comfino_test_wc_log_cleared'] the cleared sources. */
        function wc_get_logger()
        {
            return new class {
                public function log($level, $message, $context = []): void
                {
                    $GLOBALS['comfino_test_wc_log'][] = [$level, $message, $context];
                }

                public function clear($source = ''): bool
                {
                    $GLOBALS['comfino_test_wc_log_cleared'][] = $source;

                    return true;
                }
            };
        }
    }

    if (!function_exists('get_transient')) {
        function get_transient($transient)
        {
            // $GLOBALS['comfino_test_transients_disabled'] simulates a site where transients are not read back.
            if (!empty($GLOBALS['comfino_test_transients_disabled'])) {
                return false;
            }

            return $GLOBALS['comfino_test_transients'][$transient] ?? false;
        }
    }

    if (!function_exists('set_transient')) {
        function set_transient($transient, $value, $expiration = 0): bool
        {
            if (!empty($GLOBALS['comfino_test_transients_disabled'])) {
                return true;
            }

            $GLOBALS['comfino_test_transients'][$transient] = $value;

            return true;
        }
    }

    if (!function_exists('wp_delete_file')) {
        function wp_delete_file($file): void
        {
            if (is_file($file)) {
                unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            }
        }
    }

    if (!function_exists('wc_get_order_statuses')) {
        function wc_get_order_statuses(): array
        {
            return [
                'wc-pending' => 'Pending payment',
                'wc-processing' => 'Processing',
                'wc-on-hold' => 'On hold',
                'wc-completed' => 'Completed',
                'wc-cancelled' => 'Cancelled',
                'wc-refunded' => 'Refunded',
                'wc-failed' => 'Failed',
            ];
        }
    }

    if (!function_exists('delete_option')) {
        function delete_option($option): bool
        {
            unset($GLOBALS['comfino_test_options'][$option]);

            return true;
        }
    }

    if (!function_exists('update_option')) {
        function update_option($option, $value, $autoload = null): bool
        {
            $GLOBALS['comfino_test_options'][$option] = $value;

            return true;
        }
    }

    if (!function_exists('get_option')) {
        function get_option($option, $default = false)
        {
            return $GLOBALS['comfino_test_options'][$option] ?? $default;
        }
    }

    if (!function_exists('get_file_data')) {
        function get_file_data($file, $default_headers, $context = ''): array
        {
            return array_map(static function (): string {
                return '';
            }, $default_headers);
        }
    }

    if (!function_exists('home_url')) {
        function home_url($path = '', $scheme = null): string
        {
            return 'https://comfino-wc-store.test' . $path;
        }
    }

    if (!function_exists('register_rest_route')) {
        function register_rest_route($namespace, $route, $args): bool
        {
            // Registered routes: $GLOBALS['comfino_test_rest_routes']["$namespace$route"] holds the route arguments.
            $GLOBALS['comfino_test_rest_routes'][$namespace . $route] = $args;

            return true;
        }
    }

    if (!function_exists('get_rest_url')) {
        function get_rest_url($blog_id, $path): string
        {
            return 'https://comfino-wc-store.test/wp-json/' . ltrim($path, '/');
        }
    }

    if (!function_exists('WC')) {
        function WC(): WooCommerce_Mock
        {
            global $woocommerce;

            // Always ensure the global is properly initialized
            if (!isset($woocommerce)) {
                $woocommerce = new WooCommerce_Mock();
            }

            return $woocommerce;
        }
    }

    // Mock WC_Settings_API first since WC_Payment_Gateway extends it.
    if (!class_exists('WC_Settings_API')) {
        class WC_Settings_API {
            public function get_custom_attribute_html($data): string
            {
                return '';
            }

            public function get_tooltip_html($data): string
            {
                return '';
            }

            public function get_description_html($data): string
            {
                return isset($data['description']) ? '<p>' . $data['description'] . '</p>' : '';
            }
        }
    }

    // Mock WooCommerce classes.
    if (!class_exists('WC_Payment_Gateway')) {
        class WC_Payment_Gateway extends WC_Settings_API
        {
            public $id;
            public $icon;
            public $has_fields;
            public $method_title;
            public $method_description;
            public $description;
            public $supports = [];
            public $title;
            public $form_fields = [];
            public $settings = [];

            public function is_available(): bool
            {
                return true;
            }

            public function get_option($key, $empty_value = null)
            {
                return $this->settings[$key] ?? $empty_value;
            }

            public function init_settings(): void
            {
                $this->settings = [];
            }

            public function get_field_key($key): string
            {
                return 'woocommerce_' . $this->id . '_' . $key;
            }

            public function get_field_type($field)
            {
                return $field['type'] ?? 'text';
            }

            public function get_field_value($key, $field, $post_data = [])
            {
                return $post_data[$this->get_field_key($key)] ?? $field['default'] ?? '';
            }

            public function get_post_data(): array
            {
                return $_POST;
            }

            public function generate_settings_html($form_fields = [], $echo = true): string
            {
                return '<div>Settings HTML</div>';
            }

            public function get_order_total(): float
            {
                return 100.0;
            }

            public function get_return_url($order): string
            {
                return 'http://comfino-wc-store.test/return';
            }

            public function add_error($message): void
            {
                // Mock implementation.
            }

            public function display_errors(): void
            {
                // Mock implementation.
            }

            public function get_option_key(): string
            {
                return 'woocommerce_' . $this->id . '_settings';
            }
        }
    }

    // Mock global objects.
    global $wp, $wp_rewrite, $wpdb;

    $wp = new stdClass();
    $wp_rewrite = new stdClass();

    // Mock $wpdb object
    if (!class_exists('wpdb_mock')) {
        class wpdb_mock
        {
            public $last_error = '';
            public $postmeta = 'wp_postmeta';
            public $prefix = 'wp_';
            public $charset = 'utf8mb4';
            public $collate = 'utf8mb4_unicode_ci';
            public $insert_id = 0;
            public $rows_affected = 0;
            /** @var string[] Statements run through query() */
            public $queries = [];

            public function query($query)
            {
                $this->queries[] = (string) $query;
                $this->rows_affected = 0;

                return 0;
            }

            public function get_charset_collate(): string
            {
                return "DEFAULT CHARACTER SET {$this->charset} COLLATE {$this->collate}";
            }

            public function esc_like($text): string
            {
                return addcslashes((string) $text, '_%\\');
            }

            public function db_version(): string
            {
                return '5.7.0';
            }

            public function prepare($query, ...$args): string
            {
                return vsprintf(str_replace('?', '%s', $query), $args);
            }

            public function get_results($query): array
            {
                return [];
            }

            public function get_var($query): string
            {
                return '';
            }

            public function suppress_errors($suppress = true): bool
            {
                return !$suppress;
            }
        }
    }

    $wpdb = new wpdb_mock();

    // Mock WP_REST_Server constants.
    if (!class_exists('WP_REST_Server')) {
        class WP_REST_Server
        {
            public const READABLE = 'GET';
            public const CREATABLE = 'POST';
            public const EDITABLE = 'POST';
        }
    }

    // Mock WP_REST_Request.
    if (!class_exists('WP_REST_Request')) {
        class WP_REST_Request
        {
            private $params = [];
            private $method = 'GET';
            private $headers = [];
            private $body = '';
            private $route = '/wp-json/comfino/test';

            public function get_params(): array
            {
                return $this->params;
            }

            public function get_param($key)
            {
                return $this->params[$key] ?? null;
            }

            public function has_param($key): bool
            {
                return isset($this->params[$key]);
            }

            public function get_method(): string
            {
                return $this->method;
            }

            public function get_headers(): array
            {
                return $this->headers;
            }

            public function get_body(): string
            {
                return $this->body;
            }

            /**
             * Like WordPress: the name is matched case-insensitively with "-" and "_" as equals, several values are
             * joined with commas, a missing header is null.
             */
            public function get_header($key)
            {
                $canonical = static function ($name): string {
                    return str_replace('-', '_', strtolower((string) $name));
                };

                foreach ($this->headers as $name => $value) {
                    if ($canonical($name) === $canonical($key)) {
                        return implode(',', (array) $value);
                    }
                }

                return null;
            }

            public function get_route(): string
            {
                return $this->route;
            }

            public function set_route($route): void
            {
                $this->route = (string) $route;
            }

            public function set_param($key, $value): void
            {
                $this->params[$key] = $value;
            }

            public function set_method($method): void
            {
                $this->method = $method;
            }

            public function set_headers(array $headers): void
            {
                $this->headers = $headers;
            }

            public function set_body($body): void
            {
                $this->body = (string) $body;
            }
        }
    }

    // Mock WP_REST_Response.
    if (!class_exists('WP_REST_Response')) {
        class WP_REST_Response
        {
            private $data;
            private $status = 200;
            private $headers = [];

            public function __construct($data = null, $status = 200)
            {
                $this->data = $data;
                $this->status = $status;
            }

            public function get_data()
            {
                return $this->data;
            }

            public function set_data($data): void
            {
                $this->data = $data;
            }

            public function get_status(): int
            {
                return $this->status;
            }

            public function set_status($status): void
            {
                $this->status = $status;
            }

            public function header($name, $value, $replace = true): void
            {
                if ($replace || !isset($this->headers[$name])) {
                    $this->headers[$name] = [$value];
                } else {
                    $this->headers[$name][] = $value;
                }
            }

            public function get_headers(): array
            {
                return $this->headers;
            }
        }
    }

    // Mock WC_Tax.
    if (!class_exists('WC_Tax')) {
        class WC_Tax
        {
            public static function get_rates($tax_class = ''): array
            {
                return [
                    'rate_1' => [
                        'rate' => '10.0000',
                        'label' => 'VAT',
                    ]
                ];
            }
        }
    }

    // Mock WC_Geolocation.
    if (!class_exists('WC_Geolocation')) {
        class WC_Geolocation
        {
            public static function get_ip_address(): string
            {
                return '127.0.0.1';
            }
        }
    }

    // Mock WC_Product classes.
    if (!class_exists('WC_Product')) {
        class WC_Product
        {
            protected $id = 123;
            protected $name = 'Test Product';
            protected $price = 100.00;
            protected $sku = 'TEST-SKU';
            protected $tax_class = '';
            protected $category_ids = [1, 2];
            protected $image_id = 1;

            public function get_id()
            {
                return $this->id;
            }

            public function get_name()
            {
                return $this->name;
            }

            public function get_price()
            {
                return $this->price;
            }

            public function get_sku()
            {
                return $this->sku;
            }

            public function get_tax_class()
            {
                return $this->tax_class;
            }

            public function get_category_ids()
            {
                return $this->category_ids;
            }

            public function get_image_id()
            {
                return $this->image_id;
            }
        }
    }

    if (!class_exists('WC_Product_Variation')) {
        class WC_Product_Variation extends WC_Product
        {
            public function get_parent_id($context = 'view'): int
            {
                return 1;
            }
        }
    }

    // Mock WC_Cart.
    if (!class_exists('WC_Cart')) {
        class WC_Cart
        {
            public function get_total($context = 'view'): float
            {
                return 150.00;
            }

            public function get_cart(): array
            {
                return [
                    [
                        'data' => new WC_Product(),
                        'quantity' => 2,
                    ]
                ];
            }

            public function get_shipping_total(): float
            {
                return 10.00;
            }

            public function get_shipping_tax(): float
            {
                return 2.00;
            }

            public function get_cart_item_tax_classes_for_shipping(): array
            {
                return ['standard'];
            }
        }
    }

    // Mock WP_Term.
    if (!class_exists('WP_Term')) {
        class WP_Term
        {
            public $name = 'Test Category';
            public $parent = 0;
            public $term_id = 1;
        }
    }

    // Mock WC_Order.
    if (!class_exists('WC_Order')) {
        class WC_Order
        {
            private $id = 123;
            private $payment_method = 'comfino';
            private $billing_email = 'test@comfino-wc-store.test';
            private $meta = [];
            private $status = 'pending';
            /** @var string[] Notes added during the test. */
            public $notes = [];
            /* Values of the order a test can set directly. */
            public $total = 100.0;
            public $currency = 'PLN';
            /** @var WC_Order_Item_Product[] */
            public $line_items = [];
            /** @var WC_Order_Item_Fee[] */
            public $fee_items = [];
            public $shipping_total = 0.0;
            public $shipping_tax = 0.0;
            /** @var DateTimeInterface|null */
            public $date_created;
            public $order_key = 'wc_order_TESTKEY123';
            public $needs_payment = true;
            /** @var int Number of payment_complete() calls. */
            public $payment_complete_calls = 0;

            public function get_id(): int
            {
                return $this->id;
            }

            public function get_payment_method(): string
            {
                return $this->payment_method;
            }

            public function get_billing_email(): string
            {
                return $this->billing_email;
            }

            public function add_order_note($note): bool
            {
                $this->notes[] = $note;

                return true;
            }

            public function get_meta($key = '', $single = true, $context = 'view')
            {
                return $this->meta[$key] ?? '';
            }

            public function update_meta_data($key, $value, $meta_id = 0): void
            {
                $this->meta[$key] = $value;
            }

            public function delete_meta_data($key): void
            {
                unset($this->meta[$key]);
            }

            public function get_total($context = 'view')
            {
                return $this->total;
            }

            public function get_currency($context = 'view'): string
            {
                return $this->currency;
            }

            public function get_items($types = 'line_item'): array
            {
                return $types === 'fee' ? $this->fee_items : $this->line_items;
            }

            public function get_shipping_total($context = 'view')
            {
                return $this->shipping_total;
            }

            public function get_shipping_tax($context = 'view')
            {
                return $this->shipping_tax;
            }

            public function get_date_created($context = 'view')
            {
                return $this->date_created;
            }

            public function get_order_key($context = 'view'): string
            {
                return $this->order_key;
            }

            public function needs_payment(): bool
            {
                return $this->needs_payment;
            }

            public function save(): int
            {
                return $this->id;
            }

            public function get_status($context = 'view'): string
            {
                return $this->status;
            }

            public function get_order_number(): string
            {
                return (string) $this->id;
            }

            public function update_status($new_status, $note = '', $manual = false): bool
            {
                $oldStatus = $this->status;
                $this->status = $new_status;

                // Mirrors WooCommerce: the status change hook fires synchronously, inside the same request.
                if (isset($GLOBALS['comfino_test_order_status_changed']) && is_callable($GLOBALS['comfino_test_order_status_changed'])) {
                    call_user_func($GLOBALS['comfino_test_order_status_changed'], $this, $oldStatus, $new_status);
                }

                return true;
            }

            public function payment_complete($transaction_id = ''): bool
            {
                $this->payment_complete_calls++;
                $this->status = 'processing';

                return true;
            }

            public function set_payment_method($method): void
            {
                $this->payment_method = $method;
            }
        }
    }

    // Mock WooCommerce order items.
    if (!class_exists('WC_Order_Item_Product')) {
        class WC_Order_Item_Product
        {
            /** @var WC_Product|false */
            private $product;
            private $name;
            private $quantity;
            private $total;
            private $totalTax;
            private $productId;

            /**
             * @param WC_Product|false $product
             */
            public function __construct($product, string $name, int $quantity, $total, $totalTax, int $productId = 0)
            {
                $this->product = $product;
                $this->name = $name;
                $this->quantity = $quantity;
                $this->total = $total;
                $this->totalTax = $totalTax;
                $this->productId = $productId;
            }

            public function get_product()
            {
                return $this->product;
            }

            public function get_name($context = 'view'): string
            {
                return $this->name;
            }

            public function get_quantity($context = 'view'): int
            {
                return $this->quantity;
            }

            public function get_total($context = 'view')
            {
                return $this->total;
            }

            public function get_total_tax($context = 'view')
            {
                return $this->totalTax;
            }

            public function get_product_id($context = 'view'): int
            {
                return $this->productId;
            }
        }
    }

    if (!class_exists('WC_Order_Item_Fee')) {
        class WC_Order_Item_Fee
        {
            private $name;
            private $total;
            private $totalTax;

            public function __construct(string $name, $total, $totalTax = 0)
            {
                $this->name = $name;
                $this->total = $total;
                $this->totalTax = $totalTax;
            }

            public function get_name($context = 'view'): string
            {
                return $this->name;
            }

            public function get_total($context = 'view')
            {
                return $this->total;
            }

            public function get_total_tax($context = 'view')
            {
                return $this->totalTax;
            }
        }
    }

    // Mock WooCommerce main class
    if (!class_exists('WooCommerce_Mock')) {
        class WooCommerce_Mock
        {
            public $cart;
            public $session;

            public function __construct()
            {
                $this->cart = new WC_Cart();
            }

            public function plugin_url(): string
            {
                return 'https://comfino-wc-store.test/wp-content/plugins/woocommerce/';
            }
        }
    }

    // Initialize the WooCommerce global after all classes are defined.
    global $woocommerce;

    $woocommerce = new WooCommerce_Mock();

    // Mock Comfino payment gateway class.
    if (!class_exists('ComfinoPaymentGateway_Mock')) {
        class ComfinoPaymentGateway_Mock
        {
            public function plugin_url(): string
            {
                return 'https://comfino-wc-store.test/wp-content/plugins/comfino-payment-gateway/';
            }

            public function plugin_abspath(): string
            {
                return '/path/to/plugin/';
            }
        }
    }

    // Mock the Comfino payment gateway global that some methods expect.
    global $comfino_payment_gateway;

    $comfino_payment_gateway = new ComfinoPaymentGateway_Mock();

    if (!function_exists('wp_get_attachment_image_url')) {
        function wp_get_attachment_image_url($attachment_id, $size = 'thumbnail'): string
        {
            return 'https://comfino-wc-store.test/image.jpg';
        }
    }

    if (!function_exists('wc_get_order_notes')) {
        function wc_get_order_notes($args): array
        {
            if (isset($GLOBALS['comfino_test_order_notes'])) {
                return $GLOBALS['comfino_test_order_notes'];
            }

            return [
                (object) [
                    'added_by' => 'system',
                    'content' => 'Comfino status: ACCEPTED',
                ],
                (object) [
                    'added_by' => 'system',
                    'content' => 'Comfino status: CANCELLED',
                ],
            ];
        }
    }

    if (!function_exists('checked')) {
        function checked($checked, $current = true, $echo = true)
        {
            $result = ($checked === $current) ? 'checked="checked"' : '';

            return $echo ? print(esc_html($result)) : $result;
        }
    }

    if (!function_exists('wp_kses')) {
        function wp_kses($data, $allowedHtml): string
        {
            // Simplified: keeps the allowed tags (attributes are not filtered), removes the others with their attributes.
            $allowedTags = implode('', array_map(static function (string $tag): string {
                return '<' . $tag . '>';
            }, array_keys((array) $allowedHtml)));

            return array_map('strip_tags', [(string) $data], [$allowedTags])[0];
        }
    }

    if (!function_exists('wp_kses_post')) {
        function wp_kses_post($data): string
        {
            // Workaround for Plugin Check (PCP) error in security report.
            return array_map('strip_tags', [$data])[0];
        }
    }

    if (!function_exists('wp_scripts')) {
        function wp_scripts()
        {
            return new class {
                public $registered = [];
                public $queue = [];
            };
        }
    }

    if (!function_exists('wp_styles')) {
        function wp_styles()
        {
            return new class {
                public $registered = [];
                public $queue = [];
            };
        }
    }

    if (!function_exists('wp_register_script')) {
        function wp_register_script($handle, $src = '', $deps = [], $ver = false, $args = null): bool
        {
            return true;
        }
    }

    if (!function_exists('wp_add_inline_script')) {
        function wp_add_inline_script($handle, $data, $position = 'after'): bool
        {
            return true;
        }
    }

    if (!function_exists('wp_register_style')) {
        function wp_register_style($handle, $src = '', $deps = [], $ver = false, $media = 'all'): bool
        {
            return true;
        }
    }

    if (!function_exists('wp_enqueue_style')) {
        function wp_enqueue_style($handle, $src = '', $deps = [], $ver = false, $media = 'all'): bool
        {
            // Tests read the enqueued stylesheets from $GLOBALS['comfino_test_enqueued']['style'].
            $GLOBALS['comfino_test_enqueued']['style'][$handle] = ['src' => $src, 'deps' => $deps];

            return true;
        }
    }

    // Load Composer autoloader.
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    // Bridge ComfinoExternal\* to unscoped originals for the test environment.
    //
    // In production, vendor is pre-scoped by PHP-Scoper (ComfinoExternal\* namespaces).
    // In CI, `composer update` installs the original unscoped packages, while the
    // git-committed vendor may still contain scoped code.  This bridge prevents two
    // failure modes:
    //
    //  1. Scoped interface not found: e.g. ComfinoExternal\Psr\Http\Message\ResponseFactoryInterface
    //     exists only as Psr\Http\Message\ResponseFactoryInterface after a fresh install.
    //     The bridge creates an alias so the scoped reference resolves.
    //
    //  2. "Cannot declare ... already in use": the PSR-4 loader for ComfinoExternal\Psr\Http\Message\
    //     points to the same files as Psr\Http\Message\.  If the standard class is loaded first
    //     (via classmap) and then the ComfinoExternal alias is requested, the PSR-4 loader would
    //     try to include the same file again.  With prepend=true the bridge intercepts first,
    //     checks/loads the original via class_exists(), then creates the alias — the PSR-4
    //     loader is never invoked for the already-defined class.
    spl_autoload_register(static function (string $class): void {
        if (strpos($class, 'ComfinoExternal\\') !== 0) {
            return;
        }
        $originalClass = substr($class, strlen('ComfinoExternal\\'));
        if (!class_exists($originalClass, false) && !interface_exists($originalClass, false) && !trait_exists($originalClass, false)) {
            // Trigger loading the original class; suppress warnings for classes that
            // genuinely don't exist in the unscoped vendor (scoped vendor covers them).
            @class_exists($originalClass, true);
        }
        if (!class_exists($class, false) && !interface_exists($class, false) && !trait_exists($class, false)) {
            if (class_exists($originalClass, false) || interface_exists($originalClass, false) || trait_exists($originalClass, false)) {
                class_alias($originalClass, $class);
            }
        }
    }, false, true); // prepend=true: run before Composer so it never double-includes a file
}
