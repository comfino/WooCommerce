<?php

namespace Comfino\View\Block;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Comfino\Api\ApiClient;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\SettingsManager;
use Comfino\DebugLogger;
use Comfino\ErrorLogger;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;
use Comfino\Main;
use Comfino\Sdk\SdkAvailability;
use Comfino\View\FrontendManager;
use Comfino\View\PaywallCartSerializer;

final class PaymentGateway extends AbstractPaymentMethodType
{
    /**
     * The gateway instance.
     *
     * @var \Comfino\PaymentGateway
     */
    private $gateway;

    public function __construct()
    {
        $this->name = \Comfino\PaymentGateway::GATEWAY_ID;
    }

    /**
     * Initializes the payment method type.
     */
    public function initialize(): void
    {
    }

    /**
     * Returns if this payment method should be active. If false, the scripts will not be enqueued.
     */
    public function is_active(): bool
    {
        foreach (WC()->payment_gateways()->payment_gateways as $gateway) {
            if ($gateway instanceof \Comfino\PaymentGateway) {
                $this->gateway = $gateway;
                $this->settings = $gateway->settings;

                break;
            }
        }

        return $this->gateway !== null && $this->gateway->is_available();
    }

    /**
     * Returns an array of scripts/handles to be registered for this payment method.
     */
    public function get_payment_method_script_handles(): array
    {
        static $scriptIds = [];

        if (count($scriptIds) > 0 || !is_checkout()) {
            return $scriptIds;
        }

        /** @var \Comfino_Payment_Gateway $comfino_payment_gateway */
        global $comfino_payment_gateway;

        /* Local fallback for shoppers who cannot load the ComfinoPay CDN (usually already in the page head through
           Main::enqueueCheckoutEmergencyAssets()): a dependency of the CDN script, so it always runs before it. */
        Main::enqueueEmergencyAssets(true);

        wp_enqueue_style('comfino-item-gate', ConfigManager::getCheckoutCssUrl());

        wp_register_script(
            'comfino-blocks',
            ConfigManager::getBlocksCheckoutScriptUrl(),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n', 'comfino-emergency'],
            null,
            true
        );
        wp_script_add_data('comfino-blocks', 'crossorigin', 'anonymous');
        wp_enqueue_script('comfino-blocks');

        /* Runs after the CDN script (a failed <script src> does not stop the scripts that follow it): registers a plain
           ComfinoPay payment method when the CDN script could not register the real one. */
        wp_register_script(
            'comfino-blocks-emergency',
            FrontendManager::getLocalScriptUrl('comfino-blocks-emergency.min.js'),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'comfino-emergency', 'comfino-blocks'],
            \Comfino\PaymentGateway::VERSION,
            true
        );
        wp_enqueue_script('comfino-blocks-emergency');

        $scriptIds = ['comfino-blocks', 'comfino-blocks-emergency'];

        DebugLogger::logEvent(
            '[PAYWALL]', 'get_payment_method_script_handles registered scripts.',
            ['$scriptIds' => $scriptIds]
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations(
                'comfino-blocks',
                'comfino-payment-gateway',
                $comfino_payment_gateway->plugin_abspath() . 'languages/'
            );
        }

