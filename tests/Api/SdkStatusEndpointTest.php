<?php

namespace Comfino\Tests\Api;

use Comfino\Api\ApiService;
use Comfino\Common\Backend\Clock\ClockInterface;
use Comfino\Common\Backend\Sdk\SdkAvailabilityMonitor;
use Comfino\Common\Backend\Sdk\SdkAvailabilityReporterInterface;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Sdk\SdkAvailability;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;
use ComfinoExternal\Cache\Adapter\PHPArray\ArrayCachePool;

/**
 * The sdkstatus endpoint: same-origin reports only, one forwarded report per outage window, one recovery report, the
 * flag read by the checkout and the widget session, and the REST route wiring.
 */
class SdkStatusEndpointTest extends \PHPUnit_Framework_TestCase
{
    private const SHOP_HOST = 'comfino-wc-store.test';

    /** @var array<int, array> */
    private $reports = [];

    /** @var object Clock of the monitor, moved by the tests */
    private $clock;

    public function setUp(): void
    {
        parent::setUp();

        if (!interface_exists(SdkAvailabilityReporterInterface::class)) {
            $this->markTestSkipped('The shared library without the SDK availability monitor is vendored.');
        }

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = self::SHOP_HOST;

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();
        TestState::setApiClient(new StubApiClient());
        // Sets the route paths of the endpoint URLs.
        ApiService::registerEndpoints();

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', 'TEST_API_KEY_0123456789');

        $this->reports = [];
        $reports = &$this->reports;

        $reporter = new class($reports) implements SdkAvailabilityReporterInterface {
            private $reports;

            public function __construct(array &$reports)
            {
                $this->reports = &$reports;
            }

            public function reportUnavailable($since, $asset, $failures, $emergency, $online, $reason = 'load'): void
            {
                $this->reports[] = ['unavailable', $asset, $failures, $reason];
            }

            public function reportUrlRefused($since, $asset, $failures, $emergency, $online): void
            {
                $this->reports[] = ['url_refused', $asset, $failures];
            }

            public function reportRecovered($since, $durationSeconds, $failures): void
            {
                $this->reports[] = ['recovered', $failures];
            }
        };

        $this->clock = new class implements ClockInterface {
            public $now = 1700000000;

            public function now(): int
            {
                return $this->now;
            }
        };

        SdkAvailability::setMonitor(new SdkAvailabilityMonitor(new ArrayCachePool(), $reporter, $this->clock));
    }

    public function tearDown(): void
    {
        unset($_COOKIE['wp_woocommerce_session_test']);
        WC()->cart = new \WC_Cart();
        TestState::reset();

        parent::tearDown();
    }

    public function testNothingIsForwardedWithoutAnApiKey(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', '');

        $this->assertSame(204, $this->report('failed'));
        $this->assertSame(204, $this->report('failed'));
        $this->assertSame([], $this->reports);
        $this->assertFalse(SdkAvailability::isUnavailable());
    }

    public function testCrossSiteReportIsRefused(): void
    {
        $status = SdkAvailability::handleStatusRequest(
            'POST',
            $this->body('failed'),
            'https://evil.test',
            null,
            'cross-site',
            [self::SHOP_HOST]
        );

        $this->assertSame(403, $status);
        $this->assertFalse(SdkAvailability::isUnavailable());
        $this->assertSame([], $this->reports);
    }

    public function testForeignOriginIsRefused(): void
    {
        $this->assertSame(
            403,
            SdkAvailability::handleStatusRequest(
                'POST',
                $this->body('failed'),
                'https://evil.test',
                null,
                null,
                [self::SHOP_HOST]
            )
        );
    }

    public function testOnlyPostIsAccepted(): void
    {
        $this->assertSame(
            405,
            SdkAvailability::handleStatusRequest('GET', '', null, null, 'same-origin', [self::SHOP_HOST])
        );
    }

    public function testRepeatedFailuresAreForwardedOnce(): void
    {
        $this->assertSame(204, $this->report('failed'));
        $this->assertSame(
            204,
            SdkAvailability::handleStatusRequest(
                'POST',
                $this->body('failed'),
                'https://www.' . self::SHOP_HOST,
                null,
                null,
                [self::SHOP_HOST]
            )
        );

        $this->assertTrue(SdkAvailability::isUnavailable());
        $this->assertSame([['unavailable', 1, 1, 'load']], $this->reports);
    }

    public function testRecoveryAfterAMinuteIsForwardedOnceAndDropsTheFlag(): void
    {
        $this->report('failed');

        // Too early: a session that loaded the SDK right after the failure does not end the outage.
        $this->clock->now += 30;
        $this->report('recovered');

        $this->assertTrue(SdkAvailability::isUnavailable());

        $this->clock->now += 31;
        $this->report('recovered');
        $this->report('recovered');

        $this->assertFalse(SdkAvailability::isUnavailable());
        $this->assertSame([['unavailable', 1, 1, 'load'], ['recovered', 1]], $this->reports);
    }

