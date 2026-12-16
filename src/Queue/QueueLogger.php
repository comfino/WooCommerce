<?php

namespace Comfino\Queue;

use Comfino\Api\SensitiveDataRedactor;
use Comfino\Common\Backend\Queue\SqlRetryQueueStorage;
use Comfino\DebugLogger;
use ComfinoExternal\Psr\Log\AbstractLogger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Passes the queue's own log entries to the plugin's debug log, with the context as separate fields. The error text
 * holds the API's raw message, so it is redacted and capped like the stored last_error.
 */
final class QueueLogger extends AbstractLogger
{
    private const MESSAGE_PREFIX = '[REQUEST_QUEUE] ';

    public function log($level, $message, array $context = [])
    {
        try {
            $message = (string) $message;

            if (strpos($message, self::MESSAGE_PREFIX) === 0) {
                $message = substr($message, strlen(self::MESSAGE_PREFIX));
            }

            DebugLogger::logEvent(
                '[REQUEST_QUEUE]',
                $message,
                array_merge(['level' => (string) $level], self::sanitizeContext($context))
            );
        } catch (\Throwable $e) {
            // Logging must never break a drain.
        }
    }

    /**
     * @param array<string, mixed> $context Context of a queue log entry
     *
     * @return array<string, mixed> The same context with the error text redacted and capped
     */
    public static function sanitizeContext(array $context): array
    {
        if (isset($context['error']) && is_string($context['error'])) {
            $context['error'] = SensitiveDataRedactor::truncate(
                SensitiveDataRedactor::redactText($context['error']),
                SqlRetryQueueStorage::LAST_ERROR_MAX_BYTES
            );
        }

        return $context;
    }
}
