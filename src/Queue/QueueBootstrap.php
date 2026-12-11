<?php

namespace Comfino\Queue;

use Comfino\Api\ApiClient;
use Comfino\Api\ApiHealth;
use Comfino\Common\Backend\Factory\OutboundRequestQueueFactory;
use Comfino\Common\Backend\Queue\OutboundRequestQueue;
use Comfino\Common\Backend\Queue\OutboundRequestQueueProcessor;
use Comfino\Common\Backend\Queue\QueueDrainResult;
use Comfino\Common\Backend\Queue\QueueSchema;
use Comfino\Common\Backend\Queue\ReportErrorHandler;
use Comfino\Common\Backend\Queue\RetryQueueStorageInterface;
use Comfino\Common\Backend\Queue\SqlRetryQueueStorage;
use Comfino\Common\Backend\Queue\SubmitResult;
use Comfino\Configuration\ConfigManager;
use Comfino\DebugLogger;
use Comfino\PluginShared\CacheManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Outbound request queue of the plugin: order cancellations and error reports that ComfinoPay did not take at once are
 * stored in the {prefix}comfino_request_queue table and sent again by a drain.
 *
 * Drain triggers: POST /wp-json/comfino/processqueue (HMAC-signed, ProcessQueueEndpoint), a recurring Action Scheduler
 * action (WP-Cron without Action Scheduler), the end of a transactionstatus webhook once its response is sent, and the
 * end of a request that stored an error report.
 *
 * The queue is built on first use: building it reads the configuration and the storage touches the database, which
 * requests that send nothing must not pay for. The table and the scheduled action are removed by uninstall(), which
 * needs WordPress only (WooCommerce may be gone by then).
 */
final class QueueBootstrap
{
    /** Rows older than this are deleted on every drain, whatever their state (paused, backing off). */
    public const RETENTION_SECONDS = 30 * 86400;
    /** Items sent by the drain at the end of a request that stored an error report. */
    public const SHUTDOWN_DRAIN_BATCH_SIZE = 5;

    /** Version of the queue table created by this release; the table is created again when the stored one differs. */
    public const SCHEMA_VERSION = '1';
    public const SCHEMA_VERSION_OPTION = 'comfino_queue_schema_version';
    /** Set after a failed table creation, so a missing CREATE privilege is not retried on every request. */
    public const TABLE_RETRY_TRANSIENT = 'comfino_queue_table_retry';

    /** Action Scheduler action (WP-Cron event without Action Scheduler) draining the queue. */
    public const DRAIN_HOOK = 'comfino_process_request_queue';
    public const DRAIN_INTERVAL = 300;
    public const ACTION_GROUP = 'comfino';
    /** WP-Cron schedule of the fallback event. */
    public const CRON_SCHEDULE = 'comfino_request_queue';
    /** Throttles the check of the scheduled action on admin screens. */
    public const SCHEDULE_CHECK_TRANSIENT = 'comfino_queue_schedule_checked';
    /** Seconds between two looks at the queue by ordinary site requests (see scheduleTrafficDrain()). */
    public const TRAFFIC_LOOK_INTERVAL = 60;
    /** Set for the interval after a request looked at the queue. */
    public const TRAFFIC_LOOK_TRANSIENT = 'comfino_queue_traffic_look';

    private const TRANSACTION_STATUS_ROUTE = '/comfino/transactionstatus';
    private const VALID_IDENTIFIER = '/^[A-Za-z0-9_]+$/';

    /** @var RetryQueueStorageInterface|null */
    private static $storage;
    /** @var OutboundRequestQueue|null */
    private static $outboundQueue;
    /** @var OutboundRequestQueue|null */
    private static $errorReportQueue;
    /** @var bool */
    private static $drainScheduled = false;

    /**
     * Hooks of the drain triggers and of the paused-queue admin notice (Main::init()).
     */
    public static function registerHooks(): void
    {
        // Closures: WordPress passes an empty string to callbacks of actions without arguments.
        add_action(self::DRAIN_HOOK, static function (): void {
            self::drainQuietly();
        });

        add_filter('cron_schedules', static function ($schedules) {
            if (!is_array($schedules)) {
                $schedules = [];
            }

            $schedules[self::CRON_SCHEDULE] = [
                'interval' => self::DRAIN_INTERVAL,
                'display' => __('Every 5 minutes (ComfinoPay request queue)', 'comfino-payment-gateway'),
            ];

            return $schedules;
        });

        add_filter('rest_pre_serve_request', [self::class, 'serveTransactionStatusThenDrain'], 10, 4);

        add_action('admin_init', static function (): void {
            self::ensureDrainScheduled();
        }, 20);

        // Sends the waiting requests on ordinary traffic where the scheduled drain cannot run (no WP-Cron, no loopback).
        add_action('init', static function (): void {
            self::scheduleTrafficDrain();
        }, 20);

        add_action('admin_notices', static function (): void {
            QueueDiagnostics::displayPauseNotice();
        });
    }

