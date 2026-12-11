<?php

namespace Comfino\Tests\Configuration;

use Comfino\Configuration\SettingsManager;
use Comfino\Main;
use Comfino\PluginShared\CacheManager;
use Comfino\Tests\TestState;

/**
 * Product types, widget types and creditors are read through one cache: a success is kept for the API's cache
 * lifetime (or a jittered fallback), a failure is not retried for 5 minutes, and the last good list is served while
 * the API fails.
 */
class ApiListCacheTest extends \PHPUnit_Framework_TestCase
{
    private const LIST = ['INSTALLMENTS_ZERO_PERCENT' => 'Raty 0%', 'PAY_LATER' => 'Kup teraz, zapłać później'];

    /** @var array|\Throwable */
    public static $apiResponse = [];
    /** @var string[] */
    public static $apiHeaders = [];
    /** @var int */
    public static $apiCalls = 0;

    /** @var string */
    private $productTypesKey;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        TestState::reset();
        TestState::setApiClient(new StubListClient());

        self::$apiResponse = [];
        self::$apiHeaders = [];
        self::$apiCalls = 0;

        $this->productTypesKey = 'product_types.paywall.' . Main::getShopLanguage();
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testSuccessIsCachedAndNotRefetched(): void
    {
        self::$apiResponse = self::LIST;

        $this->assertSame(self::LIST, SettingsManager::getProductTypes('paywall'));
        $this->assertSame(self::LIST, SettingsManager::getProductTypes('paywall'));
        $this->assertSame(1, self::$apiCalls);
    }

    public function testFallbackLifetimeIsJitteredAndHeaderWins(): void
    {
        self::$apiResponse = self::LIST;
        SettingsManager::getProductTypes('paywall');

        $ttl = $this->cachedTtl($this->productTypesKey);

        $this->assertGreaterThanOrEqual(3600 - 5, $ttl);
        $this->assertLessThanOrEqual(3600 + 900, $ttl);

        TestState::reset();
        TestState::setApiClient(new StubListClient());
        self::$apiHeaders = ['Comfino-Cache-TTL' => '7200'];
        SettingsManager::getProductTypes('paywall');

        $this->assertEquals(7200, $this->cachedTtl($this->productTypesKey), '', 5);
    }

    public function testFailureIsRememberedAndNotRetriedOnEveryRequest(): void
    {
        self::$apiResponse = new \RuntimeException('Bad Gateway [502]');

        $this->assertSame([], SettingsManager::getProductTypes('paywall'));
        $this->assertSame([], SettingsManager::getProductTypes('paywall'));
        $this->assertSame([], SettingsManager::getWidgetTypes());
        $this->assertSame([], SettingsManager::getWidgetTypes());
        $this->assertSame(2, self::$apiCalls, 'One call per list, then the negative cache answers.');
        $this->assertEquals(300, $this->cachedTtl("$this->productTypesKey.failed"), '', 5);
    }

    public function testFailureMessageIsReturnedToAdminWhileRemembered(): void
    {
        self::$apiResponse = new \RuntimeException('Bad Gateway [502]');

        SettingsManager::getProductTypes('widget', true);

        $this->assertSame(['error' => 'Bad Gateway [502]'], SettingsManager::getProductTypes('widget', true));
        $this->assertSame(1, self::$apiCalls);
    }

    public function testStaleListIsServedOnFirstFailureAndInvalidationDoesNotDropIt(): void
    {
        self::$apiResponse = self::LIST;
        SettingsManager::getProductTypes('paywall');

        // Invalidation (or expiry) of the tagged entry; the untagged stale copy stays.
        CacheManager::getCachePool()->invalidateTags(['admin_product_types']);
        self::$apiResponse = new \RuntimeException('Internal Server Error [500]');

        $this->assertSame(self::LIST, SettingsManager::getProductTypes('paywall'), 'The first failure gets the stale copy.');
        $this->assertSame(self::LIST, SettingsManager::getProductTypes('paywall'));
        $this->assertSame(2, self::$apiCalls);
    }

    public function testRecoveryAfterNegativeCacheExpiry(): void
    {
        self::$apiResponse = new \RuntimeException('down');
        SettingsManager::getProductTypes('paywall');

        CacheManager::getCachePool()->deleteItem("$this->productTypesKey.failed");
        self::$apiResponse = self::LIST;

        $this->assertSame(self::LIST, SettingsManager::getProductTypes('paywall'));
        $this->assertSame(2, self::$apiCalls);
    }

    public function testCreditorsAndWidgetTypesUseTheSameCache(): void
    {
        self::$apiResponse = self::LIST;

        $this->assertSame(self::LIST, SettingsManager::getWidgetTypes());
        SettingsManager::getWidgetTypes();
        $this->assertSame(1, self::$apiCalls);

        self::$apiResponse = new \RuntimeException('down');

        $this->assertSame([], SettingsManager::getCreditors());
        $this->assertSame([], SettingsManager::getCreditors());
        $this->assertSame(2, self::$apiCalls);
    }

    private function cachedTtl(string $key): int
    {
        $item = CacheManager::getCachePool()->getItem($key);
        $item->isHit(); // Items are loaded lazily; the expiry is known after the first read.

        return (int) $item->getExpirationTimestamp() - time();
    }
}

/**
 * API client double for the list endpoints: answers with ApiListCacheTest::$apiResponse and $apiHeaders.
 */
class StubListClient extends \Comfino\Common\Api\Client
{
    public function __construct()
    {
    }

    public function getApiKey(): string
    {
        return 'TEST_API_KEY_0123456789';
    }

    public function setCustomApiHost($host): void
    {
    }

    public function setApiKey($apiKey): void
    {
    }

    public function setApiLanguage($language): void
    {
    }

    public function enableSandboxMode(): void
    {
    }

    public function disableSandboxMode(): void
    {
    }

    public function getProductTypes($listType): \Comfino\Api\Response\GetProductTypes
    {
        $response = $this->build(\Comfino\Api\Response\GetProductTypes::class);
        $response->productTypesWithNames = ApiListCacheTest::$apiResponse;
        $response->productTypesWithPublicNames = ApiListCacheTest::$apiResponse;

        return $response;
    }

    public function getWidgetTypes($useNewApi = true): \Comfino\Api\Response\GetWidgetTypes
    {
        $response = $this->build(\Comfino\Api\Response\GetWidgetTypes::class);
        $response->widgetTypesWithNames = ApiListCacheTest::$apiResponse;

        return $response;
    }

    public function getCreditors(): \Comfino\Api\Response\GetCreditors
    {
        $response = $this->build(\Comfino\Api\Response\GetCreditors::class);
        $response->creditors = ApiListCacheTest::$apiResponse;

        return $response;
    }

    private function build(string $class)
    {
        ApiListCacheTest::$apiCalls++;

        if (ApiListCacheTest::$apiResponse instanceof \Throwable) {
            throw ApiListCacheTest::$apiResponse;
        }

        $response = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        $headers = new \ReflectionProperty(\Comfino\Api\Response::class, 'headers');
        $headers->setAccessible(true);
        $headers->setValue($response, ApiListCacheTest::$apiHeaders);

        return $response;
    }
}
