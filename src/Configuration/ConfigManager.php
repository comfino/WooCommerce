<?php

namespace Comfino\Configuration;

use Comfino\Api\ApiClient;
use Comfino\CategoryTree\BuildStrategy;
use Comfino\Common\Backend\Cache\ItemTypeEnum;
use Comfino\Common\Backend\Configuration\StorageAdapterInterface;
use Comfino\Common\Backend\ConfigurationManager;
use Comfino\Common\Frontend\FrontendHelper;
use Comfino\Common\Shop\Order\StatusManager;
use Comfino\Common\Shop\Product\CategoryTree;
use Comfino\DebugLogger;
use Comfino\Extended\Api\Serializer\Json as JsonSerializer;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;
use Comfino\Main;
use Comfino\Order\OrderManager;
use Comfino\Order\ShopStatusManager;
use Comfino\PaymentGateway;
use Comfino\PluginShared\CacheManager;
use Comfino\View\FrontendManager;

if (!defined('ABSPATH')) {
    exit;
}

final class ConfigManager
{
    public const CONFIG_OPTIONS_MAP = [
        'COMFINO_ENABLED' => 'enabled',
        'COMFINO_API_KEY' => 'production_key',
        'COMFINO_PAYMENT_TEXT_ENABLED' => 'payment_text_enabled',
        'COMFINO_PAYMENT_TEXT' => 'payment_text',
        'COMFINO_CHECKOUT_PRODUCT_TYPES' => 'checkout_product_types',
        'COMFINO_CHECKOUT_PRODUCT_TYPES_ORDER' => 'checkout_product_types_order',
        'COMFINO_MINIMAL_CART_AMOUNT' => 'min_cart_amount',
        'COMFINO_CART_VALUE_LIMITS_CONFIG' => 'cart_value_limits_config',
        'COMFINO_USE_ORDER_REFERENCE' => 'use_order_reference',
        'COMFINO_IS_SANDBOX' => 'sandbox_mode',
        'COMFINO_DEBUG' => 'debug_mode',
        'COMFINO_SERVICE_MODE' => 'service_mode',
        'COMFINO_DEV_ENV_VARS' => 'dev_env_vars',
        'COMFINO_SANDBOX_API_KEY' => 'sandbox_key',
        'COMFINO_PRODUCT_CATEGORY_FILTERS' => 'product_category_filters',
        'COMFINO_PRODUCT_ID_FILTER' => 'product_id_filter',
        'COMFINO_ALLOWED_PRODUCTS_CONFIG' => 'allowed_products_config',
        'COMFINO_ALLOWED_PRODUCTS_CONFIG_ENABLED' => 'allowed_products_config_enabled',
        'COMFINO_CAT_FILTER_AVAIL_PROD_TYPES' => 'cat_filter_avail_prod_types',
        'COMFINO_ALLOWED_PRODUCTS_CONFIG_FORBIDDEN_PROD_TYPES' => 'allowed_products_config_forbidden_prod_types',
        'COMFINO_PAYWALL_DIRECT_REDIRECT' => 'paywall_direct_redirect',
        'COMFINO_PAYWALL_TRACKING_CONSENT' => 'paywall_tracking_consent',
        'COMFINO_TRACKING_CONSENT_CONTROL' => 'tracking_consent_control',
        'COMFINO_PAYWALL_CUSTOM_CSS_URL' => 'paywall_custom_css_url',
        'COMFINO_WIDGET_ENABLED' => 'widget_enabled',
        'COMFINO_WIDGET_KEY' => 'widget_key',
        'COMFINO_WIDGET_PRICE_SELECTOR' => 'widget_price_selector',
        'COMFINO_WIDGET_PRICE_ATTRIBUTE' => 'widget_price_attribute',
        'COMFINO_WIDGET_TARGET_SELECTOR' => 'widget_target_selector',
        'COMFINO_WIDGET_PRICE_OBSERVER_SELECTOR' => 'widget_price_observer_selector',
        'COMFINO_WIDGET_PRICE_OBSERVER_LEVEL' => 'widget_price_observer_level',
        'COMFINO_WIDGET_TYPE' => 'widget_type',
        'COMFINO_WIDGET_OFFER_TYPES' => 'widget_offer_types',
        'COMFINO_WIDGET_EMBED_METHOD' => 'widget_embed_method',
        'COMFINO_WIDGET_SHOW_PROVIDER_LOGOS' => 'widget_show_provider_logos',
        'COMFINO_WIDGET_CUSTOM_BANNER_CSS_URL' => 'widget_custom_banner_css_url',
        'COMFINO_WIDGET_CUSTOM_CALCULATOR_CSS_URL' => 'widget_custom_calculator_css_url',
        'COMFINO_WIDGET_DISABLE_BANNER' => 'widget_disable_banner',
        'COMFINO_WIDGET_CALCULATOR_TRIGGER_SELECTOR' => 'widget_calculator_trigger_selector',
        'COMFINO_ABANDONED_CART_ENABLED' => 'abandoned_cart_enabled',
        'COMFINO_ABANDONED_PAYMENTS' => 'abandoned_payments',
        'COMFINO_IGNORED_STATUSES' => 'ignored_statuses',
        'COMFINO_FORBIDDEN_STATUSES' => 'forbidden_statuses',
        'COMFINO_STATUS_MAP' => 'status_map',
        'COMFINO_API_CONNECT_TIMEOUT' => 'api_connect_timeout',
        'COMFINO_API_TIMEOUT' => 'api_timeout',
        'COMFINO_API_CONNECT_NUM_ATTEMPTS' => 'api_connect_num_attempts',
        'COMFINO_ERROR_LOGGING_ACCESS_TOKEN' => 'error_logging_access_token',
        'COMFINO_ERROR_LOGGING_ACCESS_TOKEN_EXPIRES_AT' => 'error_logging_access_token_expires_at',
        'COMFINO_REMOTE_FLAGS' => 'remote_flags',
        'COMFINO_RETRY_QUEUE_ENABLED' => 'retry_queue_enabled',
        'COMFINO_RETRY_QUEUE_MAX_ATTEMPTS' => 'retry_queue_max_attempts',
        'COMFINO_RETRY_QUEUE_BATCH_SIZE' => 'retry_queue_batch_size',
        'COMFINO_RETRY_QUEUE_COOLDOWN' => 'retry_queue_cooldown',
        'COMFINO_RETRY_QUEUE_BASE_DELAY' => 'retry_queue_base_delay',
        'COMFINO_RETRY_QUEUE_MAX_DELAY' => 'retry_queue_max_delay',
        'COMFINO_API_QUEUE_CONNECT_TIMEOUT' => 'api_queue_connect_timeout',
        'COMFINO_API_QUEUE_TIMEOUT' => 'api_queue_timeout',
    ];

