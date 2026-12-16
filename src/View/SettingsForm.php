<?php

namespace Comfino\View;

use Comfino\Api\ApiClient;
use Comfino\Api\ApiService;
use Comfino\Api\Dto\Payment\LoanTypeEnum;
use Comfino\Api\Exception\AccessDenied;
use Comfino\Api\Exception\AuthorizationError;
use Comfino\Api\Exception\NotFound;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\RemoteValueValidator;
use Comfino\Configuration\SettingsManager;
use Comfino\DebugLogger;
use Comfino\ErrorLogger;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;
use Comfino\Main;
use Comfino\PaymentGateway;
use Comfino\PluginShared\CacheManager;
use Comfino\Telemetry\ShopEnvironmentReporter;

if (!defined('ABSPATH')) {
    exit;
}

final class SettingsForm
{
    public const ERROR_LOG_NUM_LINES = 100;
    public const DEBUG_LOG_NUM_LINES = 200;
    public const COMFINO_SUPPORT_EMAIL = 'pomoc@comfino.pl';
    public const COMFINO_SUPPORT_PHONE = '887-106-027';

    /**
     * Processes form submission from plugin configuration page.
     *
     * Handles various form submissions including:
     * - Plugin diagnostics actions (module reset, log clearing).
     * - Configuration updates for all settings tabs.
     * - API key validation and widget key retrieval.
     *
     * @param string $activeTab Active tab identifier
     * @param array $configurationOptionsToSave Configuration options to save
     * @param array $postData Posted form data
     *
     * @return array Processing result with success status and error messages
     */
    public static function processForm(string $activeTab, array $configurationOptionsToSave, array $postData): array
    {
        $errorMessages = [];
        $widgetKeyError = false;
        $apiKeyFields = [];
        $newKeyEntered = false;
        $apiKeyVerified = false;
        $widgetKey = ConfigManager::getConfigurationValue('COMFINO_WIDGET_KEY', '');

        /* translators: s%: Validated form field name */
        $errorEmptyMsg = __("Field '%s' can not be empty.", 'comfino-payment-gateway');
        /* translators: s%: Validated form field name */
        $errorNumericFormatMsg = __("Field '%s' has wrong numeric format.", 'comfino-payment-gateway');

        switch ($activeTab) {
            case 'payment_settings':
            case 'developer_settings':
                if ($activeTab === 'payment_settings') {
                    // An empty field keeps the stored key; the production key is required and can only be replaced.
                    $apiKeyFields['COMFINO_API_KEY'] = ApiKeyField::resolve(
                        (string) ($configurationOptionsToSave['COMFINO_API_KEY'] ?? ''),
                        (string) ConfigManager::getConfigurationValue('COMFINO_API_KEY'),
                        false,
                        true
                    );

                    $sandboxMode = ConfigManager::isSandboxMode();
                    $apiKey = $sandboxMode
                        ? ConfigManager::getConfigurationValue('COMFINO_SANDBOX_API_KEY')
                        : $apiKeyFields['COMFINO_API_KEY']['value'];
                    $newKeyEntered = !$sandboxMode &&
                        $apiKeyFields['COMFINO_API_KEY']['action'] === ApiKeyField::ACTION_SET;

                    if (!$apiKeyFields['COMFINO_API_KEY']['valid']) {
                        $errorMessages[] = sprintf($errorEmptyMsg, __('Production environment API key', 'comfino-payment-gateway'));
                    }
                    if (is_array($configurationOptionsToSave['COMFINO_CHECKOUT_PRODUCT_TYPES'] ?? null)) {
                        // No upper bound: the checkout label shows the names of every selected type.
                        $configurationOptionsToSave['COMFINO_CHECKOUT_PRODUCT_TYPES'] = array_values(
                            array_filter($configurationOptionsToSave['COMFINO_CHECKOUT_PRODUCT_TYPES'])
                        );
                    }
                    if (empty($configurationOptionsToSave['COMFINO_MINIMAL_CART_AMOUNT'])) {
                        $errorMessages[] = sprintf($errorEmptyMsg, __('Minimal amount in cart', 'comfino-payment-gateway'));
                    } elseif (!is_numeric($configurationOptionsToSave['COMFINO_MINIMAL_CART_AMOUNT'])) {
                        $errorMessages[] = sprintf($errorNumericFormatMsg, __('Minimal amount in cart', 'comfino-payment-gateway'));
                    }

                    $cartValueLimitsConfig = [];
                    $cartValueLimitsData = $postData['comfino_cart_value_limits'] ?? [];
                    $validProductTypes = LoanTypeEnum::values();

                    foreach ($cartValueLimitsData as $productType => $limits) {
                        $productType = sanitize_text_field($productType);

                        if (!in_array($productType, $validProductTypes, true)) {
                            /* translators: %s: Unknown product type code submitted in cart value limits form */
                            $errorMessages[] = sprintf(__('Unknown product type "%s" in cart value limits — entry skipped.', 'comfino-payment-gateway'), $productType);

                            continue;
                        }

                        $minAmount = isset($limits['minAmount']) && $limits['minAmount'] !== '' && is_numeric($limits['minAmount'])
                            ? (float) $limits['minAmount']
                            : null;
                        $maxAmount = isset($limits['maxAmount']) && $limits['maxAmount'] !== '' && is_numeric($limits['maxAmount'])
                            ? (float) $limits['maxAmount']
                            : null;

                        if ($minAmount !== null && $maxAmount !== null && $minAmount > $maxAmount) {
                            /* translators: %s: Product type code */
                            $errorMessages[] = sprintf(__('Cart value limits for "%s": min cart value must not exceed max cart value.', 'comfino-payment-gateway'), $productType);

                            continue;
                        }

                        if ($minAmount !== null || $maxAmount !== null) {
                            $cartValueLimitsConfig[] = array_filter(
                                ['type' => $productType, 'minAmount' => $minAmount, 'maxAmount' => $maxAmount],
                                static function ($itemValue): bool { return $itemValue !== null; }
                            );
                        }
                    }

                    $configurationOptionsToSave['COMFINO_CART_VALUE_LIMITS_CONFIG'] = !empty($cartValueLimitsConfig)
                        ? $cartValueLimitsConfig
                        : null;

                    if (!empty($customCssUrl = $configurationOptionsToSave['COMFINO_PAYWALL_CUSTOM_CSS_URL'] ?? '')) {
                        if (!wp_http_validate_url($customCssUrl)) {
                            /* translators: s%: Custom CSS URL */
                            $errorMessages[] = sprintf(__('Custom CSS URL "%s" is not valid.', 'comfino-payment-gateway'), $customCssUrl);
                        } elseif (wp_parse_url($customCssUrl, PHP_URL_SCHEME) === null) {
                            /* translators: s%: Custom CSS URL */
                            $errorMessages[] = sprintf(__('Custom CSS URL "%s" is not absolute.', 'comfino-payment-gateway'), $customCssUrl);
                        } elseif (!RemoteValueValidator::isValidCssUrl($customCssUrl)) {
                            $errorMessages[] = sprintf(
                                /* translators: 1: Custom CSS URL 2: Shop domain */
                                __('Custom CSS URL "%1$s" is not in shop domain "%2$s".', 'comfino-payment-gateway'),
                                $customCssUrl,
                                Main::getShopDomain()
                            );
                        }
                    }
                } else {
                    // An empty field keeps the stored test key; only its "Remove saved key" checkbox removes it.
                    $apiKeyFields['COMFINO_SANDBOX_API_KEY'] = ApiKeyField::resolve(
                        (string) ($configurationOptionsToSave['COMFINO_SANDBOX_API_KEY'] ?? ''),
                        (string) ConfigManager::getConfigurationValue('COMFINO_SANDBOX_API_KEY'),
                        !empty($postData[ApiKeyField::getRemoveFieldName('sandbox_key')]),
                        false
                    );

                    $sandboxMode = (bool) $configurationOptionsToSave['COMFINO_IS_SANDBOX'];
                    $apiKey = $sandboxMode
                        ? $apiKeyFields['COMFINO_SANDBOX_API_KEY']['value']
                        : ConfigManager::getConfigurationValue('COMFINO_API_KEY');
                    $newKeyEntered = $sandboxMode &&
                        $apiKeyFields['COMFINO_SANDBOX_API_KEY']['action'] === ApiKeyField::ACTION_SET;

                    if (isset($configurationOptionsToSave['COMFINO_DEV_ENV_VARS'])) {
                        ConfigManager::updateConfigurationValue(
                            'COMFINO_DEV_ENV_VARS',
                            $configurationOptionsToSave['COMFINO_DEV_ENV_VARS']
                        );
                    }
                }

                $apiClient = ApiClient::getInstance($sandboxMode, $apiKey);

                if (!empty($apiKey) && !count($errorMessages)) {
                    $cacheInvalidateUrl = ApiService::getEndpointUrl('cacheInvalidate');
                    $configurationUrl = ApiService::getEndpointUrl('configuration');

                    try {
                        // Check if passed API key is valid.
                        $apiClient->isShopAccountActive($cacheInvalidateUrl, $configurationUrl);

                        $apiKeyVerified = $newKeyEntered;

                        try {
                            // If API key is valid fetch widget key from API endpoint.
                            $widgetKey = $apiClient->getWidgetKey();
                        } catch (\Throwable $e) {
                            ApiClient::processApiError(
                                ($activeTab === 'payment_settings' ? 'Payment' : 'Developer') .
                                ' settings error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)',
                                $e,
                                OperationContext::Configuration
                            );

                            $errorMessages[] = $e->getMessage();
                            $widgetKeyError = true;

                            if (!empty(getenv('COMFINO_DEV'))) {
                                $errorMessages[] = sprintf('ComfinoPay API host: %s', $apiClient->getApiHost());
                            }
                        }
                    } catch (AuthorizationError|AccessDenied $e) {
                        $errorMessages[] = self::getApiKeyCheckErrorMessage(
                            $e,
                            ($activeTab === 'payment_settings' ? 'Payment' : 'Developer') .
                            ' settings error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)'
                        );

                        if (!empty(getenv('COMFINO_DEV'))) {
                            $errorMessages[] = sprintf('ComfinoPay API host: %s', $apiClient->getApiHost());
                        }
                    } catch (\Throwable $e) {
                        ApiClient::processApiError(
                            ($activeTab === 'payment_settings' ? 'Payment' : 'Developer') .
                            ' settings error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)',
                            $e,
                            OperationContext::Configuration
                        );

                        $errorMessages[] = $e->getMessage();

                        if (!empty(getenv('COMFINO_DEV'))) {
                            $errorMessages[] = sprintf('ComfinoPay API host: %s', $apiClient->getApiHost());
                        }
                    }
                }

                $configurationOptionsToSave['COMFINO_WIDGET_KEY'] = $widgetKey;

                // A kept key is not written at all; a new or removed key is written as resolved.
                foreach ($apiKeyFields as $optionName => $apiKeyField) {
                    if ($apiKeyField['action'] === ApiKeyField::ACTION_KEEP) {
                        unset($configurationOptionsToSave[$optionName]);
                    } else {
                        $configurationOptionsToSave[$optionName] = $apiKeyField['value'];
                    }
                }

                break;

            case 'sale_settings':
                $categoriesTree = ConfigManager::getCategoriesTree();
                $productCategories = array_keys(ConfigManager::getAllProductCategories());
                $productCategoryFilters = [];

                foreach ($postData['product_categories'] as $productType => $categoryIds) {
                    $nodeIds = [];

                    foreach (explode(',', $categoryIds) as $categoryId) {
                        if (($categoryNode = $categoriesTree->getNodeById((int) $categoryId)) !== null
                            && count($pathNodes = $categoryNode->getPathToRoot()) > 0
                        ) {
                            $nodeIds[] = $categoriesTree->getPathNodeIds($pathNodes);
                        }
                    }

                    if (count($nodeIds) > 0) {
                        $productCategoryFilters[$productType] = array_values(array_diff(
                            $productCategories,
                            ...$nodeIds
                        ));
                    } else {
                        $productCategoryFilters[$productType] = $productCategories;
                    }
                }

                $configurationOptionsToSave['COMFINO_PRODUCT_CATEGORY_FILTERS'] = $productCategoryFilters;

                $productIdFilter = [];

                if (!empty($postData['comfino_product_id_filter'])) {
                    $productIdFilter = array_values(array_unique(array_filter(
                        array_map('intval', preg_split('/[\s,]+/', (string) $postData['comfino_product_id_filter'])),
                        static function (int $id): bool { return $id > 0; }
                    )));
                }

                $configurationOptionsToSave['COMFINO_PRODUCT_ID_FILTER'] = $productIdFilter;

                if (!ConfigManager::getConfigurationValue('COMFINO_ALLOWED_PRODUCTS_CONFIG_ENABLED')) {
                    break;
                }

                $allowedProductsConfig = [];
                $termLimitsData = $postData['comfino_term_limits'] ?? [];
                $validProductTypes = LoanTypeEnum::values();

                foreach ($termLimitsData as $productType => $limits) {
                    $productType = sanitize_text_field($productType);

                    if (!in_array($productType, $validProductTypes, true)) {
                        /* translators: %s: Unknown product type code submitted in term-limits form */
                        $errorMessages[] = sprintf(__('Unknown product type "%s" in term limits — entry skipped.', 'comfino-payment-gateway'), $productType);

                        continue;
                    }

                    $maxTerm = isset($limits['maxTerm']) && $limits['maxTerm'] !== '' ? (int) $limits['maxTerm'] : null;
                    $minTerm = isset($limits['minTerm']) && $limits['minTerm'] !== '' ? (int) $limits['minTerm'] : null;
                    $termsRaw = isset($limits['terms']) && $limits['terms'] !== '' ? $limits['terms'] : null;
                    $terms = null;

                    if ($termsRaw !== null) {
                        $terms = array_values(array_filter(
                            array_map('intval', explode(',', $termsRaw)),
                            static function (int $term): bool { return $term > 0; }
                        ));

                        if (empty($terms)) {
                            $terms = null;
                        }
                    }

                    if ($minTerm !== null && $maxTerm !== null && $minTerm > $maxTerm) {
                        /* translators: %s: Product type code */
                        $errorMessages[] = sprintf(__('Term limits for "%s": minTerm must not exceed maxTerm.', 'comfino-payment-gateway'), $productType);

                        continue;
                    }

                    if ($maxTerm !== null || $minTerm !== null || $terms !== null) {
                        $allowedProductsConfig[] = array_filter(
                            ['type' => $productType, 'maxTerm' => $maxTerm, 'minTerm' => $minTerm, 'terms' => $terms],
                            static function ($v): bool { return $v !== null; }
                        );
                    }
                }

                $configurationOptionsToSave['COMFINO_ALLOWED_PRODUCTS_CONFIG'] = !empty($allowedProductsConfig)
                    ? $allowedProductsConfig
                    : null;

                break;

            case 'widget_settings':
                if (empty($configurationOptionsToSave['COMFINO_WIDGET_PRICE_OBSERVER_LEVEL'])) {
                    $configurationOptionsToSave['COMFINO_WIDGET_PRICE_OBSERVER_LEVEL'] = '0';
                }

                if (!is_numeric($configurationOptionsToSave['COMFINO_WIDGET_PRICE_OBSERVER_LEVEL'])) {
                    $errorMessages[] = sprintf(
                        $errorNumericFormatMsg,
                        __('Price change detection - container hierarchy level', 'comfino-payment-gateway')
                    );
                }

                $customCssUrlOptionNames = [
                    'COMFINO_WIDGET_CUSTOM_BANNER_CSS_URL',
                    'COMFINO_WIDGET_CUSTOM_CALCULATOR_CSS_URL',
                ];

                foreach ($customCssUrlOptionNames as $customCssUrlOptionName) {
                    if (!empty($customCssUrl = $configurationOptionsToSave[$customCssUrlOptionName] ?? '')) {
                        if (!wp_http_validate_url($customCssUrl)) {
                            /* translators: s%: Custom CSS URL */
                            $errorMessages[] = sprintf(__('Custom CSS URL "%s" is not valid.', 'comfino-payment-gateway'), $customCssUrl);
                        } elseif (wp_parse_url($customCssUrl, PHP_URL_SCHEME) === null) {
                            /* translators: s%: Custom CSS URL */
                            $errorMessages[] = sprintf(__('Custom CSS URL "%s" is not absolute.', 'comfino-payment-gateway'), $customCssUrl);
                        } elseif (!RemoteValueValidator::isValidCssUrl($customCssUrl)) {
                            $errorMessages[] = sprintf(
                                /* translators: 1: Custom CSS URL 2: Shop domain */
                                __('Custom CSS URL "%1$s" is not in shop domain "%2$s".', 'comfino-payment-gateway'),
                                $customCssUrl,
                                Main::getShopDomain()
                            );
                        }
                    }
                }

                if (!count($errorMessages) && !empty($apiKey = ConfigManager::getApiKey())) {
                    // Update widget key.
                    try {
                        $cacheInvalidateUrl = ApiService::getEndpointUrl('cacheInvalidate');
                        $configurationUrl = ApiService::getEndpointUrl('configuration');

                        // Check if passed API key is valid.
                        ApiClient::getInstance()->isShopAccountActive($cacheInvalidateUrl, $configurationUrl);

                        try {
                            $widgetKey = ApiClient::getInstance()->getWidgetKey();
                        } catch (\Throwable $e) {
                            ApiClient::processApiError(
                                'Widget settings error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)',
                                $e,
                                OperationContext::Configuration
                            );

                            $errorMessages[] = $e->getMessage();
                            $widgetKeyError = true;
                        }
                    } catch (AuthorizationError|AccessDenied $e) {
                        $errorMessages[] = self::getApiKeyCheckErrorMessage(
                            $e,
                            'Widget settings error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)'
                        );
                    } catch (\Throwable $e) {
                        ApiClient::processApiError(
                            'Widget settings error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)',
                            $e,
                            OperationContext::Configuration
                        );

                        $errorMessages[] = $e->getMessage();
                    }
                }

                $configurationOptionsToSave['COMFINO_WIDGET_KEY'] = $widgetKey;
                break;

            case 'plugin_diagnostics':
                // Handle diagnostics tab button submissions. These are handled separately and don't update configuration.
                if (isset($postData['submit_module_reset'])) {
                    // Module reset is handled separately via session data. The actual reset is triggered and results are stored for display.
                    return ['success' => true, 'errorMessages' => []];
                }

                if (isset($postData['submit_clear_error_log'])) {
                    ErrorLogger::clearLogs();

                    return ['success' => true, 'errorMessages' => [], 'log_cleared' => 'error'];
                }

                if (isset($postData['submit_clear_debug_log'])) {
                    DebugLogger::clearLogs();

                    return ['success' => true, 'errorMessages' => [], 'log_cleared' => 'debug'];
                }

                // No action buttons pressed - just viewing the diagnostics page.
                return ['success' => true, 'errorMessages' => []];
        }

        if (!$widgetKeyError && count($errorMessages)) {
            $success = false;
        } else {
            // Update plugin configuration.
            ConfigManager::updateConfiguration($configurationOptionsToSave, false);

            // Report the shop environment to ComfinoPay after a successful settings save (fire-and-forget).
            if (!empty(ConfigManager::getApiKey())) {
                ShopEnvironmentReporter::report();
            }

            $success = true;
        }

        // Clear configuration and front cache.
        CacheManager::getCachePool()->clear();

        // Enable debug mode admin notice.
        update_user_meta(get_current_user_id(), 'comfino_debug_notice_dismissed', false);

        return [
            'success' => $success,
            'errorMessages' => $errorMessages,
            'apiKeyVerified' => $success && $apiKeyVerified,
        ];
    }