        return $scriptIds;
    }

    /**
     * Returns an array of key => value pairs of data made available to the payment methods script.
     */
    public function get_payment_method_data(): array
    {
        ApiClient::pinCheckoutTrackId();

        $wcCart = WC()->cart;
        // Kept in sync with Main::renderPaywallIframe(): on the order-pay page the order being paid decides.
        $orderPayOrder = Main::getOrderPayOrder();
        $authToken = FrontendManager::getAuthToken();

        $allowedProductTypes = null;
        $shopCart = null;

        if ($wcCart !== null || $orderPayOrder !== null) {
            try {
                $shopCart = Main::getCheckoutShopCart($wcCart, $orderPayOrder);
                $allowedProductTypes = SettingsManager::getAllowedProductTypes(
                    ProductTypesListTypeEnum::LIST_TYPE_PAYWALL,
                    $shopCart
                );
            } catch (\InvalidArgumentException $e) {
                DebugLogger::logEvent('[PAYWALL]', 'get_payment_method_data: cart validation failed.', ['error_message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                ErrorLogger::sendError($e, OperationContext::PaymentProcessing, (string) $e->getCode(), $e->getMessage());
            }
        }

        [$sortedProductTypes, $sortedProductTypeNames] = SettingsManager::sortPaywallProductTypes(
            $allowedProductTypes,
            SettingsManager::getProductTypes(ProductTypesListTypeEnum::LIST_TYPE_PAYWALL, false, true)
        );

        $loanAmount = $shopCart !== null ? $shopCart->getTotalAmount() : ($wcCart !== null ? (int) round($wcCart->get_total('edit') * 100) : 0);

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

        return [
            'authToken' => $authToken,
            'loggingToken' => FrontendManager::getLoggingToken(),
            'trackId' => FrontendManager::getTrackId(),
            'trackingConsent' => ConfigManager::isPaywallTrackingEnabled(),
            'consentControl' => ConfigManager::isConsentControlEnabled(),
            'loanAmount' => $loanAmount,
            'environment' => ConfigManager::isSandboxMode() ? 'sandbox' : 'production',
            'sdkScriptUrl' => ConfigManager::getSdkScriptUrl(),
            'paymentMethodAuth' => ConfigManager::getPaywallLogoAuthHash(),
            'paymentMethodLabel' => ConfigManager::getPaymentMethodLabel(),
            /* Blocks builds its own payment-method `label` node client-side (no server-rendered markup to attach a
               placeholder `<img>` to, unlike classic checkout's get_icon()), so the default logo URL must travel
               through the bootstrap config instead. */
            'defaultLogoUrl' => ConfigManager::getDefaultLogoUrl(),
            'supports' => $this->gateway ? array_filter($this->gateway->supports, [$this->gateway, 'supports']) : ['products'],
            'productTypes' => $sortedProductTypes,
            'productTypeNames' => $sortedProductTypeNames ?: null,
            'cart' => $cartPayload,
            'paywallSettings' => [
                'language' => Main::getShopLanguage(),
                'currency' => Main::getShopCurrency(),
                'customPaywallCss' => ConfigManager::getCustomCssUrl('COMFINO_PAYWALL_CUSTOM_CSS_URL'),
            ],
            /* Browser-safe shop environment payload — mirrors the shape produced by
               AbstractShopEnvironmentBuilder::buildForFrontend() in php-sdk. Replaces the deprecated
               `shopInfo` field. Kept in sync with the legacy-checkout payload built in Main::renderPaywallIframe();
               candidate for refactor into a shared WooCommerceShopEnvironmentBuilder. */
            'shopEnvironment' => [
                'platform' => 'woocommerce',
                'platformName' => 'WooCommerce',
                'platformDomain' => Main::getShopDomain(),
                'theme' => ['family' => 'woocommerce'],
                'language' => Main::getShopLanguage(),
                'currency' => Main::getShopCurrency(),
                'pageContext' => ['type' => 'checkout'],
            ],
            'directRedirect' => (bool) ConfigManager::getConfigurationValue('COMFINO_PAYWALL_DIRECT_REDIRECT'),
            'creditors' => SettingsManager::getCreditors() ?: null,
            'allowedProductsConfig' => SettingsManager::getAllowedProductsConfigForFrontend(),
            'flags' => ConfigManager::getRemoteFlags() ?: null,
            // Forwarded as received (raw PROMO included): the SDK interprets the attributes and gates on `flags`.
            'flagAttributes' => ConfigManager::getCheckoutFlagAttributes() ?: null,
            // Read by the emergency scripts (the SDK ignores it). Kept in sync with Main::renderPaywallIframe().
            'sdkUnavailable' => $sdkUnavailable,
            /* Settings of comfino-emergency.js (the classic checkout renders them as #comfino-emergency-config) and of
               the plain payment method registered by comfino-blocks-emergency.js. */
            'emergency' => Main::getEmergencyConfig(true, $sdkUnavailable) + [
                'title' => $this->gateway !== null ? wp_strip_all_tags($this->gateway->get_title()) : 'ComfinoPay',
                'note' => __(
                    'The financing offer will be chosen after you go to the ComfinoPay website.',
                    'comfino-payment-gateway'
                ),
            ],
        ];
    }
}
