<?php /** @noinspection PhpExpressionResultUnusedInspection */

namespace Comfino;

use Comfino\Api\ApiClient;
use Comfino\Api\ApiHealth;
use Comfino\Api\ApiService;
use Comfino\Api\InvalidApplicationUrl;
use Comfino\Api\SignatureFailureCounter;
use Comfino\Api\Dto\Payment\AllowedProductConfig;
use Comfino\Api\Dto\Payment\LoanQueryCriteria;
use Comfino\Api\Dto\Payment\LoanTypeEnum;
use Comfino\Common\Backend\ConfigurationManager;
use Comfino\Common\Backend\Factory\OrderFactory;
use Comfino\Common\Shop\Cart;
use Comfino\Common\Shop\Order\PromoCode;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\ConfigurationAuditTrail;
use Comfino\Configuration\SettingsManager;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;
use Comfino\Order\LoanSelection;
use Comfino\Order\OrderManager;
use Comfino\Order\ShopStatusManager;
use Comfino\PluginShared\CacheManager;
use Comfino\Queue\QueueDiagnostics;
use Comfino\Shop\Order\Customer;
use Comfino\Shop\Order\Order;
use Comfino\Shop\Order\OrderInterface;
use Comfino\Update\ReleaseCheck;
use Comfino\View\ApiKeyField;
use Comfino\View\FrontendManager;
use Comfino\View\SettingsForm;
use Comfino\View\TemplateManager;

if (!defined('ABSPATH')) {
    exit;
}

class PaymentGateway extends \WC_Payment_Gateway
{
    public const GATEWAY_ID = 'comfino';
    public const VERSION = '4.5.0';
    public const BUILD_TS = 1796989188;

    public function __construct()
    {
        $this->id = self::GATEWAY_ID;
        $this->has_fields = true;
        $this->method_title = __('ComfinoPay payments', 'comfino-payment-gateway');
        $this->method_description = __(
            'ComfinoPay is an innovative payment method for customers of e-commerce stores! These are installment payments, deferred (buy now, pay later) and corporate payments available on one platform with the help of quick integration. Grow your business with ComfinoPay!',
            'comfino-payment-gateway'
        );
        $this->description = __(
            'The wide range of ComfinoPay installment payments means fast and safe shopping without burdening your budget here and now. Unexpected expenses, larger purchases, or maybe you just prefer to pay later? With ComfinoPay you have a choice! 0% installments, Convenient Installments and deferred payments "Buy now, pay later". All so that you can enjoy shopping without worrying about your finances.',
            'comfino-payment-gateway'
        );
        $this->supports = ['products'];
        $this->title = 'ComfinoPay';

        if (is_admin() && strpos(Main::getCurrentUrl(), $this->id) === false && strpos(Main::getCurrentUrl(), 'wc-orders') === false) {
            return;
        }

        // Initialize ComfinoPay plugin.
        Main::init();

        $this->init_form_fields();
        $this->init_settings();

        add_action('admin_enqueue_scripts', [$this, 'admin_scripts']);

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_order_status_changed', [$this, 'order_status_changed'], 10, 3);

        add_filter(
            'woocommerce_available_payment_gateways',
            static function (array $gateways): array {
                if (is_wc_endpoint_url('order-pay') && ConfigManager::isAbandonedCartEnabled()) {
                    $order = wc_get_order(absint(get_query_var('order-pay')));

                    if ($order instanceof \WC_Order && $order->has_status('failed')) {
                        if (ConfigManager::getConfigurationValue('COMFINO_ABANDONED_PAYMENTS') === PaymentGateway::GATEWAY_ID) {
                            foreach ($gateways as $name => $gateway) {
                                if ($name !== PaymentGateway::GATEWAY_ID) {
                                    unset($gateways[$name]);
                                }
                            }
                        } else {
                            foreach ($gateways as $name => $gateway) {
                                if ($name !== PaymentGateway::GATEWAY_ID) {
                                    $gateway->chosen = false;
                                } else {
                                    $gateway->chosen = true;
                                }
                            }
                        }
                    }
                }

                return $gateways;
            },
            1
        );
    }

    public function is_available(): bool
    {
        // On the order-pay page the order being paid decides, not the session cart.
        return parent::is_available() && Main::paymentIsAvailable(WC()->cart, Main::getOrderPayOrder());
    }

