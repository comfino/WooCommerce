<?php

declare(strict_types=1);

namespace Comfino\Api\Exception;

use Comfino\Api\HttpErrorExceptionInterface;

class AccessDenied extends \RuntimeException implements HttpErrorExceptionInterface
{
    use SensitiveHttpExceptionTrait;

    /**
     * @var string
     */
    private $url;
    /**
     * @var string
     */
    private $requestBody;
    /**
     * @var string
     */
    private $responseBody;
    /**
     * @var bool
     */
    private $idempotentFailure = false;

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, string $url = '', string $requestBody = '', string $responseBody = '')
    {
        parent::__construct($message, $code, $previous);

        $this->url = $url;
        $this->requestBody = $requestBody;
        $this->responseBody = $responseBody;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    /**
     * @param string $url
     */
    public function setUrl($url): void
    {
        $this->url = $url;
    }

    public function getRequestBody(): string
    {
        return $this->requestBody;
    }

    /**
     * @param string $requestBody
     */
    public function setRequestBody($requestBody): void
    {
        $this->requestBody = $requestBody;
    }

    public function getResponseBody(): string
    {
        return $this->responseBody;
    }

    /**
     * @param string $responseBody
     */
    public function setResponseBody($responseBody): void
    {
        $this->responseBody = $responseBody;
    }

    public function getStatusCode(): int
    {
        return 403;
    }

    public function isIdempotentFailure(): bool
    {
        return $this->idempotentFailure;
    }

    /**
     * @param bool $idempotentFailure
     * @return static
     */
    public function setIdempotentFailure($idempotentFailure)
    {
        $this->idempotentFailure = $idempotentFailure;

        return $this;
    }
}
