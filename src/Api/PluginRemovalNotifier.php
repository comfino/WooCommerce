<?php

namespace Comfino\Api;

use Comfino\Common\Api\Client;
use Comfino\Common\Backend\Factory\ApiClientFactory;
use Comfino\Main;
use Comfino\PaymentGateway;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Notifies ComfinoPay that the plugin was deleted (PUT /v1/log-plugin-remove, called by Main::uninstall()).
 *
 * WordPress runs uninstall.php for an inactive plugin, often after WooCommerce itself was deactivated or deleted. Without
 * WooCommerce, ConfigManager, ApiClient and PaymentGateway can't be loaded (they depend on WC_Payment_Gateway), so this
 * class reads the gateway settings option directly and builds its own API client. Create it before the settings are
 * deleted: it needs the API key.
 */
final class PluginRemovalNotifier
{
    /** Option of the gateway settings (WC_Settings_API::get_option_key(): 'woocommerce_' . gateway ID . '_settings'). */
    public const SETTINGS_OPTION = 'woocommerce_comfino_settings';

    /* An admin action, not a storefront render: allow the full retry budget (see ApiClient::MAX_CONNECT_TIMEOUT). */
    private const CONNECT_TIMEOUT = 3;
    private const TRANSFER_TIMEOUT = 10;
    private const CONNECT_ATTEMPTS = 3;

    /** @var Client */
    private $apiClient;

    private function __construct(Client $apiClient)
    {
        $this->apiClient = $apiClient;
    }

    /**
     * Returns null when no API key is set: a shop that never configured the service is not reported (WordPress.org
     * guideline 7).
     */
    public static function create(string $pluginFile): ?self
    {
        $settings = get_option(self::SETTINGS_OPTION);

        if (!is_array($settings)) {
            return null;
        }

        $sandboxMode = ($settings['sandbox_mode'] ?? 'no') === 'yes';
        $apiKey = trim((string) ($settings[$sandboxMode ? 'sandbox_key' : 'production_key'] ?? ''));

        if ($apiKey === '') {
            return null;
        }

        // Same rule as ConfigManager::getApiHost() and ApiClient::getDevEnvCurlOptions().
        $apiHost = null;
        $curlOptions = [];

        if (getenv('COMFINO_DEV_ENV') === 'TRUE' && ($settings['dev_env_vars'] ?? 'no') === 'yes' && getenv('COMFINO_DEV_API_HOST')) {
            $apiHost = (string) getenv('COMFINO_DEV_API_HOST');

            if (stripos($apiHost, 'http://') === 0) {
                $curlOptions = [
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                ];
            }
        }

        $wooCommerceLoaded = class_exists('WC_Payment_Gateway', false);
        $shopDomain = $wooCommerceLoaded ? Main::getShopDomain() : self::getHomeDomain();
        $pluginVersion = get_file_data($pluginFile, ['Version' => 'Version'])['Version'] ?? '';

        $apiClient = (new ApiClientFactory())->createClient(
            $apiKey,
            sprintf(
                'WC Comfino [%s], WP [%s], WC [%s], PHP [%s], %s',
                $pluginVersion !== '' ? $pluginVersion : 'unknown',
                get_bloginfo('version'),
                defined('WC_VERSION') ? WC_VERSION : 'n/a',
                PHP_VERSION,
                $shopDomain
            ),
            $apiHost,
            Main::getShopLanguage(),
            self::CONNECT_TIMEOUT,
            self::TRANSFER_TIMEOUT,
            self::CONNECT_ATTEMPTS,
            $curlOptions
        );

        $apiClient->setClientHostName($shopDomain);

        if ($wooCommerceLoaded) {
            $apiClient->addCustomHeader('Comfino-Build-Timestamp', (string) PaymentGateway::BUILD_TS);
        }

        if ($sandboxMode) {
            $apiClient->enableSandboxMode();
        }

        return new self($apiClient);
    }

    /**
     * Sends the notification. False when the request couldn't be sent (connection failures are retried by the client)
     * or the API rejected it with an error status.
     */
    public function notify(): bool
    {
        return $this->apiClient->notifyPluginRemoval();
    }

    public function getApiClient(): Client
    {
        return $this->apiClient;
    }

    /**
     * Host (with a non-default port) of the site home URL: Main::getShopDomain() needs WooCommerce (shop page link).
     */
    private static function getHomeDomain(): string
    {
        $homeUrl = home_url();
        $domain = (string) wp_parse_url($homeUrl, PHP_URL_HOST);
        $port = wp_parse_url($homeUrl, PHP_URL_PORT);

        // Same port rule as Main::getShopDomain().
        return !empty($port) && $port !== 80 ? "$domain:$port" : $domain;
    }
}
