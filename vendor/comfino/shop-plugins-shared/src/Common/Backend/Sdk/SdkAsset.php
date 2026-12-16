<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Sdk;

final class SdkAsset
{
    public const CHECKOUT_SCRIPT = 1;

    public const WIDGET_SCRIPT = 2;

    public const SDK_CORE = 3;

    public const STYLESHEET = 4;

    private const LABELS = [
        self::CHECKOUT_SCRIPT => 'checkout script',
        self::WIDGET_SCRIPT => 'widget script',
        self::SDK_CORE => 'SDK core',
        self::STYLESHEET => 'stylesheet',
    ];

    public static function isValid(int $asset): bool
    {
        return isset(self::LABELS[$asset]);
    }

    public static function label(int $asset): string
    {
        return self::LABELS[$asset] ?? 'unknown asset';
    }
}
