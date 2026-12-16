<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Sdk;

use Comfino\Common\Backend\Clock\ClockInterface;
use Comfino\Common\Backend\ErrorLogger;
use ComfinoExternal\Psr\Cache\CacheItemPoolInterface;
use ComfinoExternal\Psr\Log\LoggerInterface;

final class SdkAvailabilityMonitorFactory
{
    /**
     * @param CacheItemPoolInterface $pool
     * @param ErrorLogger $errorLogger
     * @param ClockInterface|null $clock
     * @param LoggerInterface|null $logger
     */
    public function create(
        CacheItemPoolInterface $pool,
        ErrorLogger $errorLogger,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null
    ): SdkAvailabilityMonitor {
        return new SdkAvailabilityMonitor(
            $pool,
            new ErrorLoggerSdkAvailabilityReporter($errorLogger),
            $clock,
            600,
            60,
            $logger
        );
    }
}