    public const CONFIG_OPTIONS = [
        'payment_settings' => [
            'COMFINO_ENABLED' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_API_KEY' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_PAYMENT_TEXT_ENABLED' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_PAYMENT_TEXT' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_CHECKOUT_PRODUCT_TYPES' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            'COMFINO_CHECKOUT_PRODUCT_TYPES_ORDER' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            'COMFINO_MINIMAL_CART_AMOUNT' => ConfigurationManager::OPT_VALUE_TYPE_FLOAT,
            'COMFINO_CART_VALUE_LIMITS_CONFIG' => ConfigurationManager::OPT_VALUE_TYPE_JSON,
            'COMFINO_USE_ORDER_REFERENCE' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_PAYWALL_DIRECT_REDIRECT' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_PAYWALL_TRACKING_CONSENT' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_TRACKING_CONSENT_CONTROL' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_PAYWALL_CUSTOM_CSS_URL' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
        ],
        'sale_settings' => [
            'COMFINO_ALLOWED_PRODUCTS_CONFIG'  => ConfigurationManager::OPT_VALUE_TYPE_JSON,
            'COMFINO_PRODUCT_CATEGORY_FILTERS' => ConfigurationManager::OPT_VALUE_TYPE_JSON,
            'COMFINO_PRODUCT_ID_FILTER'        => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
        ],
        'widget_settings' => [
            'COMFINO_WIDGET_ENABLED' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_WIDGET_KEY' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_PRICE_SELECTOR' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_PRICE_ATTRIBUTE' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_TARGET_SELECTOR' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_PRICE_OBSERVER_SELECTOR' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_PRICE_OBSERVER_LEVEL' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_WIDGET_TYPE' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_OFFER_TYPES' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            'COMFINO_WIDGET_EMBED_METHOD' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_SHOW_PROVIDER_LOGOS' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_WIDGET_CUSTOM_BANNER_CSS_URL' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_CUSTOM_CALCULATOR_CSS_URL' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_WIDGET_DISABLE_BANNER' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_WIDGET_CALCULATOR_TRIGGER_SELECTOR' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
        ],
        'abandoned_cart_settings' => [
            'COMFINO_ABANDONED_CART_ENABLED' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_ABANDONED_PAYMENTS' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
        ],
        'developer_settings' => [
            'COMFINO_IS_SANDBOX' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_SANDBOX_API_KEY' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_DEBUG' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_SERVICE_MODE' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_DEV_ENV_VARS' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
        ],
        'hidden_settings' => [
            'COMFINO_CAT_FILTER_AVAIL_PROD_TYPES' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            'COMFINO_ALLOWED_PRODUCTS_CONFIG_FORBIDDEN_PROD_TYPES' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            'COMFINO_ALLOWED_PRODUCTS_CONFIG_ENABLED' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_IGNORED_STATUSES' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            'COMFINO_FORBIDDEN_STATUSES' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            'COMFINO_STATUS_MAP' => ConfigurationManager::OPT_VALUE_TYPE_JSON,
            'COMFINO_API_CONNECT_TIMEOUT' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_API_TIMEOUT' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_API_CONNECT_NUM_ATTEMPTS' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_ERROR_LOGGING_ACCESS_TOKEN' => ConfigurationManager::OPT_VALUE_TYPE_STRING,
            'COMFINO_ERROR_LOGGING_ACCESS_TOKEN_EXPIRES_AT' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_REMOTE_FLAGS' => ConfigurationManager::OPT_VALUE_TYPE_STRING_ARRAY,
            // Outbound request queue: local only, never in ACCESSIBLE_CONFIG_OPTIONS (see getRetryQueueOptions()).
            'COMFINO_RETRY_QUEUE_ENABLED' => ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            'COMFINO_RETRY_QUEUE_MAX_ATTEMPTS' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_RETRY_QUEUE_BATCH_SIZE' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_RETRY_QUEUE_COOLDOWN' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_RETRY_QUEUE_BASE_DELAY' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_RETRY_QUEUE_MAX_DELAY' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_API_QUEUE_CONNECT_TIMEOUT' => ConfigurationManager::OPT_VALUE_TYPE_INT,
            'COMFINO_API_QUEUE_TIMEOUT' => ConfigurationManager::OPT_VALUE_TYPE_INT,
        ],
    ];

    /** Options of the outbound request queue: local only, never remotely writable. */
    public const RETRY_QUEUE_CONFIG_OPTIONS = [
        'COMFINO_RETRY_QUEUE_ENABLED',
        'COMFINO_RETRY_QUEUE_MAX_ATTEMPTS',
        'COMFINO_RETRY_QUEUE_BATCH_SIZE',
        'COMFINO_RETRY_QUEUE_COOLDOWN',
        'COMFINO_RETRY_QUEUE_BASE_DELAY',
        'COMFINO_RETRY_QUEUE_MAX_DELAY',
        'COMFINO_API_QUEUE_CONNECT_TIMEOUT',
        'COMFINO_API_QUEUE_TIMEOUT',
    ];

    public const ACCESSIBLE_CONFIG_OPTIONS = [
        'COMFINO_ENABLED',
        'COMFINO_PAYMENT_TEXT_ENABLED',
        'COMFINO_PAYMENT_TEXT',
        'COMFINO_CHECKOUT_PRODUCT_TYPES',
        'COMFINO_CHECKOUT_PRODUCT_TYPES_ORDER',
        'COMFINO_MINIMAL_CART_AMOUNT',
        'COMFINO_CART_VALUE_LIMITS_CONFIG',
        'COMFINO_USE_ORDER_REFERENCE',
        'COMFINO_PAYWALL_DIRECT_REDIRECT',
        'COMFINO_PAYWALL_CUSTOM_CSS_URL',
        'COMFINO_IS_SANDBOX',
        'COMFINO_DEBUG',
        'COMFINO_SERVICE_MODE',
        'COMFINO_ALLOWED_PRODUCTS_CONFIG',
        'COMFINO_ALLOWED_PRODUCTS_CONFIG_ENABLED',
        'COMFINO_PRODUCT_CATEGORY_FILTERS',
        'COMFINO_PRODUCT_ID_FILTER',
        'COMFINO_CAT_FILTER_AVAIL_PROD_TYPES',
        'COMFINO_ALLOWED_PRODUCTS_CONFIG_FORBIDDEN_PROD_TYPES',
        'COMFINO_WIDGET_ENABLED',
        'COMFINO_WIDGET_KEY',
        'COMFINO_WIDGET_PRICE_SELECTOR',
        'COMFINO_WIDGET_PRICE_ATTRIBUTE',
        'COMFINO_WIDGET_TARGET_SELECTOR',
        'COMFINO_WIDGET_PRICE_OBSERVER_SELECTOR',
        'COMFINO_WIDGET_PRICE_OBSERVER_LEVEL',
        'COMFINO_WIDGET_TYPE',
        'COMFINO_WIDGET_OFFER_TYPES',
        'COMFINO_WIDGET_EMBED_METHOD',
        'COMFINO_WIDGET_SHOW_PROVIDER_LOGOS',
        'COMFINO_WIDGET_CUSTOM_BANNER_CSS_URL',
        'COMFINO_WIDGET_CUSTOM_CALCULATOR_CSS_URL',
        'COMFINO_WIDGET_DISABLE_BANNER',
        'COMFINO_WIDGET_CALCULATOR_TRIGGER_SELECTOR',
        'COMFINO_ABANDONED_CART_ENABLED',
        'COMFINO_ABANDONED_PAYMENTS',
        'COMFINO_IGNORED_STATUSES',
        'COMFINO_FORBIDDEN_STATUSES',
        'COMFINO_STATUS_MAP',
        'COMFINO_API_CONNECT_TIMEOUT',
        'COMFINO_API_TIMEOUT',
        'COMFINO_API_CONNECT_NUM_ATTEMPTS',
        'COMFINO_DEV_ENV_VARS',
        'COMFINO_REMOTE_FLAGS',
    ];

