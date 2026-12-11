<?php /** @noinspection PhpExpressionResultUnusedInspection */

namespace Comfino;

use Comfino\Api\ApiClient;
use Comfino\Api\ApiHealth;
use Comfino\Api\ApiService;
use Comfino\Api\PluginRemovalNotifier;
use Comfino\Api\SignatureFailureCounter;
use Comfino\Common\Backend\FileUtils;
use Comfino\Common\Shop\Cart;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\ConfigurationAuditTrail;
use Comfino\Configuration\SettingsManager;
use Comfino\Configuration\StorageAdapter;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;
use Comfino\Log\WooCommerceLogHandler;
use Comfino\Order\AmountCheck;
use Comfino\Order\LoanSelection;
use Comfino\Order\OrderManager;
use Comfino\PluginShared\CacheManager;
use Comfino\Queue\QueueBootstrap;
use Comfino\Sdk\SdkAvailability;
use Comfino\Update\ReleaseCheck;
use Comfino\Update\ReleaseNotice;
use Comfino\Update\UpdateNoticeLog;
use Comfino\View\FrontendManager;
use Comfino\View\PaywallCartSerializer;
use Comfino\View\TemplateManager;

if (!defined('ABSPATH')) {
    exit;
}

final class Main
{
    private const MIN_PHP_VERSION_ID = 70100;
    private const MIN_PHP_VERSION = '7.1.0';
    private const MIN_WC_VERSION = '5.0.0';

    private const INSTALL_LOG_FILENAME = 'install.log';
    private const UPGRADE_LOG_FILENAME = 'upgrade.log';
    private const UNINSTALL_LOG_FILENAME = 'uninstall.log';
    // The upgrade log is appended on every upgrade - keep only its newest part.
    private const UPGRADE_LOG_MAX_SIZE = 65536;

    /** Transient throttling the PHP error log entry for a storefront rendering failure to one an hour. */
    private const RENDERING_ERROR_LOG_TRANSIENT = 'comfino_rendering_error_logged';
    private const RENDERING_ERROR_LOG_INTERVAL = 3600;

    /**
     * Release of the plugin files, equal to PaymentGateway::VERSION in a complete installation. Change both together:
     * the plugin compares them to detect files of different releases (an interrupted upload or a partial copy over an
     * older version) and then disables its storefront hooks.
     */
    public const RELEASE_VERSION = '4.5.0';

