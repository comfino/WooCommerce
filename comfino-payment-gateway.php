<?php /** @noinspection PhpExpressionResultUnusedInspection */
/*
 * Plugin Name: ComfinoPay Payment Gateway
 * Plugin URI: https://github.com/comfino/WooCommerce.git
 * Description: ComfinoPay Payment Gateway for WooCommerce.
 * Version: 4.5.0
 * Author: ComfinoPay
 * Author URI: https://github.com/comfino
 * Domain Path: /languages
 * Text Domain: comfino-payment-gateway
 * WC tested up to: 11.3.0
 * WC requires at least: 5.0
 * Requires at least: 5.0
 * Requires PHP: 7.1
 * License: GPLv3
 *
 * @license http://www.gnu.org/licenses/gpl-3.0.html GNU General Public License v3.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Guard clause to prevent plugin execution in incompatible environments. This MUST be placed before any code that uses
 * PHP 7.1+ syntax and before any use statements. Uses PHP 5.6+ compatible syntax.
 */
if (PHP_VERSION_ID < 70100) {
    // Display admin notice about PHP version incompatibility.
    add_action('admin_notices', static function () {
        $pluginData = get_file_data(__FILE__, ['Version' => 'Version', 'RequiresPHP' => 'Requires PHP']);

        $current_php_version = PHP_VERSION;
        $required_php_version = $pluginData['RequiresPHP'] ?: '7.1';
        $plugin_version = $pluginData['Version'] ?: 'unknown';
        $can_deactivate = current_user_can('activate_plugins');

        // Load template file.
        include __DIR__ . '/views/admin/php-compatibility-notice.php';
    });

    // Deactivate plugin if it's active.
    add_action('admin_init', static function () {
        // Ensure plugin.php functions are loaded.
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugin_file = plugin_basename(__FILE__);

        if (is_plugin_active($plugin_file)) {
            deactivate_plugins($plugin_file);

            // Clear the 'Plugin activated' notice.
            if (isset($_GET['activate'])) {
                unset($_GET['activate']);
            }
        }
    });

    return;
}

/* Environment check passed - now safe to use PHP 7.1+ features. */

use Comfino\Api\ApiClient;
use Comfino\Common\Shop\Order\StatusManager;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\PaymentTextRebrand;
use Comfino\DebugLogger;
use Comfino\ErrorLogger;
use Comfino\Main;
use Comfino\Order\AmountCheck;
use Comfino\Order\ShopStatusManager;
use Comfino\PaymentGateway;
use Comfino\PluginShared\CacheManager;
use Comfino\Queue\QueueBootstrap;
use Comfino\Telemetry\ShopEnvironmentReporter;
use Comfino\Update\ReleaseCheck;
use Comfino\Update\ReleaseNotice;
use Comfino\View\FrontendManager;
use Comfino\View\TemplateManager;

class Comfino_Payment_Gateway
{
    /** Admin screens showing the new release notice (WordPress.org guideline 11: contextual, not site-wide). */
    private const RELEASE_NOTICE_SCREENS = ['dashboard', 'plugins', 'update-core', 'woocommerce_page_wc-settings'];

    /** @var array */
    public $notices = [];

    /** @var Comfino_Payment_Gateway */
    private static $instance;

    /** @var bool|null Whether all plugin files come from the same release (computed once per request) */
    private $release_files_consistent;

    public static function get_instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        if (is_readable(__DIR__ . '/vendor/autoload.php')) {
            require_once __DIR__ . '/vendor/autoload.php';
        } else {
            $this->add_admin_notice('vendor_access_error', 'error', 'File ' . __DIR__ . '/vendor/autoload.php is not readable.');
            $this->admin_notices();

            return;
        }

        // Check for available GitHub updates (information only, no automatic updates).
        $this->check_github_version();

        // Basic hooks
        add_action('init', [$this, 'init']);
        add_action('admin_init', [$this, 'check_environment']);
        add_action('admin_init', [$this, 'check_debug_mode']);
        add_action('admin_notices', [$this, 'admin_notices'], 15);
        add_action('admin_post_comfino_plugin_reset', [$this, 'handle_plugin_reset']);
        add_action('admin_post_comfino_clear_error_log', [$this, 'handle_clear_error_log']);
        add_action('admin_post_comfino_clear_debug_log', [$this, 'handle_clear_debug_log']);
        add_action('wp_ajax_' . ReleaseNotice::DISMISS_ACTION, [$this, 'dismiss_release_notice']);
        add_action('wp_ajax_' . ReleaseNotice::EVENT_ACTION, [$this, 'record_release_notice_event']);
        add_action('plugins_loaded', function (): void {
            if (!$this->release_files_consistent()) {
                // Don't record the version or run the upgrade with files of different releases.
                return;
            }

            // Store current version in persistent option for upgrade tracking.
            if (($previousVersion = get_option('comfino_plugin_current_version', '')) !== PaymentGateway::VERSION) {
                if ($previousVersion !== '') {
                    set_transient('comfino_plugin_updated', 1);
                    set_transient('comfino_plugin_prev_version', $previousVersion);
                }

                update_option('comfino_plugin_current_version', PaymentGateway::VERSION, false);
            }

            if (get_transient('comfino_plugin_updated')) {
                $this->upgrade_plugin();
            }

            /* Request queue table, gated on its schema version: a manual zip/FTP overwrite can skip the upgrade
               routine. Without WooCommerce the plugin does nothing, so neither is the table created. */
            if (class_exists('WC_Payment_Gateway')) {
                QueueBootstrap::ensureTable();
            }
        });

