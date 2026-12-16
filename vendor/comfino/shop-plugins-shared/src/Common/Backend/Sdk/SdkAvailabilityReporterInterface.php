<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Sdk;

interface SdkAvailabilityReporterInterface
{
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
    ): void;

    /**
     * @param int $since
     * @param int $asset
     * @param int $failures
     * @param bool $emergency
     * @param bool|null $online
     */
    public function reportUrlRefused($since, $asset, $failures, $emergency, $online): void;

    /**
     * @param int $since
     * @param int $durationSeconds
     * @param int $failures
     */
    public function reportRecovered($since, $durationSeconds, $failures): void;
}
