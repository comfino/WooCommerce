<?php

namespace Comfino\Tests;

use Comfino\Api\ApiClient;
use Comfino\Api\ApiHealth;
use Comfino\Common\Backend\ConfigurationManager;
use Comfino\Common\Backend\Payment\ProductTypeFilterManager;
use Comfino\Common\Shop\Order\StatusApplicationContext;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\SettingsManager;
use Comfino\PluginShared\CacheManager;
use Comfino\Queue\QueueBootstrap;
use Comfino\Sdk\SdkAvailability;

/**
 * Resets the static state shared between tests: configuration managers, the API client, the status application
 * context, the cache, the in-memory transients and the simulated request, user and cron state.
 */
final class TestState
{
    public static function reset(): void
    {
        self::setStatic(ConfigManager::class, 'configurationManager', null);
        self::setStatic(ConfigurationManager::class, 'instances', []);
        self::setStatic(ApiClient::class, 'apiClient', null);
        self::setStatic(ApiClient::class, 'minimalTimeoutClient', null);
        self::setStatic(SettingsManager::class, 'filterManager', []);
        self::setStatic(ProductTypeFilterManager::class, 'instance', null);
        self::setStatic(SdkAvailability::class, 'monitor', null);

        StatusApplicationContext::reset();
        QueueBootstrap::reset();
        ApiHealth::reset();
        CacheManager::init('');

        $GLOBALS['comfino_test_transients'] = [];

        unset(
            $GLOBALS['comfino_test_options'],
            $GLOBALS['comfino_test_is_admin'],
            $GLOBALS['comfino_test_order_notes'],
            $GLOBALS['comfino_test_order_status_changed'],
            $GLOBALS['comfino_test_translations'],
            $GLOBALS['comfino_test_transients_disabled'],
            $GLOBALS['comfino_test_doing_ajax'],
            $GLOBALS['comfino_test_doing_cron'],
            $GLOBALS['comfino_test_user_caps'],
            $GLOBALS['comfino_test_user_meta'],
            $GLOBALS['comfino_test_json_responses'],
            $GLOBALS['comfino_test_cron_events'],
            $GLOBALS['comfino_test_cron_recurrences'],
            $GLOBALS['comfino_test_rest_routes'],
            $GLOBALS['comfino_test_filters'],
            $GLOBALS['comfino_test_query_vars'],
            $GLOBALS['comfino_test_wc_endpoint'],
            $GLOBALS['comfino_test_notices'],
            $GLOBALS['comfino_test_orders'],
            $GLOBALS['comfino_test_enqueued'],
            $GLOBALS['comfino_test_current_screen']
        );
    }

    /**
     * @param mixed $client
     */
    public static function setApiClient($client): void
    {
        self::setStatic(ApiClient::class, 'apiClient', $client);
        // The request queue sends with its own short-timeout client: the same double.
        self::setStatic(ApiClient::class, 'minimalTimeoutClient', $client);
    }

    /**
     * @param mixed $value
     */
    public static function setStatic(string $className, string $propertyName, $value): void
    {
        $property = new \ReflectionProperty($className, $propertyName);
        $property->setAccessible(true);
        $property->setValue(null, $value);
    }
}
