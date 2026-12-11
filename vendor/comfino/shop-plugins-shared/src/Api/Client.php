<?php

declare(strict_types=1);

namespace Comfino\Api;

use Comfino\Api\Dto\Payment\LoanQueryCriteria;
use Comfino\Api\Dto\Payment\LoanTypeEnum;
use Comfino\Api\Exception\AccessDenied;
use Comfino\Api\Exception\AuthorizationError;
use Comfino\Api\Exception\RequestValidationError;
use Comfino\Api\Exception\ResponseValidationError;
use Comfino\Api\Exception\ServiceUnavailable;
use Comfino\Api\Request\CancelOrder as CancelOrderRequest;
use Comfino\Api\Request\CreateOrder as CreateOrderRequest;
use Comfino\Api\Request\GetFinancialProductDetails as GetFinancialProductDetailsRequest;
use Comfino\Api\Request\GetFinancialProducts as GetFinancialProductsRequest;
use Comfino\Api\Request\GetOrder as GetOrderRequest;
use Comfino\Api\Request\GetPaywall as GetPaywallRequest;
use Comfino\Api\Request\GetPaywallItemDetails as GetPaywallItemDetailsRequest;
use Comfino\Api\Dto\Plugin\ShopEnvironmentReport;
use Comfino\Api\Request\GetCreditors as GetCreditorsRequest;
use Comfino\Api\Request\ReportShopEnvironment as ReportShopEnvironmentRequest;
use Comfino\Api\Request\GetProductTypes as GetProductTypesRequest;
use Comfino\Api\Request\GetUserSettings as GetUserSettingsRequest;
use Comfino\Api\Request\GetWidgetKey as GetWidgetKeyRequest;
use Comfino\Api\Request\GetWidgetTypes as GetWidgetTypesRequest;
use Comfino\Api\Request\IsShopAccountActive as IsShopAccountActiveRequest;
use Comfino\Api\Response\Base as BaseApiResponse;
use Comfino\Api\Response\CreateOrder as CreateOrderResponse;
use Comfino\Api\Response\GetFinancialProductDetails as GetFinancialProductDetailsResponse;
use Comfino\Api\Response\GetFinancialProducts as GetFinancialProductsResponse;
use Comfino\Api\Response\GetOrder as GetOrderResponse;
use Comfino\Api\Response\GetPaywall as GetPaywallResponse;
use Comfino\Api\Response\GetPaywallItemDetails as GetPaywallItemDetailsResponse;
use Comfino\Api\Response\GetCreditors as GetCreditorsResponse;
use Comfino\Api\Response\GetProductTypes as GetProductTypesResponse;
use Comfino\Api\Response\GetUserSettings as GetUserSettingsResponse;
use Comfino\Api\Response\GetWidgetKey as GetWidgetKeyResponse;
use Comfino\Api\Response\GetWidgetTypes as GetWidgetTypesResponse;
use Comfino\Api\Response\IsShopAccountActive as IsShopAccountActiveResponse;
use Comfino\Api\Response\ValidateOrder as ValidateOrderResponse;
use Comfino\Api\Serializer\Json as JsonSerializer;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;
use Comfino\Shop\Order\CartInterface;
use Comfino\Shop\Order\OrderInterface;
use ComfinoExternal\Psr\Http\Client\ClientExceptionInterface;
use ComfinoExternal\Psr\Http\Client\ClientInterface;
use ComfinoExternal\Psr\Http\Message\RequestFactoryInterface;
use ComfinoExternal\Psr\Http\Message\ResponseInterface;
use ComfinoExternal\Psr\Http\Message\StreamFactoryInterface;

/**
 * Comfino API client.
 *
 * @version 1.1.2
 * @author Artur Kozubski <akozubski@comperia.pl>
 */
class Client
{
    /**
     * @var RequestFactoryInterface
     */
    protected $requestFactory;
    /**
     * @var StreamFactoryInterface
     */
    protected $streamFactory;
    /**
     * @var ClientInterface
     */
    protected $client;
    /**
     * @var string|null
     */
    protected $apiKey;
    /**
     * @var int
     */
    protected $apiVersion = 1;
    /**
     * @var SerializerInterface|null
     */
    protected $serializer;
    public const CLIENT_VERSION = '1.3.0';
    public const PRODUCTION_HOST = 'https://api-ecommerce.comfino.pl';
    public const SANDBOX_HOST = 'https://api-ecommerce.craty.pl';

