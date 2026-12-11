<?php

namespace Comfino\Queue;

use Comfino\Common\Backend\Queue\TenantPauseReporterInterface;
use Comfino\DebugLogger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Records that a drain paused the queued requests, because the API refused the API key (401/403) or kept failing. The
 * paused requests stay queued and are retried when the pause ends. The admin notice reads the pause from the drain
 * result (ApiHealth::getLastDrain()), not from here.
 */
final class TenantPauseReporter implements TenantPauseReporterInterface
{
    public function reportPaused($tenantKey, $request, $error, $reason): void
    {
        // Called while the queue holds a batch.
        try {
            DebugLogger::logEvent(
                '[QUEUE_PAUSED]',
                'Queued requests paused.',
                [
                    'reason' => $reason,
                    'operationType' => $request->operationType,
                    'wcOrderId' => $request->payload['wcOrderId'] ?? null,
                    'exception' => get_class($error),
                ]
            );
        } catch (\Throwable $e) {
            // Reporting is best effort.
        }
    }
}