    public function testRouteIsRegisteredUnderThePluginNamespace(): void
    {
        $this->assertSame(
            'https://' . self::SHOP_HOST . '/wp-json/comfino/sdkstatus',
            ApiService::getEndpointUrl('sdkStatus')
        );
    }

    public function testRouteAnswersWithoutContentAndIsNeverCached(): void
    {
        $response = $this->callRoute(['Sec-Fetch-Site' => ['same-origin']], $this->body('failed'));

        $this->assertSame(204, $response->get_status());
        $this->assertNull($response->get_data());
        $this->assertContains('no-store', $response->get_headers()['Cache-Control'][0]);
        $this->assertTrue(SdkAvailability::isUnavailable());
    }

    public function testRouteRefusesAReportFromAnotherSite(): void
    {
        $response = $this->callRoute(['Origin' => ['https://evil.test']], $this->body('failed'));

        $this->assertSame(403, $response->get_status());
        $this->assertFalse(SdkAvailability::isUnavailable());
    }

    public function testRouteAcceptsTheShopOriginAndRefusesAnOversizedBody(): void
    {
        $this->assertSame(
            204,
            $this->callRoute(['Origin' => ['https://' . self::SHOP_HOST]], $this->body('failed'))->get_status()
        );
        $this->assertSame(
            413,
            $this->callRoute(['Sec-Fetch-Site' => ['same-origin']], str_repeat(' ', 2048))->get_status()
        );
    }

    public function testFailureReasonIsAccepted(): void
    {
        $body = json_encode(
            ['v' => 1, 'state' => 'failed', 'asset' => 1, 'emergency' => true, 'online' => true, 'reason' => 'load']
        );

        $this->assertSame(
            204,
            SdkAvailability::handleStatusRequest('POST', $body, null, null, 'same-origin', [self::SHOP_HOST])
        );
        $this->assertTrue(SdkAvailability::isUnavailable());
    }

    public function testInitFailureIsReportedWithoutRaisingTheFlag(): void
    {
        $body = json_encode(['v' => 1, 'state' => 'failed', 'asset' => 3, 'emergency' => true, 'reason' => 'init']);

        $this->assertSame(
            204,
            SdkAvailability::handleStatusRequest('POST', $body, null, null, 'same-origin', [self::SHOP_HOST])
        );
        $this->assertFalse(SdkAvailability::isUnavailable());
    }

    public function testRefusedSdkUrlIsNotAnOutage(): void
    {
        $body = json_encode(['v' => 1, 'state' => 'failed', 'asset' => 3, 'emergency' => true, 'reason' => 'config']);

        $this->assertSame(
            204,
            SdkAvailability::handleStatusRequest('POST', $body, null, null, 'same-origin', [self::SHOP_HOST])
        );
        $this->assertFalse(SdkAvailability::isUnavailable());
    }

    public function testAllowedHostsContainTheShopHost(): void
    {
        $this->assertContains(self::SHOP_HOST, SdkAvailability::getAllowedHosts());
    }

    public function testWidgetSessionCarriesTheFlag(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_WIDGET_ENABLED', true);

        $this->assertArrayNotHasKey('sdkUnavailable', (array) $this->getWidgetSessionData());

        $this->report('failed');

        $this->assertTrue(((array) $this->getWidgetSessionData())['sdkUnavailable']);
    }

    public function testCheckoutConfigsCarryTheFlag(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertContains("'sdkUnavailable' => \$sdkUnavailable,", file_get_contents($root . '/src/Main.php'));
        $this->assertContains(
            "'sdkUnavailable' => \$sdkUnavailable,",
            file_get_contents($root . '/src/View/Block/PaymentGateway.php')
        );
    }

    private function report(string $state): int
    {
        return SdkAvailability::handleStatusRequest(
            'POST',
            $this->body($state),
            null,
            null,
            'same-origin',
            [self::SHOP_HOST]
        );
    }

    private function body(string $state): string
    {
        return json_encode(['v' => 1, 'state' => $state, 'asset' => 1, 'emergency' => true, 'online' => true]);
    }

    private function callRoute(array $headers, string $body): \WP_REST_Response
    {
        $request = new \WP_REST_Request();
        $request->set_method('POST');
        $request->set_headers($headers);
        $request->set_body($body);

        $method = new \ReflectionMethod(ApiService::class, 'getSdkStatusResponse');
        $method->setAccessible(true);

        return $method->invoke(null, $request);
    }

    private function getWidgetSessionData()
    {
        $method = new \ReflectionMethod(ApiService::class, 'getWidgetSessionResponse');
        $method->setAccessible(true);

        return $method->invoke(null, new \WP_REST_Request())->get_data();
    }
}
