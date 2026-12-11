<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\RestEndpoint;

use Comfino\Api\HttpErrorExceptionInterface;
use Comfino\Common\Backend\RestEndpoint;
use Comfino\Common\Exception\InvalidRequest;
use Comfino\Common\Shop\Order\StatusManager;
use Comfino\Common\Shop\Order\StatusNotificationData;
use ComfinoExternal\Psr\Http\Message\ServerRequestInterface;
use ComfinoExternal\Psr\Log\LoggerInterface;

class StatusNotification extends RestEndpoint
{
    /**
     * @var \Comfino\Common\Shop\Order\StatusManager
     */
    private $statusManager;
    /**
     * @var mixed[]
     */
    private $forbiddenStatuses;
    /**
     * @var mixed[]
     */
    private $ignoredStatuses;
    /**
     * @var \ComfinoExternal\Psr\Log\LoggerInterface|null
     */
    private $logger;
    public function __construct(
        string $name,
        string $endpointUrl,
        StatusManager $statusManager,
        array $forbiddenStatuses,
        array $ignoredStatuses,
        ?LoggerInterface $logger = null
    ) {
        $this->statusManager = $statusManager;
        $this->forbiddenStatuses = $forbiddenStatuses;
        $this->ignoredStatuses = $ignoredStatuses;
        $this->logger = $logger;
        parent::__construct($name, $endpointUrl);

        $this->methods = ['POST', 'PUT', 'PATCH'];
    }

    /**
     * @param ServerRequestInterface $serverRequest
     * @param string|null $endpointName
     */
    public function processRequest($serverRequest, $endpointName = null): ?array
    {
        $requestPayload = parent::processRequest($serverRequest, $endpointName);

        if (!isset($requestPayload['status'])) {
            throw new InvalidRequest(
                (string) $serverRequest->getUri(),
                $serverRequest->getBody()->getContents(),
                'Status must be set.'
            );
        }

        if (in_array($requestPayload['status'], $this->ignoredStatuses, true)) {
            return null;
        }

        if (!isset($requestPayload['externalId'])) {
            throw new InvalidRequest(
                (string) $serverRequest->getUri(),
                $serverRequest->getBody()->getContents(),
                'External ID must be set.'
            );
        }

        if (in_array($requestPayload['status'], $this->forbiddenStatuses, true)) {
            throw new InvalidRequest(
                (string) $serverRequest->getUri(),
                $serverRequest->getBody()->getContents(),
                'Invalid status "' . $requestPayload['status'] . '".'
            );
        }

        try {
            $invalidFields = [];
            $notificationData = StatusNotificationData::fromPayload($requestPayload, $invalidFields);

            if ($invalidFields !== []) {
                ($nullsafeVariable1 = $this->logger) ? $nullsafeVariable1->warning('Status notification fields of a wrong type ignored: {fields}.', ['fields' => implode(', ', $invalidFields)]) : null;
            }

            $this->statusManager->setOrderStatus(
                $requestPayload['externalId'],
                $requestPayload['status'],
                $notificationData
            );
        } catch (\Throwable $e) {
            if ($e instanceof HttpErrorExceptionInterface) {
                throw $e;
            }

            throw new InvalidRequest(
                (string) $serverRequest->getUri(),
                $serverRequest->getBody()->getContents(),
                $e->getMessage(),
                $e->getCode(),
                $e
            );
        }

        try {
            $snapshot = $this->statusManager->getOrderSnapshot($requestPayload['externalId']);
        } catch (\Throwable $e) {
            ($nullsafeVariable2 = $this->logger) ? $nullsafeVariable2->error('Order snapshot for the status notification failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]) : null;

            $snapshot = null;
        }

        if ($snapshot === null) {
            return null;
        }

        return ['externalId' => $requestPayload['externalId'], 'status' => $requestPayload['status']] + $snapshot->toArray();
    }
}