    /**
     * Renders the standard-rendering ComfinoPay logo placeholder via WooCommerce's gateway-icon mechanism: `src` is the
     * default CDN SVG, marked `data-comfino-logo` so the SDK's DefaultPaymentMethodItemRenderer adopts this same `<img>`
     * (instead of injecting a second one) and swaps its `src` to the auth API logo while the tile is still hidden behind
     * the loader overlay (comfino-item-gate-woocommerce.css). The loader span is rendered alongside it for the same reason.
     */
    public function get_icon(): string
    {
        $icon = '<img class="comfino-payment-method-item__logo" data-comfino-logo' .
            ' src="' . esc_url(ConfigManager::getDefaultLogoUrl()) . '" alt="' . esc_attr($this->get_title()) . '" />' .
            '<span class="comfino-payment-method-item__loader" aria-hidden="true">' .
            '<span class="comfino-payment-method-item__loader-spinner"><span></span></span>' .
            '</span>';

        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    /* Shop cart checkout front logic. */

    public function payment_fields(): void
    {
        $this->generatePaywallIframe(false);
    }

    public function process_payment($order_id): array
    {
        /* Create the order with the trackId of the paywall events: sent by the frontend SDK (hidden input in the
           classic checkout, payment_data in Blocks), else the one of this checkout session's paywall render, if any. */
        $submittedTrackId = $_POST[ApiClient::TRACK_ID_REQUEST_FIELD] ?? '';

        ApiClient::pinCheckoutTrackId(
            is_string($submittedTrackId) ? sanitize_text_field(wp_unslash($submittedTrackId)) : ''
        );

        $cart = WC()->cart;
        $isOrderPay = Main::isOrderPayRequest();

        DebugLogger::logEvent(
            '[PAYMENT GATEWAY]',
            'process_payment',
            [
                'cart_id' => $cart !== null ? $cart->get_cart_hash() : null,
                '$order_id' => $order_id,
                'order_pay' => $isOrderPay,
                'comfino_loan_type' => $_POST['comfino_loan_type'] ?? 'undefined',
                'comfino_loan_term' => $_POST['comfino_loan_term'] ?? 'undefined',
                'comfino_sdk_unavailable' => $_POST['comfino_sdk_unavailable'] ?? 'undefined',
            ]
        );

        $wcOrder = wc_get_order($order_id);

        if (!$wcOrder instanceof \WC_Order) {
            wc_add_notice(
                __('There was a technical problem. Please try again in a moment and it should work!', 'comfino-payment-gateway'),
                'error'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        // Get order ID or reference based on configuration.
        if ($useOrderReference = ConfigManager::isOrderReferenceEnabled()) {
            $orderId = !empty($wcOrder->get_order_number()) ? $wcOrder->get_order_number() : (string) $order_id;
        } else {
            $orderId = (string) $order_id;
        }

        DebugLogger::logEvent(
            '[PAYMENT]',
            'Order identifier for ComfinoPay API',
            [
                'use_reference' => $useOrderReference,
                'order_id' => $orderId,
                'reference' => $wcOrder->get_order_number() ?? 'not_set',
            ]
        );

        /* Only the selection is read from the request. The amount, the installment, the amount to pay and the RRSO the
           SDK may post (comfino_loan_amount, comfino_installment_amount, comfino_to_pay, comfino_rrso) are never
           read: the amount is the order total and ComfinoPay calculates the rest. */
        $loanType = sanitize_text_field(wp_unslash($_POST['comfino_loan_type'] ?? ''));
        $loanTerm = (int) filter_var(sanitize_text_field(wp_unslash($_POST['comfino_loan_term'] ?? '0')), FILTER_VALIDATE_INT);

        /* Set by the emergency script (hidden input in the classic checkout, payment_data in Blocks) when the ComfinoPay
           payment window could not be loaded: the shopper saw no offer, so no posted selection is used and the order
           goes out with the default offer, chosen again by the shopper on the ComfinoPay application pages. */
        $rawSdkUnavailable = $_POST['comfino_sdk_unavailable'] ?? '';
        $sdkUnavailable = is_string($rawSdkUnavailable) && sanitize_text_field(wp_unslash($rawSdkUnavailable)) === '1';

        // Optional customer-entered promotional code (hidden input in the classic checkout, payment_data in Blocks).
        $rawPromoCode = $_POST[PromoCode::REQUEST_FIELD] ?? null;
        $promoCode = PromoCode::normalize(is_string($rawPromoCode) ? sanitize_text_field(wp_unslash($rawPromoCode)) : null);

        if ($loanType === 'undefined') {
            $loanType = '';
        }

        try {
            $shopCart = self::getPaymentShopCart($wcOrder, $isOrderPay ? null : $cart);
        } catch (\Throwable $e) {
            wc_add_notice(FrontendManager::processError('Shop cart creation error', $e, null, null, null, '[ERROR]', OperationContext::OrderCreation)['title'], 'error');

            return ['result' => 'failure', 'redirect' => ''];
        }

        // The selection posted by the paywall, validated against the allowed product types and term bounds.
        $allowedProductTypes = LoanSelection::getAllowedProductTypes($shopCart);
        $allowedProductsConfig = SettingsManager::getAllowedProductsConfigForFrontend();
        $directRedirect = (bool) ConfigManager::getConfigurationValue('COMFINO_PAYWALL_DIRECT_REDIRECT');
        // Direct redirect mode renders no payment window, so its default offer is not an emergency.
        $sdkEmergency = $sdkUnavailable && !$directRedirect;
        $postedSelection = $sdkEmergency
            ? null
            : LoanSelection::validate($loanType, $loanTerm, $allowedProductTypes, $allowedProductsConfig);

        /* The selection is checked against the offers for the order amount (the API does not check the term). A type
           or term that is not offered, or no usable selection at all, is replaced, never refused: a safe default
           product is better than a lost order, because the shopper still sees and confirms the real offer on the
           ComfinoPay application page after the redirect. Direct redirect mode renders no paywall and fires no
           selection event, so the default product is the documented behaviour there. */
        $offers = $this->getOffers($shopCart, $apiErrorMessage);
        $resolved = LoanSelection::resolve($postedSelection, $offers);
        $selection = $resolved['selection'];

        if ($selection !== null && $resolved['source'] === 'default') {
            // The default is checked against the allowlist too; its term comes from the API's own offer.
            $selection = LoanSelection::validate($selection[0], $selection[1], $allowedProductTypes);
        }

        if ($selection === null) {
            wc_add_notice(
                $apiErrorMessage ?? __('Preselected financial offer data incomplete. Please try again.', 'comfino-payment-gateway'),
                'error'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        /* The report and the substitution record are written only once ComfinoPay accepted the application: a checkout
           that fails (validation, API error) and is submitted again must not leave a note and a count per attempt. */
        $notPostedReport = null;

        if ($sdkEmergency) {
            $resolved['reason'] = LoanSelection::REASON_SDK_UNAVAILABLE;
            $notPostedReport = [LoanSelection::CODE_SDK_UNAVAILABLE, ['comfino_loan_type', 'comfino_loan_term']];
        } elseif ($postedSelection === null && !$directRedirect) {
            $missingFields = array_keys(array_filter([
                'comfino_loan_type' => $loanType === '',
                'comfino_loan_term' => $loanTerm === 0,
            ]));

            if (empty($missingFields)) {
                // Both fields were posted, but the selection is not acceptable (tampered or disallowed).
                $missingFields = ['comfino_loan_type', 'comfino_loan_term'];
            }

            $notPostedReport = [LoanSelection::CODE_DEFAULTED, $missingFields];
        }

        $loanType = (string) $selection[0];
        $loanTerm = (int) $selection[1];

        // Direct redirect mode posts no selection by design: its default product is not a replacement.
        $recordSubstitution = $resolved['reason'] !== null && !($directRedirect && $postedSelection === null);

        $shopCustomer = OrderManager::getShopCustomerFromOrder($wcOrder);
        $returnUrl = $this->get_return_url($wcOrder);

        $order = $this->createOrder($orderId, $loanType, $loanTerm, $returnUrl, $shopCart, $shopCustomer, $promoCode, $directRedirect);

        // Perform comprehensive validation before sending credit application.
        $validationErrors = $this->validatePaymentData($order, $wcOrder);

        if (!empty($validationErrors)) {
            DebugLogger::logEvent(
                '[PAYMENT]',
                'Validation failed',
                ['errors' => $validationErrors, '$order_id' => $order_id]
            );

            if ($this->isBlocksCheckout()) {
                wc_add_notice(implode("\n", $validationErrors), 'error');
            } else {
                foreach ($validationErrors as $error) {
                    wc_add_notice($error, 'error');
                }
            }

            return ['result' => 'failure', 'redirect' => ''];
        }

        DebugLogger::logEvent(
            '[PAYMENT]',
            'Validation passed - proceeding with order creation',
            [
                '$cartTotalValue' => $shopCart->getTotalValue(),
                '$loanAmount' => $order->getCart()->getTotalAmount(),
                '$loanType' => (string) $order->getLoanParameters()->getType(),
                '$loanTerm' => $order->getLoanParameters()->getTerm(),
                '$shopCart' => $shopCart->getAsArray(),
            ]
        );

        /* What is sent, stored on the order before the request: the status notification is answered with it, and the
           order is marked paid only for this amount. */
        OrderManager::storeSentOrderData($wcOrder, $loanType, $loanTerm, $shopCart->getTotalValue());

        try {
            $response = ApiClient::getInstance()->createOrder($order);

            ApiHealth::recordSuccess();

            if (!$this->isAllowedApplicationUrl($response->applicationUrl)) {
                DebugLogger::logEvent(
                    '[CREATE_ORDER_APPLICATION_URL_REJECTED]',
                    'process_payment',
                    [
                        'order_id' => $orderId,
                        '$applicationUrl' => $response->applicationUrl,
                        '$apiHost' => ApiClient::getInstance()->getApiHost(),
                    ]
                );

                /* Thrown before the cart is emptied and the stock reduced, so that the customer keeps a usable
                   cart and can retry the payment - the catch block below reports the error and shows a notice. */
                throw new InvalidApplicationUrl(
                    __(
                        'Invalid payment address received from the payment gateway. Please try again or choose another payment method.',
                        'comfino-payment-gateway'
                    )
                );
            }

            if ($wcOrder->get_status() === 'failed') {
                $wcOrder->update_status('pending');
            }

            $wcOrder->add_order_note(__("ComfinoPay create order", 'comfino-payment-gateway'));

            if ($notPostedReport !== null) {
                LoanSelection::reportNotPosted($notPostedReport[0], $notPostedReport[1], $this->isBlocksCheckout());
            }

            if ($recordSubstitution) {
                LoanSelection::recordSubstitution(
                    $wcOrder,
                    $resolved['requested'],
                    [$loanType, $loanTerm],
                    $resolved['reason']
                );
            } else {
                // An earlier application for this order (order-pay retry) may have been sent with a substitute.
                LoanSelection::clearSubstitution($wcOrder);
            }

            wc_reduce_stock_levels($wcOrder);

            // Mark order stock as reduced to enable stock restoration on cancellation.
            $wcOrder->get_data_store()->set_stock_reduced($wcOrder->get_id(), true);

            /* The session cart was turned into this order on the regular checkout. An existing order paid on the
               order-pay page has nothing to do with the session cart: leave it alone. */
            if (!$isOrderPay && $cart !== null) {
                $cart->empty_cart();
            }

            // The order is created: the next checkout starts a new journey (own trackId).
            ApiClient::releaseCheckoutTrackId();

            $result = ['result' => 'success', 'redirect' => $response->applicationUrl];
        } catch (\Throwable $e) {
            $apiError = ApiClient::processApiError(
                'Order creation error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)',
                $e,
                OperationContext::OrderCreation
            );

            /* Never show raw exception text (cURL errors, API responses) to the customer. The rejected application URL
               carries its own translated customer message. */
            wc_add_notice($e instanceof InvalidApplicationUrl ? $e->getMessage() : $apiError['title'], 'error');

            $result = ['result' => 'failure', 'redirect' => ''];
        } finally {
            if (($apiRequest = ApiClient::getInstance()->getRequest()) !== null) {
                DebugLogger::logEvent(
                    '[CREATE_ORDER_API_REQUEST]',
                    'createOrder',
                    ['order_id' => $order_id, 'request_body_length' => strlen($apiRequest->getRequestBody())]
                );
            }
        }

        return $result;
    }

    /**
     * The ComfinoPay cart of an order payment: always built from the order, so the amount and items sent to ComfinoPay
     * are those of the order being paid (on the order-pay page the session cart can hold anything). On the regular
     * checkout the order was just created from the session cart, so both give the same total; a difference is logged.
     *
     * @param \WC_Cart|null $sessionCart Session cart of a regular checkout, null on the order-pay page
     *
     * @throws \InvalidArgumentException If the order total is negative
     */
    public static function getPaymentShopCart(\WC_Order $wcOrder, ?\WC_Cart $sessionCart): Cart
    {
        $shopCart = OrderManager::getShopCartFromOrder($wcOrder);

        if ($sessionCart !== null && count($sessionCart->get_cart()) > 0) {
            try {
                $sessionTotal = OrderManager::getShopCart($sessionCart)->getTotalValue();

                if ($sessionTotal !== $shopCart->getTotalValue()) {
                    DebugLogger::logEvent('[PAYMENT]', 'Order total differs from the session cart total.', [
                        'order_id' => $wcOrder->get_id(),
                        'order_total' => $shopCart->getTotalValue(),
                        'cart_total' => $sessionTotal,
                    ]);
                }
            } catch (\Throwable $e) {
                // Diagnostics only: the order cart is what is sent.
            }
        }

        return $shopCart;
    }

    public function order_status_changed(int $order_id, string $status_old, string $status_new): void
    {
        ShopStatusManager::orderStatusUpdateEventHandler(wc_get_order($order_id), $status_old, $status_new);
    }

    /* Shop admin backend logic. */

    public function init_form_fields(): void
    {
        $this->form_fields = SettingsForm::getFormFields();
    }

    public function admin_options(): void
    {
        global $wp, $wp_version;

        $activeTab = $this->getSubsection();

        $viewVariables = [
            'wp' => $wp,
            'title' => $this->method_title,
            'description' => $this->method_description,
            'active_tab' => $activeTab,
            'support_email_address' => SettingsForm::COMFINO_SUPPORT_EMAIL,
            'support_email_subject' => sprintf(
            /* translators: 1: WordPress version 2: WooCommerce version 3: ComfinoPay plugin version */
                __('WordPress %1$s WooCommerce %2$s ComfinoPay %3$s - question', 'comfino-payment-gateway'),
                $wp_version,
                WC_VERSION,
                self::VERSION
            ),
            'support_email_body' => sprintf(
                'WordPress %1$s WooCommerce %2$s ComfinoPay %3$s, PHP %s',
                $wp_version,
                WC_VERSION,
                self::VERSION,
                PHP_VERSION
            ),
            'contact_msg1' => __('Do you want to ask about something? Write to us at', 'comfino-payment-gateway'),
            'contact_msg2' => sprintf(
            /* translators: s%: ComfinoPay support telephone */
                __('or contact us by phone. We are waiting on the number: %s. We will answer all your questions!', 'comfino-payment-gateway'),
                SettingsForm::COMFINO_SUPPORT_PHONE
            ),
            'plugin_version' => self::VERSION,
            'comfino_logo_img' => FrontendManager::renderAdminLogo(),
            'comfino_logo_allowed_html' => FrontendManager::getImageAllowedHtml(),
            'cache_root_path' => Main::getCacheRootPath(),
            'cache_path' => Main::getCachePath(),
        ];

        /* "What's new" HTML of the latest release, shown in the config header (all tabs) - but only when a newer
           version is available (hidden when up to date). Reduced to text formatting: no links, no images. */
        $githubVersionData = ReleaseCheck::getReleaseData();
        $updateAvailable = (
            is_array($githubVersionData) &&
            !empty($githubVersionData['github_version']) &&
            !empty($githubVersionData['description_html']) &&
            version_compare($githubVersionData['github_version'], PaymentGateway::VERSION, '>')
        );
        $viewVariables['release_description'] = $updateAvailable
            ? ReleaseCheck::sanitizeDescription((string) $githubVersionData['description_html'])
            : '';
        $viewVariables['update_available_message'] = $updateAvailable
            ? sprintf(
                /* translators: 1: Available plugin version 2: Current plugin version */
                __('New ComfinoPay %1$s plugin version is available. You are using %2$s version. Please update your ComfinoPay plugin.', 'comfino-payment-gateway'),
                $githubVersionData['github_version'],
                self::VERSION
            )
            : '';

        if ($activeTab === 'plugin_diagnostics') {
            $viewVariables['shop_info'] = sprintf(
                'WooCommerce Comfino %1$s, WordPress %2$s, WooCommerce %3$s, PHP %4$s, web server %5$s, database %6$s',
                ...array_values(ConfigManager::getEnvironmentInfo([
                    'plugin_version',
                    'wordpress_version',
                    'shop_version',
                    'php_version',
                    'server_software',
                    'database_version',
                ]))
            );
            $viewVariables['errors_log'] = ErrorLogger::getLoggerInstance()->getErrorLog(SettingsForm::ERROR_LOG_NUM_LINES);
            $viewVariables['debug_log'] = DebugLogger::getLoggerInstance()->getDebugLog(SettingsForm::DEBUG_LOG_NUM_LINES);
            $viewVariables['api_host'] = ApiClient::getInstance()->getApiHost();
            $viewVariables['shop_domain'] = Main::getShopDomain();
            $viewVariables['widget_key'] = ConfigManager::getWidgetKey();
            $viewVariables['is_dev_env'] = ConfigManager::useDevEnvVars();
            $viewVariables['build_ts'] = \DateTime::createFromFormat('U', self::BUILD_TS)->format('Y-m-d H:i:s');

            // Get GitHub version information (reuses the release data already read above for the header description).
            $viewVariables['github_version'] = !empty($githubVersionData['github_version']) ? $githubVersionData['github_version'] : null;
            $viewVariables['github_version_checked_at'] = !empty($githubVersionData['checked_at']) ? $githubVersionData['checked_at'] : null;
            // WordPress.org changelog only: no links to downloads outside WordPress.org (guideline 8).
            $viewVariables['release_notes_url'] = ReleaseCheck::WORDPRESS_ORG_CHANGELOG_URL;
            // Release check state (last/next check, failures, whether transients persist).
            $viewVariables['release_check'] = ReleaseCheck::getDiagnostics();
            $viewVariables['auto_updates_enabled'] = in_array(plugin_basename(Main::getPluginFile()), (array) get_site_option(implode('_', ['auto', 'update', 'plugins']), []), true);
            // Connection, request queue, plugin files, audit trail, rejected signatures, defaulted selections.
            $viewVariables = array_merge($viewVariables, self::getDiagnosticsStateVariables());
        } else {
            $viewVariables['settings_html'] = $this->generate_settings_html(SettingsForm::getFormFields($activeTab), false);
        }

        $viewVariables['settings_allowed_html'] = FrontendManager::getAdminPanelAllowedHtml();

        TemplateManager::renderView('configuration', 'admin', $viewVariables);
    }

    /**
     * View variables of the state section of the Plugin diagnostics tab (views/admin/_configure/diagnostics-state.php).
     * Each part is read on its own: a part that fails is shown as unavailable, never breaks the tab.
     *
     * @return array<string, mixed>
     */
    public static function getDiagnosticsStateVariables(): array
    {
        $read = static function (callable $reader, $fallback) {
            try {
                return $reader();
            } catch (\Throwable $e) {
                return $fallback;
            }
        };

        $loanSelectionDefaults = [];

        foreach ([LoanSelection::CODE_DEFAULTED, LoanSelection::CODE_SDK_UNAVAILABLE] as $code) {
            $state = $read(static function () use ($code): ?array {
                return LoanSelection::getOccurrenceState($code);
            }, null);

            if ($state !== null) {
                $loanSelectionDefaults[] = ['code' => $code, 'count' => $state['count'], 'since' => $state['since']];
            }
        }

        return [
            'queue_diagnostics' => $read([QueueDiagnostics::class, 'collect'], null),
            'queue_drain_url' => $read(static function (): string {
                return ApiService::getEndpointUrl('processQueue');
            }, ''),
            'release_files' => [
                'consistent' => Main::RELEASE_VERSION === self::VERSION,
                'release_version' => Main::RELEASE_VERSION,
                'gateway_version' => self::VERSION,
            ],
            // Newest first.
            'config_audit_entries' => array_reverse($read([ConfigurationAuditTrail::class, 'getEntries'], [])),
            'signature_failures' => $read([SignatureFailureCounter::class, 'getState'], null),
            'loan_selection_defaults' => $loanSelectionDefaults,
        ];
    }

    public function process_admin_options(): bool
    {
        $activeTab = $this->getSubsection();

        $configurationOptions = $this->get_post_data();
        $configurationOptionsToSave = [];
        $optionsMap = array_flip(ConfigManager::CONFIG_OPTIONS_MAP);
        $errorMessages = [];

        foreach (SettingsForm::getFormFields($activeTab) as $key => $field) {
            if (($fieldType = $this->get_field_type($field)) === 'hidden' || $fieldType === 'title') {
                continue;
            }

            $fieldKey = $this->get_field_key($key);

            if (isset($optionsMap[$key]) && (ConfigManager::getConfigurationValueType($optionsMap[$key]) & ConfigurationManager::OPT_VALUE_TYPE_BOOL)) {
                if (isset($configurationOptions[$fieldKey])) {
                    $configurationOptions[$fieldKey] = 'yes';
                } else {
                    $configurationOptions[$fieldKey] = 'no';
                }
            }

            if ($activeTab === 'sale_settings') {
                $productCategories = array_keys(ConfigManager::getAllProductCategories());
                $productCategoryFilters = [];

                foreach ($configurationOptions['product_categories'] as $productType => $categoryIds) {
                    $productCategoryFilters[$productType] = array_values(array_diff(
                        $productCategories,
                        explode(',', $configurationOptions['product_categories'][$productType])
                    ));
                }

                $configurationOptionsToSave[$optionsMap['product_category_filters']] = $productCategoryFilters;
            } elseif (array_key_exists($fieldKey, $configurationOptions)) {
                try {
                    if ($configurationOptions[$fieldKey] === 'yes' || $configurationOptions[$fieldKey] === 'no') {
                        $configurationOptionsToSave[$optionsMap[$key]] = ($configurationOptions[$fieldKey] === 'yes');
                    } elseif ($key === 'widget_offer_types' || $key === 'checkout_product_types') {
                        $configurationOptions[$fieldKey] = implode(',', $configurationOptions[$fieldKey]);
                        $configurationOptionsToSave[$optionsMap[$key]] = explode(',', $this->get_field_value($key, $field, $configurationOptions));
                    } else {
                        $configurationOptionsToSave[$optionsMap[$key]] = $this->get_field_value($key, $field, $configurationOptions);
                    }
                } catch (\Exception $e) {
                    $errorMessages[] = $e->getMessage();
                }
            } elseif ($key === 'widget_offer_types' || $key === 'checkout_product_types') {
                $configurationOptionsToSave[$optionsMap[$key]] = [];
            }
        }

        $result = SettingsForm::processForm($activeTab, $configurationOptionsToSave, $configurationOptions);
        $errorMessages = array_merge($errorMessages, $result['errorMessages']);

        if (!empty($result['apiKeyVerified']) && class_exists('WC_Admin_Settings')) {
            \WC_Admin_Settings::add_message(__('API key verified.', 'comfino-payment-gateway'));
        }

        if (count($errorMessages) > 0) {
            foreach ($errorMessages as $errorMessage) {
                $this->add_error($errorMessage);
            }

            $this->display_errors();

            if (!$result['success']) {
                return false;
            }
        }

        return true;
    }

    public function admin_scripts($hook): void
    {
        if ($hook === 'woocommerce_page_wc-settings') {
            FrontendManager::includeLocalScripts(
                ['tree.min.js', 'payment-settings.js'],
                ['payment-settings.js' => ['jquery']],
                false,
                false,
                self::VERSION
            );
            FrontendManager::includeLocalStyles(['comfino-release-description.css'], [], self::VERSION, false);
        }
    }

    public function generate_hidden_html(string $key, array $data): string
    {
        if (is_array($optionValue = ConfigManager::getConfigurationValueByInternalName($key))) {
            $optionValue = implode(',', $optionValue);
        }

        return FrontendManager::renderHiddenInput(
            $this->get_field_key($key),
            $optionValue,
            $data,
            $this
        );
    }

    /**
     * Masked API key field (production_key, sandbox_key): the stored key is never written into the page.
     */
    public function generate_comfino_api_key_html(string $key, array $data): string
    {
        return ApiKeyField::render(
            $this->get_field_key($key),
            (string) ConfigManager::getConfigurationValueByInternalName($key),
            $data
        );
    }

    /**
     * Returns the submitted key as entered (empty when the field was left untouched). What the save does with it (keep
     * the stored key, set a new one or clear it) is decided by SettingsForm::processForm() with ApiKeyField::resolve().
     *
     * @param string $key
     * @param string|null $value
     */
    public function validate_comfino_api_key_field($key, $value): string
    {
        return is_string($value) ? trim(sanitize_text_field(wp_unslash($value))) : '';
    }

    public function generate_checkboxset_html(string $key, $data): string
    {
        if (!is_array($optionValue = ConfigManager::getConfigurationValueByInternalName($key))) {
            $optionValue = explode(',', $optionValue);
        }

        return FrontendManager::renderCheckboxSet(
            $this->get_field_key($key),
            $optionValue,
            $data,
            $this
        );
    }

    public function generate_product_category_filter_group_html(string $key, array $data): string
    {
        return FrontendManager::renderProductCategoryFilterGroup($data);
    }

    public function generate_product_id_filter_html(string $key, array $data): string
    {
        return FrontendManager::renderProductIdFilter($data);
    }

    public function generate_allowed_products_config_html(string $key, array $data): string
    {
        return FrontendManager::renderAllowedProductsConfig($data);
    }

    public function generate_cart_value_limits_config_html(string $key, array $data): string
    {
        return FrontendManager::renderCartValueLimitsConfig($data);
    }

    public function generate_hr_html(string $key, array $data): string
    {
        return '<tr><td colspan="2"><hr style="margin: 1.5em 0"></td></tr>';
    }

    public function generatePaywallIframe(bool $isPaymentBlock): string
    {
        // On the order-pay page the paywall is for the order being paid (its total and items), not the session cart.
        $orderPayOrder = Main::getOrderPayOrder();

        if (WC()->cart === null && $orderPayOrder === null) {
            return '';
        }

        return Main::renderPaywallIframe(WC()->cart, $this->get_order_total(), $isPaymentBlock, $orderPayOrder);
    }

    public function getTotal(): float
    {
        return absint(get_query_var('order-pay')) > 0 || WC()->cart !== null ? $this->get_order_total() : 0;
    }

    private function getSubsection(): string
    {
        check_admin_referer('comfino_settings', 'comfino_nonce');

        $active_tab = sanitize_key(wp_unslash($_GET['subsection'] ?? 'payment_settings'));

        if (!in_array(
            $active_tab,
            [
                'payment_settings',
                'sale_settings',
                'widget_settings',
                'abandoned_cart_settings',
                'developer_settings',
                'plugin_diagnostics',
            ],
            true
        )) {
            $active_tab = 'payment_settings';
        }

        return $active_tab;
    }

    /**
     * Checks whether an API supplied payment application URL is safe to redirect the customer to.
     *
     * The URL is taken from the ComfinoPay API response, so it is only as trustworthy as that response. To be
     * accepted, it must be an absolute HTTPS URL pointing at the same registrable domain as the configured API
     * host, which keeps a spoofed or tampered response from turning the shop checkout into an open redirect.
     *
     * @param string|null $applicationUrl
     */
    private function isAllowedApplicationUrl($applicationUrl): bool
    {
        if (empty($applicationUrl) || !is_string($applicationUrl)) {
            return false;
        }

        $urlParts = wp_parse_url($applicationUrl);

        if (!is_array($urlParts) || empty($urlParts['host']) || empty($urlParts['scheme'])) {
            return false;
        }

        /* Plain HTTP is tolerated only in a local development environment, where the API host is usually
           an unencrypted service running on the developer machine. */
        if (strtolower($urlParts['scheme']) !== 'https' && !ConfigManager::useDevEnvVars()) {
            return false;
        }

        /* In a local development environment the API host, paywall host and application URL host are
           typically separate ad-hoc container/tunnel hostnames that share no common registrable domain,
           so the same-domain check below does not apply there. */
        if (ConfigManager::useDevEnvVars()) {
            return true;
        }

        $host = strtolower($urlParts['host']);
        $allowedDomain = $this->getApplicationUrlDomain(ApiClient::getInstance()->getApiHost());

        if ($allowedDomain === '') {
            return false;
        }

        return $host === $allowedDomain || substr($host, -(strlen($allowedDomain) + 1)) === '.' . $allowedDomain;
    }

    /**
     * Reduces an API host to the registrable domain every ComfinoPay service of that environment shares,
     * so that the payment gateway host does not have to be configured separately from the API host.
     */
    private function getApplicationUrlDomain(string $apiHost): string
    {
        $host = wp_parse_url($apiHost, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            // A bare host name without a scheme is not recognized by wp_parse_url() as a host component.
            $host = preg_replace('#^.*://|[:/].*$#', '', $apiHost);
        }

        $host = strtolower(trim((string) $host));
        $labels = explode('.', $host);

        if (count($labels) < 2) {
            return $host;
        }

        return implode('.', array_slice($labels, -2));
    }

    /**
     * Detects if the current checkout is using WooCommerce Blocks.
     */
    private function isBlocksCheckout(): bool
    {
        // Primary check: REST API request.
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }

        // Secondary check: WooCommerce Store API.
        if (function_exists('wc_is_rest_api_request') && wc_is_rest_api_request()) {
            return true;
        }

        // Tertiary check: Request URI contains Store API path.
        if (isset($_SERVER['REQUEST_URI']) && strpos(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), '/wp-json/wc/store/') !== false) {
            return true;
        }

        return false;
    }

    /**
     * Validates payment data from the Order object before processing.
     *
     * @return string[] Array of error messages, empty if validation passes.
     */
    private function validatePaymentData(OrderInterface $order, \WC_Order $wcOrder): array
    {
        $errors = [];

        // 1. Validate customer e-mail.
        $customerEmail = $order->getCustomer()->getEmail();

        if (empty($customerEmail) || !is_email($customerEmail)) {
            $errors[] = __('Invalid customer e-mail address. Please check your account contact data.', 'comfino-payment-gateway');
        }

        // 2. Validate phone number.
        $phoneNumber = $order->getCustomer()->getPhoneNumber();

        if (empty($phoneNumber)) {
            $errors[] = __(
                'Phone number is required. Please add a phone number to your billing or delivery address.',
                'comfino-payment-gateway'
            );
        }

        // 3. Validate customer names.
        if (empty(trim($order->getCustomer()->getFirstName()))) {
            $errors[] = __('First name is required.', 'comfino-payment-gateway');
        }

        if (empty(trim($order->getCustomer()->getLastName()))) {
            $errors[] = __('Last name is required.', 'comfino-payment-gateway');
        }

        // 4. Validate cart data.
        $cartItems = $order->getCart()->getItems();

        if (empty($cartItems)) {
            $errors[] = __('Cart is empty. Please add products to your cart.', 'comfino-payment-gateway');
        }

        // 5. Validate order amount.
        if ($order->getCart()->getTotalAmount() <= 0) {
            $errors[] = __('Cart total amount must be greater than zero.', 'comfino-payment-gateway');
        }

        // 6. Validate payment availability (for the order being paid, whatever the session cart holds).
        if (!Main::paymentIsAvailable(null, $wcOrder)) {
            $errors[] = __(
                'ComfinoPay payment is not available for this cart. Please check cart amount and product types.',
                'comfino-payment-gateway'
            );
        }

        if (!empty($errors)) {
            // Do not call validation at ComfinoPay API side if any errors detected locally.
            return $errors;
        }

        try {
            // Call ComfinoPay API validation as a second step of order validation if no errors detected locally.
            $validationResult = ApiClient::getInstance()->validateOrder($order);
        } catch (\Throwable $e) {
            return [
                ApiClient::processApiError(
                    'Order validation error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)',
                    $e,
                    OperationContext::OrderCreation
                )['title'],
            ];
        }

        if (!$validationResult->success) {
            $errors = self::escapeApiMessages($validationResult->errors);
        }

        return $errors;
    }

    /**
     * Messages from the ComfinoPay API shown as checkout notices: plain text, never markup (a message could echo
     * request data such as product names). Plugin messages are not passed through here.
     *
     * @param mixed[] $messages
     *
     * @return string[]
     */
    public static function escapeApiMessages(array $messages): array
    {
        return array_values(array_map(
            static function ($message): string {
                return esc_html(is_scalar($message) ? (string) $message : (string) wp_json_encode($message));
            },
            $messages
        ));
    }

    /**
     * Offers for the order amount, reduced to type and terms (LoanSelection::normalizeOffers()), cached for a few
     * minutes per amount, type filter and term limits so a retried order does not ask the API again.
     *
     * @param string|null $errorMessage Set to the customer-facing error title when the API call fails.
     *
     * @return array<int, array{type: string, loanTerm: int, terms: int[]}>|null Null when the API could not be asked
     */
    private function getOffers(Cart $shopCart, ?string &$errorMessage = null): ?array
    {
        $errorMessage = null;
        $loanAmount = $shopCart->getTotalValue();

        try {
            $allowedProductTypes = SettingsManager::getAllowedProductTypes(
                ProductTypesListTypeEnum::LIST_TYPE_PAYWALL,
                $shopCart
            );
            $allowedProductsConfig = self::buildAllowedProductsConfig();
            $cacheKey = LoanSelection::getOffersCacheKey(
                $loanAmount,
                $allowedProductTypes,
                SettingsManager::getAllowedProductsConfigForFrontend()
            );

            if (is_array($offers = self::readOffersCache($cacheKey))) {
                return $offers;
            }

            $criteria = new LoanQueryCriteria($loanAmount, null, null, null, $allowedProductTypes, null, $allowedProductsConfig);
            $offers = LoanSelection::normalizeOffers(
                ApiClient::getInstance()->getFinancialProducts($criteria)->financialProducts
            );

            ApiHealth::recordSuccess();

            self::writeOffersCache($cacheKey, $offers);

            return $offers;
        } catch (\Throwable $e) {
            $errorMessage = ApiClient::processApiError(
                'Financial offers retrieving error on page "' . Main::getCurrentPath() . '" (ComfinoPay API)',
                $e,
                OperationContext::PaymentProcessing
            )['title'];

            return null;
        }
    }

    /**
     * @return mixed Cached offers, null when absent or unreadable
     */
    private static function readOffersCache(string $cacheKey)
    {
        try {
            return CacheManager::get($cacheKey);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function writeOffersCache(string $cacheKey, array $offers): void
    {
        try {
            CacheManager::set($cacheKey, $offers, LoanSelection::OFFERS_CACHE_TTL);
        } catch (\Throwable $e) {
            // The cache is an optimization only.
        }
    }

    private function createOrder(
        string $orderId,
        string $loanType,
        int $loanTerm,
        string $returnUrl,
        Cart $shopCart,
        Customer $shopCustomer,
        ?string $promoCode = null,
        ?bool $directRedirect = null
    ): Order
    {
        return (new OrderFactory())->createOrder(
            $orderId,
            $shopCart->getTotalValue(),
            $shopCart->getDeliveryCost(),
            $loanTerm,
            new LoanTypeEnum($loanType, false),
            $shopCart->getCartItems(),
            $shopCustomer,
            $returnUrl,
            ApiService::getEndpointUrl('transactionStatus'),
            SettingsManager::getAllowedProductTypes(ProductTypesListTypeEnum::LIST_TYPE_PAYWALL, $shopCart),
            $shopCart->getDeliveryNetCost(),
            $shopCart->getDeliveryTaxRate(),
            $shopCart->getDeliveryTaxValue(),
            null,
            self::buildAllowedProductsConfig(),
            $promoCode,
            $directRedirect
        );
    }

    /**
     * @return AllowedProductConfig[]|null
     */
    private static function buildAllowedProductsConfig(): ?array
    {
        $normalized = SettingsManager::getAllowedProductsConfigForFrontend();

        if ($normalized === null) {
            return null;
        }

        $result = [];

        foreach ($normalized as $entry) {
            try {
                $result[] = new AllowedProductConfig(
                    new LoanTypeEnum($entry['type']),
                    $entry['maxTerm'] ?? null,
                    $entry['minTerm'] ?? null,
                    $entry['terms'] ?? null
                );
            } catch (\Throwable $e) {
                DebugLogger::logEvent(
                    '[ALLOWED_PRODUCTS_CONFIG]',
                    'Invalid allowed product config entry skipped.',
                    ['$entry' => $entry, '$error' => $e->getMessage()]
                );
            }
        }

        return !empty($result) ? $result : null;
    }
}
