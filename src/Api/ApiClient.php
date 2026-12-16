<?php

namespace Comfino\Api;

use Comfino\Api\Exception\AccessDenied;
use Comfino\Common\Backend\Factory\ApiClientFactory;
use Comfino\Common\Backend\Log\ResponseBodySummarizer;
use Comfino\Common\Exception\ConnectionTimeout;
use Comfino\Common\Frontend\FrontendHelper;
use Comfino\Configuration\ConfigManager;
use Comfino\DebugLogger;
use Comfino\ErrorLogger;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\Main;
use Comfino\PaymentGateway;
use Comfino\View\PaymentErrorCatalogue;
use ComfinoExternal\Psr\Http\Client\NetworkExceptionInterface;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiClient
{
    /** Cookie keeping the checkout track ID between the paywall render and the order-create request. */
    private const CHECKOUT_TRACK_ID_COOKIE = 'comfino_checkout_track_id';
    /** Same sliding lifetime as the SDK journey cookie, which the SDK clears when the shopper starts the payment. */
    private const CHECKOUT_TRACK_ID_COOKIE_TTL = 1800;
    /** Track ID format accepted from cookies and requests, shared with the frontend SDK and the Comfino API. */
    private const CHECKOUT_TRACK_ID_PATTERN = '/^[A-Za-z0-9_.:-]{1,128}$/';
    /** Cookie owned by the frontend SDK with the consent-gated shopper journey track ID (read only, never written). */
    private const JOURNEY_TRACK_ID_COOKIE = 'comfino_journey_track_id';
    /** Place-order request field with the paywall track ID, written by the frontend SDK. */
    public const TRACK_ID_REQUEST_FIELD = 'comfino_track_id';

    /**
     * Upper bound of the remotely writable connection timeout in seconds, tighter than the shared client's own floor.
     * Retries double the timeouts, so the limit keeps a single API call from stalling a page for minutes.
     */
    public const MAX_CONNECT_TIMEOUT = 5;
    /** Upper bound of the remotely writable transfer timeout in seconds (see MAX_CONNECT_TIMEOUT). */
    public const MAX_TRANSFER_TIMEOUT = 15;
    /** Upper bound of the remotely writable number of connection attempts (see MAX_CONNECT_TIMEOUT). */
    public const MAX_CONNECT_ATTEMPTS = 3;

    /** @var \Comfino\Common\Api\Client */
    private static $apiClient;
    /** @var \Comfino\Common\Api\Client|null Short-timeout, single-attempt client of queued requests */
    private static $minimalTimeoutClient;

    public static function getInstance(?bool $sandboxMode = null, ?string $apiKey = null): \Comfino\Common\Api\Client
    {
        [$sandboxMode, $apiKey] = self::resolveCredentials($sandboxMode, $apiKey);

        if (self::$apiClient === null) {
            self::$apiClient = self::createClient($apiKey, self::getTransportSettings());
        } else {
            self::repointClient(self::$apiClient, $apiKey);
        }

        return self::applySandboxMode(self::$apiClient, $sandboxMode);
    }

    /**
     * Client of the requests sent through the outbound request queue (inline attempt and drains): about 1 s to
     * connect, 2 s to transfer and one attempt (ConfigManager::getQueueTransportOptions()), so a failed attempt is
     * queued quickly instead of holding the request. A separate instance: the main client keeps its own timeouts.
     */
    public static function getMinimalTimeoutInstance(
        ?bool $sandboxMode = null,
        ?string $apiKey = null
    ): \Comfino\Common\Api\Client {
        [$sandboxMode, $apiKey] = self::resolveCredentials($sandboxMode, $apiKey);

        if (self::$minimalTimeoutClient === null) {
            self::$minimalTimeoutClient = self::createClient($apiKey, ConfigManager::getQueueTransportOptions());
        } else {
            self::repointClient(self::$minimalTimeoutClient, $apiKey);
        }

        return self::applySandboxMode(self::$minimalTimeoutClient, $sandboxMode);
    }

    /**
     * Clamps the transport options to the plugin bounds, whatever value is stored (the options are remotely writable).
     * The transfer timeout always stays above the connect timeout, so the shared client does not rewrite it. Requests
     * that only render storefront pages make a single attempt: a failed read is cached and must not stall the page.
     *
     * @return int[] [connect timeout, transfer timeout, connect attempts]
     */
    public static function getTransportSettings(?bool $storefrontRequest = null): array
    {
        $connectionTimeout = max(1, min(self::MAX_CONNECT_TIMEOUT, (int) ConfigManager::getConfigurationValue('COMFINO_API_CONNECT_TIMEOUT', 1)));
        $transferTimeout = max(
            $connectionTimeout + 1,
            min(self::MAX_TRANSFER_TIMEOUT, (int) ConfigManager::getConfigurationValue('COMFINO_API_TIMEOUT', 3))
        );
        $connectionMaxNumAttempts = max(
            1,
            min(self::MAX_CONNECT_ATTEMPTS, (int) ConfigManager::getConfigurationValue('COMFINO_API_CONNECT_NUM_ATTEMPTS', 3))
        );

        if ($storefrontRequest ?? self::isStorefrontRenderRequest()) {
            $connectionMaxNumAttempts = 1;
        }

        return [$connectionTimeout, $transferTimeout, $connectionMaxNumAttempts];
    }

    /**
     * Tells whether the current request only renders storefront pages or fragments (product page, cart, checkout
     * refresh). Order submission, the admin panel, cron and the plugin's own REST endpoints keep the configured retries.
     */
    private static function isStorefrontRenderRequest(): bool
    {
        if ((function_exists('is_admin') && is_admin()) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            return false;
        }

        $requestUri = Main::getCurrentUrl();

        if ($requestUri === '' || strpos($requestUri, '/' . PaymentGateway::GATEWAY_ID . '/') !== false) {
            return false;
        }

        // Read-only routing checks, no state change: no nonce involved.
        $wcAjaxAction = sanitize_key(wp_unslash($_GET['wc-ajax'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $requestMethod = sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if ($wcAjaxAction === 'checkout' || isset($_POST['woocommerce_pay'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return false;
        }

        if ($requestMethod === 'POST' && strpos($requestUri, '/wc/store/') !== false && strpos($requestUri, '/checkout') !== false) {
            return false;
        }

        return true;
    }

    /**
     * The shared client restricts cURL to HTTPS. A local development API host set via COMFINO_DEV_API_HOST may be plain
     * HTTP, so HTTP is allowed again for that case only: dev environment variable set to TRUE, dev env vars option
     * active and an http:// API host. Production stays HTTPS-only.
     */
    private static function getDevEnvCurlOptions(): array
    {
        if (!ConfigManager::useDevEnvVars() || stripos((string) ConfigManager::getApiHost(), 'http://') !== 0) {
            return [];
        }

        return [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
    }

    /**
     * Fills in the credentials not given from the configuration.
     *
     * @return array{0: bool, 1: string}
     */
    private static function resolveCredentials(?bool $sandboxMode, ?string $apiKey): array
    {
        if ($sandboxMode === null) {
            $sandboxMode = ConfigManager::isSandboxMode();
        }

        if ($apiKey === null) {
            if ($sandboxMode) {
                $apiKey = (string) ConfigManager::getConfigurationValue('COMFINO_SANDBOX_API_KEY');
            } else {
                $apiKey = (string) ConfigManager::getConfigurationValue('COMFINO_API_KEY');
            }
        }

        return [$sandboxMode, $apiKey];
    }

    /**
     * @param int[] $transportSettings [connect timeout, transfer timeout, connect attempts]
     */
    private static function createClient(string $apiKey, array $transportSettings): \Comfino\Common\Api\Client
    {
        [$connectionTimeout, $transferTimeout, $connectionMaxNumAttempts] = $transportSettings;

        $client = (new ApiClientFactory())->createClient(
            $apiKey,
            sprintf(
                'WC Comfino [%s], WP [%s], WC [%s], PHP [%s], %s',
                ...array_merge(
                    array_values(ConfigManager::getEnvironmentInfo([
                        'plugin_version',
                        'wordpress_version',
                        'shop_version',
                        'php_version',
                    ])),
                    [Main::getShopDomain()]
                )
            ),
            ConfigManager::getApiHost(),
            Main::getShopLanguage(),
            $connectionTimeout,
            $transferTimeout,
            $connectionMaxNumAttempts,
            self::getDevEnvCurlOptions()
        );

        $client->setClientHostName(Main::getShopDomain());
        $client->addCustomHeader('Comfino-Build-Timestamp', (string) PaymentGateway::BUILD_TS);

        return $client;
    }

    private static function repointClient(\Comfino\Common\Api\Client $client, string $apiKey): void
    {
        $client->setCustomApiHost(ConfigManager::getApiHost());
        $client->setApiKey($apiKey);
        $client->setApiLanguage(Main::getShopLanguage());
    }

    private static function applySandboxMode(
        \Comfino\Common\Api\Client $client,
        bool $sandboxMode
    ): \Comfino\Common\Api\Client {
        if ($sandboxMode) {
            $client->enableSandboxMode();
        } else {
            $client->disableSandboxMode();
        }

        return $client;
    }

    /**
     * Pins this instance's trackId to the checkout-scoped cookie value, so a checkout-page paywall render and the
     * later separate order-create request share the same trackId. Checkout-only: never call this from product-page
     * rendering, where a fresh trackId per page load is still correct behavior.
     *
     * When the merchant enabled statistics consent, a valid SDK-owned journey cookie (set only with the shopper's
     * analytics consent) takes precedence, so product-page widget events and checkout share one trackId. The journey
     * cookie is never read with the setting off, and never written here.
     *
     * A valid track ID sent with the place-order request by the frontend SDK (the one of the paywall events, see
     * TRACK_ID_REQUEST_FIELD) wins over both cookies: the SDK clears the journey cookie when the payment starts, and
     * the checkout cookie may be missing or expired by then.
     *
     * @param string $submittedTrackId Track ID from the place-order request, empty when the request has none
     */
    public static function pinCheckoutTrackId(string $submittedTrackId = ''): void
    {
        $client = self::getInstance();

        if (preg_match(self::CHECKOUT_TRACK_ID_PATTERN, $submittedTrackId) === 1) {
            $client->setTrackId($submittedTrackId);
        } elseif (ConfigManager::isPaywallTrackingEnabled() &&
            self::isValidTrackIdCookie(self::JOURNEY_TRACK_ID_COOKIE)
        ) {
            $client->setTrackId($_COOKIE[self::JOURNEY_TRACK_ID_COOKIE]);
        } elseif (self::isValidTrackIdCookie(self::CHECKOUT_TRACK_ID_COOKIE)) {
            $client->setTrackId($_COOKIE[self::CHECKOUT_TRACK_ID_COOKIE]);
        }

        self::writeCheckoutTrackIdCookie($client->getTrackId(), time() + self::CHECKOUT_TRACK_ID_COOKIE_TTL);
    }

    /**
     * Releases the checkout-scoped trackId after the order was created with it, so the next checkout of the same
     * browser (a retry after a failed or canceled payment, another order within the cookie lifetime) starts a new
     * journey instead of reusing the trackId of the finished one.
     *
     * The SDK-owned journey cookie is not touched here: the SDK clears it itself when the payment starts.
     */
    public static function releaseCheckoutTrackId(): void
    {
        unset($_COOKIE[self::CHECKOUT_TRACK_ID_COOKIE]);

        self::writeCheckoutTrackIdCookie('', time() - 3600);
    }

    /**
     * Writes the checkout trackId cookie (an expiry in the past deletes it).
     */
    private static function writeCheckoutTrackIdCookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }

        /* Browsers drop a Secure cookie sent over plain HTTP, which would leave the order-create request without
           the checkout trackId. */
        $secure = is_ssl();

        if (PHP_VERSION_ID >= 70300) {
            setcookie(self::CHECKOUT_TRACK_ID_COOKIE, $value, [
                'expires' => $expires,
                'path' => '/',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } else {
            /* PHP 7.1/7.2 target: setcookie()'s array-options 4th param (needed for a clean SameSite flag) requires
               PHP 7.3+. SameSite is set via the well-known path-suffix workaround instead. Since PHP 8.1, setcookie()
               rejects ";"/" " in the "path" arg, so this branch must stay 7.3-excluded. */
            setcookie(
                self::CHECKOUT_TRACK_ID_COOKIE,
                $value,
                $expires,
                '/; SameSite=Lax',
                '',
                $secure,
                true
            );
        }
    }

    /**
     * Logs and reports an API error and returns the shopper message. A timeout, connection error, 429 or 5xx counts
     * toward the circuit that withdraws the payment option (ApiHealth).
     */
    public static function processApiError(
        string $errorPrefix,
        \Throwable $exception,
        string $context = OperationContext::ApiCommunication
    ): array {
        ApiHealth::recordFailure($exception);

        return self::handleApiError($errorPrefix, $exception, $context);
    }

    /**
     * Logs and reports an API error like processApiError(), without counting it toward the circuit: for failures that
     * say nothing about the API's current state, such as a queued request given up after its last attempt.
     */
    public static function reportApiError(
        string $errorPrefix,
        \Throwable $exception,
        string $context = OperationContext::ApiCommunication
    ): void {
        self::handleApiError($errorPrefix, $exception, $context);
    }

    private static function handleApiError(string $errorPrefix, \Throwable $exception, string $context): array
    {
        // A fixed message per error class: no text of the API response or of the exception reaches the shopper.
        $userErrorMessage = PaymentErrorCatalogue::getMessage(PaymentErrorCatalogue::getCodeForException($exception));

        $statusCode = 500;
        $isTimeout = false;
        $connectAttemptIdx = 1;
        [$connectionTimeout, $transferTimeout] = self::getTransportSettings(false);

        if ($exception instanceof HttpErrorExceptionInterface) {
            $statusCode = $exception->getStatusCode();
            $url = $exception->getUrl();
            $requestBody = $exception->getRequestBody();
            $responseBody = $exception->getResponseBody();

            if ($exception instanceof ConnectionTimeout) {
                $isTimeout = true;
                $connectAttemptIdx = $exception->getConnectAttemptIdx();
                $connectionTimeout = $exception->getConnectionTimeout();
                $transferTimeout = $exception->getTransferTimeout();

                DebugLogger::logEvent(
                    '[API_TIMEOUT]',
                    $errorPrefix,
                    [
                        'exception' => $exception->getPrevious() !== null ? get_class($exception->getPrevious()) : '',
                        'code' => $exception->getPrevious() !== null ? $exception->getPrevious()->getCode() : 0,
                        'connect_attempt_idx' => $exception->getConnectAttemptIdx(),
                        'connection_timeout' => $exception->getConnectionTimeout(),
                        'transfer_timeout' => $exception->getTransferTimeout(),
                    ]
                );
            }
        } elseif ($exception instanceof NetworkExceptionInterface) {
            $exception->getRequest()->getBody()->rewind();

            DebugLogger::logEvent('[API_NETWORK_ERROR]', $errorPrefix, ['error_message' => $exception->getMessage()]);

            $url = $exception->getRequest()->getRequestTarget();
            $requestBody = $exception->getRequest()->getBody()->getContents();
            $responseBody = null;
        } else {
            $url = null;
            $requestBody = null;
            $responseBody = null;
        }

        $responseBody = ResponseBodySummarizer::summarize($responseBody);

        DebugLogger::logEvent(
            '[API_ERROR]',
            $errorPrefix,
            [
                'exception' => get_class($exception),
                'error_message' => $exception->getMessage(),
                'error_code' => $exception->getCode(),
                'error_file' => $exception->getFile(),
                'error_line' => $exception->getLine(),
                'error_trace' => $exception->getTraceAsString(),
            ]
        );

        /* A 404 and an idempotent failure (e.g. canceling an order that is already canceled) need no report: the
           requested state already holds or the resource is gone. */
        if ($statusCode !== 404 && !($exception instanceof AccessDenied && $exception->isIdempotentFailure())) {
            ErrorLogger::sendError(
                $exception,
                $context,
                (string) $exception->getCode(),
                $exception->getMessage(),
                $url !== '' ? $url : null,
                $requestBody !== '' ? $requestBody : null,
                $responseBody !== '' ? $responseBody : null,
                $exception->getTraceAsString()
            );
        }

        return [
            'title' => $userErrorMessage,
            'error_details' => FrontendHelper::prepareErrorDetails(
                $userErrorMessage,
                $statusCode,
                ConfigManager::useDevEnvVars(),
                $exception,
                $isTimeout,
                $connectAttemptIdx,
                $connectionTimeout,
                $transferTimeout,
                $url,
                $requestBody,
                $responseBody
            ),
        ];
    }

    private static function isValidTrackIdCookie(string $cookieName): bool
    {
        return isset($_COOKIE[$cookieName]) &&
            is_string($_COOKIE[$cookieName]) &&
            preg_match(self::CHECKOUT_TRACK_ID_PATTERN, $_COOKIE[$cookieName]) === 1;
    }
}
