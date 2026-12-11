<?php /** @noinspection PhpExpressionResultUnusedInspection */

namespace Comfino\Api;

use Comfino\Common\Backend\Auth\HmacRequestVerifier;
use Comfino\Common\Backend\Factory\ApiServiceFactory;
use Comfino\Common\Backend\Queue\QueueDrainResult;
use Comfino\Common\Backend\RestEndpoint\CacheInvalidate;
use Comfino\Common\Backend\RestEndpoint\Configuration;
use Comfino\Common\Backend\RestEndpoint\StatusNotification;
use Comfino\Common\Backend\RestEndpointManager;
use Comfino\Common\Backend\Sdk\SdkStatusRequestHandler;
use Comfino\Common\Shop\Order\StatusManager;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\ConfigurationAuditTrail;
use Comfino\DebugLogger;
use Comfino\Order\StatusAdapter;
use Comfino\PaymentGateway;
use Comfino\PluginShared\CacheManager;
use Comfino\Queue\ProcessQueueEndpoint;
use Comfino\Queue\QueueBootstrap;
use Comfino\Sdk\SdkAvailability;
use Comfino\View\SettingsForm;
use ComfinoExternal\Psr\Http\Message\ResponseInterface;
use ComfinoExternal\Psr\Http\Message\ServerRequestInterface;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiService
{
    /**
     * Minimal length of an API key accepted as a request signature secret.
     *
     * A value below this length cannot be a real ComfinoPay API key.
     */
    private const MIN_API_KEY_LENGTH = 16;

    /** @var RestEndpointManager */
    private static $endpointManager;
    /** @var string[] */
    private static $endpoints = [];
    /** @var string[] */
    private static $endpointUrls = [];
    /** @var callable[] */
    private static $requestCallbacks = [];

    /**
     * Removes API keys which must never be accepted as a request signature secret.
     *
     * An unconfigured key slot holds null or an empty string, and a signature calculated with such a value
     * collapses to a hash of the request body alone - something any caller can compute without knowing any
     * secret at all. Empty slots are therefore dropped before they can be used for signature verification.
     *
     * @param mixed[] $apiKeys
     *
     * @return string[]
     */
    public static function filterApiKeys(array $apiKeys): array
    {
        return array_values(
            array_filter(
                $apiKeys,
                static function ($apiKey): bool {
                    return is_string($apiKey) && trim($apiKey) !== '' && strlen($apiKey) >= self::MIN_API_KEY_LENGTH;
                }
            )
        );
    }

    public static function init(): void
    {
        global $comfino_payment_gateway;

        /* Public frontend endpoint, accessible without authentication. Per-visitor and visitor-variant values of the
           product widget (session overlay): fetched by the ComfinoPay widget script from the `sessionUrl` of the widget
           config, because the page itself may be served from a full-page cache. Never cached. */
        self::registerWordPressApiEndpoint(
            'widgetSession',
            [
                [
                    'methods' => \WP_REST_Server::READABLE,
                    'callback' => static function (\WP_REST_Request $request): \WP_REST_Response {
                        return self::getWidgetSessionResponse($request);
                    },
                    'args' => [
                        'productId' => ['sanitize_callback' => 'absint'],
                        'product_id' => ['sanitize_callback' => 'absint'],
                    ],
                    'permission_callback' => '__return_true',
                ],
            ]
        );

        /* Public frontend endpoint, same-origin only (checked by SdkStatusRequestHandler, no secret: the product page may
           come from a full-page cache). The local emergency script reports that the shopper's browser could not load
           the ComfinoPay CDN ("failed") or could again ("recovered"). Never cached, always an empty response. */
        self::registerWordPressApiEndpoint(
            'sdkStatus',
            [
                [
                    'methods' => \WP_REST_Server::CREATABLE,
                    'callback' => static function (\WP_REST_Request $request): \WP_REST_Response {
                        return self::getSdkStatusResponse($request);
                    },
                    'permission_callback' => '__return_true',
                ],
            ]
        );

        /* Drain of the outbound request queue, called by a cron job (system cron, external cron service or ComfinoPay).
           Server-to-server like the callbacks below, but authenticated by the shared HmacRequestVerifier (HMAC-SHA3-256
           over the raw body in CR-HMAC-Signature), not by RestEndpointManager::verifyRequest(): the HMAC is the
           authentication, hence the open permission callback. POST only. */
        self::registerWordPressApiEndpoint(
            'processQueue',
            [
                [
                    'methods' => \WP_REST_Server::CREATABLE,
                    'callback' => static function (\WP_REST_Request $request): \WP_REST_Response {
                        return self::getProcessQueueResponse($request);
                    },
                    'permission_callback' => '__return_true',
                ],
            ]
        );

        /* ComfinoPay API callback endpoints - require request signature authentication. These are server-to-server requests
           from ComfinoPay API (no WordPress user context). Authentication is performed by RestEndpointManager::verifyRequest(). */

        self::getEndpointManager()->registerEndpoint(
            new StatusNotification(
                'transactionStatus',
                self::registerWordPressApiEndpoint(
                    'transactionStatus',
                    [
                        [
                            'methods' => \WP_REST_Server::EDITABLE,
                            'callback' => function (\WP_REST_Request $request): \WP_REST_Response {
                                return self::processRequest('transactionStatus', $request);
                            },
                            'permission_callback' => '__return_true',
                        ],
                    ]
                ),
                StatusManager::getInstance(new StatusAdapter()),
                ConfigManager::getForbiddenStatuses(),
                ConfigManager::getIgnoredStatuses()
            )
        );

        self::getEndpointManager()->registerEndpoint(
            new Configuration(
                'configuration',
                self::registerWordPressApiEndpoint(
                    'configuration',
                    [
                        [
                            'methods' => \WP_REST_Server::READABLE,
                            'callback' =>  function (\WP_REST_Request $request): \WP_REST_Response {
                                return self::processRequest('configuration', $request);
                            },
                            'args' => ['vkey' => ['sanitize_callback' => 'sanitize_key']],
                            'permission_callback' => '__return_true',
                        ],
                        [
                            'methods' => \WP_REST_Server::EDITABLE,
                            'callback' => function (\WP_REST_Request $request): \WP_REST_Response {
                                return self::processRequest('configuration', $request);
                            },
                            'permission_callback' => '__return_true',
                        ],
                    ]
                ),
                ConfigManager::getInstance(),
                DebugLogger::getLoggerInstance(),
                'WooCommerce',
                ...array_merge(
                    array_values(
                        ConfigManager::getEnvironmentInfo(
                            ['shop_version', 'plugin_version', 'plugin_build_ts', 'database_version']
                        )
                    ),
                    [SettingsForm::DEBUG_LOG_NUM_LINES], // $debugLogNumLines
                    [
                        array_merge($comfino_payment_gateway->get_plugin_update_details(),
                        ConfigManager::getEnvironmentInfo(['wordpress_version'])),
                    ], // $shopExtraVariables
                    [
                        static function (): ?array {
                            return \Comfino\Telemetry\ShopEnvironmentReporter::getReportArray();
                        },
                    ] // $shopEnvironmentReportProvider
                )
            )
        );

        self::getEndpointManager()->registerEndpoint(
            new CacheInvalidate(
                'cacheInvalidate',
                self::registerWordPressApiEndpoint(
                    'cacheInvalidate',
                    [
                        [
                            'methods' => \WP_REST_Server::EDITABLE,
                            'callback' => function (\WP_REST_Request $request): \WP_REST_Response {
                                return self::processRequest('cacheInvalidate', $request);
                            },
                            'permission_callback' => '__return_true',
                        ],
                    ]
                ),
                CacheManager::getCachePool()
            )
        );
    }

    public static function registerEndpoints(): void
    {
        self::$endpointUrls = [
            'transactionStatus' => '/transactionstatus',
            'configuration' => '/configuration(?:/(?P<vkey>[a-f0-9]+))?',
            'cacheInvalidate' => '/cacheinvalidate',
            'widgetSession' => '/widgetsession',
            'sdkStatus' => '/sdkstatus',
            'processQueue' => '/processqueue',
        ];

        add_action('rest_api_init', [self::class, 'init']);
    }

    public static function getEndpointUrl(string $endpointName): string
    {
        if (($endpoint = self::getEndpointManager()->getEndpointByName($endpointName)) !== null) {
            return $endpoint->getEndpointUrl();
        }

        return self::$endpoints[$endpointName] ?? self::getRestUrl(self::$endpointUrls[$endpointName] ?? '');
    }

    public static function getEndpointPath(string $endpointName): string
    {
        $endpointUrl = self::getEndpointUrl($endpointName);
        $endpointPath = wp_parse_url($endpointUrl, PHP_URL_PATH);
        $endpointParams = wp_parse_url($endpointUrl, PHP_URL_QUERY);

        return $endpointPath . (!empty($endpointParams) ? '?' . $endpointParams : '');
    }

    /**
     * GET comfino/widgetsession: the session overlay of the product widget, which must not be embedded in
     * full-page-cached product pages. The per-visitor values (track ID, logging token), the visitor's cart and the flag
     * attributes for the promotion line, and with a productId parameter the visitor-variant product values (price, cart
     * details, available financial products) read for that product, never from the page context. Never cached.
     *
     * trackId and loggingToken keep their 4.4 format, so the 4.4 widget loader works against this endpoint.
     */
    private static function getWidgetSessionResponse(?\WP_REST_Request $request = null): \WP_REST_Response
    {
        $values = [];

        if (ConfigManager::isWidgetEnabled()) {
            $values = ConfigManager::getWidgetSessionValues();

            try {
                $values += ConfigManager::getWidgetCartSessionValues();
            } catch (\Throwable $e) {
                // The overlay is optional: the widget shows no promotion line for the cart.
                DebugLogger::logEvent('[WIDGET]', 'Widget session cart error', ['error_message' => $e->getMessage()]);
            }

            try {
                $values += ConfigManager::getWidgetFlagSessionValues();
            } catch (\Throwable $e) {
                // The overlay is optional: the widget shows no promotion line.
                DebugLogger::logEvent('[WIDGET]', 'Widget session flags error', ['error_message' => $e->getMessage()]);
            }

            $productId = $request !== null
                ? absint($request->get_param('productId') ?? $request->get_param('product_id') ?? 0)
                : 0;

            if ($productId > 0) {
                try {
                    $values += ConfigManager::getWidgetProductSessionValues($productId);
                } catch (\Throwable $e) {
                    // The overlay is optional: the widget keeps the values of the page.
                    DebugLogger::logEvent(
                        '[WIDGET]',
                        'Widget session product error',
                        ['error_message' => $e->getMessage()]
                    );
                }
            }

            // Shoppers cannot load the ComfinoPay CDN (the product page itself may come from a full-page cache).
            if (SdkAvailability::isUnavailable()) {
                $values['sdkUnavailable'] = true;
            }

            $values = array_filter(
                $values,
                static function ($value): bool {
                    return $value !== null;
                }
            );
        }

        $response = new \WP_REST_Response((object) $values, 200);

        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $response->header('Pragma', 'no-cache');
        $response->header('Expires', 'Wed, 11 Jan 1984 05:00:00 GMT');

        return $response;
    }

    /**
     * POST comfino/sdkstatus: a report of the local emergency script (see SdkAvailability). The body is read up to one
     * byte over the handler's limit, so a larger body is refused without being read whole.
     */
    private static function getSdkStatusResponse(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $status = SdkAvailability::handleStatusRequest(
                $request->get_method(),
                substr((string) $request->get_body(), 0, SdkStatusRequestHandler::MAX_BODY_BYTES + 1),
                self::getHeaderValue($request, 'origin'),
                self::getHeaderValue($request, 'referer'),
                self::getHeaderValue($request, 'sec_fetch_site'),
                SdkAvailability::getAllowedHosts()
            );
        } catch (\Throwable $e) {
            $status = 500;
        }

        $response = new \WP_REST_Response(null, $status);

        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $response->header('Pragma', 'no-cache');

        if ($status === SdkStatusRequestHandler::STATUS_METHOD_NOT_ALLOWED) {
            $response->header('Allow', 'POST');
        }

        return $response;
    }

    /**
     * POST comfino/processqueue: sends the queued requests that are due (ProcessQueueEndpoint). The body is read up to
     * one byte over the verifier's limit, so a larger body is refused. Rejected signatures are counted like those of
     * the other signed endpoints. No answer carries an error detail or the plugin version header.
     */
    private static function getProcessQueueResponse(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            [$status, $body] = ProcessQueueEndpoint::respond(
                (string) $request->get_method(),
                substr((string) $request->get_body(), 0, HmacRequestVerifier::MAX_BODY_BYTES + 1),
                self::getHeaderValue($request, 'cr_hmac_signature'),
                self::getSignatureKeys(),
                ConfigManager::isRetryQueueEnabled(),
                static function (): QueueDrainResult {
                    return QueueBootstrap::drain();
                }
            );
        } catch (\Throwable $e) {
            [$status, $body] = [500, []];
        }

        if ($status === 401 || $status === 403) {
            SignatureFailureCounter::increment('processQueue');
        }

        $response = new \WP_REST_Response($status === 200 ? $body : null, $status);

        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');

        if ($status === 405) {
            $response->header('Allow', 'POST');
        }

        return $response;
    }

    private static function getHeaderValue(\WP_REST_Request $request, string $name): ?string
    {
        $value = $request->get_header($name);

        return is_string($value) ? $value : null;
    }

    public static function processRequest(string $endpointName, \WP_REST_Request $request): \WP_REST_Response
    {
        $endpointManager = self::getEndpointManager();

        if (ConfigManager::isDebugMode()) {
            DebugLogger::logEvent(
                '[REST API request]',
                'processRequest',
                [
                    '$endpointName' => $endpointName,
                    'METHOD' => $request->get_method(),
                    'PARAMS' => $request->get_params(),
                    'HEADERS' => self::getLoggableHeaders($request->get_headers()),
                    'BODY' => self::getLoggableBody($request->get_body()),
                ]
            );
        }

        if (isset(self::$endpoints[$endpointName], self::$requestCallbacks[$endpointName])) {
            return call_user_func(self::$requestCallbacks[$endpointName], $request);
        }

        if (empty($endpointManager->getRegisteredEndpoints())) {
            return new \WP_REST_Response('Endpoint manager not initialized.', 503);
        }

        $apiResponse = new \WP_REST_Response();

        // Remote configuration write: snapshot the remotely writable options for the audit trail.
        $isConfigurationWrite = $endpointName === 'configuration' && strtoupper($request->get_method()) !== 'GET';
        $configurationBefore = $isConfigurationWrite ? ConfigManager::getInstance()->returnConfigurationOptions() : [];

        $response = $endpointManager->processRequest($endpointName, self::createServerRequest($request));

        if (self::isSignatureRejection($response)) {
            SignatureFailureCounter::increment($endpointName);
        } elseif ($isConfigurationWrite && in_array($response->getStatusCode(), [200, 201, 204], true)) {
            ConfigurationAuditTrail::record(
                $configurationBefore,
                ConfigManager::getInstance()->returnConfigurationOptions()
            );
        }

        foreach ($response->getHeaders() as $headerName => $headerValues) {
            foreach ($headerValues as $headerValue) {
                $apiResponse->header($headerName, $headerValue, false);
            }
        }

        // The body stream is read once: a second getContents() returns an empty string.
        $responseBodyContents = $response->getBody()->getContents();
        $responseBody = json_decode($responseBodyContents, true);

        $apiResponse->set_status($response->getStatusCode());
        $apiResponse->set_data(!empty($responseBody) ? $responseBody : $response->getReasonPhrase());

        if (ConfigManager::isDebugMode() && $response->getStatusCode() !== 200) {
            DebugLogger::logEvent(
                '[REST API response]',
                'processRequest',
                [
                    '$endpointName' => $endpointName,
                    'RECEIVED-CR-SIGNATURE-FINGERPRINT' => $endpointManager->getReceivedCrSignatureFingerprint(),
                    'CALCULATED-CR-SIGNATURE-FINGERPRINT' => $endpointManager->getCalculatedCrSignature(),
                    'HEADERS' => $response->getHeaders(),
                    'STATUS' => $response->getStatusCode(),
                    'BODY' => self::getLoggableBody($responseBodyContents),
                ]
            );
        }

        return $apiResponse;
    }

    /**
     * Whether a signed request was rejected by RestEndpointManager::verifyRequest(): a 401/403 without the
     * "Comfino-Plugin" header, which the manager adds only to responses of verified requests.
     */
    private static function isSignatureRejection(ResponseInterface $response): bool
    {
        return in_array($response->getStatusCode(), [401, 403], true) && !$response->hasHeader('Comfino-Plugin');
    }

    /**
     * Request headers for the debug log: the signature headers are reduced to a fingerprint (WordPress normalizes
     * header names to lower case with underscores, e.g. "cr_signature").
     *
     * @param array<string, string[]> $headers
     *
     * @return array<string, string[]>
     */
    private static function getLoggableHeaders(array $headers): array
    {
        foreach ($headers as $headerName => $headerValues) {
            if (in_array(str_replace('-', '_', strtolower((string) $headerName)), ['cr_signature', 'x_cr_signature'], true)) {
                $headers[$headerName] = array_map(
                    static function ($headerValue): string {
                        return 'fingerprint:' . substr(hash('sha256', (string) $headerValue), 0, 12);
                    },
                    (array) $headerValues
                );
            }
        }

        return $headers;
    }

    /**
     * Request or response body for the debug log: a JSON body is logged as structured data, so the log processor
     * redacts sensitive keys; any other body is logged by length only.
     *
     * @return array|string
     */
    private static function getLoggableBody(string $body)
    {
        if ($body === '') {
            return '';
        }

        if (is_array($decodedBody = json_decode($body, true))) {
            return $decodedBody;
        }

        return sprintf('[non-JSON body, %d bytes]', strlen($body));
    }

    /**
     * Permission callback for admin-only endpoints (future use).
     * Requires WordPress admin capabilities.
     *
     * Note: This is NOT used for webhook/callback endpoints which authenticate via request signature.
     * Use this only for admin panel features that modify plugin settings or trigger diagnostic actions.
     *
     * @return bool True if user has WooCommerce management capabilities.
     */
    private static function permissionAdminOnly(): bool
    {
        // For future admin-only endpoints (e.g., plugin diagnostics, manual actions).
        return current_user_can('manage_woocommerce');
    }

    private static function getRestUrl(string $endpointPath): string
    {
        if (empty($endpointPath)) {
            return '';
        }

        $endpointPath = ltrim($endpointPath, '/');
        $restEndpointPath = 'comfino/';

        if (($argsPos = strpos($endpointPath, '(')) !== false) {
            $restEndpointPath .= substr($endpointPath, 0, $argsPos);
        } else {
            $restEndpointPath .= $endpointPath;
        }

        return get_rest_url(null, $restEndpointPath);
    }

    /**
     * Keys accepted as request signature secrets: the production key, and the sandbox key only in sandbox mode, both
     * through filterApiKeys().
     *
     * @return string[]
     */
    public static function getSignatureKeys(): array
    {
        $apiKeys = [ConfigManager::getConfigurationValue('COMFINO_API_KEY')];

        /* The test environment key is accepted only while the shop actually runs in sandbox mode. Accepting
           both keys at once doubles the signature verification surface without any functional gain, and it
           mirrors ConfigManager::getApiKey(), which selects a single key by the same flag. */
        if (ConfigManager::isSandboxMode()) {
            $apiKeys[] = ConfigManager::getConfigurationValue('COMFINO_SANDBOX_API_KEY');
        }

        return self::filterApiKeys($apiKeys);
    }

    private static function getEndpointManager(): RestEndpointManager
    {
        if (self::$endpointManager === null) {
            self::$endpointManager = (new ApiServiceFactory())->createService(
                'WooCommerce',
                WC_VERSION,
                PaymentGateway::VERSION,
                self::getSignatureKeys()
            );
        }

        return self::$endpointManager;
    }

    private static function registerWordPressApiEndpoint(string $endpointName, array $endpointCallbacks): string
    {
        register_rest_route(
            PaymentGateway::GATEWAY_ID,
            self::$endpointUrls[$endpointName],
            array_map(
                static function (array $endpointCallback): array {
                    $endpointParams = [
                        'methods' => $endpointCallback['methods'],
                        'callback' => $endpointCallback['callback'],
                        'permission_callback' => $endpointCallback['permission_callback'] ?? '__return_true',
                    ];

                    if (isset($endpointCallback['args'])) {
                        $endpointParams['args'] = $endpointCallback['args'];
                    }

                    return $endpointParams;
                },
                $endpointCallbacks
            )
        );

        self::$endpoints[$endpointName] = self::getRestUrl(self::$endpointUrls[$endpointName]);

        return self::$endpoints[$endpointName];
    }

    private static function createServerRequest(\WP_REST_Request $request): ?ServerRequestInterface
    {
        return count($requestParams = $request->get_params())
            ? self::getEndpointManager()->getServerRequest()->withQueryParams($requestParams)
            : null;
    }

}