    /**
     * Generates form fields configuration for plugin settings.
     *
     * Builds form field definitions for different configuration tabs:
     * - payment_settings: API key, payment text, minimal cart amount, logo display
     * - sale_settings: Product category filters for financial products
     * - widget_settings: Widget configuration and appearance options
     * - abandoned_cart_settings: Abandoned cart reminder settings
     * - developer_settings: Sandbox mode, debug mode, service mode
     *
     * @param string|null $activeTab Active tab identifier (null returns all fields)
     *
     * @return array Form fields configuration for WooCommerce form rendering
     */
    public static function getFormFields(?string $activeTab = null): array
    {
        if (empty($activeTab)) {
            /* The gateway builds its form fields on every request that loads it (storefront, cart, checkout, other
               plugins' block integrations): the lists fetched from the ComfinoPay API are loaded only on the settings
               screen, so a slow or unreachable API never delays a shop page. */
            return self::getFormFieldsDefinitions(self::isSettingsScreen());
        }

        $formFields = [];

        switch ($activeTab) {
            case 'payment_settings':
                $formFields = array_intersect_key(
                    self::getFormFieldsDefinitions(),
                    array_flip([
                        'enabled', 'production_key', 'payment_text_enabled', 'payment_text',  'checkout_product_types',
                        'min_cart_amount', 'cart_value_limits_config', 'use_order_reference',  'paywall_settings_section',
                        'paywall_direct_redirect', 'paywall_tracking_consent', 'tracking_consent_control',
                        'paywall_custom_css_url',
                    ])
                );

                $savedCartValueLimits = ConfigManager::getConfigurationValue('COMFINO_CART_VALUE_LIMITS_CONFIG');
                $savedCartValueLimitsByType = [];

                if (is_array($savedCartValueLimits)) {
                    foreach ($savedCartValueLimits as $entry) {
                        if (isset($entry['type'])) {
                            $savedCartValueLimitsByType[$entry['type']] = $entry;
                        }
                    }
                }

                $cartLimitsProductTypes = SettingsManager::getProductTypesSelectList(
                    ProductTypesListTypeEnum::LIST_TYPE_PAYWALL
                );

                $formFields['cart_value_limits_config']['product_types'] = isset($cartLimitsProductTypes['error'])
                    ? []
                    : $cartLimitsProductTypes;
                $formFields['cart_value_limits_config']['saved_config'] = $savedCartValueLimitsByType;

                break;

            case 'sale_settings':
                $allowedProductsConfigEnabled = (bool) ConfigManager::getConfigurationValue('COMFINO_ALLOWED_PRODUCTS_CONFIG_ENABLED');
                $saleSettingsFieldKeys = ['cat_filter_avail_prod_types', 'sale_settings_fin_prods_avail_rules'];

                if ($allowedProductsConfigEnabled) {
                    $saleSettingsFieldKeys[] = 'allowed_products_config';
                }

                $formFields = array_intersect_key(self::getFormFieldsDefinitions(), array_flip($saleSettingsFieldKeys));

                $productCategories = ConfigManager::getAllProductCategories();
                $productCategoryFilters = SettingsManager::getProductCategoryFilters();

                $productTypesData = [];

                foreach (SettingsManager::getCatFilterAvailProdTypes() as $prodTypeCode => $prodTypeName) {
                    if (isset($productCategoryFilters[$prodTypeCode])) {
                        $selectedCategories = array_diff(
                            array_keys($productCategories),
                            $productCategoryFilters[$prodTypeCode]
                        );
                    } else {
                        $selectedCategories = array_keys($productCategories);
                    }

                    $productTypesData[$prodTypeCode] = [
                        'name' => $prodTypeName,
                        'selected_categories' => array_values($selectedCategories),
                    ];
                }

                $formFields['sale_settings_product_category_filter'] = [
                    'title' => __('Product categories', 'comfino-payment-gateway'),
                    'type' => 'product_category_filter_group',
                    'id' => 'product_categories',
                    'description' => __(
                        'Restrict the availability of each financial product type by product category. For each financial product listed below, select the categories whose products should be eligible for that payment option. If a customer\'s cart contains only products from unselected categories, that financial product will not be offered at checkout.',
                        'comfino-payment-gateway'
                    ),
                    'product_types' => $productTypesData,
                ];

                $formFields['sale_settings_product_id_filter'] = [
                    'title' => __('Filter by product ID', 'comfino-payment-gateway'),
                    'type' => 'product_id_filter',
                    'description' => __(
                        'Enter product IDs (separated by commas) for which ComfinoPay payment options should not be offered. If the cart contains any of the listed products, all ComfinoPay financial products will be hidden at checkout.',
                        'comfino-payment-gateway'
                    ),
                    'product_ids' => SettingsManager::getProductIdFilter(),
                ];

                if ($allowedProductsConfigEnabled) {
                    $savedConfig = ConfigManager::getConfigurationValue('COMFINO_ALLOWED_PRODUCTS_CONFIG');
                    $savedConfigByType = [];

                    if (is_array($savedConfig)) {
                        foreach ($savedConfig as $entry) {
                            if (isset($entry['type'])) {
                                $savedConfigByType[$entry['type']] = $entry;
                            }
                        }
                    }

                    $formFields['allowed_products_config'] = [
                        'title' => __('Installment term limits', 'comfino-payment-gateway'),
                        'type' => 'allowed_products_config',
                        'product_types' => SettingsManager::getAllowedProductsConfigAvailProdTypes(),
                        'saved_config' => $savedConfigByType,
                    ];
                }

                break;

            case 'widget_settings':
                $formFields = array_intersect_key(
                    self::getFormFieldsDefinitions(),
                    array_flip([
                        'widget_settings_basic',
                        'widget_enabled', 'widget_key', 'widget_type', 'widget_offer_types', 'widget_show_provider_logos',
                        'widget_disable_banner', 'widget_calculator_trigger_selector',
                        'widget_settings_divider',
                        'widget_settings_advanced',
                        'widget_price_selector', 'widget_price_attribute', 'widget_target_selector',
                        'widget_price_observer_selector',
                        'widget_price_observer_level', 'widget_embed_method', 'widget_custom_banner_css_url',
                        'widget_custom_calculator_css_url',
                    ])
                );
                break;

            case 'abandoned_cart_settings':
                $formFields = array_intersect_key(
                    self::getFormFieldsDefinitions(),
                    array_flip(['abandoned_cart_enabled', 'abandoned_payments'])
                );
                break;

            case 'developer_settings':
                $formFields = array_intersect_key(
                    self::getFormFieldsDefinitions(),
                    array_flip(['sandbox_mode', 'sandbox_key', 'debug_mode', 'service_mode', 'dev_env_vars'])
                );
                break;
        }

        return $formFields;
    }

