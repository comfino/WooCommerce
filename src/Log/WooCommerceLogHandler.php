<?php

namespace Comfino\Log;

use Comfino\Common;
use ComfinoExternal\Monolog\Formatter\LineFormatter;
use ComfinoExternal\Monolog\Handler\AbstractProcessingHandler;
use ComfinoExternal\Monolog\Logger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Forwards the plugin's log records to the WooCommerce logger (WooCommerce > Status > Logs), in addition to the plugin's
 * own files in var/log/. Records arrive already redacted: the Monolog logger runs its processors (SensitiveDataProcessor)
 * before its handlers. Retention follows the WooCommerce log settings.
 */
final class WooCommerceLogHandler extends AbstractProcessingHandler
{
    public const ERROR_SOURCE = 'comfino-payment-gateway';
    public const DEBUG_SOURCE = 'comfino-payment-gateway-debug';

    /** @var string */
    private $source;
    /** @var bool */
    private static $registered = false;
    /** @var bool Guards against a record logged while WooCommerce itself writes one (e.g. a PHP warning in its handler). */
    private static $writing = false;

    public function __construct(string $source, int $level = Logger::DEBUG)
    {
        parent::__construct($level, true);

        $this->source = $source;

        // WooCommerce adds the timestamp and the level itself.
        $this->setFormatter(new LineFormatter('%message% %context%', null, true, true));
    }

    /**
     * Registers the handler on both log channels of the shared library (once per request): every Monolog logger the
     * library creates afterwards for the debug or the error channel also writes to WooCommerce > Status > Logs. The
     * loggers stay lazy, so nothing creates var/log/ before the first record.
     */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        Common\Backend\Log\LoggerFactory::addHandlerFactory(static function (string $channel): ?self {
            switch ($channel) {
                case Common\Backend\Log\LoggerFactory::CHANNEL_ERROR:
                    return new self(self::ERROR_SOURCE);

                case Common\Backend\Log\LoggerFactory::CHANNEL_DEBUG:
                    return new self(self::DEBUG_SOURCE);

                default:
                    return null;
            }
        });
    }

    /**
     * Forgets the registration (the library keeps its factory list until it is reset as well).
     */
    public static function forgetRegistration(): void
    {
        self::$registered = false;
    }

    /**
     * Deletes the WooCommerce log entries of the given source.
     */
    public static function clear(string $source): void
    {
        if (self::isAvailable() && method_exists($logger = wc_get_logger(), 'clear')) {
            $logger->clear($source);
        }
    }

    /**
     * @param array $record
     * @return void
     */
    protected function write(array $record)
    {
        /* Before WooCommerce is loaded (e.g. while this plugin's file is included, which happens before WooCommerce's
           one), the record goes to the plugin's own file only. */
        if (self::$writing || !self::isAvailable()) {
            return;
        }

        self::$writing = true;

        try {
            wc_get_logger()->log(
                strtolower($record['level_name']),
                trim((string) $record['formatted']),
                ['source' => $this->source]
            );
        } catch (\Throwable $e) {
            // The plugin's own log file keeps the record: a failing WooCommerce logger must not break the request.
        } finally {
            self::$writing = false;
        }
    }

    private static function isAvailable(): bool
    {
        return function_exists('wc_get_logger') && function_exists('did_action') && did_action('woocommerce_loaded');
    }
}