        // Upgrade hook
        add_action('upgrader_process_complete', static function (WP_Upgrader $upgrader, array $options): void {
            $comfinoPluginPathName = plugin_basename(__FILE__);

            if ($options['action'] === 'update' && $options['type'] === 'plugin') {
                $pluginUpdated = false;

                // Plugin updated.
                if (isset($options['plugins'])) {
                    // Bulk plugins update (update page)
                    foreach($options['plugins'] as $pluginPathName) {
                        if ($pluginPathName === $comfinoPluginPathName) {
                            $pluginUpdated = true;

                            break;
                        }
                    }
                } elseif (isset($options['plugin'])) {
                    // Normal plugin update or via auto update
                    if ($options['plugin'] === $comfinoPluginPathName) {
                        $pluginUpdated = true;
                    }
                }

                if ($pluginUpdated && ($previousVersion = get_option('comfino_plugin_current_version', 'unknown')) !== PaymentGateway::VERSION) {
                    // Only set transient if version actually changed.
                    set_transient('comfino_plugin_updated', 1);
                    set_transient('comfino_plugin_prev_version', $previousVersion);
                    set_transient('comfino_plugin_updated_at', time());
                }
            }
        }, 10, 2);

        // Overwrite hook
        add_action('upgrader_overwrote_package', static function (string $package, array $data, string $package_type): void {
            // Both the pre-rebrand and the ComfinoPay plugin names are recognized, so the header rename can't break upgrades.
            if ($package_type === 'plugin' && in_array($data['Name'] ?? '', ['Comfino Payment Gateway', 'ComfinoPay Payment Gateway'], true) &&
                ($previousVersion = get_option('comfino_plugin_current_version', 'unknown')) !== PaymentGateway::VERSION
            ) {
                // Only set transient if version actually changed.
                set_transient('comfino_plugin_updated', 1);
                set_transient('comfino_plugin_prev_version', $previousVersion);
                set_transient('comfino_plugin_updated_at', time());
            }
        }, 10, 3);

        // Add a ComfinoPay gateway to the WooCommerce payment methods available for customer.
        add_filter('woocommerce_payment_gateways', static function (array $methods): array {
            if (!self::get_instance()->release_files_consistent()) {
                return $methods;
            }

            $methods[] = PaymentGateway::class;

            return $methods;
        });

        /* Add loaded script tag filter for adding a custom attribute which prevents blocking by Google CMP scripts.
           Also prevent Cloudflare RocketLoader and JS bundlers (PhastPress, Autoptimize, WP Rocket) from deferring
           ComfinoPay frontend scripts asynchronously. These scripts depend on the wp_add_inline_script data block that
           immediately precedes them in the HTML; async delivery breaks that ordering guarantee. */
        add_filter('script_loader_tag', static function (string $tag, string $handle): string {
            if (strpos($handle, 'comfino') !== 0 || !self::get_instance()->release_files_consistent()) {
                return $tag;
            }

            $attributes = [];

            if (strpos($handle, 'async') !== false) {
                if (strpos($tag, 'async') === false) {
                    $attributes[] = 'async';
                }
            } elseif (strpos($handle, 'defer') !== false) {
                if (strpos($tag, 'defer') === false) {
                    $attributes[] = 'defer';
                }
            }

            $attributes[] = 'data-cmp-ab="2"'; // Google CMP blocking prevention
            $attributes[] = 'data-cfasync="false"'; // Cloudflare RocketLoader async deferral prevention

            /* WordPress core never prints the "crossorigin" value set with wp_script_add_data(): emit it here for the
               ComfinoPay CDN scripts which set it (prerequisite for subresource integrity). */
            if (
                ($crossOrigin = wp_scripts()->get_data($handle, 'crossorigin')) &&
                in_array($crossOrigin, ['anonymous', 'use-credentials'], true) &&
                strpos($tag, 'crossorigin') === false
            ) {
                $attributes[] = 'crossorigin="' . esc_attr($crossOrigin) . '"';
            }

            return str_replace('">', '" ' . implode(' ', $attributes) . '>', $tag);
        }, 10, 2);

        // Add inline script tag filter for adding custom attribute which prevents blocking by Google CMP scripts.
        add_filter('wp_inline_script_attributes', static function (array $attributes): array {
            if (
                isset($attributes['id']) &&
                strpos($attributes['id'], 'comfino') === 0 &&
                self::get_instance()->release_files_consistent()
            ) {
                $attributes['data-cmp-ab'] = '2';
            }

            return $attributes;
        });

