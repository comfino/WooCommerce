<?php

namespace Comfino;

use Comfino\Configuration\ConfigManager;
use Comfino\Log\WooCommerceLogHandler;

if (!defined('ABSPATH')) {
    exit;
}

final class DebugLogger
{
    /** @var Common\Backend\DebugLogger */
    private static $debugLogger;

    public static function getLoggerInstance(): Common\Backend\DebugLogger
    {
        if (self::$debugLogger === null) {
            // Before the shared logger creates its Monolog logger: the WooCommerce log mirror is added on creation.
            WooCommerceLogHandler::register();

            self::$debugLogger = Common\Backend\DebugLogger::getInstance(
                Main::getPluginDirectory() . '/var/log/debug.log'
            );
        }

        return self::$debugLogger;
    }

    public static function logEvent(string $eventPrefix, string $eventMessage, ?array $parameters = null): void
    {
        // Service mode: only requests with the public service cookie are logged, see Main::paymentIsAvailable().
        if ((!isset($_COOKIE['COMFINO_SERVICE_SESSION']) || $_COOKIE['COMFINO_SERVICE_SESSION'] !== 'ACTIVE') && ConfigManager::isServiceMode()) {
            return;
        }

        if (ConfigManager::isDebugMode()) {
            self::getLoggerInstance()->logEvent($eventPrefix, $eventMessage, $parameters);
        }
    }

    public static function clearLogs(): void
    {
        self::getLoggerInstance()->clearLogs();

        WooCommerceLogHandler::clear(WooCommerceLogHandler::DEBUG_SOURCE);
    }
}
