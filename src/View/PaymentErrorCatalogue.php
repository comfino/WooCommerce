<?php

namespace Comfino\View;

use Comfino\Api\Exception\TooManyRequests;
use Comfino\Api\HttpErrorExceptionInterface;
use Comfino\Common\Exception\ConnectionTimeout;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fixed list of the errors a shopper can be shown when a ComfinoPay API call fails. The checkout notice is resolved
 * from a code here, so no text of an API response (or of an exception) is ever shown to the shopper.
 */
final class PaymentErrorCatalogue
{
    public const TECHNICAL = 'technical';
    public const CONFIGURATION = 'configuration';
    public const OUTAGE = 'outage';

    /**
     * Code of the message for a failed API call.
     */
    public static function getCodeForException(\Throwable $exception): string
    {
        if ($exception instanceof ConnectionTimeout || !$exception instanceof HttpErrorExceptionInterface) {
            return self::TECHNICAL;
        }

        $statusCode = $exception->getStatusCode();

        if ($statusCode < 500 && !$exception instanceof TooManyRequests) {
            return $statusCode === 404 ? self::TECHNICAL : self::CONFIGURATION;
        }

        // A rate-limited request (429) is a temporary outage for the customer, not a shop misconfiguration.
        return $statusCode < 504 || $exception instanceof TooManyRequests ? self::OUTAGE : self::TECHNICAL;
    }

    public static function isKnownCode(string $code): bool
    {
        return in_array($code, [self::TECHNICAL, self::CONFIGURATION, self::OUTAGE], true);
    }

    /**
     * Translated message of a code; the technical problem message for an unknown code.
     */
    public static function getMessage(string $code): string
    {
        switch ($code) {
            case self::CONFIGURATION:
                return __(
                    'We have a configuration problem. The store is already working on a solution!',
                    'comfino-payment-gateway'
                );

            case self::OUTAGE:
                return __('It looks like we have an outage. We\'ll fix it as soon as possible!', 'comfino-payment-gateway');

            default:
                return __(
                    'There was a technical problem. Please try again in a moment and it should work!',
                    'comfino-payment-gateway'
                );
        }
    }
}