        // Add admin URL filter for adding custom nonce parameter to ComfinoPay plugin links which redirect to the settings panel.
        add_filter('admin_url', static function (string $url): string {
            if (strpos($url, 'section=comfino') === false || strpos($url, 'comfino_nonce') !== false) {
                return $url;
            }

            return wp_nonce_url($url, 'comfino_settings', 'comfino_nonce');
        }, 10, 2);

        // Declare compatibility with WooCommerce HPOS and Payment Blocks.
        add_action('before_woocommerce_init', static function (): void {
            if (class_exists('Automattic\WooCommerce\Utilities\FeaturesUtil')) {
                Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
                Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__);
            }
        });

        // Register integration hook for WooCommerce Cart and Checkout Blocks.
        add_action('woocommerce_blocks_loaded', static function (): void {
            if (!self::get_instance()->release_files_consistent()) {
                return;
            }

            if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
                add_action(
                    'woocommerce_blocks_payment_method_type_registration',
                    static function (Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $paymentMethodRegistry): void {
                        $paymentMethodRegistry->register(new Comfino\View\Block\PaymentGateway());
                    }
                );
            }
        });

        Main::setPluginDirectory(__DIR__);
        Main::setPluginFile(__FILE__);
    }

    /**
     * Automatically disables the plugin on activation if it doesn't meet minimum requirements.
     *
     * @param bool $network_wide True when a Multisite Super Admin used "Network Activate" instead of activating the
     *                           plugin on a single site. WordPress passes this to every activation hook; the absence of
     *                           a `Network: true` plugin header does not prevent network activation, it only means we do
     *                           not force it - so this case is reachable without any change on our side.
     */
    public function activation_check($network_wide = false): void
    {
        if ($network_wide) {
            /* Network activation is not supported. WordPress fires this hook only once for the whole network, so
               per-site provisioning (Main::install() and, from 5.0.0, the outbound request queue table) would run for
               the current site alone, leaving every other site in the network - and every site created later - without
               it. Supporting this properly means iterating get_sites() with switch_to_blog() here plus a
               'wp_initialize_site' handler for new sites; until that exists, refuse loudly instead of activating into a
               half-provisioned state. ComfinoPay is designed to be activated per site, which is also how WooCommerce
               itself is normally run under Multisite. */
            deactivate_plugins(plugin_basename(__FILE__), false, true);
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die(
                esc_html__(
                    'The ComfinoPay plugin could not be network activated. ComfinoPay does not support network activation - activate it individually on each site in the network that should offer ComfinoPay payments.',
                    'comfino-payment-gateway'
                )
            );
        }

        $environmentWarning = Main::getEnvironmentWarning(true);

        if ($environmentWarning) {
            deactivate_plugins(plugin_basename(__FILE__));
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die(wp_kses_post($environmentWarning));
        }

        if (!in_array('sha3-256', hash_algos(), true)) {
            add_action('admin_notices', static function () {
                echo '<div class="notice notice-error"><p>'
                    . esc_html__(
                        'ComfinoPay requires OpenSSL >= 1.1.0 (SHA-3 support) for the V3 paywall.',
                        'comfino-payment-gateway'
                    )
                    . '</p></div>';
            });
        }

        Main::install();
    }

    /**
     * Plugin deactivation: removes the scheduled drain of the request queue (the queued rows stay for a reactivation;
     * uninstall removes them).
     */
    public function deactivation(): void
    {
        if (class_exists(QueueBootstrap::class)) {
            QueueBootstrap::unscheduleDrain();
        }
    }

    /**
     * Plugin URL.
     */
    public function plugin_url(): string
    {
        return untrailingslashit(plugins_url('/', __FILE__));
    }

    /**
     * Plugin absolute path.
     */
    public function plugin_abspath(): string
    {
        return trailingslashit(plugin_dir_path(__FILE__));
    }

    /**
     * Plugin initialization.
     */
    public function init(): void
    {
        if ($this->check_environment()) {
            return;
        }

        if (!$this->release_files_consistent()) {
            // Only the admin notice: the storefront hooks would fail on the files of the other release.
            $this->add_admin_notice(
                'mixed_release_files',
                'error',
                esc_html__(
                    'ComfinoPay plugin files are from different releases – re-upload the plugin ZIP.',
                    'comfino-payment-gateway'
                )
            );

            return;
        }

        // Initialize ComfinoPay plugin.
        Main::init();
    }

    /**
     * Whether the plugin files come from one release: an interrupted upload or a partial copy over an older version
     * leaves files of two releases, and the storefront then fails with missing classes or methods. Compares the
     * release constants of Main and PaymentGateway and checks that the classes used on every page load exist. Without
     * WooCommerce nothing is compared (PaymentGateway can't be loaded then, check_environment() reports it).
     */
    public function release_files_consistent(): bool
    {
        if ($this->release_files_consistent !== null) {
            return $this->release_files_consistent;
        }

        if (!class_exists('WC_Payment_Gateway')) {
            return true;
        }

        $this->release_files_consistent = class_exists(Main::class) &&
            defined(Main::class . '::RELEASE_VERSION') &&
            class_exists(PaymentGateway::class) &&
            constant(Main::class . '::RELEASE_VERSION') === PaymentGateway::VERSION &&
            class_exists(ConfigManager::class) &&
            class_exists(FrontendManager::class);

        return $this->release_files_consistent;
    }

    /**
     * @return string|bool
     */
    public function check_environment()
    {
        $environmentWarning = Main::getEnvironmentWarning();

        /* The activation-time guard in activation_check() cannot catch an installation already network activated before
           that guard shipped - WordPress does not re-fire the activation hook for it. Warn on every admin page instead
           of silently running half-provisioned, but do not force a deactivation here: that would take ComfinoPay payments
           offline across the whole network without the Super Admin asking for it. */
        if (is_multisite()) {
            if (!function_exists('is_plugin_active_for_network')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }

            if (is_plugin_active_for_network(plugin_basename(__FILE__))) {
                $this->add_admin_notice(
                    'network_activated',
                    'error',
                    esc_html__(
                        'The ComfinoPay plugin is network activated, which is not supported. Only the site it was activated from is fully configured; other sites in the network may be missing ComfinoPay settings and database tables. Deactivate it for the network and activate it individually on each site that should offer ComfinoPay payments.',
                        'comfino-payment-gateway'
                    )
                );
            }
        }

        if ($environmentWarning) {
            // Ensure is_plugin_active() is available.
            if (!function_exists('is_plugin_active')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }

            if (is_plugin_active(plugin_basename(__FILE__))) {
                deactivate_plugins(plugin_basename(__FILE__));
                $this->add_admin_notice('bad_environment', 'error', $environmentWarning);

                if (isset($_GET['activate'])) {
                    unset($_GET['activate']);
                }
            }
        }

        return $environmentWarning;
    }

    public function add_admin_notice(string $slug, string $class, string $message): void
    {
        $this->notices[$slug] = ['class' => $class, 'message' => $message];
    }

    public function admin_notices(): void
    {
        if (get_transient('comfino_plugin_updated') && $this->release_files_consistent()) {
            echo '<div class="notice notice-success">' . wp_kses(sprintf(
                /* translators: 1: Previous plugin version 2: Current plugin version */
                __('ComfinoPay plugin updated from version %1$s to %2$s.', 'comfino-payment-gateway'),
                get_transient('comfino_plugin_prev_version'),
                PaymentGateway::VERSION
            ), 'user_description') . '</div>';

            $this->upgrade_plugin();
        }

        // Check for plugin reset results.
        if ($resetResults = get_transient('comfino_plugin_reset_results')) {
            $hasErrors = ($resetResults['config_failed'] ?? 0) > 0;
            $noticeClass = $hasErrors ? 'notice notice-warning is-dismissible' : 'notice notice-success is-dismissible';
            $noticeMessage = $hasErrors
                ? __('Plugin reset completed with some errors.', 'comfino-payment-gateway')
                : __('Plugin reset completed successfully.', 'comfino-payment-gateway');
            $noticeMessage .= ' ' . sprintf(
                /* translators: 1: Number of configuration options repaired 2: Number of configuration options failed */
                __('Configuration: %1$d repaired, %2$d failed', 'comfino-payment-gateway'),
                $resetResults['config_repaired'] ?? 0,
                $resetResults['config_failed'] ?? 0
            );

            $this->add_admin_notice('plugin_reset', $noticeClass, $noticeMessage);

            delete_transient('comfino_plugin_reset_results');
        }

        // Check for error log cleared.
        if (get_transient('comfino_error_log_cleared')) {
            $this->add_admin_notice(
                'error_log_cleared',
                'notice notice-success is-dismissible',
                __('Error log cleared successfully.', 'comfino-payment-gateway')
            );

            delete_transient('comfino_error_log_cleared');
        }

        // Check for debug log cleared.
        if (get_transient('comfino_debug_log_cleared')) {
            $this->add_admin_notice(
                'debug_log_cleared',
                'notice notice-success is-dismissible',
                __('Debug log cleared successfully.', 'comfino-payment-gateway')
            );

            delete_transient('comfino_debug_log_cleared');
        }

        foreach ($this->notices as $noticeKey => $notice) {
            echo '<div class="' . esc_attr($notice['class']) . '"><p>';
            echo wp_kses($notice['message'], ['a' => ['href' => []]]);
            echo "</p></div>";
        }
    }

    public function get_plugin_update_details(): array
    {
        static $updateDetails = null;

        if ($updateDetails === null) {
            $updateDetails = [
                'comfino_plugin_current_version' => get_option('comfino_plugin_current_version'),
                'comfino_plugin_updated' => get_transient('comfino_plugin_updated'),
                'comfino_plugin_prev_version' => get_transient('comfino_plugin_prev_version'),
                'comfino_plugin_updated_at' => get_transient('comfino_plugin_updated_at'),
            ];
        }

        return $updateDetails;
    }

    /**
     * Displays an admin notice when a newer plugin version is available. The notice points to the WordPress updates
     * screen and the WordPress.org changelog only (guideline 8: no updates from other sources).
     */
    public function display_github_version_notice(): void
    {
        if (($versionData = $this->get_release_notice_data()) === null) {
            return;
        }

        $githubVersion = $versionData['github_version'];
        $currentVersion = PaymentGateway::VERSION;

        if (version_compare($githubVersion, $currentVersion, '>')) {
            // Notice usage sent with the release check (at most one write per UTC day and version).
            ReleaseNotice::recordShown($githubVersion);

            echo '<div class="notice notice-info is-dismissible" id="comfino-release-notice">';
            echo '<p>';
            echo wp_kses(
                sprintf(
                    /* translators: 1: Current version 2: Available version 3: WordPress.org changelog URL */
                    __('<strong>ComfinoPay Payment Gateway:</strong> A new version (%2$s) is available. You are currently using version %1$s. See the <a href="%3$s" class="comfino-release-notes-link" target="_blank">changelog on WordPress.org</a>.', 'comfino-payment-gateway'),
                    esc_html($currentVersion),
                    esc_html($githubVersion),
                    esc_url(ReleaseCheck::WORDPRESS_ORG_CHANGELOG_URL)
                ),
                ['strong' => [], 'a' => ['href' => [], 'class' => [], 'target' => []]]
            );
            echo ' ';

            if (current_user_can('update_plugins')) {
                echo wp_kses(
                    sprintf(
                        /* translators: %s: URL of the WordPress updates screen */
                        __('Update the plugin on the <a href="%s">WordPress updates</a> screen.', 'comfino-payment-gateway'),
                        esc_url(self_admin_url('update-core.php'))
                    ),
                    ['a' => ['href' => []]]
                );
            } else {
                echo esc_html__('Ask the site administrator to update the plugin.', 'comfino-payment-gateway');
            }

            echo '</p>';

            /* "What's new" HTML of the available release. Server-sanitized already; passed through wp_kses_post so the
               notice output stays safe per marketplace requirements. */
            if (!empty($versionData['description_html'])) {
                echo '<div class="comfino-release-description">' .
                    wp_kses_post(ReleaseCheck::sanitizeDescription((string) $versionData['description_html'])) .
                    '</div>';
            }

            echo '</div>';
            ?>
<script type="text/javascript">
jQuery(($) => {
    const notice = $('#comfino-release-notice');
    const version = '<?php echo esc_js($githubVersion) ?>';

    notice.on('click', '.notice-dismiss', () => {
        $.post(ajaxurl, {
            action: '<?php echo esc_js(ReleaseNotice::DISMISS_ACTION) ?>',
            nonce: '<?php echo esc_js(wp_create_nonce(ReleaseNotice::DISMISS_NONCE)) ?>',
            version
        });
    });

    /* Release notes opened: recorded with the date only and sent to ComfinoPay with the daily release check. The
       link opens in a new tab, so the request is not cut off by a page change. */
    notice.on('click', '.comfino-release-notes-link', () => {
        $.post(ajaxurl, {
            action: '<?php echo esc_js(ReleaseNotice::EVENT_ACTION) ?>',
            nonce: '<?php echo esc_js(wp_create_nonce(ReleaseNotice::EVENT_NONCE)) ?>',
            event: 'release_notes',
            version
        });
    });
});
</script>
            <?php
        }
    }

    /**
     * AJAX handler for dismissing the new release notice. The dismissal is stored per user and per release version, so
     * the notice comes back only for a newer release, and recorded in the notice usage log (UpdateNoticeLog).
     */
    public function dismiss_release_notice(): void
    {
        ReleaseNotice::handleDismissal();
    }

    /**
     * AJAX handler recording that the release notes link of the new release notice was opened.
     */
    public function record_release_notice_event(): void
    {
        ReleaseNotice::handleEvent();
    }

    /**
     * Returns the cached release data when the new release notice should be shown on the current request: a newer
     * release is known, the user manages WooCommerce, the screen is one of RELEASE_NOTICE_SCREENS and the user has not
     * dismissed the notice for this release.
     */
    private function get_release_notice_data(): ?array
    {
        if (!current_user_can('manage_woocommerce') || !function_exists('get_current_screen')) {
            return null;
        }

        $screen = get_current_screen();

        if ($screen === null || !in_array($screen->id, self::RELEASE_NOTICE_SCREENS, true)) {
            return null;
        }

        $versionData = ReleaseCheck::getReleaseData();

        if (
            !is_array($versionData) ||
            isset($versionData['error']) ||
            empty($versionData['github_version']) ||
            !version_compare($versionData['github_version'], PaymentGateway::VERSION, '>')
        ) {
            return null;
        }

        $dismissedVersion = get_user_meta(get_current_user_id(), ReleaseNotice::DISMISSED_META, true);

        if ($dismissedVersion === $versionData['github_version']) {
            return null;
        }

        return $versionData;
    }

    /**
     * Enqueue the stylesheet used to render the "what's new" release description block shown by
     * display_github_version_notice() above. Runs on admin_enqueue_scripts (before admin_notices is printed) so the
     * <link> tag ends up in <head> as WordPress expects.
     */
    public function enqueue_release_description_styles(): void
    {
        if (($versionData = $this->get_release_notice_data()) !== null && !empty($versionData['description_html'])) {
            FrontendManager::includeLocalStyles(['comfino-release-description.css'], [], PaymentGateway::VERSION, false);
        }
    }

    /**
     * Check if debug mode is enabled and display warning notice.
     * Debug mode should not be used in production environments as it may impact performance
     * and log sensitive data (though automatically redacted by SensitiveDataProcessor).
     * Use service mode together with debug mode if you want to debug in production environment
     * to collect debug logs only from one service session.
     */
    public function check_debug_mode(): void
    {
        if (!current_user_can('manage_woocommerce') || !ConfigManager::isDebugMode()) {
            return;
        }

        // Check if user has dismissed the notice.
        if (get_user_meta(get_current_user_id(), 'comfino_debug_notice_dismissed', true)) {
            return;
        }

        // Register AJAX handler for dismissing the notice.
        add_action('wp_ajax_comfino_dismiss_debug_notice', [$this, 'dismiss_debug_mode_notice']);

        // Display the notice.
        add_action('admin_notices', [$this, 'display_debug_mode_notice']);
    }

    /**
     * Display admin notice warning that debug mode is enabled.
     * Notice is dismissible and remembers user preference.
     */
    public function display_debug_mode_notice(): void
    {
        if (!ConfigManager::isDebugMode() || get_user_meta(get_current_user_id(), 'comfino_debug_notice_dismissed', true)) {
            return;
        }

        TemplateManager::renderView(
            'debug-mode-notice',
            'admin',
            [
                'settings_url' => admin_url('admin.php?page=wc-settings&tab=checkout&section=comfino'),
                'nonce_value' => wp_create_nonce('comfino-dismiss-debug-notice'),
            ]
        );
    }

    /**
     * AJAX handler for dismissing debug mode notice.
     * Stores user preference in user meta to persist dismissal across sessions.
     */
    public function dismiss_debug_mode_notice(): void
    {
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['nonce'])), 'comfino-dismiss-debug-notice')) {
            wp_send_json_error(['message' => __('Invalid nonce.', 'comfino-payment-gateway')]);

            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'comfino-payment-gateway')]);

            return;
        }

        update_user_meta(get_current_user_id(), 'comfino_debug_notice_dismissed', true);

        wp_send_json_success(['message' => __('Notice dismissed.', 'comfino-payment-gateway')]);
    }

    /**
     * Handle plugin reset action.
     */
    public function handle_plugin_reset(): void
    {
        if (!isset($_POST['comfino_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['comfino_nonce'])), 'comfino_settings')) {
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die('Security check failed.');
        }

        if (!current_user_can('manage_woocommerce')) {
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die('You do not have permission to perform this action.');
        }

        set_transient('comfino_plugin_reset_results', Main::reset(), 60);

        wp_safe_redirect(wp_get_referer());

        exit;
    }

    /**
     * Handle clear error log action.
     */
    public function handle_clear_error_log(): void
    {
        if (!isset($_POST['comfino_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['comfino_nonce'])), 'comfino_settings')) {
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die('Security check failed.');
        }

        if (!current_user_can('manage_woocommerce')) {
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die('You do not have permission to perform this action.');
        }

        ErrorLogger::clearLogs();

        set_transient('comfino_error_log_cleared', true, 60);

        wp_safe_redirect(wp_get_referer());

        exit;
    }

    /**
     * Handle clear debug log action.
     */
    public function handle_clear_debug_log(): void
    {
        if (!isset($_POST['comfino_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['comfino_nonce'])), 'comfino_settings')) {
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die('Security check failed.');
        }

        if (!current_user_can('manage_woocommerce')) {
            /** @noinspection ForgottenDebugOutputInspection */
            wp_die('You do not have permission to perform this action.');
        }

        DebugLogger::clearLogs();

        set_transient('comfino_debug_log_cleared', true, 60);

        wp_safe_redirect(wp_get_referer());

        exit;
    }

    private function upgrade_plugin(): void
    {
        /* 4.2.0 */
        if (is_array($ignoredStatuses = ConfigManager::getConfigurationValue('COMFINO_IGNORED_STATUSES'))
            && in_array(StatusManager::STATUS_CANCELLED_BY_SHOP, $ignoredStatuses, true)
        ) {
            ConfigManager::updateConfigurationValue('COMFINO_IGNORED_STATUSES', StatusManager::DEFAULT_IGNORED_STATUSES);
        }

        /* 4.2.1 */
        if (!is_array(ConfigManager::getConfigurationValue('COMFINO_WIDGET_OFFER_TYPES'))) {
            ConfigManager::updateConfigurationValue(
                'COMFINO_WIDGET_OFFER_TYPES',
                [ConfigManager::getConfigurationValue('COMFINO_WIDGET_OFFER_TYPE')]
            );
        }

        if (is_array($catFilterAvailProdTypes = ConfigManager::getConfigurationValue('COMFINO_CAT_FILTER_AVAIL_PROD_TYPES'))
            && !in_array('LEASING', $catFilterAvailProdTypes, true)
        ) {
            ConfigManager::updateConfigurationValue(
                'COMFINO_CAT_FILTER_AVAIL_PROD_TYPES',
                ['INSTALLMENTS_ZERO_PERCENT', 'PAY_LATER', 'LEASING']
            );
        }

        ConfigManager::initConfigurationValues(['COMFINO_API_CONNECT_TIMEOUT' => 3, 'COMFINO_API_TIMEOUT' => 5]);

        /* 4.2.3 */
        if (!in_array(ConfigManager::getConfigurationValue('COMFINO_WIDGET_TYPE'), ['standard', 'classic'])) {
            ConfigManager::updateConfigurationValue('COMFINO_WIDGET_TYPE', 'standard');
        }

        ConfigManager::initConfigurationValues([
            'COMFINO_WIDGET_SHOW_PROVIDER_LOGOS' => false,
            'COMFINO_DEV_ENV_VARS' => false,
        ]);

        if (is_array($catFilterAvailProdTypes = ConfigManager::getConfigurationValue('COMFINO_CAT_FILTER_AVAIL_PROD_TYPES'))
            && (!in_array('COMPANY_BNPL', $catFilterAvailProdTypes, true) || !in_array('COMPANY_INSTALLMENTS', $catFilterAvailProdTypes, true))
        ) {
            ConfigManager::updateConfigurationValue(
                'COMFINO_CAT_FILTER_AVAIL_PROD_TYPES',
                ['INSTALLMENTS_ZERO_PERCENT', 'PAY_LATER', 'COMPANY_BNPL', 'COMPANY_INSTALLMENTS', 'LEASING']
            );
        }

        /* 4.2.4 */
        if (is_array($catFilterAvailProdTypes = ConfigManager::getConfigurationValue('COMFINO_CAT_FILTER_AVAIL_PROD_TYPES'))
            && (!in_array('PAY_IN_PARTS', $catFilterAvailProdTypes, true))
        ) {
            ConfigManager::updateConfigurationValue(
                'COMFINO_CAT_FILTER_AVAIL_PROD_TYPES',
                array_merge($catFilterAvailProdTypes, ['PAY_IN_PARTS'])
            );
        }

        /* 4.2.6 */
        // Ensure status map contains all default mappings, especially STATUS_CANCELLED_BY_SHOP.
        $currentStatusMap = ConfigManager::getConfigurationValue('COMFINO_STATUS_MAP');
        $defaultStatusMap = ShopStatusManager::DEFAULT_STATUS_MAP;

        if (!is_array($currentStatusMap)) {
            // Status map not set, use defaults.
            ConfigManager::updateConfigurationValue('COMFINO_STATUS_MAP', $defaultStatusMap);
        } else {
            // Status map exists, check if it contains all default statuses.
            $needsUpdate = false;

            foreach ($defaultStatusMap as $status => $wcStatus) {
                if (!array_key_exists($status, $currentStatusMap)) {
                    // Missing status mapping, add it.
                    $currentStatusMap[$status] = $wcStatus;
                    $needsUpdate = true;
                }
            }

            if ($needsUpdate) {
                ConfigManager::updateConfigurationValue('COMFINO_STATUS_MAP', $currentStatusMap);
            }
        }

        /* 4.2.7 */
        // Initialize version tracking option if not set (for existing installations).
        if (!get_option('comfino_plugin_current_version') && ($previousVersion = get_transient('comfino_plugin_prev_version')) && $previousVersion !== 'unknown') {
            // First upgrade after implementing version tracking. Use the previous version from transient if available.
            update_option('comfino_plugin_current_version', $previousVersion, false);
        }

        /* 4.3.0 */
        // Remove COMFINO_SHOW_LOGO — logo is now entirely SDK/CDN-driven; stored value is dead data.
        $comfinoSettings = get_option('woocommerce_comfino_settings', []);

        if (is_array($comfinoSettings) && array_key_exists('show_logo', $comfinoSettings)) {
            unset($comfinoSettings['show_logo']);
            update_option('woocommerce_comfino_settings', $comfinoSettings);
        }

        if (!is_array(ConfigManager::getConfigurationValue('COMFINO_ALLOWED_PRODUCTS_CONFIG_FORBIDDEN_PROD_TYPES'))) {
            ConfigManager::updateConfigurationValue(
                'COMFINO_ALLOWED_PRODUCTS_CONFIG_FORBIDDEN_PROD_TYPES',
                ['BLIK', 'PAY_LATER', 'PAY_IN_PARTS', 'INSTANT_PAYMENTS']
            );
        }

        /* 4.4.0 */
        /* Flag attributes moved from the COMFINO_REMOTE_FLAG_ATTRIBUTES option to the tagged file cache (tag
           "remote_flags", invalidated by the backend) - remove the stored value of the retired option. */
        $comfinoSettings = get_option('woocommerce_comfino_settings', []);

        if (is_array($comfinoSettings) && array_key_exists('remote_flag_attributes', $comfinoSettings)) {
            unset($comfinoSettings['remote_flag_attributes']);
            update_option('woocommerce_comfino_settings', $comfinoSettings);
        }

        // The tracking consent switch is hidden in 4.4.0: persist its default so the stored state matches the form.
        ConfigManager::initConfigurationValues(['COMFINO_PAYWALL_TRACKING_CONSENT' => false]);

        /* 4.5.0 */
        /* Payment text rebrand, compared trimmed and extended to the long defaults of earlier versions: only a known old
           default is rewritten to "ComfinoPay"; a merchant's own text is kept as is. */
        if (PaymentTextRebrand::isOldDefault(ConfigManager::getConfigurationValue('COMFINO_PAYMENT_TEXT'))) {
            ConfigManager::updateConfigurationValue('COMFINO_PAYMENT_TEXT', PaymentTextRebrand::NEW_TEXT);
        }

        // Statistics consent for shoppers (shown by the ComfinoPay SDK): off until the merchant turns it on.
        ConfigManager::initConfigurationValues(['COMFINO_TRACKING_CONSENT_CONTROL' => false]);

        /* Outbound request queue (order cancellations and error reports): its local-only options and its table. The
           recurring drain is scheduled on the next admin screen (Action Scheduler needs init). */
        $comfinoSettings = get_option('woocommerce_comfino_settings', []);
        $missingQueueOptions = array_filter(
            ConfigManager::RETRY_QUEUE_CONFIG_OPTIONS,
            static function (string $optionName) use ($comfinoSettings): bool {
                return !is_array($comfinoSettings) || !array_key_exists(ConfigManager::CONFIG_OPTIONS_MAP[$optionName], $comfinoSettings);
            }
        );

        if ($missingQueueOptions !== []) {
            ConfigManager::updateConfiguration(
                array_intersect_key(ConfigManager::getDefaultConfigurationValues(), array_flip($missingQueueOptions)),
                false
            );
        }

        $queueTableCreated = QueueBootstrap::ensureTable(true);

        /* Orders placed from now on carry the amount sent to ComfinoPay: an "accepted" notification marks them paid
           only for that amount. Older orders are not checked against it. */
        AmountCheck::markStart();

        // Clear configuration and front cache.
        CacheManager::getCachePool()->clear();

        // Clear plugin logs.
        ErrorLogger::clearLogs();
        DebugLogger::clearLogs();

        // Enable debug mode admin notice.
        update_user_meta(get_current_user_id(), 'comfino_debug_notice_dismissed', false);

        // Log upgrade statistics.
        $upgradeStats = [
            'plugin_name' => 'ComfinoPay Payment Gateway',
            'previous_version' => get_transient('comfino_plugin_prev_version') ?: 'unknown',
            'current_version' => PaymentGateway::VERSION,
            'upgraded_at' => get_transient('comfino_plugin_updated_at')
                ? gmdate('Y-m-d H:i:s', get_transient('comfino_plugin_updated_at'))
                : gmdate('Y-m-d H:i:s'),
            'operations' => [
                ['name' => 'configuration_migration', 'success' => true],
                ['name' => 'cache_clear', 'success' => true],
                ['name' => 'logs_clear', 'success' => true],
                ['name' => 'queue_table_created', 'success' => $queueTableCreated],
            ],
        ];

        Main::updateUpgradeLog(print_r($upgradeStats, true));

        // Report the shop environment to ComfinoPay on upgrade (fire-and-forget).
        if (!empty(ConfigManager::getApiKey())) {
            ShopEnvironmentReporter::report();
        }

        set_transient('comfino_plugin_updated', 0);
    }

    /**
     * Check for available updates (information only, see ReleaseCheck).
     *
     * This method only displays an admin notice when a newer version is available. It does NOT perform automatic
     * updates to comply with WordPress plugin guidelines. Only runs when WordPress automatic updates are disabled for
     * this plugin.
     */
    private function check_github_version(): void
    {
        // Only check if automatic updates are disabled for this plugin.
        if (in_array(plugin_basename(__FILE__), (array) get_site_option(implode('_', ['auto', 'update', 'plugins']), []), true)) {
            return;
        }

        // The notice reads the last known release on every eligible request (until dismissed), not only on the request that refreshed it.
        add_action('admin_notices', [$this, 'display_github_version_notice']);
        // Enqueue the release-description stylesheet used by the notice above (runs before admin_notices).
        add_action('admin_enqueue_scripts', [$this, 'enqueue_release_description_styles']);

        /* An admin screen of a WooCommerce manager only schedules the check (throttled by an option, never from AJAX,
           cron, REST or WP-CLI requests); the request to ComfinoPay runs from WP-Cron. Closures: WordPress passes an
           empty string to callbacks of actions without arguments. */
        add_action(ReleaseCheck::CRON_HOOK, static function (): void {
            ReleaseCheck::run();
        });
        add_action('admin_init', static function (): void {
            ReleaseCheck::maybeSchedule();
        }, 20);
    }
}

global $comfino_payment_gateway;

$comfino_payment_gateway = Comfino_Payment_Gateway::get_instance();

register_activation_hook(__FILE__, [$comfino_payment_gateway, 'activation_check']);
register_deactivation_hook(__FILE__, [$comfino_payment_gateway, 'deactivation']);