    public const TRACK_ID_PATTERN = '/^[A-Za-z0-9_.:-]{1,128}$/';

    /**
     * @var string
     */
    protected $apiLanguage = 'pl';
    /**
     * @var string
     */
    protected $apiCurrency = 'PLN';
    /**
     * @var string|null
     */
    protected $customApiHost;
    /**
     * @var string|null
     */
    protected $customUserAgent;
    /**
     * @var string[]
     */
    protected $customHeaders = [];
    /**
     * @var string
     */
    protected $clientHostName = '';
    /**
     * @var bool
     */
    protected $isSandboxMode = false;
    /**
     * @var Request|null
     */
    protected $request;
    /**
     * @var ResponseInterface|null
     */
    protected $response;
    /**
     * @var string|null
     */
    private $trackId;

    /**
     * @param RequestFactoryInterface $requestFactory
     * @param StreamFactoryInterface $streamFactory
     * @param ClientInterface $client
     * @param string|null $apiKey
     * @param int $apiVersion
     * @param SerializerInterface|null $serializer
     */
    public function __construct(
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        ClientInterface $client,
        ?string $apiKey,
        int $apiVersion = 1,
        ?SerializerInterface $serializer = null
    ) {
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;
        $this->client = $client;
        $this->apiKey = $apiKey;
        $this->apiVersion = $apiVersion;
        $this->serializer = $serializer;
        $this->serializer = $this->serializer ?? new JsonSerializer();
    }

    /**
     * @param SerializerInterface $serializer
     * @return void
     */
    public function setSerializer($serializer): void
    {
        $this->serializer = $serializer;
    }

    /**
     * @param int $version
     * @return void
     */
    public function setApiVersion($version): void
    {
        $this->apiVersion = $version;
    }

    /**
     * @return string
     */
    public function getApiKey(): string
    {
        return $this->apiKey ?? '';
    }

    /**
     * @param string $apiKey
     * @return void
     */
    public function setApiKey($apiKey): void
    {
        $this->apiKey = $apiKey;
    }

    /**
     * @return string
     */
    public function getApiLanguage(): string
    {
        return $this->apiLanguage;
    }

    /**
     * @param string $language
     * @return void
     */
    public function setApiLanguage($language): void
    {
        $this->apiLanguage = $language;
    }

    /**
     * @return string
     */
    public function getApiCurrency(): string
    {
        return $this->apiCurrency;
    }

    /**
     * @param string $apiCurrency
     * @return void
     */
    public function setApiCurrency($apiCurrency): void
    {
        $this->apiCurrency = $apiCurrency;
    }

    /**
     * @return string
     */
    public function getApiHost(): string
    {
        return $this->customApiHost ?? ($this->isSandboxMode ? self::SANDBOX_HOST : self::PRODUCTION_HOST);
    }

    /**
     * @param string|null $host
     * @return void
     */
    public function setCustomApiHost($host): void
    {
        $this->customApiHost = $host;
    }

    /**
     * @param string|null $userAgent
     * @return void
     */
    public function setCustomUserAgent($userAgent): void
    {
        $this->customUserAgent = $userAgent;
    }

