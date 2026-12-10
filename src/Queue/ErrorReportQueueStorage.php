<?php

namespace Comfino\Queue;

use Comfino\Common\Backend\Queue\ReportErrorHandler;
use Comfino\Common\Backend\Queue\RetryQueueStorageInterface;
use Comfino\DebugLogger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Queue storage of the error reporter: error reports are stored in the request queue and sent by the next drain.
 *
 * Error reporting must never fail the request that reports: a report that cannot be stored (missing table, database
 * error) or exceeds the limit of waiting reports is dropped here, and the error stays in the local error log and the
 * WooCommerce log. Every stored report schedules a drain at the end of the request, so reports still go out right away
 * while ComfinoPay answers.
 */
final class ErrorReportQueueStorage implements RetryQueueStorageInterface
{
    /** Waiting reports kept during a long outage; later reports stay in the local error log only. */
    public const MAX_PENDING_REPORTS = 200;

    /** @var RetryQueueStorageInterface */
    private $storage;
    /** @var callable(): ?int */
    private $countPendingReports;
    /** @var callable(): void */
    private $onStored;

    public function __construct(
        RetryQueueStorageInterface $storage,
        ?callable $countPendingReports = null,
        ?callable $onStored = null
    ) {
        $this->storage = $storage;
        $this->countPendingReports = $countPendingReports ?? static function (): ?int {
            return QueueBootstrap::getPendingCount(ReportErrorHandler::OPERATION_TYPE);
        };
        $this->onStored = $onStored ?? static function (): void {
            QueueBootstrap::scheduleDrainAtShutdown();
        };
    }

    public function enqueue($request): void
    {
        try {
            $pendingReports = ($this->countPendingReports)();

            if ($pendingReports === null) {
                // The queue table cannot be read: storing would fail too.
                return;
            }

            if ($pendingReports >= self::MAX_PENDING_REPORTS) {
                DebugLogger::logEvent(
                    '[QUEUE]',
                    'Error report not queued: too many reports waiting.',
                    ['limit' => self::MAX_PENDING_REPORTS, 'errorCode' => $request->payload['errorCode'] ?? null]
                );

                return;
            }

            $this->storage->enqueue($request);
        } catch (\Throwable $e) {
            try {
                DebugLogger::logEvent('[QUEUE]', 'Error report not queued.', ['exception' => get_class($e)]);
            } catch (\Throwable $loggingError) {
                // Nothing left to record it with.
            }

            return;
        }

        try {
            ($this->onStored)();
        } catch (\Throwable $e) {
            // The scheduled drain, the status webhook and processqueue send it later.
        }
    }

    public function peekBatch($limit, $tenantKey = null, $dueAt = null): array
    {
        return $this->storage->peekBatch($limit, $tenantKey, $dueAt);
    }

    public function update($request): void
    {
        $this->storage->update($request);
    }

    public function remove($request): void
    {
        $this->storage->remove($request);
    }

    public function count($tenantKey = null): int
    {
        return $this->storage->count($tenantKey);
    }

    public function pendingTenantKeys($dueAt = null): array
    {
        return $this->storage->pendingTenantKeys($dueAt);
    }
}