    private const CONFIG_MANAGER_OPTIONS = 0;

    private const REMOTE_FLAGS_CACHE_KEY = 'remote_flag_attributes';
    // Daily fallback re-fetch for shops whose server rejects cache invalidation requests.
    private const REMOTE_FLAGS_MAX_TTL = 86400;
    private const REMOTE_FLAGS_FAILURE_TTL = 300;
    private const REMOTE_FLAG_NAME_PATTERN = '/^[A-Z0-9_]{1,64}$/';

    // Lines of the visitor's cart sent to the product page (promotion line), at most.
    private const WIDGET_CART_ITEMS_LIMIT = 50;

    private const ERROR_LOGGING_TOKEN_COOLDOWN_CACHE_KEY = 'error_logging_token_claim_cooldown';
    // Pause after a failed claim.
    private const ERROR_LOGGING_TOKEN_FAILURE_TTL = 300;
    // Pause after a successful claim of a token that expires within the refresh window.
    private const ERROR_LOGGING_TOKEN_SHORT_LIVED_TTL = 900;
    // A token expiring within this many seconds is refreshed.
    private const ERROR_LOGGING_TOKEN_REFRESH_WINDOW = 3600;

    /** @var ConfigurationManager */
    private static $configurationManager;
    /** @var StorageAdapterInterface */
    private static $storageAdapter;
    /** @var int[] */
    private static $availConfigOptions;

    public static function getInstance(): ConfigurationManager
    {
        if (self::$configurationManager === null) {
            self::$storageAdapter = new StorageAdapter();
            self::$configurationManager = ConfigurationManager::getInstance(
                self::getAvailableConfigOptions(),
                self::ACCESSIBLE_CONFIG_OPTIONS,
                self::CONFIG_MANAGER_OPTIONS,
                self::$storageAdapter,
                new JsonSerializer()
            );
        }

        return self::$configurationManager;
    }

    /**
     * @param string[]|null $selectedEnvFields
     *
     * @return string[]
     */
    public static function getEnvironmentInfo(?array $selectedEnvFields = null): array
    {
        global $wp_version;

        $envFields = [
            'plugin_version' => PaymentGateway::VERSION,
            'plugin_build_ts' => PaymentGateway::BUILD_TS,
            'shop_version' => WC_VERSION,
            'wordpress_version' => $wp_version,
            'php_version' => PHP_VERSION,
            'server_software' => sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'] ?? 'n/a')),
            'server_name' => sanitize_text_field(wp_unslash($_SERVER['SERVER_NAME'] ?? 'n/a')),
            'database_version' => self::getDatabaseVersion(),
        ];

        if (empty($selectedEnvFields)) {
            return $envFields;
        }

        $filteredEnvFields = [];

        foreach ($selectedEnvFields as $envField) {
            if (array_key_exists($envField, $envFields)) {
                $filteredEnvFields[$envField] = $envFields[$envField];
            }
        }

        return $filteredEnvFields;
    }

    /**
     * Database server version, or "n/a" when it can't be read. Called while rendering storefront pages, so it must
     * never throw: wpdb::db_version() raises a TypeError from mysqli_get_server_info() when the connection handle is
     * null.
     */
    private static function getDatabaseVersion(): string
    {
        global $wpdb;

        if (!is_object($wpdb) || !method_exists($wpdb, 'db_version')) {
            return 'n/a';
        }

        if ($wpdb instanceof \wpdb && empty($wpdb->dbh)) {
            return 'n/a';
        }

        try {
            $version = $wpdb->db_version();
        } catch (\Throwable $e) {
            return 'n/a';
        }

        return is_string($version) && $version !== '' ? $version : 'n/a';
    }

    /**
     * @return string[]
     */
    public static function getAllProductCategories(): ?array
    {
        static $categories = null;

        if ($categories === null) {
            $categories = [];
            $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name']);

            foreach ($terms as $term) {
                /** @var \WP_Term $term */
                $categories[$term->term_id] = $term->name;
            }
        }

        return $categories;
    }

    public static function getCategoriesTree(): CategoryTree
    {
        /** @var CategoryTree $categoriesTree */
        static $categoriesTree = null;

        if ($categoriesTree === null) {
            $categoriesTree = new CategoryTree(new BuildStrategy());
        }

        return $categoriesTree;
    }

    public static function getConfigurationValueByInternalName(string $optionName, $defaultValue = null)
    {
        if (($externalOptionName = self::getExternalOptionName($optionName)) === null) {
            return $defaultValue;
        }

        return self::getConfigurationValue($externalOptionName, $defaultValue);
    }

    public static function getConfigurationValue(string $optionName, $defaultValue = null)
    {
        if ($defaultValue === null && array_key_exists($optionName, self::CONFIG_OPTIONS_MAP) &&
            ($defaultValue = self::getDefaultValue(self::CONFIG_OPTIONS_MAP[$optionName])) !== null &&
            !is_array($defaultValue) && (self::getConfigurationValueType($optionName) & ConfigurationManager::OPT_VALUE_TYPE_ARRAY)
        ) {
            $defaultValue = array_map('trim', explode(',', $defaultValue));
        }

        return self::getInstance()->getConfigurationValue($optionName) ?? $defaultValue;
    }

    public static function getConfigurationValueType(string $optionName): int
    {
        return self::getAvailableConfigOptions()[$optionName] ?? ConfigurationManager::OPT_VALUE_TYPE_STRING;
    }

    public static function isEnabled(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_ENABLED') ?? false;
    }

    public static function isSandboxMode(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_IS_SANDBOX') ?? false;
    }

    public static function isWidgetEnabled(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_WIDGET_ENABLED') ?? false;
    }

    public static function isDebugMode(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_DEBUG') ?? false;
    }

    public static function isServiceMode(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_SERVICE_MODE') ?? false;
    }

    public static function useDevEnvVars(): bool
    {
        return getenv('COMFINO_DEV_ENV') === 'TRUE' && self::getInstance()->getConfigurationValue('COMFINO_DEV_ENV_VARS') ?? false;
    }

    public static function useUnminifiedScripts(): bool
    {
        return getenv('COMFINO_DEV_USE_UNMINIFIED_SCRIPTS') === 'TRUE';
    }

    public static function isAbandonedCartEnabled(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_ABANDONED_CART_ENABLED') ?? false;
    }

    public static function isOrderReferenceEnabled(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_USE_ORDER_REFERENCE') ?? false;
    }

    public static function isPaywallTrackingEnabled(): bool
    {
        return self::getInstance()->getConfigurationValue('COMFINO_PAYWALL_TRACKING_CONSENT') === true;
    }

    /**
     * Whether the ComfinoPay SDK shows shoppers its statistics consent control next to the widget and the payment
     * option. Only together with the paywall statistics; the control, its text and the stored decision belong to the SDK.
     */
    public static function isConsentControlEnabled(): bool
    {
        return self::isPaywallTrackingEnabled() &&
            self::getInstance()->getConfigurationValue('COMFINO_TRACKING_CONSENT_CONTROL') === true;
    }