    /**
     * @param string $headerName
     * @param string $headerValue
     * @return void
     */
    public function addCustomHeader($headerName, $headerValue): void
    {
        if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $headerName) !== 1) {
            throw new \InvalidArgumentException(
                sprintf('Invalid HTTP header name: "%s".', $headerName)
            );
        }

        if (preg_match('/[\r\n\x00]/', $headerValue) === 1) {
            throw new \InvalidArgumentException(
                sprintf('HTTP header "%s" value contains illegal control characters.', $headerName)
            );
        }

        $this->customHeaders[$headerName] = $headerValue;
    }

    /**
     * @param string $host
     * @return void
     */
    public function setClientHostName($host): void
    {
        if (($filteredHost = filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) === false) {
            $filteredHost = gethostname();
        }

        $this->clientHostName = $filteredHost !== false ? $filteredHost : '';
    }

    public function enableSandboxMode(): void
    {
        $this->isSandboxMode = true;
    }

    public function disableSandboxMode(): void
    {
        $this->isSandboxMode = false;
    }

    /**
     * @param \ComfinoExternal\Psr\Http\Client\ClientInterface $client
     */
    public function setClient($client): void
    {
        $this->client = $client;
    }

    /**
     * @return string
     */
    public function getVersion(): string
    {
        return self::CLIENT_VERSION;
    }

    /**
     * @return Request|null
     */
    public function getRequest(): ?Request
    {
        return $this->request;
    }

    /**
     * @param string|null $cacheInvalidateUrl
     * @param string|null $configurationUrl
     * @return bool
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function isShopAccountActive($cacheInvalidateUrl = null, $configurationUrl = null): bool
    {
        $this->request = (new IsShopAccountActiveRequest($cacheInvalidateUrl, $configurationUrl))->setSerializer($this->serializer);

        return (new IsShopAccountActiveResponse($this->request, $this->sendRequest($this->request), $this->serializer))->isActive;
    }

    /**
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getUserSettings(): GetUserSettingsResponse
    {
        $this->request = (new GetUserSettingsRequest())->setSerializer($this->serializer);

        return new GetUserSettingsResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @param LoanQueryCriteria $queryCriteria
     * @param CartInterface $cart
     * @return GetFinancialProductDetailsResponse
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getFinancialProductDetails($queryCriteria, $cart): GetFinancialProductDetailsResponse
    {
        $this->request = (new GetFinancialProductDetailsRequest($queryCriteria, $cart))->setSerializer($this->serializer);

        return new GetFinancialProductDetailsResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @param LoanQueryCriteria $queryCriteria
     * @return GetFinancialProductsResponse
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getFinancialProducts($queryCriteria): GetFinancialProductsResponse
    {
        $this->request = (new GetFinancialProductsRequest($queryCriteria))->setSerializer($this->serializer);

        return new GetFinancialProductsResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @param OrderInterface $order
     * @return CreateOrderResponse
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function createOrder($order): CreateOrderResponse
    {
        $this->request = (new CreateOrderRequest($order, $this->apiKey ?? ''))->setSerializer($this->serializer);

        return new CreateOrderResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @param OrderInterface $order
     * @return ValidateOrderResponse
     */
    public function validateOrder($order): ValidateOrderResponse
    {
        try {
            $this->request = (new CreateOrderRequest($order, $this->apiKey ?? '', true))->setSerializer($this->serializer);

            return new ValidateOrderResponse($this->request, $this->sendRequest($this->request), $this->serializer);
        } catch (\Throwable $e) {
            return new ValidateOrderResponse(
                $this->request,
                $e instanceof RequestValidationError ? $e->getResponse() : $this->response,
                $this->serializer,
                $e
            );
        }
    }

    /**
     * @param string $orderId
     * @return GetOrderResponse
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getOrder($orderId): GetOrderResponse
    {
        $this->request = (new GetOrderRequest($orderId))->setSerializer($this->serializer);

        return new GetOrderResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @param string $orderId
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function cancelOrder($orderId): void
    {
        $this->request = (new CancelOrderRequest($orderId))->setSerializer($this->serializer);

        new BaseApiResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @param ShopEnvironmentReport $report
     * @return bool
     */
    public function reportShopEnvironment($report): bool
    {
        try {
            $this->request = (new ReportShopEnvironmentRequest($report))->setSerializer($this->serializer);

            new BaseApiResponse($this->request, $this->sendRequest($this->request), $this->serializer);
        } catch (\Throwable $exception) {
            return false;
        }

        return true;
    }

    /**
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     * @param \Comfino\FinancialProduct\ProductTypesListTypeEnum $listType
     */
    public function getProductTypes($listType): GetProductTypesResponse
    {
        $this->request = (new GetProductTypesRequest($listType))->setSerializer($this->serializer);

        return new GetProductTypesResponse($this->request, $this->sendRequest($this->request, 2), $this->serializer);
    }

    /**
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getCreditors(): GetCreditorsResponse
    {
        $this->request = (new GetCreditorsRequest())->setSerializer($this->serializer);

        return new GetCreditorsResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getWidgetKey(): string
    {
        $this->request = (new GetWidgetKeyRequest())->setSerializer($this->serializer);

        return (new GetWidgetKeyResponse($this->request, $this->sendRequest($this->request), $this->serializer))->widgetKey;
    }

    /**
     * @param bool $useNewApi
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getWidgetTypes($useNewApi = true): GetWidgetTypesResponse
    {
        $this->request = (new GetWidgetTypesRequest($useNewApi))->setSerializer($this->serializer);

        return new GetWidgetTypesResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @param LoanQueryCriteria $queryCriteria
     * @param string|null $recalculationUrl
     * @return GetPaywallResponse
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getPaywall($queryCriteria, $recalculationUrl = null): GetPaywallResponse
    {
        $this->request = (new GetPaywallRequest($queryCriteria, $recalculationUrl))->setSerializer($this->serializer);

        return new GetPaywallResponse($this->request, $this->sendRequest($this->request, 2), $this->serializer);
    }

    /**
     * @param int $loanAmount
     * @param LoanTypeEnum $loanType
     * @param CartInterface $cart
     * @return GetPaywallItemDetailsResponse
     * @throws RequestValidationError
     * @throws ResponseValidationError
     * @throws AuthorizationError
     * @throws AccessDenied
     * @throws ServiceUnavailable
     * @throws ClientExceptionInterface
     */
    public function getPaywallItemDetails($loanAmount, $loanType, $cart): GetPaywallItemDetailsResponse
    {
        $this->request = (new GetPaywallItemDetailsRequest($loanAmount, $loanType, $cart))->setSerializer($this->serializer);

        return new GetPaywallItemDetailsResponse($this->request, $this->sendRequest($this->request), $this->serializer);
    }

    /**
     * @return string
     */
    public function getTrackId(): string
    {
        return $this->trackId = $this->trackId ?? $this->generateTrackId();
    }

    /**
     * @param string|null $trackId
     */
    public function setTrackId($trackId): void
    {
        if ($this->trackId !== null || $trackId === null || preg_match(self::TRACK_ID_PATTERN, $trackId) !== 1) {
            return;
        }

        $this->trackId = $trackId;
    }

    /**
     * @throws RequestValidationError
     * @throws ClientExceptionInterface
     * @param \Comfino\Api\Request $request
     * @param int|null $apiVersion
     */
    protected function sendRequest($request, $apiVersion = null): ResponseInterface
    {
        $this->trackId = $this->trackId ?? $this->generateTrackId();

        $apiRequest = $request->getPsrRequest(
            $this->requestFactory,
            $this->streamFactory,
            $this->getApiHost(),
            $apiVersion ?? $this->apiVersion
        )
        ->withHeader('Content-Type', 'application/json')
        ->withHeader('Api-Language', $this->apiLanguage)
        ->withHeader('Api-Currency', $this->apiCurrency)
        ->withHeader('User-Agent', $this->getUserAgent())
        ->withHeader('Comfino-Track-Id', $this->trackId);

        if (count($this->customHeaders) > 0) {
            foreach ($this->customHeaders as $headerName => $headerValue) {
                $apiRequest = $apiRequest->withHeader($headerName, $headerValue);
            }
        }

        $this->response = $this->client->sendRequest(
            !empty($this->apiKey) ? $apiRequest->withHeader('Api-Key', $this->apiKey) : $apiRequest
        );

        return $this->response;
    }

    protected function getUserAgent(): string
    {
        return $this->customUserAgent ?? "Comfino API client {$this->getVersion()}";
    }

    private function generateTrackId(): string
    {
        $random = random_bytes(10);
        $random[0] = chr((ord($random[0]) & 0x0f) | 0x70);
        $random[2] = chr((ord($random[2]) & 0x3f) | 0x80);

        return bin2hex(substr(pack('J', (int) floor(microtime(true) * 1000)), 2) . $random);
    }
}