    public static function getOutboundQueue(): OutboundRequestQueue
    {
        if (self::$outboundQueue === null) {
            $options = ConfigManager::getRetryQueueOptions();

            self::$outboundQueue = (new OutboundRequestQueueFactory())->create(
                self::getStorage(),
                [
                    CancelOrderHandler::OPERATION_TYPE => new CancelOrderHandler(),
                    ReportErrorHandler::OPERATION_TYPE => self::createReportErrorHandler(),
                ],
                new QueueLogger(),
                new DeadLetterReporter(),
                null,
                null,
                $options['max_attempts'],
                null,
                $options['base_delay'],
                $options['max_delay'],
                1,
                new TenantPauseReporter()
            );
        }

        return self::$outboundQueue;
    }

    /**
     * Queue the error reporter stores its reports in. Only stores: the reports are sent by the drains of the main
     * queue, which has the same handler. Its storage never throws, so a broken queue table cannot break error
     * reporting.
     */
    public static function getErrorReportQueue(): OutboundRequestQueue
    {
        if (self::$errorReportQueue === null) {
            $options = ConfigManager::getRetryQueueOptions();

            self::$errorReportQueue = (new OutboundRequestQueueFactory())->create(
                new ErrorReportQueueStorage(self::getStorage()),
                [ReportErrorHandler::OPERATION_TYPE => self::createReportErrorHandler()],
                new QueueLogger(),
                null,
                null,
                null,
                $options['max_attempts'],
                null,
                $options['base_delay'],
                $options['max_delay']
            );
        }

        return self::$errorReportQueue;
    }

    public static function getStorage(): RetryQueueStorageInterface
    {
        if (self::$storage === null) {
            self::$storage = new SqlRetryQueueStorage(new WpdbQueueDatabaseAdapter());
        }

        return self::$storage;
    }

    /**
     * Replaces the storage (tests); null restores the database storage on next use.
     */
    public static function setStorage(?RetryQueueStorageInterface $storage): void
    {
        self::reset();

        self::$storage = $storage;
    }

    /**
     * Drops the built queues, so the next use reads the current configuration.
     */
    public static function reset(): void
    {
        self::$storage = null;
        self::$outboundQueue = null;
        self::$errorReportQueue = null;
        self::$drainScheduled = false;
    }

    /**
     * Sends an order cancellation through the queue: one short attempt now, and on a failure a later attempt can fix, a
     * queued retry. Called after the redundant-cancel guard (ShopStatusManager::getCancelSuppressionReason()).
     *
     * @param string $orderId Order ID as ComfinoPay knows it (the order number when COMFINO_USE_ORDER_REFERENCE is on)
     * @param int $wcOrderId WooCommerce order ID, for the terminal status check before each attempt
     *
     * @return string|null A SubmitResult value, or null when the queue is off or unusable: the caller then sends the
     *                     cancellation directly
     */
    public static function submitCancellation(string $orderId, int $wcOrderId): ?string
    {
        if (!ConfigManager::isRetryQueueEnabled()) {
            return null;
        }

        try {
            $result = self::getOutboundQueue()->submit(
                CancelOrderHandler::OPERATION_TYPE,
                ['orderId' => $orderId, 'wcOrderId' => $wcOrderId]
            );
        } catch (\Throwable $e) {
            // Usually a missing queue table (interrupted upgrade, files replaced by hand).
            DebugLogger::logEvent(
                '[QUEUE]',
                'Request queue unavailable, order cancellation sent directly.',
                ['wcOrderId' => $wcOrderId, 'exception' => get_class($e)]
            );

            return null;
        }

        if ($result === SubmitResult::QUEUED) {
            // A queued cancellation needs a drain: make sure the scheduled action exists.
            self::ensureDrainScheduled(true);
        }

        return $result;
    }

