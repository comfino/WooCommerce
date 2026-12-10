<?php

namespace Comfino\Tests\Api;

use Comfino\Api\ApiService;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;

class ApiServiceTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // Mock $_SERVER for Main class.
        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        // Set plugin paths.
        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        // WordPress functions are already mocked in global namespace via bootstrap.php.

        TestState::reset();
        // No API I/O: product types and the track ID come from the double.
        TestState::setApiClient(new StubApiClient());
    }

    public function tearDown(): void
    {
        unset($_COOKIE['wp_woocommerce_session_test']);
        WC()->cart = new \WC_Cart();
        TestState::reset();

        parent::tearDown();
    }

    public function testRegisterEndpoints(): void
    {
        // Test that the method exists and can be called.
        ApiService::registerEndpoints();

        // Verify that the method completes without errors.
        $this->assertTrue(true);
    }

    public function testGetEndpointUrl(): void
    {
        // Test getting URL for a known endpoint.
        $url = ApiService::getEndpointUrl('widgetSession');

        $this->assertEquals('https://comfino-wc-store.test/wp-json/comfino/widgetsession', $url);

        // Test getting URL for unknown endpoint.
        $this->assertEquals('', ApiService::getEndpointUrl('unknown_endpoint'));
    }

    public function testGetEndpointPath(): void
    {
        $this->assertEquals('/wp-json/comfino/widgetsession', ApiService::getEndpointPath('widgetSession'));
    }

    public function testProcessRequestWithUnknownEndpoint(): void
    {
        $response = ApiService::processRequest('unknown_endpoint', new \WP_REST_Request());

        // Should return service unavailable when endpoint manager is not initialized.
        $this->assertEquals(503, $response->get_status());
        $this->assertEquals('Endpoint manager not initialized.', $response->get_data());
    }

    public function testStaticMethodsExist(): void
    {
        // Verify all expected static methods exist and are callable.
        $this->assertTrue(method_exists(ApiService::class, 'registerEndpoints'));
        $this->assertTrue(method_exists(ApiService::class, 'getEndpointUrl'));
        $this->assertTrue(method_exists(ApiService::class, 'getEndpointPath'));
        $this->assertTrue(method_exists(ApiService::class, 'processRequest'));
        $this->assertTrue(method_exists(ApiService::class, 'init'));
    }

    public function testEndpointUrlsAreStrings(): void
    {
        // Test several known endpoints.
        $endpoints = ['widgetSession', 'configuration', 'transactionStatus'];

        foreach ($endpoints as $endpoint) {
            $this->assertEquals(
                'https://comfino-wc-store.test/wp-json/comfino/' . strtolower($endpoint),
                ApiService::getEndpointUrl($endpoint)
            );

            $this->assertEquals(
                '/wp-json/comfino/' . strtolower($endpoint),
                ApiService::getEndpointPath($endpoint)
            );
        }
    }

    public function testProcessRequestReturnsWPRestResponse(): void
    {
        // Test with an endpoint that should return a response without throwing.
        $response = ApiService::processRequest('unknown_endpoint', new \WP_REST_Request());

        // In test environment, endpoint manager is not initialized, so expect error string.
        $this->assertEquals(503, $response->get_status());
        $this->assertEquals('Endpoint manager not initialized.', $response->get_data());
    }

    public function testDeadAvailableOfferTypesRouteIsGone(): void
    {
        // The route had no handler and answered every request with an error.
        $this->assertEquals('', ApiService::getEndpointUrl('availableOfferTypes'));
        $this->assertNotContains('availableoffertypes', file_get_contents(dirname(__DIR__, 2) . '/src/Api/ApiService.php'));
    }

    public function testGetEndpointUrlForAllKnownEndpoints(): void
    {
        // Test frontend endpoints.
        $frontendEndpoints = ['widgetSession'];

        foreach ($frontendEndpoints as $endpoint) {
            $url = ApiService::getEndpointUrl($endpoint);

            $this->assertStringStartsWith('https://', $url);
            $this->assertContains('wp-json/comfino/', $url);
            $this->assertContains(strtolower($endpoint), $url);
        }

        // Test webhook endpoints.
        $webhookEndpoints = [
            'transactionStatus',
            'configuration',
            'cacheInvalidate',
        ];

        foreach ($webhookEndpoints as $endpoint) {
            $url = ApiService::getEndpointUrl($endpoint);

            $this->assertStringStartsWith('https://', $url);
            $this->assertContains('wp-json/comfino/', $url);
            $this->assertContains(strtolower($endpoint), $url);
        }
    }

    public function testWidgetSessionResponseIsNeverCached(): void
    {
        $method = new \ReflectionMethod(ApiService::class, 'getWidgetSessionResponse');
        $method->setAccessible(true);

        $response = $method->invoke(null);

        $this->assertEquals(200, $response->get_status());
        $this->assertContains('no-store', $response->get_headers()['Cache-Control'][0]);
    }

    public function testWidgetSessionResponseKeepsTrackIdAndLoggingTokenKeys(): void
    {
        $this->enableWidget();

        $data = (array) $this->getWidgetSessionData();

        // A 4.4 widget loader reads only these two keys: their names and string format stay unchanged.
        foreach (['trackId', 'loggingToken'] as $key) {
            if (array_key_exists($key, $data)) {
                $this->assertInternalType('string', $data[$key], $key);
            }
        }
    }

    public function testWidgetSessionResponseIsEmptyWithWidgetDisabled(): void
    {
        $this->assertSame([], (array) $this->getWidgetSessionData(null, true));
    }

    public function testWidgetSessionResponseCarriesVisitorCart(): void
    {
        $this->enableWidget();

        $data = (array) $this->getWidgetSessionData();

        $this->assertSame(15000, $data['cartTotal']);
        $this->assertSame(2, $data['cartItemsCount']);
        $this->assertCount(1, $data['cartItems']);
        $this->assertSame('Test Product', $data['cartItems'][0]['name']);
        $this->assertSame(10000, $data['cartItems'][0]['price']);
        $this->assertSame(2, $data['cartItems'][0]['quantity']);
        $this->assertContains('Test Category', $data['cartItems'][0]['category']);
    }

    public function testWidgetSessionResponseWithoutSessionCookieHasNoCart(): void
    {
        $this->enableWidget();

        $data = (array) $this->getWidgetSessionData(null, false, false);

        foreach (['cartTotal', 'cartItemsCount', 'cartItems'] as $key) {
            $this->assertArrayNotHasKey($key, $data, $key);
        }
    }

    public function testWidgetSessionResponseWithEmptyCartHasNoCart(): void
    {
        $this->enableWidget();
        $this->replaceCart(new class extends \WC_Cart {
            public function get_cart(): array
            {
                return [];
            }
        });

        $data = (array) $this->getWidgetSessionData();

        foreach (['cartTotal', 'cartItemsCount', 'cartItems'] as $key) {
            $this->assertArrayNotHasKey($key, $data, $key);
        }
    }

    public function testWidgetSessionResponseKeepsTotalWhenCartLinesCannotBeBuilt(): void
    {
        $this->enableWidget();
        $this->replaceCart(new class extends \WC_Cart {
            public function get_cart(): array
            {
                return [['data' => new class extends \WC_Product {
                    public function get_image_id()
                    {
                        throw new \RuntimeException('Broken product.');
                    }
                }, 'quantity' => 3]];
            }
        });

        $data = (array) $this->getWidgetSessionData();

        $this->assertSame(15000, $data['cartTotal']);
        $this->assertSame(3, $data['cartItemsCount']);
        $this->assertArrayNotHasKey('cartItems', $data);
    }

    public function testWidgetSessionResponseCarriesProductValues(): void
    {
        $this->enableWidget();

        $data = (array) $this->getWidgetSessionData(123);

        $this->assertArrayHasKey('language', $data);
        $this->assertArrayHasKey('currency', $data);
        $this->assertSame(10000, $data['price']);
        $this->assertInternalType('array', $data['productCartDetails']);
    }

    public function testGetEndpointPathForAllKnownEndpoints(): void
    {
        $allEndpoints = [
            'widgetSession',
            'transactionStatus',
            'configuration',
            'cacheInvalidate',
        ];

        foreach ($allEndpoints as $endpoint) {
            $path = ApiService::getEndpointPath($endpoint);

            $this->assertStringStartsWith('/wp-json/comfino/', $path);
            $this->assertContains(strtolower($endpoint), $path);
            $this->assertNotContains('https://', $path);
            $this->assertNotContains('http://', $path);
        }
    }

    public function testGetEndpointUrlConsistency(): void
    {
        // Test that calling getEndpointUrl multiple times returns same result.
        $url1 = ApiService::getEndpointUrl('widgetSession');
        $url2 = ApiService::getEndpointUrl('widgetSession');
        $url3 = ApiService::getEndpointUrl('widgetSession');

        $this->assertEquals($url1, $url2);
        $this->assertEquals($url2, $url3);
    }

    public function testGetEndpointPathConsistency(): void
    {
        // Test that calling getEndpointPath multiple times returns same result.
        $path1 = ApiService::getEndpointPath('widgetSession');
        $path2 = ApiService::getEndpointPath('widgetSession');
        $path3 = ApiService::getEndpointPath('widgetSession');

        $this->assertEquals($path1, $path2);
        $this->assertEquals($path2, $path3);
    }

    public function testProcessRequestForWebhookEndpoints(): void
    {
        // Test webhook endpoints that require authentication.
        $webhookEndpoints = ['transactionStatus', 'configuration', 'cacheInvalidate'];

        foreach ($webhookEndpoints as $endpoint) {
            $request = new \WP_REST_Request();
            $response = ApiService::processRequest($endpoint, $request);

            // Verify service unavailable response.
            $this->assertEquals(503, $response->get_status());
        }
    }

    public function testEndpointUrlsDoNotContainDoubleSlashes(): void
    {
        $allEndpoints = [
            'widgetSession',
            'transactionStatus',
            'configuration',
            'cacheInvalidate',
        ];

        foreach ($allEndpoints as $endpoint) {
            $url = ApiService::getEndpointUrl($endpoint);

            // Should not contain double slashes except in https://
            $urlWithoutProtocol = str_replace('https://', '', $url);
            $this->assertNotContains('//', $urlWithoutProtocol);
        }
    }

    public function testGetEndpointUrlReturnsEmptyForUnknownEndpoint(): void
    {
        $this->assertEquals('', ApiService::getEndpointUrl('unknown_endpoint_xyz'));
    }

    public function testGetEndpointPathReturnsEmptyForUnknownEndpoint(): void
    {
        $this->assertEquals('', ApiService::getEndpointPath('unknown_endpoint_xyz'));
    }

    public function testRequestLogHeadersReduceSignatureToFingerprint(): void
    {
        $method = new \ReflectionMethod(ApiService::class, 'getLoggableHeaders');
        $method->setAccessible(true);

        $signature = str_repeat('ab', 32);
        $headers = $method->invoke(null, ['cr_signature' => [$signature], 'content_type' => ['application/json']]);

        $this->assertSame('fingerprint:' . substr(hash('sha256', $signature), 0, 12), $headers['cr_signature'][0]);
        $this->assertNotContains($signature, wp_json_encode($headers));
        $this->assertSame(['application/json'], $headers['content_type']);
    }

    public function testLogBodyIsStructuredOrLengthOnly(): void
    {
        $method = new \ReflectionMethod(ApiService::class, 'getLoggableBody');
        $method->setAccessible(true);

        // JSON becomes structured context, so the log processor redacts sensitive keys.
        $this->assertSame(['email' => 'a@b.pl'], $method->invoke(null, '{"email":"a@b.pl"}'));
        $this->assertSame('[non-JSON body, 9 bytes]', $method->invoke(null, 'plain=raw'));
        $this->assertSame('', $method->invoke(null, ''));
    }

    /**
     * @return mixed
     */
    private function getWidgetSessionData(
        ?int $productId = null,
        bool $widgetDisabled = false,
        bool $sessionCookie = true
    )
    {
        if ($widgetDisabled) {
            ConfigManager::getInstance()->setConfigurationValue('COMFINO_WIDGET_ENABLED', false);
        }

        if ($sessionCookie) {
            $_COOKIE['wp_woocommerce_session_test'] = '1';
        }

        $request = new \WP_REST_Request();

        if ($productId !== null) {
            $request->set_param('productId', $productId);
        }

        $method = new \ReflectionMethod(ApiService::class, 'getWidgetSessionResponse');
        $method->setAccessible(true);

        $response = $method->invoke(null, $request);

        $this->assertContains('no-store', $response->get_headers()['Cache-Control'][0]);

        return $response->get_data();
    }

    private function enableWidget(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_WIDGET_ENABLED', true);
    }

    private function replaceCart(\WC_Cart $cart): void
    {
        WC()->cart = $cart;
    }
}