    /** @var bool */
    private static $initialized = false;
    /** @var string */
    private static $pluginDirectory;
    /** @var string */
    private static $pluginFile;
    /** @var string Class reporting storefront rendering errors (replaceable in tests) */
    private static $renderingErrorHandler = FrontendManager::class;

    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }

        ErrorLogger::init();

        add_action('wp_head', static function (): void {
            self::renderGuarded([self::class, 'renderProductWidget'], 'Widget rendering error');
        });

        // Local fallback for shoppers who cannot load the ComfinoPay CDN, in the page head before the CDN files.
        add_action('wp_enqueue_scripts', [self::class, 'enqueueCheckoutEmergencyAssets']);

        add_filter('plugin_action_links_' . plugin_basename(self::$pluginFile), static function (array $links): array {
            return array_merge([
                '<a href="' . wp_nonce_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=comfino'), 'comfino_settings', 'comfino_nonce') . '">' .
                __('Settings', 'comfino-payment-gateway') . '</a>',
            ], $links);
        });

        add_filter('wc_order_statuses', static function (array $statuses): array {
            global $post;

            if (isset($post) && 'shop_order' === $post->post_type) {
                $order = wc_get_order($post->ID);

                if (isset($statuses['wc-cancelled']) && $order->get_payment_method() === PaymentGateway::GATEWAY_ID && $order->has_status('completed')) {
                    unset($statuses['wc-cancelled']);
                }
            }

            return $statuses;
        });

        /* Isolate cached API responses (creditors, product/widget types) per site - defends against cross-site
           leakage when the plugin filesystem is shared across a WP Multisite network with independent API keys. */
        CacheManager::init(self::getCacheRootPath(), (string) get_current_blog_id());

        // Register module API endpoints.
        ApiService::registerEndpoints();

        // Drain triggers of the outbound request queue and the paused-cancellations admin notice.
        QueueBootstrap::registerHooks();

        ConfigManager::refreshErrorLoggingTokenIfNeeded();

        self::$initialized = true;
    }

    /**
     * Runs a storefront rendering callback so that no failure can break the page: any \Throwable (including an \Error
     * from a missing or mismatched plugin file) is reported and the callback's partial output is discarded.
     */
    public static function renderGuarded(callable $render, string $errorPrefix): void
    {
        $bufferLevel = ob_get_level();

        ob_start();

        try {
            $render();

            ob_end_flush();
        } catch (\Throwable $e) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            self::reportRenderingError($errorPrefix, $e);
        }
    }

    /**
     * Product page widget: emits the widget config block in the page head and enqueues the CDN widget script.
     */
    public static function renderProductWidget(): void
    {
        global $product;

        if (is_single() && is_product() && ConfigManager::isWidgetEnabled() && ConfigManager::getWidgetKey() !== '') {
            // Widget initialization script
            if (!($product instanceof \WC_Product)) {
                $wcProduct = wc_get_product(get_the_ID());
            } else {
                $wcProduct = $product;
            }

            if (!($wcProduct instanceof \WC_Product)) {
                // No product object on this page (deleted, unpublished or a non-standard product page template).
                DebugLogger::logEvent('[WIDGET]', 'No product object found - widget not rendered.');

                return;
            }

            try {
                $allowedProductTypes = SettingsManager::getAllowedProductTypes(
                    ProductTypesListTypeEnum::LIST_TYPE_WIDGET,
                    OrderManager::getShopCartFromProduct($wcProduct)
                );
            } catch (\Throwable $e) {
                FrontendManager::processError(
                    'Widget product types error',
                    $e,
                    null,
                    null,
                    null,
                    '[WIDGET]',
                    OperationContext::WidgetRendering
                );

                return;
            }

            if ($allowedProductTypes === []) {
                // Filters active - all product types disabled.
                DebugLogger::logEvent('[WIDGET]', 'Filters active - all product types disabled.');

                return;
            }

            /* Product-page widget via the CDN product widget script: emit the JSON config block in the head and
               enqueue the per-platform script that reads it, imports the SDK, and calls sdk.bootstrapWidget(). The page
               may be served from a full-page cache: the script fetches the per-visitor values (track ID, logging token,
               price, cart) from the uncached endpoint named by `sessionUrl` in the config and merges them in. */
            $configElement = FrontendManager::renderWidgetConfigElement($wcProduct->get_id());

            if ($configElement === '') {
                return;
            }

            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo $configElement;

            /* Reports a widget script that cannot be loaded from the ComfinoPay CDN (no fallback: the widget is
               informational). The emergency script is a dependency, so it is printed before the widget script. */
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo self::renderEmergencyConfigElement(false);

            self::enqueueEmergencyAssets(false);

            wp_enqueue_script(
                'comfino-product-widget',
                ConfigManager::getProductWidgetScriptUrl(),
                ['comfino-emergency'],
                null,
                true
            );
        }
    }

    public static function install(): void
    {
        ErrorLogger::init();

        // Initialize version tracking option for upgrade detection.
        update_option('comfino_plugin_current_version', PaymentGateway::VERSION, false);

        // Initialize default configuration values on first activation.
        $resultStats = self::initDefaultConfiguration();

        // Orders placed from now on must carry the amount sent to ComfinoPay before they can be marked paid.
        AmountCheck::markStart();

        // Outbound request queue: its table and the recurring drain.
        $resultStats['operations'][] = [
            'name' => 'queue_table_created',
            'success' => QueueBootstrap::ensureTable(true),
        ];
        QueueBootstrap::ensureDrainScheduled(true);

        self::createInstallLog(print_r($resultStats, true));
    }

    public static function uninstall(string $pluginDirectory): void
    {
        self::$pluginDirectory = $pluginDirectory;

        /* WordPress runs uninstall.php for an inactive plugin, often after WooCommerce was deactivated or deleted. Without
           WooCommerce, ConfigManager, ApiClient and PaymentGateway can't be loaded (they depend on WC_Payment_Gateway),
           so the steps below don't use them. */
        if (class_exists('WC_Payment_Gateway', false)) {
            ErrorLogger::init();
        }

        /* Created before the settings are deleted: the removal notice needs the API key. A shop that never configured
           the service is not reported at all (WordPress.org guideline 7). */
        $removalNotifier = PluginRemovalNotifier::create($pluginDirectory . DIRECTORY_SEPARATOR . 'comfino-payment-gateway.php');

        // 1. Delete configuration values.
        delete_option(PluginRemovalNotifier::SETTINGS_OPTION);

        // 2. Delete options and transients.
        delete_option('comfino_plugin_current_version');
        delete_option(ConfigurationAuditTrail::OPTION_NAME);
        delete_option(SignatureFailureCounter::OPTION_NAME);
        delete_option(AmountCheck::OPTION_SINCE);

        ApiHealth::clear();
        UpdateNoticeLog::clear();
        // Release check state, cached release and scheduled check.
        ReleaseCheck::clear();

        delete_transient('comfino_plugin_updated');
        delete_transient('comfino_plugin_prev_version');
        delete_transient('comfino_plugin_updated_at');

        // Counters of orders sent without the selected financing offer.
        LoanSelection::clearOccurrenceState();

        // Notice dismissals stored per user.
        delete_metadata('user', 0, ReleaseNotice::DISMISSED_META, '', true);
        delete_metadata('user', 0, 'comfino_debug_notice_dismissed', '', true);

        // 3. Notify ComfinoPay API about plugin removal.
        if ($removalNotifier !== null) {
            $removalNotifier->notify();
        }

        /* Request queue: scheduled drain, table and schema version. $wpdb and WP-Cron only (QueueBootstrap::uninstall()
           needs no WooCommerce). Waiting cancellations and reports are dropped with the table. */
        QueueBootstrap::uninstall();

        /* 4. Delete logs and cache. WordPress normally deletes the plugin folder afterwards, but not when that fails or
           with "wp plugin uninstall --skip-delete" - leave no shop data behind in that case either. The log files are
           removed directly (debug, error, install and upgrade logs): ErrorLogger needs WooCommerce. The WooCommerce
           log entries can only be removed while WooCommerce is loaded. */
        self::deleteDirectoryContents(self::getVarPath() . DIRECTORY_SEPARATOR . 'log', ['index.php', '.htaccess']);

        WooCommerceLogHandler::clear(WooCommerceLogHandler::DEBUG_SOURCE);
        WooCommerceLogHandler::clear(WooCommerceLogHandler::ERROR_SOURCE);

        // CacheManager is not initialised during uninstall: remove the cache directories directly.
        self::deleteDirectoryContents(self::getCacheRootPath() . DIRECTORY_SEPARATOR . 'cache', ['index.php', '.htaccess']);
    }

    /**
     * Paywall container and checkout config. On the order-pay page the paywall is for the order being paid (its total
     * and items), never for the session cart.
     *
     * @param \WC_Order|null $order Order paid on the order-pay page, null on the regular checkout
     */
    public static function renderPaywallIframe(
        ?\WC_Cart $cart,
        float $total,
        bool $isPaymentBlock,
        ?\WC_Order $order = null
    ): string {
        static $rendered = false;

        /* Prevent duplicate render when page-builders (Elementor etc.) call payment_fields() more than once per
           request; only the first invocation should produce the container. */
        if ($rendered) {
            return '';
        }

        if ($cart === null && $order === null) {
            return '';
        }

        if (!self::paymentIsAvailable($cart, $order)) {
            DebugLogger::logEvent(
                '[PAYWALL]',
                'renderPaywallIframe: paymentIsAvailable=FALSE or preparePaywallIframe=NULL'
            );

            return '';
        }

        $rendered = true;

        if (!$isPaymentBlock) {
            ApiClient::pinCheckoutTrackId();

            $authToken = FrontendManager::getAuthToken();
            $loggingToken = FrontendManager::getLoggingToken();
            $trackId = FrontendManager::getTrackId();
            $environment = ConfigManager::isSandboxMode() ? 'sandbox' : 'production';

            $allowedProductTypes = null;
            $shopCart = null;

            try {
                $shopCart = self::getCheckoutShopCart($cart, $order);
                $allowedProductTypes = SettingsManager::getAllowedProductTypes(
                    ProductTypesListTypeEnum::LIST_TYPE_PAYWALL,
                    $shopCart
                );
            } catch (\InvalidArgumentException $e) {
                DebugLogger::logEvent('[PAYWALL]', 'renderPaywallIframe: cart validation failed.', ['error_message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                ErrorLogger::sendError($e, OperationContext::PaymentProcessing, (string) $e->getCode(), $e->getMessage());
            }

            [$sortedProductTypes, $sortedProductTypeNames] = SettingsManager::sortPaywallProductTypes(
                $allowedProductTypes,
                SettingsManager::getProductTypes(ProductTypesListTypeEnum::LIST_TYPE_PAYWALL, false, true)
            );

            $loanAmount = $shopCart !== null ? $shopCart->getTotalAmount() : (int) round($total * 100);

            $cartPayload = null;

            if ($shopCart !== null) {
                try {
                    $cartPayload = PaywallCartSerializer::toArray($shopCart);
                } catch (\Throwable $e) {
                    ErrorLogger::sendError($e, OperationContext::OrderCreation, (string) $e->getCode(), $e->getMessage());
                }
            }

            // Shoppers cannot load the ComfinoPay CDN: the checkout starts in emergency mode.
            $sdkUnavailable = SdkAvailability::isUnavailable();

            /* Local fallback for shoppers who cannot load the ComfinoPay CDN (usually already in the page head through
               enqueueCheckoutEmergencyAssets()): a dependency of the checkout script, so it always runs before it. */
            self::enqueueEmergencyAssets(true);

            wp_enqueue_style('comfino-item-gate', ConfigManager::getCheckoutCssUrl());
            wp_enqueue_script(
                'comfino-checkout',
                ConfigManager::getCheckoutScriptUrl(),
                ['comfino-emergency'],
                null,
                ['in_footer' => true]
            );
            wp_script_add_data('comfino-checkout', 'crossorigin', 'anonymous');

            /* Browser-safe shop environment payload — mirrors the shape produced by
               AbstractShopEnvironmentBuilder::buildForFrontend() in php-sdk (used by Magento via
               MagentoShopEnvironmentBuilder). Built inline here because WC has no concrete builder
               subclass yet; can be refactored to WooCommerceShopEnvironmentBuilder later for parity
               with Magento and PrestaShop. Replaces the deprecated `shopInfo` field — the SDK accepts
               this directly as PaywallOptions.shopEnvironment with no compat shim involved. */
            $shopEnvironment = [
                'platform' => 'woocommerce',
                'platformName' => 'WooCommerce',
                'platformDomain' => self::getShopDomain(),
                'theme' => ['family' => 'woocommerce'],
                'language' => self::getShopLanguage(),
                'currency' => self::getShopCurrency(),
                'pageContext' => ['type' => 'checkout'],
            ];

            $comfinoConfig = [
                'authToken' => $authToken,
                'loggingToken' => $loggingToken,
                'trackId' => $trackId,
                'trackingConsent' => ConfigManager::isPaywallTrackingEnabled(),
                'consentControl' => ConfigManager::isConsentControlEnabled(),
                'loanAmount' => $loanAmount,
                'paymentMethodAuth' => ConfigManager::getPaywallLogoAuthHash(),
                'paymentMethodLabel' => ConfigManager::getPaymentMethodLabel(),
                'environment' => $environment,
                'sdkScriptUrl' => ConfigManager::getSdkScriptUrl(),
                'productTypes' => $sortedProductTypes,
                'productTypeNames' => $sortedProductTypeNames ?: null,
                'cart' => $cartPayload,
                'paywallSettings' => [
                    'language' => self::getShopLanguage(),
                    'currency' => self::getShopCurrency(),
                    'customPaywallCss' => ConfigManager::getCustomCssUrl('COMFINO_PAYWALL_CUSTOM_CSS_URL'),
                ],
                'shopEnvironment' => $shopEnvironment,
                'directRedirect' => (bool) ConfigManager::getConfigurationValue('COMFINO_PAYWALL_DIRECT_REDIRECT'),
                'creditors' => SettingsManager::getCreditors() ?: null,
                'allowedProductsConfig' => SettingsManager::getAllowedProductsConfigForFrontend(),
                'flags' => ConfigManager::getRemoteFlags() ?: null,
                // Forwarded as received (raw PROMO included): the SDK interprets the attributes and gates on `flags`.
                'flagAttributes' => ConfigManager::getCheckoutFlagAttributes() ?: null,
                // Read by the emergency script (the SDK ignores it). Kept in sync with the Blocks payment method data.
                'sdkUnavailable' => $sdkUnavailable,
            ];

            $emergencyConfig = self::getEmergencyConfig(true, $sdkUnavailable);

            DebugLogger::logEvent(
                '[PAYWALL]', 'renderPaywallIframe registered scripts.',
                ['$loanAmount' => $loanAmount]
            );
        }

        return TemplateManager::renderView(
            'payment',
            'front',
            [
                'comfino_total_amount' => $loanAmount ?? 0,
                'comfino_checkout_config' => $comfinoConfig ?? null,
                'comfino_emergency_config' => $emergencyConfig ?? null,
            ],
            !$isPaymentBlock
        );
    }

    /**
     * Settings of the local emergency script (comfino-emergency.js), which keeps ComfinoPay selectable when shoppers
     * cannot load the ComfinoPay CDN and reports the failure to the shop.
     *
     * @param bool $checkout True on the checkout and order-pay pages, false on the product page
     * @param bool $sdkUnavailable The shop already knows that shoppers cannot load the CDN
     *
     * @return array{checkout: bool, sdkUnavailable: bool, statusUrl: string, logoUrl?: string}
     */
    public static function getEmergencyConfig(bool $checkout, bool $sdkUnavailable): array
    {
        $config = [
            'checkout' => $checkout,
            'sdkUnavailable' => $sdkUnavailable,
            'statusUrl' => ApiService::getEndpointUrl('sdkStatus'),
        ];

        if ($checkout) {
            $config['logoUrl'] = self::getLocalLogoUrl();
        }

        return $config;
    }

    /**
     * The emergency script settings as a JSON element. On the product page the flag is always false: the page may be
     * served from a full-page cache, and the widget has no fallback, so the script only reports a failed load.
     */
    public static function renderEmergencyConfigElement(bool $checkout): string
    {
        try {
            $config = self::getEmergencyConfig($checkout, $checkout && SdkAvailability::isUnavailable());
        } catch (\Throwable $e) {
            return '';
        }

        return '<script type="application/json" id="comfino-emergency-config">' .
            self::encodeCheckoutConfig($config) . '</script>';
    }

    /**
     * JSON for a `<script type="application/json">` element: hex-encoded like the checkout and widget configs, so a
     * value (e.g. "</script>") can't close the element.
     */
    public static function encodeCheckoutConfig(array $config): string
    {
        return (string) wp_json_encode(
            $config,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Local copy of the ComfinoPay logo, used when the CDN copy cannot be loaded.
     */
    public static function getLocalLogoUrl(): string
    {
        global $comfino_payment_gateway;

        return rtrim($comfino_payment_gateway->plugin_url(), '/') . '/resources/img/comfino_logo.svg';
    }

    /**
     * Adds the local emergency script (and on the checkout its stylesheet). In the page head when called before
     * wp_head, else in the footer before the CDN scripts that depend on it.
     */
    public static function enqueueEmergencyAssets(bool $withStylesheet): void
    {
        wp_enqueue_script(
            'comfino-emergency',
            FrontendManager::getLocalScriptUrl('comfino-emergency.min.js'),
            [],
            PaymentGateway::VERSION,
            false
        );

        if ($withStylesheet) {
            wp_enqueue_style(
                'comfino-emergency',
                FrontendManager::getLocalStyleUrl('comfino-emergency.css'),
                [],
                PaymentGateway::VERSION
            );
        }
    }

    /**
     * wp_enqueue_scripts: the emergency assets in the head of the checkout and order-pay pages (classic and Blocks),
     * before the ComfinoPay CDN files, so a failed CDN load is caught from the first paint.
     */
    public static function enqueueCheckoutEmergencyAssets(): void
    {
        try {
            if (function_exists('is_checkout') && is_checkout() &&
                !(function_exists('is_order_received_page') && is_order_received_page()) &&
                ConfigManager::isEnabled() && !empty(ConfigManager::getApiKey())
            ) {
                self::enqueueEmergencyAssets(true);
            }
        } catch (\Throwable $e) {
            // The assets are enqueued again with the payment fields.
        }
    }

    /**
     * Whether the ComfinoPay payment is offered: plugin configured, and payment possible for the cart (or for the order
     * paid on the order-pay page, which replaces the session cart there).
     */
    public static function paymentIsAvailable(?\WC_Cart $cart, ?\WC_Order $order = null): bool
    {
        /* Service mode is a soft-launch toggle, not a security control: the payment is hidden from shoppers and shown
           to anyone who sets the COMFINO_SERVICE_SESSION=ACTIVE cookie (ComfinoPay support or the merchant testing the
           integration). The cookie value is public by design; it gives no access beyond seeing the payment option. */
        if (ConfigManager::isServiceMode()) {
            if (isset($_COOKIE['COMFINO_SERVICE_SESSION']) && $_COOKIE['COMFINO_SERVICE_SESSION'] === 'ACTIVE') {
                DebugLogger::logEvent('[PAYWALL]', 'paymentIsAvailable: service mode is active.');
            } else {
                return false;
            }
        }

        if (!ConfigManager::isEnabled() || empty(ConfigManager::getApiKey())) {
            DebugLogger::logEvent('[PAYWALL]', 'paymentIsAvailable: plugin disabled or incomplete configuration.');

            return false;
        }

        /* ComfinoPay has not answered several times in a row: withdraw the payment option for a few minutes instead of
           offering a payment that cannot load (ApiHealth circuit). */
        if (ApiHealth::isCircuitOpen()) {
            DebugLogger::logEvent(
                '[PAYWALL]',
                'paymentIsAvailable: ComfinoPay API unreachable, payment option withdrawn.'
            );

            return false;
        }

        if ($order === null && ($cart === null || !did_action('wp_loaded'))) {
            return true;
        }

        try {
            $shopCart = self::getCheckoutShopCart($cart, $order);
            $allowedProductTypes = SettingsManager::getAllowedProductTypes(
                ProductTypesListTypeEnum::LIST_TYPE_PAYWALL,
                $shopCart
            );
        } catch (\InvalidArgumentException $e) {
            // Expected cart validation outcome (e.g. negative cart total) - hide the payment method, report nothing.
            DebugLogger::logEvent('[PAYWALL]', 'paymentIsAvailable: cart validation failed.', ['error_message' => $e->getMessage()]);

            return false;
        } catch (\Throwable $e) {
            FrontendManager::processError('Shop cart creation error', $e, null, null, null, '[ERROR]', OperationContext::PaymentProcessing);

            return false;
        }

        $paymentIsAvailable = ($allowedProductTypes !== []);

        DebugLogger::logEvent(
            '[PAYWALL]',
            sprintf('paymentIsAvailable: (paywall iframe is %s)', $paymentIsAvailable ? 'visible' : 'invisible'),
            [
                '$paymentIsAvailable' => $paymentIsAvailable,
                '$allowedProductTypes' => $allowedProductTypes,
                '$cartTotalValue' => $shopCart->getTotalValue(),
            ]
        );

        return $paymentIsAvailable;
    }

    /**
     * The ComfinoPay cart of a checkout: built from the order when one is paid (order-pay page, payment of an existing
     * order), else from the session cart.
     *
     * @throws \InvalidArgumentException If the total is negative
     */
    public static function getCheckoutShopCart(?\WC_Cart $cart, ?\WC_Order $order = null): Cart
    {
        if ($order !== null) {
            return OrderManager::getShopCartFromOrder($order);
        }

        if ($cart === null) {
            throw new \InvalidArgumentException('No cart.');
        }

        return OrderManager::getShopCart($cart);
    }

    /**
     * The order paid on the order-pay page (`/checkout/order-pay/{id}/?key=…`), checked as WooCommerce does: the order
     * exists, the order key of the URL matches and the order still needs payment. Null on any other page.
     */
    public static function getOrderPayOrder(): ?\WC_Order
    {
        if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay')) {
            return null;
        }

        $orderId = absint(get_query_var('order-pay'));
        $orderKey = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

        if ($orderId <= 0 || $orderKey === '') {
            return null;
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof \WC_Order || !hash_equals((string) $order->get_order_key(), $orderKey) ||
            !$order->needs_payment()
        ) {
            return null;
        }

        return $order;
    }

    /**
     * Whether the current request pays an existing order (order-pay form POST or the order-pay page): the session cart
     * has nothing to do with it and must be left alone.
     */
    public static function isOrderPayRequest(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the nonce of its pay form.
        if (isset($_POST['woocommerce_pay'])) {
            return true;
        }

        return function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay');
    }

    public static function getVarPath(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'var';
    }

    public static function getCacheRootPath(): string
    {
        return self::getVarPath();
    }

    public static function getCachePath(): string
    {
        return CacheManager::getCacheFullPath();
    }

    public static function getPluginDirectory(): string
    {
        return self::$pluginDirectory;
    }

    public static function setPluginDirectory(string $pluginDirectory): void
    {
        self::$pluginDirectory = $pluginDirectory;
    }

    public static function getPluginFile(): string
    {
        return self::$pluginFile;
    }

    public static function setPluginFile(string $pluginFile): void
    {
        self::$pluginFile = $pluginFile;
    }

    public static function getShopDomain(): string
    {
        $shopDomain = !empty($shopLink = self::getShopLink()) ? wp_parse_url($shopLink, PHP_URL_HOST) : '';

        if (!empty($shopDomain)) {
            $shopPort = wp_parse_url($shopLink, PHP_URL_PORT);

            if (!empty($shopPort) && $shopPort !== 80) {
                $shopDomain .= ":$shopPort";
            }
        }

        return $shopDomain;
    }

    public static function getShopUrl(bool $withoutScheme = false): string
    {
        if (empty($shopLink = self::getShopLink())) {
            return '';
        }

        $urlParts = wp_parse_url($shopLink);

        return (!$withoutScheme ? $urlParts['scheme'] . '://' : '') . $urlParts['host'] . (isset($urlParts['port']) ? ':' . $urlParts['port'] : '');
    }

    public static function getShopLanguage(): string
    {
        return substr(get_bloginfo('language'), 0, 2);
    }

    public static function getShopCurrency(): string
    {
        return get_woocommerce_currency();
    }

    public static function getCurrentUrl(): string
    {
        return sanitize_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
    }

    /**
     * Path of the current request without the query string, for log and error messages: the query can carry an order
     * key (`key=wc_order_…`, guest access to the order) or other personal data.
     */
    public static function getCurrentPath(): string
    {
        return is_string($path = wp_parse_url(self::getCurrentUrl(), PHP_URL_PATH)) ? $path : '';
    }

    /**
     * Checks the environment compatibility with ComfinoPay plugin requirements.
     * Returns a string with the first incompatibility found or false if the environment has no problems.
     *
     * @return string|bool
     */
    public static function getEnvironmentWarning(bool $duringActivation = false)
    {
        if (PHP_VERSION_ID < self::MIN_PHP_VERSION_ID) {
            return $duringActivation
                ? sprintf(
                    /* translators: 1: Minimum required PHP version 2: Current PHP version */
                    __('The plugin could not be activated. The minimum PHP version required for ComfinoPay is %1$s. You are running %2$s.', 'comfino-payment-gateway'),
                    self::MIN_PHP_VERSION,
                    PHP_VERSION
                )
                : sprintf(
                    /* translators: 1: Minimum required PHP version 2: Current PHP version */
                    __('The ComfinoPay plugin has been deactivated. The minimum PHP version required for ComfinoPay is %1$s. You are running %2$s.', 'comfino-payment-gateway'),
                    self::MIN_PHP_VERSION,
                    PHP_VERSION
                );
        }

        if (!defined('WC_VERSION')) {
            return $duringActivation
                ? __('The plugin could not be activated. WooCommerce needs to be activated.', 'comfino-payment-gateway')
                : __('The ComfinoPay plugin has been deactivated. WooCommerce needs to be activated.', 'comfino-payment-gateway');
        }

        if (version_compare(WC_VERSION, self::MIN_WC_VERSION, '<')) {
            return $duringActivation
                ? sprintf(
                    /* translators: 1: Minimum required WooCommerce version 2: Current WooCommerce version */
                    __('The plugin could not be activated. The minimum WooCommerce version required for ComfinoPay is %1$s. You are running %2$s.', 'comfino-payment-gateway'),
                    self::MIN_WC_VERSION,
                    WC_VERSION
                )
                : sprintf(
                    /* translators: 1: Minimum required WooCommerce version 2: Current WooCommerce version */
                    __('The ComfinoPay plugin has been deactivated. The minimum WooCommerce version required for ComfinoPay is %1$s. You are running %2$s.', 'comfino-payment-gateway'),
                    self::MIN_WC_VERSION,
                    WC_VERSION
                );
        }

        if (!extension_loaded('curl')) {
            return $duringActivation
                ? __('The plugin could not be activated. It requires PHP cURL extension which is not installed. More details: https://www.php.net/manual/en/book.curl.php', 'comfino-payment-gateway')
                : __('The ComfinoPay plugin has been deactivated. It requires PHP cURL extension which is not installed. More details: https://www.php.net/manual/en/book.curl.php', 'comfino-payment-gateway');
        }

        if (!extension_loaded('mbstring')) {
            return $duringActivation
                ? __('The plugin could not be activated. It requires PHP mbstring extension which is not installed. More details: https://www.php.net/manual/en/book.mbstring.php', 'comfino-payment-gateway')
                : __('The ComfinoPay plugin has been deactivated. It requires PHP mbstring extension which is not installed. More details: https://www.php.net/manual/en/book.mbstring.php', 'comfino-payment-gateway');
        }

        return false;
    }

    /**
     * Resets plugin to initial state without uninstalling.
     *
     * This method:
     * - Repairs missing configuration options.
     * - Clears configuration and frontend cache.
     *
     * @return array Reset operation statistics
     */
    public static function reset(): array
    {
        ErrorLogger::init();

        $resultStats = [
            'config_repaired' => 0,
            'config_failed' => 0,
            'operations' => [],
        ];

        // 1. Repair missing configuration options.
        try {
            $repairStats = ConfigManager::repairMissingConfigurationOptions();

            $resultStats['config_repaired'] = $repairStats['repaired'];
            $resultStats['config_failed'] = $repairStats['failed'];
            $resultStats['operations'][] = [
                'name' => 'configuration_repair',
                'success' => $repairStats['failed'] === 0,
                'details' => $repairStats,
            ];
        } catch (\Throwable $e) {
            $resultStats['operations'][] = [
                'name' => 'configuration_repair',
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }

        // 2. Clear configuration and frontend cache.
        CacheManager::getCachePool()->clear();

        // 3. Create the request queue table if it is missing (interrupted upgrade, files replaced by hand).
        $resultStats['operations'][] = [
            'name' => 'queue_table_created',
            'success' => QueueBootstrap::ensureTable(true),
        ];

        return $resultStats;
    }

    public static function updateUpgradeLog(string $logContents): void
    {
        self::appendLog(self::UPGRADE_LOG_FILENAME, $logContents);
    }

    public static function readUpgradeLog(): string
    {
        return self::readLog(self::UPGRADE_LOG_FILENAME);
    }

    public static function readInstallLog(): string
    {
        return self::readLog(self::INSTALL_LOG_FILENAME);
    }

    public static function readUninstallLog(): string
    {
        return self::readLog(self::UNINSTALL_LOG_FILENAME);
    }

    /**
     * Reports a storefront rendering failure through FrontendManager::processError(). When that class can't be used
     * (files of different releases), writes to the PHP error log instead, at most once an hour.
     */
    private static function reportRenderingError(string $errorPrefix, \Throwable $e): void
    {
        $errorHandler = self::$renderingErrorHandler;

        if (class_exists($errorHandler)) {
            try {
                $errorHandler::processError(
                    $errorPrefix,
                    $e,
                    null,
                    null,
                    null,
                    '[WIDGET]',
                    OperationContext::WidgetRendering
                );

                return;
            } catch (\Throwable $reportingError) {
                // Fall back to the PHP error log.
            }
        }

        if (get_transient(self::RENDERING_ERROR_LOG_TRANSIENT) !== false) {
            return;
        }

        set_transient(self::RENDERING_ERROR_LOG_TRANSIENT, time(), self::RENDERING_ERROR_LOG_INTERVAL);

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log(sprintf(
            'ComfinoPay: %s: %s: %s in %s:%d',
            $errorPrefix,
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
    }

    private static function createInstallLog(string $logContents): void
    {
        self::writeLog(self::INSTALL_LOG_FILENAME, $logContents);
    }

    private static function readLog(string $fileName): string
    {
        $logPath = FileUtils::buildPathFromComponents([self::getVarPath(), 'log', $fileName]);

        if (FileUtils::isReadable($logPath)) {
            return FileUtils::read($logPath);
        }

        return '';
    }

    private static function writeLog(string $fileName, string $logContents): void
    {
        $logPath = FileUtils::buildPathFromComponents([self::getVarPath(), 'log', $fileName]);

        if (FileUtils::isWritable(dirname($logPath))) {
            FileUtils::write($logPath, gmdate('Y-m-d H:i:s') . "\n$logContents");
        }
    }

    private static function appendLog(string $fileName, string $logContents): void
    {
        $logPath = FileUtils::buildPathFromComponents([self::getVarPath(), 'log', $fileName]);

        // Check if file is writable (if exists) or if directory is writable (to create new file).
        if (FileUtils::isWritable($logPath) || (!FileUtils::exists($logPath) && FileUtils::isWritable(dirname($logPath)))) {
            FileUtils::append($logPath, gmdate('Y-m-d H:i:s') . "\n$logContents");

            if ($fileName === self::UPGRADE_LOG_FILENAME && ($logSize = filesize($logPath)) !== false && $logSize > self::UPGRADE_LOG_MAX_SIZE) {
                // Keep the newest part only, starting at a line boundary.
                $logTail = substr(FileUtils::read($logPath), -self::UPGRADE_LOG_MAX_SIZE);
                $logTail = ($newLinePos = strpos($logTail, "\n")) !== false ? substr($logTail, $newLinePos + 1) : $logTail;

                FileUtils::write($logPath, $logTail);
            }
        }
    }

    /**
     * Recursively deletes the contents of a directory, keeping the listed top-level files (directory protection).
     *
     * @param string[] $keepFiles
     */
    private static function deleteDirectoryContents(string $directory, array $keepFiles = []): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $keepFiles, true)) {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path) && !is_link($path)) {
                self::deleteDirectoryContents($path);

                rmdir($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
            } else {
                wp_delete_file($path);
            }
        }
    }

    private static function getShopLink(): string
    {
        global $wp_rewrite;

        if (isset($wp_rewrite)) {
            return wc_get_page_permalink('shop');
        }

        if (isset($_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_HOST'])) {
            return sanitize_url(wp_unslash($_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST']));
        }

        return sanitize_url(wp_unslash($_SERVER['HTTP_REFERER'] ?? ''));
    }

    /**
     * Initializes default configuration values on first plugin activation.
     */
    private static function initDefaultConfiguration(): array
    {
        $resultStats = ['operations' => []];

        $storageAdapter = new StorageAdapter();
        $optionKey = $storageAdapter->get_option_key();

        // Check if configuration already exists.
        if (get_option($optionKey) !== false) {
            $resultStats['operations'][] = [
                'name' => 'configuration_exists',
                'success' => true,
                'note' => 'Configuration already exists.',
            ];

            return $resultStats;
        }

        // Persist default configuration values to database.
        $defaultValues = ConfigManager::getDefaultConfigurationValues();
        $configurationData = [];

        foreach ($defaultValues as $optionName => $defaultValue) {
            if (array_key_exists($optionName, ConfigManager::CONFIG_OPTIONS_MAP)) {
                $internalName = ConfigManager::CONFIG_OPTIONS_MAP[$optionName];

                // Convert boolean values to WooCommerce format ('yes'/'no').
                if (is_bool($defaultValue)) {
                    $defaultValue = $defaultValue ? 'yes' : 'no';
                }

                $configurationData[$internalName] = $defaultValue;
            }
        }

        if (update_option($optionKey, $configurationData)) {
            $resultStats['operations'][] = [
                'name' => 'init_configuration_options',
                'success' => true,
                'options_count' => count($configurationData),
            ];
        } else {
            $resultStats['operations'][] = [
                'name' => 'init_configuration_options',
                'success' => false,
            ];
        }

        return $resultStats;
    }
}