    /**
     * Sends the queued requests that are due and records the result for the diagnostics tab. Rows past the retention
     * window are deleted first. Inside the cooldown after a failed drain nothing is sent (result "skipped").
     */
    public static function drain(?int $batchSize = null): QueueDrainResult
    {
        self::purgeExpired();

        $options = ConfigManager::getRetryQueueOptions();

        try {
            $cachePool = CacheManager::getCachePool();
        } catch (\Throwable $e) {
            // No cooldown is better than no drain.
            $cachePool = null;
        }

        // Queued cancellations sent or given up here get an order note (CancelOrderHandler, DeadLetterReporter).
        CancelOrderHandler::setDraining(true);

        try {
            $result = (new OutboundRequestQueueProcessor(
                self::getOutboundQueue(),
                null,
                null,
                $batchSize !== null ? max(1, min($batchSize, $options['batch_size'])) : $options['batch_size'],
                $options['cooldown'],
                $cachePool
            ))->process();
        } finally {
            CancelOrderHandler::setDraining(false);
        }

        ApiHealth::recordDrain($result);

        DebugLogger::logEvent(
            '[QUEUE]',
            'Request queue drained.',
            [
                'skipped' => $result->skipped,
                'processed' => $result->processed,
                'requeued' => $result->requeued,
                'deadLettered' => $result->deadLettered,
                'notDue' => $result->notDue,
                'paused' => count($result->pausedTenants),
                'remaining' => $result->remaining,
            ]
        );

        return $result;
    }

    /**
     * Drain run by the scheduled action and at the end of other requests. Never throws: the request that runs it must
     * end the same way with or without the queue.
     */
    public static function drainQuietly(?int $batchSize = null): void
    {
        try {
            if (!ConfigManager::isRetryQueueEnabled()) {
                return;
            }

            if (self::getStorage()->count() > 0) {
                self::drain($batchSize);
            }
        } catch (\Throwable $e) {
            try {
                DebugLogger::logEvent(
                    '[QUEUE]',
                    'Request queue drain failed.',
                    ['exception' => get_class($e), 'code' => $e->getCode()]
                );
            } catch (\Throwable $loggingError) {
                // Nothing left to record it with.
            }
        }
    }

    /**
     * Sends the queued requests at the end of the current request, once. Called when the request stored an error
     * report, so reports reach ComfinoPay right away while it answers and wait in the queue while it does not.
     */
    public static function scheduleDrainAtShutdown(): void
    {
        if (self::$drainScheduled) {
            return;
        }

        self::$drainScheduled = true;

        register_shutdown_function([self::class, 'drainAtShutdown']);
    }

    /**
     * Lets an ordinary site request send the waiting queue at its end, so cancellations and reports that waited out a
     * ComfinoPay outage go out even when the scheduled drain does not run: at most one look at the queue per interval,
     * a drain only when requests are waiting, and the drain keeps its cooldown after a failed attempt. Never throws.
     */
    public static function scheduleTrafficDrain(): void
    {
        // WP-Cron requests run the scheduled drain themselves.
        if (self::$drainScheduled || wp_doing_cron() || !ConfigManager::isRetryQueueEnabled()) {
            return;
        }

        try {
            if (empty(ConfigManager::getApiKey())) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        (new TrafficDrainGate(
            static function (): bool {
                if (get_transient(self::TRAFFIC_LOOK_TRANSIENT) !== false) {
                    return false;
                }

                set_transient(self::TRAFFIC_LOOK_TRANSIENT, 1, self::TRAFFIC_LOOK_INTERVAL);

                return true;
            },
            static function (): ?int {
                return self::getPendingCount();
            },
            [self::class, 'scheduleDrainAtShutdown']
        ))->run();
    }

    /**
     * Shutdown function of scheduleDrainAtShutdown(). PHP-FPM and LiteSpeed end the response first, so the shopper does
     * not wait; elsewhere the drain adds one short request per waiting item, and the cooldown after a failed drain
     * keeps later requests from trying again while ComfinoPay does not answer. Never throws and prints nothing.
     */
    public static function drainAtShutdown(): void
    {
        try {
            if (PHP_SAPI !== 'cli') {
                if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }

                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                } elseif (function_exists('litespeed_finish_request')) {
                    @litespeed_finish_request(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                }
            }

            ignore_user_abort(true);

            ob_start();

            try {
                self::drainQuietly(self::SHUTDOWN_DRAIN_BATCH_SIZE);
            } finally {
                ob_end_clean();
            }
        } catch (\Throwable $e) {
            // The scheduled action, the status webhook and processqueue send the queue later.
        }
    }