    /**
     * @return string[]
     */
    /**
     * Whether order cancellations and error reports go through the outbound request queue. A value never stored
     * (before the 4.5.0 upgrade wrote the defaults) reads as the default, on.
     */
    public static function isRetryQueueEnabled(): bool
    {
        return (bool) self::getConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED');
    }

    /**
     * Queue settings, cast and clamped: stored values may be strings, and the queue constructor rejects out-of-range
     * ones.
     *
     * @return array{max_attempts: int, batch_size: int, cooldown: int, base_delay: int, max_delay: int}
     */
    public static function getRetryQueueOptions(): array
    {
        $baseDelay = self::getClampedInt('COMFINO_RETRY_QUEUE_BASE_DELAY', 0, 3600);

        return [
            'max_attempts' => self::getClampedInt('COMFINO_RETRY_QUEUE_MAX_ATTEMPTS', 1, 50),
            'batch_size' => self::getClampedInt('COMFINO_RETRY_QUEUE_BATCH_SIZE', 1, 100),
            'cooldown' => self::getClampedInt('COMFINO_RETRY_QUEUE_COOLDOWN', 0, 3600),
            'base_delay' => $baseDelay,
            'max_delay' => max($baseDelay, self::getClampedInt('COMFINO_RETRY_QUEUE_MAX_DELAY', 0, 86400)),
        ];
    }

    /**
     * Transport settings of the short-timeout client of queued requests: always one attempt (never 0, which the shared
     * client would turn into its default), the transfer timeout above the connect timeout.
     *
     * @return int[] [connect timeout, transfer timeout, connect attempts]
     */
    public static function getQueueTransportOptions(): array
    {
        $connectTimeout = self::getClampedInt('COMFINO_API_QUEUE_CONNECT_TIMEOUT', 1, ApiClient::MAX_CONNECT_TIMEOUT);
        $transferTimeout = max(
            $connectTimeout + 1,
            self::getClampedInt('COMFINO_API_QUEUE_TIMEOUT', 1, ApiClient::MAX_TRANSFER_TIMEOUT)
        );

        return [$connectTimeout, $transferTimeout, 1];
    }

    public static function getWidgetOfferTypes(): array
    {
        if (is_array($offerTypes = self::getConfigurationValue('COMFINO_WIDGET_OFFER_TYPES'))) {
            return $offerTypes;
        }

        $offerType = self::getConfigurationValue('COMFINO_WIDGET_OFFER_TYPE');

        return !empty($offerType) ? [$offerType] : [];
    }

    public static function getLogoApiHost(): string
    {
        return self::getApiHost(ApiClient::getInstance()->getApiHost());
    }

    /**
     * Returns the paywall logo auth hash as raw base64 (no URL-encoding). The value flows through
     * `comfinoSettings` / `comfino_data` into the JS SDK, which builds the logo URL via
     * URLSearchParams and percent-encodes the auth there. Returning a pre-encoded string would
     * double-encode `+` / `/` / `=` and invalidate the signature.
     */
    public static function getPaywallLogoAuthHash(): string
    {
        return FrontendHelper::getPaywallLogoAuthHashRaw(
            'WC',
            WC_VERSION,
            PaymentGateway::VERSION,
            ApiClient::getInstance()->getApiKey(),
            self::getWidgetKey(),
            PaymentGateway::BUILD_TS
        );
    }

    /**
     * Returns the checkout payment method item label sent to the frontend SDK: either the merchant's custom text
     * (COMFINO_PAYMENT_TEXT) when COMFINO_PAYMENT_TEXT_ENABLED is on, or the list of selected financial product
     * type codes (COMFINO_CHECKOUT_PRODUCT_TYPES) so the SDK renders its own localized label/names for them.
     *
     * @return string|string[]|null
     */
    public static function getPaymentMethodLabel()
    {
        if (self::getConfigurationValue('COMFINO_PAYMENT_TEXT_ENABLED')) {
            return self::getConfigurationValue('COMFINO_PAYMENT_TEXT') ?: null;
        }

        $productTypes = self::getConfigurationValue('COMFINO_CHECKOUT_PRODUCT_TYPES');

        return !empty($productTypes) ? array_values($productTypes) : null;
    }

    public static function getApiHost(?string $apiHost = null): ?string
    {
        if (self::useDevEnvVars() && getenv('COMFINO_DEV_API_HOST')) {
            return getenv('COMFINO_DEV_API_HOST');
        }

        return $apiHost;
    }

    public static function getApiKey(): ?string
    {
        return self::isSandboxMode()
            ? self::getInstance()->getConfigurationValue('COMFINO_SANDBOX_API_KEY')
            : self::getInstance()->getConfigurationValue('COMFINO_API_KEY');
    }

    public static function getWidgetKey(): ?string
    {
        return self::getInstance()->getConfigurationValue('COMFINO_WIDGET_KEY');
    }

    public static function getErrorLoggingAccessToken(): string
    {
        return (string) (self::getInstance()->getConfigurationValue('COMFINO_ERROR_LOGGING_ACCESS_TOKEN') ?? '');
    }

    public static function getErrorLoggingAccessTokenExpiresAt(): int
    {
        return (int) (self::getInstance()->getConfigurationValue('COMFINO_ERROR_LOGGING_ACCESS_TOKEN_EXPIRES_AT') ?? 0);
    }

    public static function refreshErrorLoggingTokenIfNeeded(): void
    {
        if (empty(self::getApiKey())) {
            return;
        }

        if (self::getErrorLoggingAccessToken() !== '' && self::getErrorLoggingAccessTokenExpiresAt() > time() + self::ERROR_LOGGING_TOKEN_REFRESH_WINDOW) {
            return;
        }

        if (CacheManager::get(self::ERROR_LOGGING_TOKEN_COOLDOWN_CACHE_KEY) !== null) {
            // A claim failed, or issued a token that is already due again - don't claim on every request.
            return;
        }

        try {
            $response = ApiClient::getInstance()->claimErrorLoggingToken();

            // The shared API client swallows request errors and returns null, so null is a failed claim, not "nothing to do".
            $expiresAt = $response !== null ? strtotime($response->expiresAt) : false;

            if ($response === null || $expiresAt === false) {
                DebugLogger::logEvent(
                    '[ERROR_LOGGING_TOKEN]',
                    'Token claim failed',
                    ['error_message' => $response === null ? 'No response.' : 'Unparsable token expiry.']
                );

                CacheManager::set(self::ERROR_LOGGING_TOKEN_COOLDOWN_CACHE_KEY, time(), self::ERROR_LOGGING_TOKEN_FAILURE_TTL);

                return;
            }

            self::updateConfigurationValue('COMFINO_ERROR_LOGGING_ACCESS_TOKEN', $response->accessToken);
            self::updateConfigurationValue('COMFINO_ERROR_LOGGING_ACCESS_TOKEN_EXPIRES_AT', $expiresAt);
            self::updateRemoteFlagsIfChanged($response->getHeader('Comfino-Flags', ''));

            // A token issued with a lifetime within the refresh window is due again at once; wait before claiming another.
            if ($expiresAt <= time() + self::ERROR_LOGGING_TOKEN_REFRESH_WINDOW) {
                CacheManager::set(self::ERROR_LOGGING_TOKEN_COOLDOWN_CACHE_KEY, time(), self::ERROR_LOGGING_TOKEN_SHORT_LIVED_TTL);
            }
        } catch (\Throwable $e) {
            // Error logging token claim is best-effort: back off for a few minutes and keep a local debug record only.
            DebugLogger::logEvent('[ERROR_LOGGING_TOKEN]', 'Token claim error', ['error_message' => $e->getMessage()]);

            CacheManager::set(self::ERROR_LOGGING_TOKEN_COOLDOWN_CACHE_KEY, time(), self::ERROR_LOGGING_TOKEN_FAILURE_TTL);
        }
    }