    /**
     * Renders product category tree for filtering.
     *
     * @param string $treeId Tree element ID
     * @param string $productType Product type code
     * @param int[] $selectedCategories Selected category IDs
     *
     * @return string Rendered HTML for category tree
     */
    public static function renderCategoryTree(string $treeId, string $productType, array $selectedCategories): string
    {
        return TemplateManager::renderView(
            'product-category-filter',
            'admin/_configure',
            [
                'tree_id' => $treeId,
                'tree_nodes' => self::buildCategoriesTree($selectedCategories),
                'close_depth' => 3,
                'product_type' => $productType,
            ],
            false
        );
    }

    /**
     * Builds hierarchical category tree structure.
     *
     * @param int[] $selectedCategories Selected category IDs
     *
     * @return array Tree structure for JavaScript tree component
     */
    private static function buildCategoriesTree(array $selectedCategories): array
    {
        return self::processTreeNodes(
            get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name']),
            $selectedCategories,
            0
        );
    }

    /**
     * Recursively processes category nodes into tree structure.
     *
     * @param \WP_Term[] $treeNodes WooCommerce category terms
     * @param int[] $selectedNodes Selected category IDs
     * @param int $parentId Parent category ID for current level
     *
     * @return array Processed tree nodes with children
     */
    private static function processTreeNodes(array $treeNodes, array $selectedNodes, int $parentId): array
    {
        $categoryTree = [];

        foreach ($treeNodes as $node) {
            if ($node->parent === $parentId) {
                $categoryTreeNode = ['id' => $node->term_id, 'text' => $node->name];
                $childNodes = self::processTreeNodes($treeNodes, $selectedNodes, $node->term_id);

                if (count($childNodes) > 0) {
                    $categoryTreeNode['children'] = $childNodes;
                } elseif (in_array($node->term_id, $selectedNodes, true)) {
                    $categoryTreeNode['checked'] = true;
                }

                $categoryTree[] = $categoryTreeNode;
            }
        }

        return $categoryTree;
    }

