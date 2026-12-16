<?php

namespace Comfino\Tests\Order;

use Comfino\Api\Exception\NotFound;
use Comfino\Common\Backend\Factory\ApiServiceFactory;
use Comfino\Common\Backend\RestEndpoint\StatusNotification;
use Comfino\Common\Backend\RestEndpointManager;
use Comfino\Common\Shop\Order\OrderSnapshotProviderInterface;
use Comfino\Common\Shop\Order\StatusManager;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Order\OrderManager;
use Comfino\Order\StatusAdapter;
use Comfino\PaymentGateway;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;
use Comfino\View\PaywallCartSerializer;
use ComfinoExternal\Sunrise\Http\Factory\ServerRequestFactory;
use ComfinoExternal\Sunrise\Http\Factory\StreamFactory;

/**
 * The status notification is answered with the cart and totals of the updated order (no customer data).
 */
class StatusAdapterTest extends \PHPUnit_Framework_TestCase
{
    const API_KEY = 'PRODUCTION_KEY_1234567890';

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/wp-json/comfino/transactionstatus';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();
        TestState::setApiClient(new StubApiClient());
        $this->resetSingletons();

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_ENABLED', true);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', self::API_KEY);

        $GLOBALS['comfino_test_order_notes'] = [];
    }

    public function tearDown(): void
    {
        TestState::reset();
        $this->resetSingletons();

        parent::tearDown();
    }

    public function testSnapshotCarriesCartTotalsOfferAndStatus(): void
    {
        $order = $this->registerOrder(501);
        $order->update_meta_data(OrderManager::LOAN_TYPE_META_KEY, 'INSTALLMENTS_ZERO_PERCENT');
        $order->update_meta_data(OrderManager::LOAN_TERM_META_KEY, '10');

        $adapter = new StatusAdapter();

        $this->assertInstanceOf(OrderSnapshotProviderInterface::class, $adapter);

        $snapshot = $adapter->getOrderSnapshot('501')->toArray();

        $this->assertSame('pending', $snapshot['orderStatus']);
        $this->assertSame(
            ['totalAmount' => 13800, 'currency' => 'PLN', 'loanType' => 'INSTALLMENTS_ZERO_PERCENT', 'loanTerm' => 10],
            $snapshot['order']
        );
        $this->assertSame(
            PaywallCartSerializer::toArray(OrderManager::getShopCartFromOrder($order)),
            $snapshot['cart']
        );
        $this->assertNotContains('test@comfino-wc-store.test', (string) wp_json_encode($snapshot));
    }

    public function testOrderWithoutStoredOfferHasNullLoanFields(): void
    {
        $this->registerOrder(501);

        $snapshot = (new StatusAdapter())->getOrderSnapshot('501')->toArray();

        $this->assertNull($snapshot['order']['loanType']);
        $this->assertNull($snapshot['order']['loanTerm']);
    }

    public function testSnapshotShowsTheStatusTheNotificationApplied(): void
    {
        $order = $this->registerOrder(501);
        $adapter = new StatusAdapter();

        $adapter->setStatus('501', 'ACCEPTED');

        $this->assertSame(1, $order->payment_complete_calls);
        $this->assertSame('processing', $adapter->getOrderSnapshot('501')->toArray()['orderStatus']);
    }

    public function testSnapshotOfAnUnknownOrderFails(): void
    {
        $this->expectException(NotFound::class);

        (new StatusAdapter())->getOrderSnapshot('999');
    }

    public function testSignedNotificationIsAnsweredWithTheSnapshot(): void
    {
        $order = $this->registerOrder(501);
        $order->update_meta_data(OrderManager::LOAN_TYPE_META_KEY, 'PAY_LATER');
        $order->update_meta_data(OrderManager::LOAN_TERM_META_KEY, '1');

        $response = $this->sendNotification('{"externalId":"501","status":"ACCEPTED"}');
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('501', $body['externalId']);
        $this->assertSame('ACCEPTED', $body['status']);
        $this->assertSame('processing', $body['orderStatus']);
        $this->assertSame(13800, $body['order']['totalAmount']);
        $this->assertSame('PAY_LATER', $body['order']['loanType']);
        $this->assertSame(1, $body['order']['loanTerm']);
        $this->assertSame(13800, $body['cart']['totalAmount']);
        $this->assertSame(1, $order->payment_complete_calls);
    }

    public function testBrokenCartBuildStillAppliesTheStatusAndAnswersNoContent(): void
    {
        $order = $this->registerOrder(501);
        // A negative total makes the cart build throw after the status was applied.
        $order->line_items = [];
        $order->fee_items = [];
        $order->total = -1.0;

        $response = $this->sendNotification('{"externalId":"501","status":"CANCELLED"}');

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('cancelled', $order->get_status());
    }

    private function registerOrder(int $orderId): \WC_Order
    {
        $order = OrderShopCartTest::createOrder();

        $id = new \ReflectionProperty(\WC_Order::class, 'id');
        $id->setAccessible(true);
        $id->setValue($order, $orderId);

        $GLOBALS['comfino_test_orders'][$orderId] = $order;

        return $order;
    }

    private function sendNotification(string $body): \ComfinoExternal\Psr\Http\Message\ResponseInterface
    {
        $manager = (new ApiServiceFactory())->createService('WooCommerce', WC_VERSION, PaymentGateway::VERSION, [self::API_KEY]);
        $endpointUrl = 'https://comfino-wc-store.test/wp-json/comfino/transactionstatus';

        $manager->registerEndpoint(
            new StatusNotification('transactionStatus', $endpointUrl, StatusManager::getInstance(new StatusAdapter()), [], [])
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('PUT', $endpointUrl)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('CR-Signature', hash('sha3-256', self::API_KEY . $body))
            ->withBody((new StreamFactory())->createStream($body));

        return $manager->processRequest('transactionStatus', $request);
    }

    /**
     * The endpoint manager and the status manager are singletons which keep the arguments of their first call.
     */
    private function resetSingletons(): void
    {
        foreach ([RestEndpointManager::class, StatusManager::class] as $className) {
            $instances = new \ReflectionProperty($className, 'instances');
            $instances->setAccessible(true);
            $instances->setValue(null, []);
        }
    }
}
