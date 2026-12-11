<?php

namespace Comfino\Queue;

use Comfino\Api\ApiClient;
use Comfino\Common\Backend\Queue\DeadLetterReporterInterface;
use Comfino\DebugLogger;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Records a queued request the queue gave up on: refused as invalid by the API, or still failing after the last
 * attempt. A given-up order cancellation goes to ComfinoPay error reporting, as the direct cancellation did before the
 * queue; a given-up error report stays in the debug log.
 */
final class DeadLetterReporter implements DeadLetterReporterInterface
{
    public function report($request, $error): void
    {
        // Called while the queue holds a batch and on the inline submit() path, where an exception is not caught.
        try {
            DebugLogger::logEvent(
                '[QUEUE_DEAD_LETTER]',
                'Queued request given up.',
                [
                    'operationType' => $request->operationType,
                    'attempts' => $request->attempts,
                    'wcOrderId' => $request->payload['wcOrderId'] ?? null,
                    'exception' => get_class($error),
                ]
            );

            if ($request->operationType !== CancelOrderHandler::OPERATION_TYPE) {
                // A given-up error report is not reported again: the report would go to the same queue and could be given up the same way.
                return;
            }

            // Given up by a drain: the order still says the cancellation will be sent again automatically.
            if (CancelOrderHandler::isDraining()) {
                CancelOrderHandler::addOrderNote(
                    (int) ($request->payload['wcOrderId'] ?? 0),
                    __('Order cancellation could not be sent to ComfinoPay.', 'comfino-payment-gateway')
                );
            }

            /* Reported without counting toward the payment-option circuit: a request given up after its last attempt
               says nothing about whether ComfinoPay answers now. */
            ApiClient::reportApiError(
                'Order cancellation given up (ComfinoPay API)',
                $error,
                OperationContext::OrderCancellation
            );
        } catch (\Throwable $e) {
            // Reporting is best effort.
        }
    }
}
