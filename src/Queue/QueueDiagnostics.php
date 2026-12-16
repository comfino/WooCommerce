<?php

namespace Comfino\Queue;

use Comfino\Api\ApiHealth;
use Comfino\Common\Backend\Queue\ReportErrorHandler;
use Comfino\Common\Backend\Queue\TenantPauseReporterInterface;
use Comfino\Configuration\ConfigManager;
use Comfino\View\TemplateManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Data of the request queue and API health section of the Plugin Diagnostics tab, and the admin notice about paused
 * order cancellations. Only counts, dates and fixed reason codes: no request content.
 */
final class QueueDiagnostics
{
    /** Pause reason: ComfinoPay refused the API key (401/403). */
    public const PAUSE_CREDENTIALS = 'credentials';
    /** Pause reason: ComfinoPay kept failing. */
    public const PAUSE_FAILURES = 'failures';

    /** Admin screens showing the paused-cancellations notice. */
    private const PAUSE_NOTICE_SCREENS = [
        'dashboard',
        'woocommerce_page_wc-settings',
        'woocommerce_page_wc-orders',
        'edit-shop_order',
    ];

    /**
     * @return array<string, mixed> Dates are UTC ("Y-m-d H:i:s"), empty when unknown; counts are null when the queue
     *                              table cannot be read
     */
    public static function collect(): array
    {
        $health = ApiHealth::getHealth();
        $lastDrain = ApiHealth::getLastDrain();

        return [
            'queue_enabled' => ConfigManager::isRetryQueueEnabled(),
            'table_ready' => QueueBootstrap::isTableReady(),
            'pending_cancellations' => QueueBootstrap::getPendingCount(CancelOrderHandler::OPERATION_TYPE),
            'pending_reports' => QueueBootstrap::getPendingCount(ReportErrorHandler::OPERATION_TYPE),
            'next_scheduled_drain' => self::formatTime((int) QueueBootstrap::getNextScheduledDrain()),
            'last_success' => self::formatTime($health['last_success']),
            'last_failure' => self::formatTime($health['last_failure']),
            'consecutive_failures' => $health['consecutive_failures'],
            'circuit_open' => ApiHealth::isCircuitOpen(),
            'last_drain' => $lastDrain !== null ? [
                'at' => self::formatTime((int) ($lastDrain['at'] ?? 0)),
                'processed' => (int) ($lastDrain['processed'] ?? 0),
                'requeued' => (int) ($lastDrain['requeued'] ?? 0),
                'dead_lettered' => (int) ($lastDrain['dead_lettered'] ?? 0),
                'not_due' => (int) ($lastDrain['not_due'] ?? 0),
                'remaining' => (int) ($lastDrain['remaining'] ?? 0),
            ] : null,
            'pause_reason' => self::getPauseReason(),
        ];
    }

    /**
     * Why the last drain paused the queued order cancellations, while cancellations are still waiting.
     *
     * @return string|null PAUSE_CREDENTIALS, PAUSE_FAILURES or null when nothing is paused
     */
    public static function getPauseReason(): ?string
    {
        $lastDrain = ApiHealth::getLastDrain();

        if ($lastDrain === null || empty($lastDrain['paused_tenants']) || !is_array($lastDrain['paused_tenants'])) {
            return null;
        }

        // A paused queue holding only error reports needs no notice: the cancellation count decides.
        if (!(QueueBootstrap::getPendingCount(CancelOrderHandler::OPERATION_TYPE) > 0)) {
            return null;
        }

        foreach ($lastDrain['paused_tenants'] as $pausedTenant) {
            if (is_array($pausedTenant) &&
                ($pausedTenant['reason'] ?? '') === TenantPauseReporterInterface::REASON_CREDENTIALS_REJECTED
            ) {
                return self::PAUSE_CREDENTIALS;
            }
        }

        return self::PAUSE_FAILURES;
    }

    /**
     * Admin notice about order cancellations the request queue holds (refused API key, or ComfinoPay not reachable).
     * Not dismissable: it disappears once the waiting cancellations have been sent. Server-rendered, escaped markup.
     */
    public static function displayPauseNotice(): void
    {
        try {
            if (!current_user_can('manage_woocommerce') || !function_exists('get_current_screen')) {
                return;
            }

            $screen = get_current_screen();

            if (!is_object($screen) || !in_array($screen->id ?? '', self::PAUSE_NOTICE_SCREENS, true)) {
                return;
            }

            if (($reason = self::getPauseReason()) === null) {
                return;
            }

            TemplateManager::renderView(
                'queue-pause-notice',
                'admin',
                [
                    'pause_reason' => $reason,
                    'diagnostics_url' => admin_url(
                        'admin.php?page=wc-settings&tab=checkout&section=comfino&subsection=plugin_diagnostics'
                    ),
                ]
            );
        } catch (\Throwable $e) {
            // A diagnostic notice must never break an admin screen.
        }
    }

    private static function formatTime(int $timestamp): string
    {
        return $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) : '';
    }
}