    /**
     * Filter "rest_pre_serve_request": for the transactionstatus route only, prints the response exactly as
     * WP_REST_Server::serve_request() would (status and headers are already sent at this point), ends it for the
     * client, then drains the queue. Any other route, a HEAD/JSONP/embed request, the queue off or empty: nothing
     * changes and WordPress prints the response itself.
     *
     * @param bool $served Whether the request has already been served
     * @param mixed $result Response of the route (\WP_REST_Response)
     * @param mixed $request Request (\WP_REST_Request)
     * @param mixed $server REST server (\WP_REST_Server)
     */
    public static function serveTransactionStatusThenDrain($served, $result, $request, $server): bool
    {
        $served = (bool) $served;

        if ($served ||
            !$result instanceof \WP_REST_Response ||
            !$request instanceof \WP_REST_Request ||
            !is_object($server) ||
            !method_exists($server, 'response_to_data') ||
            strtolower(rtrim((string) $request->get_route(), '/')) !== self::TRANSACTION_STATUS_ROUTE ||
            strtoupper((string) $request->get_method()) === 'HEAD' ||
            $request->get_param('_jsonp') !== null ||
            $request->get_param('_embed') !== null
        ) {
            return $served;
        }

        try {
            $responseBody = self::encodeRestResponse($result, $request, $server);
        } catch (\Throwable $e) {
            return $served;
        }

        return self::respondThenDrain($responseBody) || $served;
    }

    /**
     * Sends the response of the current request to the client, closes the connection, then drains the queue. The drain
     * must neither delay nor change that response, so it runs only once the client has the whole response.
     *
     * @return bool Whether the response was sent; the caller must not send it again
     */
    public static function respondThenDrain(string $responseBody): bool
    {
        try {
            if (!ConfigManager::isRetryQueueEnabled() || !(self::getPendingCount() > 0)) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }

        // The drain continues after the client has closed its end of the connection.
        ignore_user_abort(true);

        if (!self::sendResponseAndCloseConnection($responseBody)) {
            /* The connection could not be closed early (output already started), so a drain here would hold the
               client until it ends. The response has been sent; the scheduled action and processqueue drain later. */
            return true;
        }

        // Nothing the drain prints (a notice with display_errors on) may follow the response.
        ob_start();

        try {
            self::drainQuietly();
        } finally {
            ob_end_clean();
        }

        return true;
    }

