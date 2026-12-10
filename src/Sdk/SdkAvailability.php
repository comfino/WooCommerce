<?php

namespace Comfino\Sdk;

use Comfino\Common\Backend\Sdk\SdkAvailabilityMonitor;
use Comfino\Common\Backend\Sdk\SdkAvailabilityMonitorFactory;
use Comfino\Common\Backend\Sdk\SdkStatusRequestHandler;
use Comfino\Configuration\ConfigManager;
use Comfino\DebugLogger;
use Comfino\ErrorLogger;
use Comfino\Main;
use Comfino\PluginShared\CacheManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Whether the shoppers of this shop can load the ComfinoPay CDN, as reported by their browsers.
 *
 * The local emergency script reports a failed CDN load to the sdkstatus endpoint, which raises a flag in the shop's
 * cache (per site under Multisite) and tells ComfinoPay at most once every few minutes. While the flag is up, the
 * checkout starts in emergency mode at once and later sessions send no reports. A working session takes the flag down.
 */
final class SdkAvailability
{
    /** @var SdkAvailabilityMonitor|null */
    private static $monitor;

    /**
     * Never throws: a broken cache or a missing library class reads as "available".
     */
    public static function isUnavailable(): bool
    {
        try {
            return self::getMonitor()->isUnavailable();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Handles one report of the emergency script.
     *
     * @param string[] $allowedHosts Hosts the shop is reached through
     *
     * @return int HTTP status for the response
     */
    public static function handleStatusRequest(
        string $method,
        string $body,
        ?string $origin,
        ?string $referer,
        ?string $secFetchSite,
        array $allowedHosts
    ): int {
        if (empty(ConfigManager::getApiKey())) {
            // Not configured (WordPress.org guideline 7): nothing is forwarded to ComfinoPay.
            return SdkStatusRequestHandler::STATUS_NO_CONTENT;
        }

        return (new SdkStatusRequestHandler(self::getMonitor()))->handle(
            $method,
            $body,
            $origin,
            $referer,
            $secFetchSite,
            $allowedHosts
        );
    }

    /**
     * Hosts of the current site: the shop domain, the home URL and the WordPress site URL.
     *
     * @return string[]
     */
    public static function getAllowedHosts(): array
    {
        $hosts = [Main::getShopDomain()];

        foreach ([home_url('/'), function_exists('site_url') ? site_url('/') : ''] as $url) {
            $host = is_string($url) && $url !== '' ? wp_parse_url($url, PHP_URL_HOST) : null;

            if (is_string($host)) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique(array_filter($hosts, 'strlen')));
    }

    /**
     * For tests.
     */
    public static function setMonitor(?SdkAvailabilityMonitor $monitor): void
    {
        self::$monitor = $monitor;
    }

    private static function getMonitor(): SdkAvailabilityMonitor
    {
        if (self::$monitor === null) {
            self::$monitor = (new SdkAvailabilityMonitorFactory())->create(
                CacheManager::getCachePool(),
                ErrorLogger::getLoggerInstance(),
                null,
                DebugLogger::getLoggerInstance()->getLogger()
            );
        }

        return self::$monitor;
    }
}
