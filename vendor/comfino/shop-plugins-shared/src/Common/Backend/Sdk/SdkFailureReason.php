<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Sdk;

final class SdkFailureReason
{
    public const LOAD = 'load';

    public const STALL = 'stall';

    public const INIT = 'init';

    public const CONFIG = 'config';

    private const LABELS = [
        self::LOAD => 'load error',
        self::STALL => 'load timeout',
        self::INIT => 'start-up failure',
        self::CONFIG => 'URL refused',
    ];

    public static function isValid(string $reason): bool
    {
        return isset(self::LABELS[$reason]);
    }

    public static function isDeliveryOutage(string $reason): bool
    {
        return $reason === self::LOAD || $reason === self::STALL;
    }

    public static function label(string $reason): string
    {
        return self::LABELS[$reason] ?? 'unknown reason';
    }
}
