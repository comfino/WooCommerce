<?php

namespace Comfino\Queue;

use Comfino\Api\ApiClient;
use Comfino\Common\Backend\Queue\CancelOrderHandler as SharedCancelOrderHandler;
use Comfino\Common\Backend\Queue\RetryableOperationHandlerInterface;
use Comfino\DebugLogger;
use Comfino\Order\ShopStatusManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sends a queued order cancellation: the shared CancelOrderHandler, preceded by the terminal status check of the
 * redundant-cancel guard.
 *
 * The order may have reached a terminal ComfinoPay status since the cancellation was queued (ComfinoPay rejected the
 * application meanwhile). ComfinoPay already treats it as closed, so the item completes as a no-op: nothing is sent and
 * nothing is retried. The same handler runs the inline attempt of submit() and every drain, always with the
 * short-timeout client (ApiClient::getMinimalTimeoutInstance()).
 *
 * Payload: "orderId" (the ID ComfinoPay knows, the order number with COMFINO_USE_ORDER_REFERENCE on) and "wcOrderId"
 * (the WooCommerce order ID, for the terminal status check).
 */
final class CancelOrderHandler implements RetryableOperationHandlerInterface
{
    public const OPERATION_TYPE = SharedCancelOrderHandler::OPERATION_TYPE;

    /** @var callable(): \Comfino\Api\Client */
    private $clientProvider;
    /** @var callable(int): mixed */
    private $orderLoader;

    /**
     * @param callable|null $clientProvider Returns the API client, ApiClient::getMinimalTimeoutInstance() by default
     * @param callable|null $orderLoader Loads a WooCommerce order by ID, wc_get_order() by default
     */
    public function __construct(?callable $clientProvider = null, ?callable $orderLoader = null)
    {
        $this->clientProvider = $clientProvider ?? static function () {
            return ApiClient::getMinimalTimeoutInstance();
        };
        $this->orderLoader = $orderLoader ?? static function (int $wcOrderId) {
            return wc_get_order($wcOrderId);
        };
    }

    public function execute($payload): void
    {
        $wcOrderId = isset($payload['wcOrderId']) ? (int) $payload['wcOrderId'] : 0;

        if ($wcOrderId > 0 &&
            ($order = ($this->orderLoader)($wcOrderId)) instanceof \WC_Order &&
            ($reason = ShopStatusManager::getOrderTerminalReason($order)) !== null
        ) {
            DebugLogger::logEvent(
                '[QUEUE]',
                'Order cancellation not sent: the order is already closed at ComfinoPay.',
                ['wcOrderId' => $wcOrderId, 'guard' => $reason]
            );

            return;
        }

        // A missing "orderId" throws InvalidArgumentException: never retried, recorded by the dead-letter reporter.
        (new SharedCancelOrderHandler(($this->clientProvider)()))->execute($payload);
    }
}