    /**
     * Number of queued requests of one operation type (CancelOrderHandler::OPERATION_TYPE,
     * ReportErrorHandler::OPERATION_TYPE) or all. Null when the table cannot be read.
     */
    public static function getPendingCount(?string $operationType = null): ?int
    {
        try {
            if ($operationType === null) {
                return self::getStorage()->count();
            }

            $adapter = new WpdbQueueDatabaseAdapter();
            $rows = $adapter->fetchAll(sprintf(
                'SELECT COUNT(*) AS cnt FROM `%s` WHERE operation_type = %s',
                $adapter->tableName(),
                $adapter->quote($operationType)
            ));

            return (int) ($rows[0]['cnt'] ?? 0);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Creates the queue table when this release's schema version is not recorded yet: on activation, on the upgrade and
     * on plugins_loaded (a manual zip/FTP overwrite can skip the upgrade routine). Idempotent. A failed creation is not
     * retried for an hour unless forced.
     */
    public static function ensureTable(bool $force = false): bool
    {
        if ((string) get_option(self::SCHEMA_VERSION_OPTION, '') === self::SCHEMA_VERSION) {
            return true;
        }

        if (!$force && get_transient(self::TABLE_RETRY_TRANSIENT)) {
            return false;
        }

        if (self::createTable()) {
            update_option(self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true);
            delete_transient(self::TABLE_RETRY_TRANSIENT);

            return true;
        }

        set_transient(self::TABLE_RETRY_TRANSIENT, 1, 3600);

        return false;
    }

    /**
     * Whether the queue table of this release has been created.
     */
    public static function isTableReady(): bool
    {
        return (string) get_option(self::SCHEMA_VERSION_OPTION, '') === self::SCHEMA_VERSION;
    }

    /**
     * Creates the queue table unless it exists. Run through $wpdb->query(), not dbDelta(), which does not accept
     * QueueSchema's CREATE TABLE IF NOT EXISTS; the site's charset and collation are applied.
     */
    public static function createTable(): bool
    {
        global $wpdb;

        try {
            $charset = isset($wpdb->charset) && preg_match(self::VALID_IDENTIFIER, (string) $wpdb->charset) === 1
                ? (string) $wpdb->charset
                : null;

            $sql = rtrim(rtrim(QueueSchema::createTableSql(self::getTableName(), 'InnoDB', $charset)), ';');

            if ($charset !== null &&
                isset($wpdb->collate) &&
                preg_match(self::VALID_IDENTIFIER, (string) $wpdb->collate) === 1
            ) {
                $sql .= ' COLLATE=' . $wpdb->collate;
            }

            return self::runSchemaStatement($sql);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function dropTable(): bool
    {
        try {
            return self::runSchemaStatement(QueueSchema::dropTableSql(self::getTableName()));
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function getTableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . QueueSchema::TABLE;
    }

    /**
     * Schedules the recurring drain unless it exists: an Action Scheduler action (shipped with WooCommerce), or a
     * WP-Cron event without Action Scheduler. With the queue off, the scheduled drain is removed. Checked at most once
     * an hour unless forced (a cancellation was just queued).
     */
    public static function ensureDrainScheduled(bool $force = false): void
    {
        // Action Scheduler functions must not be called before init.
        if (!did_action('init')) {
            return;
        }

        try {
            if (!$force && get_transient(self::SCHEDULE_CHECK_TRANSIENT)) {
                return;
            }

            set_transient(self::SCHEDULE_CHECK_TRANSIENT, 1, 3600);

            if (!ConfigManager::isRetryQueueEnabled()) {
                self::unscheduleDrain(false);

                return;
            }

            if (self::isActionSchedulerAvailable()) {
                if (as_next_scheduled_action(self::DRAIN_HOOK, [], self::ACTION_GROUP) === false) {
                    as_schedule_recurring_action(
                        time() + self::DRAIN_INTERVAL,
                        self::DRAIN_INTERVAL,
                        self::DRAIN_HOOK,
                        [],
                        self::ACTION_GROUP
                    );
                }

                return;
            }

            if (wp_next_scheduled(self::DRAIN_HOOK) === false) {
                wp_schedule_event(time() + self::DRAIN_INTERVAL, self::CRON_SCHEDULE, self::DRAIN_HOOK);
            }
        } catch (\Throwable $e) {
            DebugLogger::logEvent('[QUEUE]', 'Request queue drain not scheduled.', ['exception' => get_class($e)]);
        }
    }

    /**
     * Removes the scheduled drain (deactivation, uninstall, queue switched off).
     */
    public static function unscheduleDrain(bool $resetCheck = true): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            try {
                as_unschedule_all_actions(self::DRAIN_HOOK, [], self::ACTION_GROUP);
            } catch (\Throwable $e) {
                // Action Scheduler not initialised (uninstall without WooCommerce): see uninstall().
            }
        }

        wp_clear_scheduled_hook(self::DRAIN_HOOK);

        if ($resetCheck) {
            delete_transient(self::SCHEDULE_CHECK_TRANSIENT);
        }
    }

    /**
     * Next run of the scheduled drain (Unix time), null when none is scheduled.
     */
    public static function getNextScheduledDrain(): ?int
    {
        try {
            if (self::isActionSchedulerAvailable()) {
                $next = as_next_scheduled_action(self::DRAIN_HOOK, [], self::ACTION_GROUP);

                // True: the action is running right now.
                return is_int($next) ? $next : ($next === true ? time() : null);
            }

            $next = wp_next_scheduled(self::DRAIN_HOOK);

            return is_int($next) ? $next : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Removes the queue on uninstall: the scheduled drain, the table and the schema version. Needs WordPress only:
     * WordPress runs uninstall.php for an inactive plugin, often without WooCommerce (and its Action Scheduler).
     */
    public static function uninstall(): void
    {
        self::unscheduleDrain();

        if (!function_exists('as_unschedule_all_actions')) {
            self::deletePendingScheduledActions();
        }

        self::dropTable();

        delete_option(self::SCHEMA_VERSION_OPTION);
        delete_transient(self::TABLE_RETRY_TRANSIENT);
        delete_transient(self::TRAFFIC_LOOK_TRANSIENT);
    }

    /**
     * Sends the response and ends it for the client while the script keeps running, on any server API:
     * - PHP-FPM and LiteSpeed end the response with their own function;
     * - elsewhere (Apache mod_php, CGI, ...) the response goes out unbuffered and uncompressed, with an exact
     *   Content-Length and "Connection: close", so the client has it complete as soon as the last byte arrives.
     *
     * @return bool False when the response was sent but the connection may stay open until the script ends
     */
    private static function sendResponseAndCloseConnection(string $responseBody): bool
    {
        // A drain that waits for the API must not keep the session locked for the customer's other requests.
        if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // The response body is the route's JSON, encoded exactly as WordPress would print it.
        if (function_exists('fastcgi_finish_request')) {
            echo $responseBody; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

            return fastcgi_finish_request();
        }

        if (function_exists('litespeed_finish_request')) {
            echo $responseBody; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

            return litespeed_finish_request();
        }

        /* Anything buffered so far belongs in front of the response, as it would on a plain exit. Buffers that cannot
           be removed (and may transform the output) leave the length unknown. */
        $buffered = '';

        while (ob_get_level() > 0) {
            $status = ob_get_status();

            if (isset($status['flags']) && !($status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) {
                break;
            }

            $buffered = (string) ob_get_clean() . $buffered;
        }

        $output = $buffered . $responseBody;

        if (headers_sent() || ob_get_level() > 0) {
            echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

            flush();

            return false;
        }

        // Compression would change the length declared below.
        if (ini_get('zlib.output_compression')) {
            ini_set('zlib.output_compression', '0'); // phpcs:ignore WordPress.PHP.IniSet.Risky
        }

        if (function_exists('apache_setenv')) {
            apache_setenv('no-gzip', '1');
        }

        header('Content-Length: ' . strlen($output));
        header('Connection: close');

        echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

        flush();

        return true;
    }

    /**
     * The JSON that WP_REST_Server::serve_request() prints for the response (same filters, same encoding options).
     *
     * @param object $server \WP_REST_Server
     */
    private static function encodeRestResponse(\WP_REST_Response $result, \WP_REST_Request $request, $server): string
    {
        $data = $server->response_to_data($result, false);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
        $data = apply_filters('rest_pre_echo_response', $data, $server, $request);

        if ((int) $result->get_status() === 204 || $data === null) {
            return '';
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
        $options = (int) apply_filters(
            'rest_json_encode_options',
            $request->has_param('_pretty') ? JSON_PRETTY_PRINT : 0,
            $request
        );
        $json = wp_json_encode($data, $options);

        if (!is_string($json)) {
            throw new \RuntimeException('The response cannot be encoded.');
        }

        return $json;
    }

    /**
     * Reports are stored without a tenant, like cancellations, and sent with the short timeouts of queued requests.
     */
    private static function createReportErrorHandler(): ReportErrorHandler
    {
        return new ReportErrorHandler(static function () {
            return ApiClient::getMinimalTimeoutInstance();
        });
    }

    private static function purgeExpired(): void
    {
        try {
            $storage = self::getStorage();

            if (!method_exists($storage, 'purgeOlderThan')) {
                return;
            }

            $purged = $storage->purgeOlderThan(time() - self::RETENTION_SECONDS);

            if ($purged > 0) {
                DebugLogger::logEvent('[QUEUE]', 'Expired queued requests deleted.', ['count' => $purged]);
            }
        } catch (\Throwable $e) {
            // The sweep runs again with the next drain.
        }
    }

    private static function isActionSchedulerAvailable(): bool
    {
        return function_exists('as_schedule_recurring_action') &&
            function_exists('as_next_scheduled_action') &&
            function_exists('as_unschedule_all_actions');
    }

    /**
     * Without Action Scheduler loaded (uninstall with WooCommerce inactive), the pending drain actions are deleted from
     * its table directly, so a later WooCommerce activation runs no action of a removed plugin.
     */
    private static function deletePendingScheduledActions(): void
    {
        global $wpdb;

        try {
            $table = $wpdb->prefix . 'actionscheduler_actions';

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return;
            }

            // Table name from $wpdb->prefix (no placeholder possible), values prepared.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->query(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->prepare("DELETE FROM `{$table}` WHERE hook = %s AND status = %s", self::DRAIN_HOOK, 'pending')
            );
        } catch (\Throwable $e) {
            // Best effort: Action Scheduler skips actions without a callback.
        }
    }

    /**
     * Runs a CREATE/DROP statement of QueueSchema (table name from $wpdb->prefix, validated by QueueSchema).
     */
    private static function runSchemaStatement(string $sql): bool
    {
        global $wpdb;

        $suppressErrors = $wpdb->suppress_errors(true);
        $wpdb->last_error = '';

        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
            $result = $wpdb->query($sql);

            return $result !== false && (string) $wpdb->last_error === '';
        } finally {
            $wpdb->suppress_errors($suppressErrors);
        }
    }
}