    /**
     * @return string[]
     */
    public static function getRemoteFlags(): array
    {
        if (!is_array($remoteFlags = self::getConfigurationValue('COMFINO_REMOTE_FLAGS'))) {
            return [];
        }

        return $remoteFlags;
    }

    /**
     * Flag attributes from the user settings API (the PROMO entry included), cached under the "remote_flags" tag so
     * they can be invalidated when the shop's promotion or flags change. Fetched lazily, on a cache miss, when a
     * checkout config is built.
     *
     * @return array<string, mixed>
     */
    public static function getRemoteFlagAttributes(): array
    {
        if (empty(self::getApiKey())) {
            return [];
        }

        if (is_array($flagAttributes = CacheManager::get(self::REMOTE_FLAGS_CACHE_KEY))) {
            return $flagAttributes;
        }

        try {
            $userSettings = ApiClient::getInstance()->getUserSettings();
            $flagAttributes = self::sanitizeRemoteFlagAttributes($userSettings->flags);
            $cacheTtl = (int) $userSettings->getHeader('Comfino-Cache-TTL', '0');
            // The API-provided cache TTL can only shorten the daily re-fetch, never lengthen it.
            $cacheTtl = $cacheTtl > 0 ? min($cacheTtl, self::REMOTE_FLAGS_MAX_TTL) : self::REMOTE_FLAGS_MAX_TTL;

            if (empty(self::getRemoteFlags()) && !empty($flagNames = array_diff(array_keys($flagAttributes), ['PROMO']))) {
                // Seed the name list right after an upgrade, before the first remote configuration update or token claim.
                self::updateConfigurationValue('COMFINO_REMOTE_FLAGS', array_values($flagNames));
            }
        } catch (\Throwable $e) {
            // Fail closed and back off: no promotion hint rather than a stale one, no API call on every checkout.
            DebugLogger::logEvent('[REMOTE_FLAGS]', 'Flag attributes fetch error', ['error_message' => $e->getMessage()]);

            $flagAttributes = [];
            $cacheTtl = self::REMOTE_FLAGS_FAILURE_TTL;
        }

        // CacheManager::set() swallows cache write errors, so a broken cache never breaks checkout.
        CacheManager::set(self::REMOTE_FLAGS_CACHE_KEY, $flagAttributes, $cacheTtl, [ItemTypeEnum::REMOTE_FLAGS]);

        return $flagAttributes;
    }

