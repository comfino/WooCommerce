<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Sdk;

use Comfino\Common\Backend\ErrorLogger;
use Comfino\Extended\Api\Dto\Plugin\ErrorCategory;
use Comfino\Extended\Api\Dto\Plugin\ErrorSeverity;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;

final class ErrorLoggerSdkAvailabilityReporter implements SdkAvailabilityReporterInterface
{
    /**
     * @var \Comfino\Common\Backend\ErrorLogger
     */
    private $errorLogger;
    public const CODE_UNAVAILABLE = 'SDK_UNAVAILABLE';
    public const CODE_RECOVERED = 'SDK_RECOVERED';
    public const CODE_URL_REFUSED = 'SDK_URL_REFUSED';

    public function __construct(ErrorLogger $errorLogger)
    {
        $this->errorLogger = $errorLogger;
    }

    /**
     * @param int $since
     * @param int $asset
     * @param int $failures
     * @param bool $emergency
     * @param bool|null $online
     * @param string $reason
     */
    public function reportUnavailable(
        $since,
        $asset,
        $failures,
        $emergency,
        $online,
        $reason = SdkFailureReason::LOAD
    ): void {
        $this->errorLogger->sendError(
            ErrorCategory::from(ErrorCategory::Other),
            ErrorSeverity::from(ErrorSeverity::Warning),
            OperationContext::from(OperationContext::PaywallRendering),
            self::CODE_UNAVAILABLE,
            sprintf(
                $reason === SdkFailureReason::INIT
                    ? 'Web Frontend SDK loaded but could not start for shoppers: %d %s since %s UTC (%s, %s, emergency mode %s).'
                    : 'Web Frontend SDK unavailable for shoppers: %d %s since %s UTC (%s, %s, emergency mode %s).',
                $failures,
                $failures === 1 ? 'failure' : 'failures',
                gmdate('Y-m-d H:i:s', $since),
                SdkAsset::label($asset),
                SdkFailureReason::label($reason),
                $emergency ? 'on' : 'off'
            ),
            null,
            null,
            null,
            null,
            $this->buildFailureDetails($since, $asset, $failures, $emergency, $online, $reason)
        );
    }

    /**
     * @param int $since
     * @param int $asset
     * @param int $failures
     * @param bool $emergency
     * @param bool|null $online
     */
    public function reportUrlRefused($since, $asset, $failures, $emergency, $online): void
    {
        $this->errorLogger->sendError(
            ErrorCategory::from(ErrorCategory::ConfigurationError),
            ErrorSeverity::from(ErrorSeverity::Warning),
            OperationContext::from(OperationContext::PaywallRendering),
            self::CODE_URL_REFUSED,
            sprintf(
                'Web Frontend SDK URL refused by the loader for shoppers: %d %s since %s UTC (%s, emergency mode %s).',
                $failures,
                $failures === 1 ? 'failure' : 'failures',
                gmdate('Y-m-d H:i:s', $since),
                SdkAsset::label($asset),
                $emergency ? 'on' : 'off'
            ),
            null,
            null,
            null,
            null,
            $this->buildFailureDetails($since, $asset, $failures, $emergency, $online, SdkFailureReason::CONFIG)
        );
    }

    /**
     * @param int $since
     * @param int $durationSeconds
     * @param int $failures
     */
    public function reportRecovered($since, $durationSeconds, $failures): void
    {
        $this->errorLogger->sendError(
            ErrorCategory::from(ErrorCategory::Other),
            ErrorSeverity::from(ErrorSeverity::Info),
            OperationContext::from(OperationContext::PaywallRendering),
            self::CODE_RECOVERED,
            sprintf(
                'Web Frontend SDK available again after %d s (%d %s).',
                $durationSeconds,
                $failures,
                $failures === 1 ? 'failure' : 'failures'
            ),
            null,
            null,
            null,
            null,
            [
                'sdkSince' => $since,
                'sdkDurationSec' => $durationSeconds,
                'sdkFailures' => $failures,
            ]
        );
    }

    /**
     * @return array<string, int|bool|string>
     */
    private function buildFailureDetails(
        int $since,
        int $asset,
        int $failures,
        bool $emergency,
        ?bool $online,
        string $reason
    ): array {
        $details = [
            'sdkAsset' => $asset,
            'sdkFailures' => $failures,
            'sdkSince' => $since,
            'sdkEmergency' => $emergency,
            'sdkReason' => $reason,
        ];

        if ($online !== null) {
            $details['sdkOnline'] = $online;
        }

        return $details;
    }
}