    /**
     * Message for a failed API key check. "API key is not valid" only for a 401, or a 403 whose body is the API's own
     * JSON error. A 403/404 with a non-JSON body (WAF, proxy, wrong API host) is a connection problem, not a key problem.
     */
    private static function getApiKeyCheckErrorMessage(\Throwable $exception, string $errorPrefix): string
    {
        $invalidApiKey = $exception instanceof AuthorizationError || (
            $exception instanceof AccessDenied &&
            !$exception instanceof NotFound &&
            $exception->getStatusCode() === 403 &&
            is_array(json_decode((string) $exception->getResponseBody(), true))
        );

        if ($invalidApiKey) {
            // No key in the message, not even a fragment (same message in every ComfinoPay module).
            return __('API key is not valid.', 'comfino-payment-gateway');
        }

        ApiClient::processApiError($errorPrefix, $exception, OperationContext::Configuration);

        return __(
            'The API key could not be verified because the ComfinoPay API could not be reached. Please check the connection and try again.',
            'comfino-payment-gateway'
        );
    }

    /**
     * Whether the current request is the ComfinoPay settings screen (display or save) in the admin panel.
     */
    private static function isSettingsScreen(): bool
    {
        if (!is_admin() || wp_doing_ajax()) {
            return false;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return $page === 'wc-settings' && $section === PaymentGateway::GATEWAY_ID;
    }

    /**
     * Returns complete form field definitions for all configuration tabs.
     *
     * Defines all available form fields with their properties, including:
     * - Field type (checkbox, text, textarea, select, etc.).
     * - Labels and descriptions.
     * - Default values.
     * - Validation rules.
     *
     * @return array Complete form field definitions
     */
    private static function getFormFieldsDefinitions(bool $loadApiLists = true): array
    {
        $paywallProductTypes = $loadApiLists
            ? SettingsManager::getProductTypesSelectList(ProductTypesListTypeEnum::LIST_TYPE_PAYWALL)
            : [];
        $widgetProductTypes = $loadApiLists
            ? SettingsManager::getProductTypesSelectList(ProductTypesListTypeEnum::LIST_TYPE_WIDGET)
            : [];

        $fieldDefinitions = [
            'enabled' => [
                'title' => __('Enable/Disable', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Enable ComfinoPay payment module', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('enabled') === true ? 'yes' : 'no',
                'description' => __('Shows ComfinoPay payment option at the payment list.', 'comfino-payment-gateway'),
            ],
            'production_key' => [
                'title' => __('Production environment API key', 'comfino-payment-gateway'),
                'type' => ApiKeyField::FIELD_TYPE,
                'placeholder' => __('Please enter the key provided during registration', 'comfino-payment-gateway'),
            ],
            'payment_text_enabled' => [
                'title' => __('Custom payment label', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Use custom payment label text', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('payment_text_enabled') === true ? 'yes' : 'no',
                'description' => __(
                    'When disabled, the text below is ignored and the checkout item label is built from the financial product types selected below instead.',
                    'comfino-payment-gateway'
                ),
            ],
            'payment_text' => [
                'title' => __('Payment text', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => (string) ConfigManager::getDefaultValue('payment_text'),
                'disabled' => !ConfigManager::getConfigurationValue('COMFINO_PAYMENT_TEXT_ENABLED'),
                'description' => __('Label displayed for ComfinoPay in the checkout payment method list.', 'comfino-payment-gateway'),
            ],
            'checkout_product_types' => [
                'title' => __('Payment label product types', 'comfino-payment-gateway'),
                'type' => 'checkboxset',
                'values' => SettingsManager::sortProductTypesByPriority($paywallProductTypes),
                'description' => __(
                    'Used only when the custom payment label above is disabled. Select the financial product types whose names are shown in the checkout payment method label.',
                    'comfino-payment-gateway'
                ),
            ],
            'min_cart_amount' => [
                'title' => __('Minimal amount in cart', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => (string) ConfigManager::getDefaultValue('min_cart_amount'),
                'description' => __(
                    'Applied to all financial product types unless overridden below.',
                    'comfino-payment-gateway'
                ),
            ],
            'cart_value_limits_config' => [
                'title' => __('Cart value limits per financial product type', 'comfino-payment-gateway'),
                'type' => 'cart_value_limits_config',
                'description' => __(
                    'Leave fields empty to apply no restriction for that product type. These limits apply on top of the global minimal cart amount above: min/max cart value further narrows the availability of each financial product.',
                    'comfino-payment-gateway'
                ),
            ],
            'use_order_reference' => [
                'title' => __('Order number', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Use order reference as external ID', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('use_order_reference') === true ? 'yes' : 'no',
                'description' => __(
                    'Use customer-visible order reference instead of numeric order ID for ComfinoPay API integration. New orders only.',
                    'comfino-payment-gateway'
                ),
            ],
            'paywall_settings_section' => [
                'title' => __('Paywall settings', 'comfino-payment-gateway'),
                'type' => 'title',
            ],
            'paywall_direct_redirect' => [
                'title' => __('Direct redirect mode', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Enable direct redirect to ComfinoPay payment gateway', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('paywall_direct_redirect') === true ? 'yes' : 'no',
                'description' => __(
                    'When enabled, the full paywall offer browser is not displayed. The order is submitted with the default financial product and the customer is redirected directly to the ComfinoPay payment gateway.',
                    'comfino-payment-gateway'
                ),
            ],
            // Local only: the merchant gives this consent, ComfinoPay can never write it remotely.
            'paywall_tracking_consent' => [
                'title' => __('Paywall statistics', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Allow collecting ComfinoPay plugin view statistics', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('paywall_tracking_consent') === true ? 'yes' : 'no',
                'description' => __(
                    'When enabled, the ComfinoPay product widget and the paywall in the checkout report their views and shopper interactions (e.g. offer and installment changes) to ComfinoPay. These statistics help optimize the widget and the paywall and thus increase sales. Linking product page visits with the checkout additionally requires the shopper\'s consent to analytics cookies in your shop.',
                    'comfino-payment-gateway'
                ),
            ],
            // Local only, like the switch above; the checkbox, its text and the shopper's decision belong to the SDK.
            'tracking_consent_control' => [
                'title' => __('Statistics consent for shoppers', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Let shoppers allow or refuse the statistics themselves', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('tracking_consent_control') === true ? 'yes' : 'no',
                'description' => __(
                    'Shows a ComfinoPay checkbox next to the widget and the ComfinoPay payment option, with which shoppers allow or refuse the shopper journey statistics themselves. Works only with paywall statistics on. Leave it off when your shop has its own cookie consent banner that passes the decision to ComfinoPay: its answer always takes precedence and hides the checkbox.',
                    'comfino-payment-gateway'
                ),
            ],
            'paywall_custom_css_url' => [
                'title' => __('Custom paywall CSS style', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('paywall_custom_css_url'),
                'description' => __(
                    'URL for a custom CSS file injected into the paywall iframe. Only links from your store domain are allowed.',
                    'comfino-payment-gateway'
                ),
            ],
            'sandbox_mode' => [
                'title' => __('Test environment', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Use test environment', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('sandbox_mode') === true ? 'yes' : 'no',
                'description' => __(
                    'The test environment allows the store owner to get acquainted with the functionality of the ComfinoPay module. This is a ComfinoPay simulator, thanks to which you can get to know all the advantages of this payment method. The use of the test mode is free (there are also no charges for orders).',
                    'comfino-payment-gateway'
                ),
            ],
            'sandbox_key' => [
                'title' => __('Test environment API key', 'comfino-payment-gateway'),
                'type' => ApiKeyField::FIELD_TYPE,
                'removable' => true,
                'description' => __('Ask the supervisor for access to the test environment (key, login, password, link). Remember, the test key is different from the production key.', 'comfino-payment-gateway'),
            ],
            'debug_mode' => [
                'title' => __('Debug mode', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Enable debug mode', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('debug_mode') === true ? 'yes' : 'no',
                'description' => __(
                    'Debug mode is useful in case of problems with ComfinoPay payment availability. In this mode module logs details of internal process responsible for displaying of ComfinoPay payment option at the payment methods list.',
                    'comfino-payment-gateway'
                ),
            ],
            'service_mode' => [
                'title' => __('Service mode', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Enable service mode', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('service_mode') === true ? 'yes' : 'no',
                'description' => __(
                    'Service mode is useful in testing ComfinoPay payment gateway without sharing it with customers. In this mode ComfinoPay payment method is visible only for selected sessions and debug logs are collected only for these sessions.',
                    'comfino-payment-gateway'
                ),
            ],
            'sale_settings_fin_prods_avail_rules' => [
                'title' => __('Rules for the availability of financial products', 'comfino-payment-gateway'),
                'type' => 'title',
            ],
            'allowed_products_config' => [
                'title' => __('Installment term limits', 'comfino-payment-gateway'),
                'type' => 'allowed_products_config',
            ],
            'cat_filter_avail_prod_types' => [
                'title' => __('Product categories', 'comfino-payment-gateway'),
                'type' => 'hidden',
                'default' => ConfigManager::getDefaultValue('cat_filter_avail_prod_types'),
            ],
            'widget_settings_basic' => [
                'title' => __('Basic settings', 'comfino-payment-gateway'),
                'type' => 'title',
            ],
            'widget_enabled' => [
                'title' => __('Widget enable', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Enable ComfinoPay widget', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('debug_mode') === true ? 'yes' : 'no',
                'description' => __('Show ComfinoPay widget in the product.', 'comfino-payment-gateway'),
            ],
            'widget_key' => [
                'title' => __('Widget key', 'comfino-payment-gateway'),
                'type' => 'hidden',
            ],
            'widget_type' => [
                'title' => __('Widget type', 'comfino-payment-gateway'),
                'type' => 'select',
                'options' => $loadApiLists ? SettingsManager::getWidgetTypesSelectList() : [],
            ],
            'widget_offer_types' => [
                'title' => __('Offer types', 'comfino-payment-gateway'),
                'type' => 'checkboxset',
                'values' => $widgetProductTypes,
                'default' => $loadApiLists
                    ? [key($widgetProductTypes)]
                    : (array) ConfigManager::getDefaultValue('widget_offer_types'),
                'description' => __('Other payment methods (Installments 0%, Buy now, pay later, Installments for companies, Leasing) available after consulting a ComfinoPay advisor (kontakt@comfino.pl).', 'comfino-payment-gateway'),
            ],
            'widget_show_provider_logos' => [
                'title' => __('Show logos', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Show logos of financial services providers', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('widget_show_provider_logos') === true ? 'yes' : 'no',
            ],
            'widget_disable_banner' => [
                'title' => __('Disable banner', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Disable standard widget banner (standalone calculator)', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('widget_disable_banner') === true ? 'yes' : 'no',
                'description' => __('Do not embed the installment banner on the product page. The ComfinoPay calculator window can still be opened from your own button/link using the trigger element selector below.', 'comfino-payment-gateway'),
            ],
            'widget_calculator_trigger_selector' => [
                'title' => __('Calculator trigger element selector', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('widget_calculator_trigger_selector'),
                'description' => __(
                    'Selector of the element (e.g. a button or link) whose click opens the ComfinoPay calculator window when the banner is disabled. Leave empty to open it yourself via window.comfinoWidget.open() or the comfino:widget:ready event.',
                    'comfino-payment-gateway'
                ),
            ],
            'widget_settings_divider' => [
                'type' => 'hr',
            ],
            'widget_settings_advanced' => [
                'title' => __('Advanced settings', 'comfino-payment-gateway'),
                'type' => 'title',
            ],
            'widget_price_selector' => [
                'title' => __('Widget price element selector', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('widget_price_selector'),
            ],
            'widget_price_attribute' => [
                'title' => __('Widget price element attribute', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('widget_price_attribute'),
                'description' => __(
                    'Attribute of the price element holding the numeric price value. When set, the widget reads the price from this attribute instead of parsing the element text, which avoids a race with asynchronous price rendering. Leave empty to parse text (WooCommerce core exposes no such attribute by default).',
                    'comfino-payment-gateway'
                ),
            ],
            'widget_target_selector' => [
                'title' => __('Widget anchor element selector', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('widget_target_selector'),
            ],
            'widget_price_observer_selector' => [
                'title' => __('Price change detection - container selector', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('widget_price_observer_selector'),
                'description' => __(
                    'Selector of observed parent element which contains price element.',
                    'comfino-payment-gateway'
                ),
            ],
            'widget_price_observer_level' => [
                'title' => __('Price change detection - container hierarchy level', 'comfino-payment-gateway'),
                'type' => 'number',
                'default' => (string) ConfigManager::getDefaultValue('widget_price_observer_level'),
                'description' => __(
                    'Hierarchy level of observed parent element relative to the price element.',
                    'comfino-payment-gateway'
                ),
            ],
            'widget_embed_method' => [
                'title' => __('Embedding method', 'comfino-payment-gateway'),
                'type' => 'select',
                'options' => [
                    'INSERT_INTO_FIRST' => 'INSERT_INTO_FIRST',
                    'INSERT_INTO_LAST' => 'INSERT_INTO_LAST',
                    'INSERT_BEFORE' => 'INSERT_BEFORE',
                    'INSERT_AFTER' => 'INSERT_AFTER',
                ],
            ],
            'widget_custom_banner_css_url' => [
                'title' => __('Custom banner CSS style', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('widget_custom_banner_css_url'),
                'description' => __(
                    'URL for the custom banner style. Only links from your store domain are allowed.',
                    'comfino-payment-gateway'
                ),
            ],
            'widget_custom_calculator_css_url' => [
                'title' => __('Custom calculator CSS style', 'comfino-payment-gateway'),
                'type' => 'text',
                'default' => ConfigManager::getDefaultValue('widget_custom_calculator_css_url'),
                'description' => __(
                    'URL for the custom calculator style. Only links from your store domain are allowed.',
                    'comfino-payment-gateway'
                ),
            ],
            'abandoned_cart_enabled' => [
                'title' => __('Enable/Disable', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('By enabling "Saving shopping cart", you agree and accept <a target="_blank" href="https://cdn.comfino.pl/regulamin/Regulamin-Ratowanie-Koszyka.pdf">Regulations</a>', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('abandoned_cart_enabled') === true ? 'yes' : 'no',
                'description' => __('With the "Cart Rescue" feature, you will effectively minimize the problem of abandoned carts that all sellers face. When a customer adds products to the cart but abandons it, also due to an unsuccessful payment, they will automatically receive a reminder e-mail with a direct link leading to payment. This service allows you to effectively recover potential transactions and increase order conversions.', 'comfino-payment-gateway'),
            ],
            'abandoned_payments' => [
                'title' => __('View in payment list', 'comfino-payment-gateway'),
                'type' => 'select',
                'options' => [
                    'comfino' => __('Only ComfinoPay', 'comfino-payment-gateway'),
                    'all' => __('All payments', 'comfino-payment-gateway'),
                ],
            ],
        ];

        if (getenv('COMFINO_DEV_ENV') === 'TRUE') {
            $fieldDefinitions['dev_env_vars'] = [
                'title' => __('Environment variables', 'comfino-payment-gateway'),
                'type' => 'checkbox',
                'label' => __('Use development environment variables', 'comfino-payment-gateway'),
                'default' => ConfigManager::getDefaultValue('dev_env_vars') === true ? 'yes' : 'no',
                'description' => __(
                    'Use of development environment variables with custom hosts which overwrite hosts stored in the plugin.',
                    'comfino-payment-gateway'
                ),
            ];
        }

        return $fieldDefinitions;
    }
}