    /**
     * Keeps entries under well-formed flag names whose values are encodable as JSON. Values are opaque to the plugin
     * (the API owns their structure, the SDK interprets them), so they pass through unchanged.
     *
     * @param mixed $flags
     *
     * @return array<string, mixed>
     */
    public static function sanitizeRemoteFlagAttributes($flags): array
    {
        if (!is_array($flags)) {
            return [];
        }

        return array_filter(
            $flags,
            static function ($attributes, $flagName): bool {
                return is_string($flagName) && preg_match(self::REMOTE_FLAG_NAME_PATTERN, $flagName) === 1 &&
                    wp_json_encode($attributes) !== false;
            },
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Flag attributes for the checkout bootstrap config (both checkout paths), forwarded to the SDK as received, raw
     * PROMO included. The SDK reads PROMO directly and decides whether to show anything.
     *
     * @return array<string, mixed>
     */
    public static function getCheckoutFlagAttributes(): array
    {
        return self::getRemoteFlagAttributes();
    }

    /**
     * Priority order of financial product type codes for the checkout payment label: preselection and the checkboxes
     * list both follow it. Stored as a plain configuration value (not hardcoded) so ComfinoPay can update it remotely via
     * the /configuration endpoint without a plugin code change or upgrade.
     *
     * @return string[]
     */
    public static function getCheckoutProductTypesOrder(): array
    {
        if (!is_array($order = self::getConfigurationValue('COMFINO_CHECKOUT_PRODUCT_TYPES_ORDER'))) {
            return [];
        }

        return $order;
    }

    private static function updateRemoteFlagsIfChanged(string $flagsHeaderValue): bool
    {
        $remoteFlags = array_values(array_unique(array_filter(array_map('trim', explode(',', $flagsHeaderValue)))));

        sort($remoteFlags);

        $storedFlags = self::getRemoteFlags();

        sort($storedFlags);

        if ($remoteFlags === $storedFlags) {
            return false;
        }

        self::updateConfigurationValue('COMFINO_REMOTE_FLAGS', $remoteFlags);

        return true;
    }

    /**
     * @return string[]
     */
    public static function getIgnoredStatuses(): array
    {
        if (!is_array($ignoredStatuses = self::getConfigurationValue('COMFINO_IGNORED_STATUSES'))) {
            return StatusManager::DEFAULT_IGNORED_STATUSES;
        }

        // The option is remotely writable: unknown status names are dropped on read too.
        return RemoteValueValidator::filterStatusList($ignoredStatuses);
    }

    /**
     * @return string[]
     */
    public static function getForbiddenStatuses(): array
    {
        if (!is_array($forbiddenStatuses = self::getConfigurationValue('COMFINO_FORBIDDEN_STATUSES'))) {
            return StatusManager::DEFAULT_FORBIDDEN_STATUSES;
        }

        return RemoteValueValidator::filterStatusList($forbiddenStatuses);
    }

    /**
     * @return string[]
     */
    public static function getStatusMap(): array
    {
        if (!is_array($statusMap = self::getConfigurationValue('COMFINO_STATUS_MAP'))) {
            return ShopStatusManager::DEFAULT_STATUS_MAP;
        }

        // The option is remotely writable: entries with an unknown ComfinoPay or order status are dropped on read too.
        if (empty($filteredStatusMap = RemoteValueValidator::filterStatusMap($statusMap)) && !empty($statusMap)) {
            return ShopStatusManager::DEFAULT_STATUS_MAP;
        }

        return $filteredStatusMap;
    }

    /**
     * Custom CSS URL option value, validated on read (the CSS URL options are remotely writable).
     */
    public static function getCustomCssUrl(string $optionName): ?string
    {
        return RemoteValueValidator::getValidCssUrl(self::getConfigurationValue($optionName));
    }

    public static function initConfigurationValues(array $configurationOptions): void
    {
        self::updateConfiguration(
            array_filter(
                $configurationOptions,
                static function ($optionName) { return self::getConfigurationValue($optionName) === null; },
                ARRAY_FILTER_USE_KEY
            ),
            false
        );
    }

    /**
     * Repairs missing configuration options by adding them with default values.
     * Does not overwrite existing options - only creates missing ones.
     *
     * @return array Statistics about the repair operation with keys:
     *               - 'checked': Total number of options checked.
     *               - 'missing': Number of missing options found.
     *               - 'repaired': Number of options successfully repaired.
     *               - 'failed': Number of options that failed to repair.
     *               - 'options_repaired': Array of option names that were repaired.
     *               - 'options_failed': Array of option names that failed to repair
     */
    public static function repairMissingConfigurationOptions(): array
    {
        $resultStats = [
            'checked' => 0,
            'missing' => 0,
            'repaired' => 0,
            'failed' => 0,
            'options_repaired' => [],
            'options_failed' => [],
        ];

        $defaultValues = self::getDefaultConfigurationValues();
        $optionsToInit = [];

        foreach ($defaultValues as $optName => $optValue) {
            $resultStats['checked']++;

            if (self::getConfigurationValue($optName) === null) {
                $resultStats['missing']++;
                $optionsToInit[$optName] = $optValue;
            }
        }

        try {
            self::updateConfiguration($optionsToInit, false);

            $resultStats['repaired'] = count($optionsToInit);
            $resultStats['options_repaired'] = array_merge($resultStats['options_repaired'], array_keys($optionsToInit));
        } catch (\Throwable $e) {
            $resultStats['failed'] = count($optionsToInit);
            $resultStats['options_failed'] = array_merge($resultStats['options_failed'], array_keys($optionsToInit));
        }

        return $resultStats;
    }

    public static function updateConfigurationValue(string $optionName, $optionValue): void
    {
        self::getInstance()->setConfigurationValue($optionName, $optionValue);
        self::getInstance()->persist();
    }

    public static function updateConfiguration(array $configurationOptions, $onlyAccessibleOptions = true): void
    {
        if ($onlyAccessibleOptions) {
            self::getInstance()->updateConfigurationOptions($configurationOptions);
        } else {
            self::getInstance()->setConfigurationValues($configurationOptions);
        }

        self::getInstance()->persist();
    }

    public static function deleteConfigurationValues(): bool
    {
        return delete_option(self::getStorageAdapter()->get_option_key());
    }

    public static function getSdkScriptUrl(): string
    {
        return self::resolveSdkScriptUrl('comfino-sdk.min.js', 'COMFINO_DEV_SDK_SCRIPT_URL');
    }

    public static function getCheckoutScriptUrl(): string
    {
        if (self::useDevEnvVars() && getenv('COMFINO_DEV_CHECKOUT_SCRIPT_URL')) {
            return sanitize_url(wp_unslash(getenv('COMFINO_DEV_CHECKOUT_SCRIPT_URL')));
        }

        $fileName = (self::useDevEnvVars() && self::useUnminifiedScripts())
            ? 'comfino-woocommerce.js'
            : 'comfino-woocommerce.min.js';

        return sanitize_url(wp_unslash(FrontendManager::getSdkCdnBaseUrl() . "/checkout/v1/$fileName"));
    }

    /**
     * CDN URL of the WooCommerce product-page widget script served from the SDK host at /product/v1/.
     * The product-page sibling of getCheckoutScriptUrl(): the classic-IIFE script reads the
     * `#comfino-widget-config` JSON block and calls sdk.bootstrapWidget().
     */
    public static function getProductWidgetScriptUrl(): string
    {
        $fileName = (self::useDevEnvVars() && self::useUnminifiedScripts())
            ? 'comfino-woocommerce-widget.js'
            : 'comfino-woocommerce-widget.min.js';

        return sanitize_url(wp_unslash(FrontendManager::getSdkCdnBaseUrl() . "/product/v1/$fileName"));
    }

    public static function getBlocksCheckoutScriptUrl(): string
    {
        if (self::useDevEnvVars() && getenv('COMFINO_DEV_BLOCKS_SCRIPT_URL')) {
            return sanitize_url(wp_unslash(getenv('COMFINO_DEV_BLOCKS_SCRIPT_URL')));
        }

        $fileName = (self::useDevEnvVars() && self::useUnminifiedScripts())
            ? 'comfino-woocommerce-blocks.js'
            : 'comfino-woocommerce-blocks.min.js';

        return sanitize_url(wp_unslash(FrontendManager::getSdkCdnBaseUrl() . "/checkout/v1/$fileName"));
    }

    public static function getCheckoutCssUrl(): string
    {
        if (self::useDevEnvVars() && getenv('COMFINO_DEV_CHECKOUT_CSS_URL')) {
            return sanitize_url(wp_unslash(getenv('COMFINO_DEV_CHECKOUT_CSS_URL')));
        }

        return sanitize_url(wp_unslash(FrontendManager::getSdkCdnBaseUrl() . '/checkout/v1/css/comfino-item-gate-woocommerce.css'));
    }

    /**
     * CDN URL of the single, SDK-hosted ComfinoPay brand logo used as the default payment-tile placeholder across all
     * shop plugins/platforms. Rendered by the plugin as the tile's initial logo (get_icon() override for classic
     * checkout, the registered `label` node for Blocks); the SDK renderer adopts it and swaps its `src` at runtime
     * (to the auth-gated API ComfinoPay logo). Hosting it centrally on the SDK CDN keeps the asset controllable without
     * plugin updates.
     */
    public static function getDefaultLogoUrl(): string
    {
        if (self::useDevEnvVars() && getenv('COMFINO_DEV_DEFAULT_LOGO_URL')) {
            return sanitize_url(wp_unslash(getenv('COMFINO_DEV_DEFAULT_LOGO_URL')));
        }

        return sanitize_url(wp_unslash(FrontendManager::getSdkCdnBaseUrl() . '/images/comfino/comfino_logo.svg'));
    }

    /**
     * Compose the CDN URL of an SDK bundle served from /sdk/v1/ on sdk.comfino.pl. Resolution order:
     *   1. An explicit full-URL dev override ($devUrlEnvVar) wins outright.
     *   2. Otherwise, the host comes from FrontendManager::getSdkCdnBaseUrl() — so COMFINO_DEV_SDK_CDN_BASE_URL points
     *      the SDK at the local dev server.
     *
     * In both branches the .min suffix is dropped when COMFINO_DEV_USE_UNMINIFIED_SCRIPTS is on.
     */
    private static function resolveSdkScriptUrl(string $scriptFileName, string $devUrlEnvVar): string
    {
        $unminified = self::useDevEnvVars() && self::useUnminifiedScripts();

        if (self::useDevEnvVars() && getenv($devUrlEnvVar)) {
            $sdkScriptUrl = sanitize_url(wp_unslash(getenv($devUrlEnvVar)));

            if ($unminified) {
                $sdkScriptUrl = str_replace('.min.js', '.js', $sdkScriptUrl);
            }

            if ($sdkScriptUrl !== '') {
                return $sdkScriptUrl;
            }
        }

        if ($unminified) {
            $scriptFileName = str_replace('.min.js', '.js', $scriptFileName);
        }

        return sanitize_url(wp_unslash(FrontendManager::getSdkCdnBaseUrl() . "/sdk/v1/$scriptFileName"));
    }

    public static function getWidgetVariables(?int $productId = null): array
    {
        $productData = self::getProductData($productId);

        return [
            'PRODUCT_ID' => $productData['product_id'],
            'PRODUCT_PRICE' => $productData['price'],
            'PLATFORM' => 'woocommerce',
            'PLATFORM_NAME' => 'WooCommerce',
            'PLATFORM_VERSION' => WC_VERSION,
            'PLATFORM_DOMAIN' => Main::getShopDomain(),
            'PLUGIN_VERSION' => PaymentGateway::VERSION,
            'AVAILABLE_PRODUCT_TYPES' => $productData['available_product_types'],
            'PRODUCT_CART_DETAILS' => $productData['product_cart_details'],
            'LANGUAGE' => Main::getShopLanguage(),
            'CURRENCY' => Main::getShopCurrency(),
        ];
    }

    /**
     * Per-visitor values of the product widget. Kept out of getWidgetVariables(): the product page (and the widget
     * config in it) may be served from a full-page cache, so these are fetched per request from an uncached endpoint.
     *
     * @return array{trackId: string|null, loggingToken: string|null}
     */
    public static function getWidgetSessionValues(): array
    {
        try {
            $trackId = FrontendManager::getTrackId();
        } catch (\Throwable $e) {
            $trackId = null;
        }

        try {
            $loggingToken = FrontendManager::getLoggingToken();
        } catch (\Throwable $e) {
            $loggingToken = '';
        }

        return ['trackId' => $trackId ?: null, 'loggingToken' => $loggingToken ?: null];
    }

    /**
     * Visitor-variant product values of the widget (price, cart details, the financial product types available for
     * that price), for the uncached session endpoint. Read from the product ID of the request, never from the page
     * context. Only the language and currency for a product that is missing or not published.
     *
     * @return array<string, mixed> language, currency; price, productCartDetails, availableProductTypes when known
     */
    public static function getWidgetProductSessionValues(int $productId): array
    {
        $values = ['language' => Main::getShopLanguage(), 'currency' => Main::getShopCurrency()];

        if ($productId <= 0 || !(($product = wc_get_product($productId)) instanceof \WC_Product) ||
            (method_exists($product, 'get_status') && $product->get_status() !== 'publish')
        ) {
            return $values;
        }

        $productData = self::getProductData($productId);

        if ($productData['price'] !== 'null') {
            // The SDK expects the price in minor units, like the widget config.
            $values['price'] = (int) round(((float) $productData['price']) * 100);
        }

        if (is_array($productData['product_cart_details'])) {
            $values['productCartDetails'] = $productData['product_cart_details'];
        }

        if (is_array($productData['available_product_types'])) {
            $values['availableProductTypes'] = array_values(
                array_map('strval', $productData['available_product_types'])
            );
        }

        return $values;
    }

    /**
     * Cart of the current visitor for the uncached session endpoint (see getWidgetCartValues()). A REST request does
     * not load the cart: it is loaded here, and only for a visitor who already has a WooCommerce session, so a product
     * view never starts one.
     *
     * @return array<string, mixed> cartTotal, cartItemsCount and cartItems; empty without a cart
     */
    public static function getWidgetCartSessionValues(): array
    {
        if (!self::hasWooCommerceSessionCookie() || !function_exists('WC')) {
            return [];
        }

        if (WC()->cart === null) {
            wc_load_cart();
        }

        return WC()->cart instanceof \WC_Cart ? self::getWidgetCartValues(WC()->cart) : [];
    }

    /**
     * The total the shopper would pay now (minor units, the same definition as at checkout), the number of items and the
     * items in a basic form (name, gross unit price in minor units, quantity, category path). Empty for an empty cart. Never
     * part of the widget config embedded in the page, which may be served from a full-page cache.
     *
     * @return array<string, mixed> cartTotal, cartItemsCount and cartItems; empty without a cart
     */
    public static function getWidgetCartValues(\WC_Cart $cart): array
    {
        $itemsCount = 0;

        foreach ($cart->get_cart() as $item) {
            $itemsCount += is_array($item) ? (int) ($item['quantity'] ?? 0) : 0;
        }

        if ($itemsCount <= 0) {
            return [];
        }

        $values = [
            'cartTotal' => (int) round(((float) $cart->get_total('edit')) * 100),
            'cartItemsCount' => $itemsCount,
        ];

        try {
            $shopCart = OrderManager::getShopCart($cart);
            $products = $shopCart->getAsArray()['products'] ?? [];
        } catch (\Throwable $e) {
            // The total is enough for the threshold; the item list is optional.
            return $values;
        }

        $values['cartTotal'] = $shopCart->getTotalAmount();
        $values['cartItems'] = [];

        foreach (array_slice($products, 0, self::WIDGET_CART_ITEMS_LIMIT) as $product) {
            $values['cartItems'][] = [
                'name' => self::truncate((string) ($product['name'] ?? ''), 255),
                'price' => (int) ($product['price'] ?? 0),
                'quantity' => (int) ($product['quantity'] ?? 0),
                'category' => self::truncate((string) ($product['category'] ?? ''), 255),
            ];
        }

        return $values;
    }

    /**
     * Flag attributes (promotion included) for the uncached session endpoint, so a product page served from a full-page
     * cache never shows a promotion or a flag that has changed or ended. Same data the checkout receives, cached under
     * the same tag (no extra API call); an entry without attributes is sent as an empty object.
     *
     * @return array{flagAttributes?: array<string, object>}
     */
    public static function getWidgetFlagSessionValues(): array
    {
        $flagAttributes = [];

        foreach (self::getCheckoutFlagAttributes() as $flagName => $attributes) {
            if (is_array($attributes)) {
                $flagAttributes[$flagName] = (object) $attributes;
            }
        }

        return $flagAttributes !== [] ? ['flagAttributes' => $flagAttributes] : [];
    }

    public static function getConfigurationValues(string $optionsGroup, array $optionsToReturn = []): array
    {
        if (!array_key_exists($optionsGroup, self::CONFIG_OPTIONS)) {
            return [];
        }

        return count($optionsToReturn)
            ? self::getInstance()->getConfigurationValues($optionsToReturn)
            : self::getInstance()->getConfigurationValues(array_keys(self::CONFIG_OPTIONS[$optionsGroup]));
    }

    public static function getDefaultValue(string $optionName)
    {
        static $defaultValues = null;

        if ($defaultValues === null) {
            $defaultValues = self::getDefaultConfigurationValues();
        }

        if (($externalOptionName = self::getExternalOptionName($optionName)) === null) {
            return null;
        }

        return $defaultValues[$externalOptionName] ?? null;
    }

    public static function getDefaultConfigurationValues(): array
    {
        return [
            'COMFINO_ENABLED' => false,
            /* Empty keys are never overwritten by repairMissingConfigurationOptions(), which writes only missing (null)
               values: a stored key is kept. */
            'COMFINO_API_KEY' => '',
            'COMFINO_SANDBOX_API_KEY' => '',
            'COMFINO_PAYMENT_TEXT_ENABLED' => false,
            'COMFINO_PAYMENT_TEXT' => 'ComfinoPay',
            'COMFINO_CHECKOUT_PRODUCT_TYPES' => [],
            'COMFINO_CHECKOUT_PRODUCT_TYPES_ORDER' => [
                'INSTALLMENTS_ZERO_PERCENT',
                'PAY_LATER',
                'CONVENIENT_INSTALLMENTS',
                'COMPANY_INSTALLMENTS',
                'COMPANY_BNPL',
                'PAY_IN_PARTS',
                'INSTANT_PAYMENTS',
                'LEASING',
                'BLIK',
            ],
            'COMFINO_MINIMAL_CART_AMOUNT' => 30,
            'COMFINO_CART_VALUE_LIMITS_CONFIG' => null,
            'COMFINO_USE_ORDER_REFERENCE' => false,
            'COMFINO_IS_SANDBOX' => false,
            'COMFINO_DEBUG' => false,
            'COMFINO_SERVICE_MODE' => false,
            'COMFINO_PRODUCT_CATEGORY_FILTERS' => '',
            'COMFINO_PRODUCT_ID_FILTER' => '',
            'COMFINO_ALLOWED_PRODUCTS_CONFIG' => null,
            'COMFINO_ALLOWED_PRODUCTS_CONFIG_ENABLED' => false,
            'COMFINO_CAT_FILTER_AVAIL_PROD_TYPES' => 'INSTALLMENTS_ZERO_PERCENT,PAY_LATER,COMPANY_BNPL,COMPANY_INSTALLMENTS,LEASING,PAY_IN_PARTS',
            'COMFINO_ALLOWED_PRODUCTS_CONFIG_FORBIDDEN_PROD_TYPES' => 'BLIK,PAY_LATER,PAY_IN_PARTS,INSTANT_PAYMENTS',
            'COMFINO_PAYWALL_DIRECT_REDIRECT' => false,
            'COMFINO_PAYWALL_TRACKING_CONSENT' => false,
            'COMFINO_TRACKING_CONSENT_CONTROL' => false,
            'COMFINO_PAYWALL_CUSTOM_CSS_URL' => '',
            'COMFINO_WIDGET_ENABLED' => false,
            'COMFINO_WIDGET_KEY' => '',
            'COMFINO_WIDGET_PRICE_SELECTOR' => '.price .woocommerce-Price-amount bdi',
            'COMFINO_WIDGET_PRICE_ATTRIBUTE' => '',
            'COMFINO_WIDGET_TARGET_SELECTOR' => '.summary .product_meta',
            'COMFINO_WIDGET_PRICE_OBSERVER_SELECTOR' => '',
            'COMFINO_WIDGET_PRICE_OBSERVER_LEVEL' => 0,
            'COMFINO_WIDGET_TYPE' => 'standard',
            'COMFINO_WIDGET_OFFER_TYPES' => ['CONVENIENT_INSTALLMENTS'],
            'COMFINO_WIDGET_EMBED_METHOD' => 'INSERT_INTO_LAST',
            'COMFINO_ABANDONED_CART_ENABLED' => false,
            'COMFINO_ABANDONED_PAYMENTS' => 'comfino',
            'COMFINO_WIDGET_SHOW_PROVIDER_LOGOS' => false,
            'COMFINO_WIDGET_CUSTOM_BANNER_CSS_URL' => '',
            'COMFINO_WIDGET_CUSTOM_CALCULATOR_CSS_URL' => '',
            'COMFINO_WIDGET_DISABLE_BANNER' => false,
            'COMFINO_WIDGET_CALCULATOR_TRIGGER_SELECTOR' => '',
            'COMFINO_IGNORED_STATUSES' => implode(',', StatusManager::DEFAULT_IGNORED_STATUSES),
            'COMFINO_FORBIDDEN_STATUSES' => implode(',', StatusManager::DEFAULT_FORBIDDEN_STATUSES),
            'COMFINO_STATUS_MAP' => wp_json_encode(ShopStatusManager::DEFAULT_STATUS_MAP),
            'COMFINO_API_CONNECT_TIMEOUT' => 1,
            'COMFINO_API_TIMEOUT' => 3,
            'COMFINO_API_CONNECT_NUM_ATTEMPTS' => 3,
            'COMFINO_DEV_ENV_VARS' => false,
            'COMFINO_REMOTE_FLAGS' => [],
            'COMFINO_RETRY_QUEUE_ENABLED' => true,
            'COMFINO_RETRY_QUEUE_MAX_ATTEMPTS' => 10,
            'COMFINO_RETRY_QUEUE_BATCH_SIZE' => 20,
            'COMFINO_RETRY_QUEUE_COOLDOWN' => 300,
            'COMFINO_RETRY_QUEUE_BASE_DELAY' => 60,
            'COMFINO_RETRY_QUEUE_MAX_DELAY' => 3600,
            'COMFINO_API_QUEUE_CONNECT_TIMEOUT' => 1,
            'COMFINO_API_QUEUE_TIMEOUT' => 2,
        ];
    }

    private static function getExternalOptionName(string $internalOptionName): ?string
    {
        static $optionsMap = null;

        if ($optionsMap === null) {
            $optionsMap = array_flip(self::CONFIG_OPTIONS_MAP);
        }

        return $optionsMap[$internalOptionName] ?? null;
    }

    private static function getStorageAdapter(): StorageAdapterInterface
    {
        return self::$storageAdapter ?? (self::$storageAdapter = new StorageAdapter());
    }

    private static function getProductData(?int $productId): array
    {
        $price = 'null';
        $productCartDetails = 'null';

        if ($productId !== null && ($product = wc_get_product($productId)) instanceof \WC_Product) {
            $shopCart = OrderManager::getShopCartFromProduct($product);

            $price = (float) preg_replace(
                ['/[^\d,.]/', '/(?<=\d),(?=\d{3}(?:[^\d]|$))/', '/,00$/', '/,/'],
                ['', '', '', '.'],
                $product->get_price()
            );
            $availableProductTypes = SettingsManager::getAllowedProductTypes(
                ProductTypesListTypeEnum::LIST_TYPE_WIDGET,
                $shopCart,
                true
            );
            $productCartDetails = $shopCart->getAsArray();
        } else {
            $availableProductTypes = SettingsManager::getProductTypesStrings(
                ProductTypesListTypeEnum::LIST_TYPE_WIDGET
            );
        }

        return [
            'product_id' => $productId ?? 'null',
            'price' => $price,
            'available_product_types' => $availableProductTypes,
            'product_cart_details' => $productCartDetails,
        ];
    }

    private static function hasWooCommerceSessionCookie(): bool
    {
        // Only the cookie names are read, never their values.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        foreach (array_keys($_COOKIE) as $cookieName) {
            if (strpos((string) $cookieName, 'wp_woocommerce_session_') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Integer option within [$min, $max]; a missing or non-numeric value resolves to the option's default.
     */
    private static function getClampedInt(string $optionName, int $min, int $max): int
    {
        $value = self::getConfigurationValue($optionName);

        if (!is_numeric($value)) {
            $value = self::getDefaultConfigurationValues()[$optionName] ?? $min;
        }

        return max($min, min($max, (int) $value));
    }

    private static function truncate(string $value, int $length): string
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
    }

    private static function getAvailableConfigOptions(): array
    {
        if (self::$availConfigOptions === null) {
            self::$availConfigOptions = array_merge(array_merge(...array_values(self::CONFIG_OPTIONS)));
        }

        return self::$availConfigOptions;
    }
}
