<?php

namespace Comfino\Api;

use Comfino\Api\Exception\ServiceUnavailable;
use Comfino\Api\Exception\TooManyRequests;
use Comfino\Common\Api\Retry\CurlErrorDetector;
use Comfino\Common\Backend\Queue\QueueDrainResult;
use Comfino\Common\Exception\ConnectionTimeout;
use ComfinoExternal\Psr\Http\Client\ClientExceptionInterface;
use ComfinoExternal\Psr\Http\Client\NetworkExceptionInterface;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Health record of the ComfinoPay API connection of this site: the last successful call, the run of consecutive
 * failures and the result of the last request queue drain. Kept in non-autoloaded options.
 *
 * It is also the circuit breaker. After CIRCUIT_FAILURE_THRESHOLD failures in a row that a later attempt could fix
 * (timeout, connection error, 429, 5xx), the circuit opens for CIRCUIT_OPEN_SECONDS: the payment option is withdrawn
 * (Main::paymentIsAvailable()) instead of offering a payment that cannot load. When that time is over, the next call
 * tries again; a success closes the circuit, another failure opens it again. Configuration problems (401, 403, 400)
 * never open it.
 *
 * The queue's cooldown is the circuit of the drain path; this record does not repeat it, it reports it.
 */
final class ApiHealth
{
    public const HEALTH_OPTION = 'comfino_api_health';
    public const LAST_DRAIN_OPTION = 'comfino_queue_last_drain';
    public const CIRCUIT_FAILURE_THRESHOLD = 3;
    public const CIRCUIT_OPEN_SECONDS = 300;

    /** A success is written at most this often while the record already shows a healthy connection. */
    private const SUCCESS_WRITE_INTERVAL = 60;

    /** @var array{last_success: int, last_failure: int, consecutive_failures: int}|null */
    private static $health;

    /**
     * @return array{last_success: int, last_failure: int, consecutive_failures: int}
     */
    public static function getHealth(): array
    {
        if (self::$health === null) {
            $stored = get_option(self::HEALTH_OPTION, []);

            if (!is_array($stored)) {
                $stored = [];
            }

            self::$health = [
                'last_success' => (int) ($stored['last_success'] ?? 0),
                'last_failure' => (int) ($stored['last_failure'] ?? 0),
                'consecutive_failures' => max(0, (int) ($stored['consecutive_failures'] ?? 0)),
            ];
        }

        return self::$health;
    }

    public static function recordSuccess(?int $now = null): void
    {
        $now = $now ?? time();
        $health = self::getHealth();

        if ($health['consecutive_failures'] === 0 && $now - $health['last_success'] < self::SUCCESS_WRITE_INTERVAL) {
            return;
        }

        self::store(['last_success' => $now, 'last_failure' => $health['last_failure'], 'consecutive_failures' => 0]);
    }

    /**
     * Counts a failure toward the circuit when a later attempt could fix it; any other error is ignored.
     */
    public static function recordFailure(\Throwable $error, ?int $now = null): void
    {
        if (!self::isTransientFailure($error)) {
            return;
        }

        $health = self::getHealth();

        self::store([
            'last_success' => $health['last_success'],
            'last_failure' => $now ?? time(),
            'consecutive_failures' => $health['consecutive_failures'] + 1,
        ]);
    }

    public static function isCircuitOpen(?int $now = null): bool
    {
        $health = self::getHealth();

        return $health['consecutive_failures'] >= self::CIRCUIT_FAILURE_THRESHOLD &&
            ($now ?? time()) - $health['last_failure'] < self::CIRCUIT_OPEN_SECONDS;
    }

    public static function isTransientFailure(\Throwable $error): bool
    {
        if ($error instanceof ConnectionTimeout || $error instanceof NetworkExceptionInterface) {
            return true;
        }

        if ($error instanceof HttpErrorExceptionInterface) {
            return $error instanceof ServiceUnavailable || $error instanceof TooManyRequests ||
                $error->getStatusCode() >= 500;
        }

        return $error instanceof ClientExceptionInterface &&
            (new CurlErrorDetector(true, true, true))->isRetryableError($error);
    }

    public static function recordDrain(QueueDrainResult $result, ?int $now = null): void
    {
        if ($result->skipped) {
            return;
        }

        $now = $now ?? time();

        self::storeOption(self::LAST_DRAIN_OPTION, [
            'at' => $now,
            'processed' => $result->processed,
            'requeued' => $result->requeued,
            'dead_lettered' => $result->deadLettered,
            'not_due' => $result->notDue,
            'remaining' => $result->remaining,
            'paused_tenants' => self::describePausedTenants($result),
            'stopped_on_transient_failure' => $result->stoppedOnTransientFailure,
        ]);

        if ($result->processed > 0) {
            self::recordSuccess($now);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getLastDrain(): ?array
    {
        $stored = get_option(self::LAST_DRAIN_OPTION, null);

        return is_array($stored) ? $stored : null;
    }

    /**
     * Forgets the record read in this request (tests, and after another process may have changed it).
     */
    public static function reset(): void
    {
        self::$health = null;
    }

    /**
     * Deletes the stored record (uninstall). Uses WordPress functions only.
     */
    public static function clear(): void
    {
        delete_option(self::HEALTH_OPTION);
        delete_option(self::LAST_DRAIN_OPTION);

        self::$health = null;
    }

    /**
     * @return array<int, array{tenant: string, reason: string}> Tenant '' is the partition without a tenant (every row
     *                                                           of this plugin)
     */
    private static function describePausedTenants(QueueDrainResult $result): array
    {
        $described = [];

        foreach ($result->pausedTenants as $tenantKey) {
            $described[] = ['tenant' => (string) $tenantKey, 'reason' => (string) $result->getPauseReason($tenantKey)];
        }

        return $described;
    }

    private static function store(array $health): void
    {
        self::$health = $health;
        self::storeOption(self::HEALTH_OPTION, $health);
    }

    private static function storeOption(string $optionName, array $value): void
    {
        try {
            update_option($optionName, $value, false);
        } catch (\Throwable $e) {
            // The record is diagnostic: never let it fail the request that writes it.
        }
    }
}
