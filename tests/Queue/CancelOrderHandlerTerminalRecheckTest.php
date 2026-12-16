<?php

namespace Comfino\Tests\Queue;

use Comfino\Common\Shop\Order\StatusApplicationContext;
use Comfino\Main;
use Comfino\Order\ShopStatusManager;
use Comfino\Queue\CancelOrderHandler;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;

/**
 * A queued cancellation is checked again when it is delivered: an order that reached a terminal ComfinoPay status in
 * the meantime completes as a no-op, with no HTTP call. Otherwise the shared handler sends it with the client it is
 * given.
 */
class CancelOrderHandlerTerminalRecheckTest extends \PHPUnit_Framework_TestCase
{
    /** @var StubApiClient */
    private $apiClient;
    /** @var \WC_Order */
    private $order;
    /** @var CancelOrderHandler */
    private $handler;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();

        $GLOBALS['comfino_test_order_notes'] = [];

        $this->apiClient = new StubApiClient();
        $this->order = new \WC_Order();

        $apiClient = $this->apiClient;
        $order = $this->order;

        $this->handler = new CancelOrderHandler(
            static function () use ($apiClient) {
                return $apiClient;
            },
            static function (int $wcOrderId) use ($order) {
                return $wcOrderId === 123 ? $order : false;
            }
        );
    }

    public function tearDown(): void
    {
        CancelOrderHandler::setDraining(false);
        TestState::reset();

        parent::tearDown();
    }

    /**
     * @dataProvider terminalStatusProvider
     */
    public function testOrderClosedMeanwhileCompletesWithoutACall(string $terminalStatus): void
    {
        $this->order->update_meta_data(ShopStatusManager::TERMINAL_STATUS_META_KEY, $terminalStatus);

        $this->handler->execute(['orderId' => '123', 'wcOrderId' => 123]);

        $this->assertSame(0, $this->apiClient->getCallCount('cancelOrder'));
    }

    public function terminalStatusProvider(): array
    {
        return array_combine(
            ShopStatusManager::TERMINAL_STATUSES,
            array_map(static function (string $status): array {
                return [$status];
            }, ShopStatusManager::TERMINAL_STATUSES)
        );
    }

    public function testLegacyStatusNoteAlsoCompletesWithoutACall(): void
    {
        $GLOBALS['comfino_test_order_notes'] = [
            (object) ['added_by' => 'system', 'content' => 'Status Comfino: REJECTED'],
        ];

        $this->handler->execute(['orderId' => '123', 'wcOrderId' => 123]);

        $this->assertSame(0, $this->apiClient->getCallCount('cancelOrder'));
    }

    public function testOpenOrderIsCancelledAtComfinoPay(): void
    {
        $this->handler->execute(['orderId' => 'WC-123', 'wcOrderId' => 123]);

        $this->assertSame(['WC-123'], $this->apiClient->cancelledOrderIds);
    }

    public function testCancellationSentByADrainGetsAnOrderNote(): void
    {
        // The order said the cancellation would be sent again automatically: it must also say when it was sent.
        CancelOrderHandler::setDraining(true);

        $this->handler->execute(['orderId' => 'WC-123', 'wcOrderId' => 123]);

        $this->assertSame(['Order cancellation sent to ComfinoPay.'], $this->order->notes);
    }

    public function testInlineAttemptAddsNoNote(): void
    {
        // ShopStatusManager notes the result of the inline attempt itself.
        $this->handler->execute(['orderId' => 'WC-123', 'wcOrderId' => 123]);

        $this->assertSame([], $this->order->notes);
    }

    public function testClosedOrderGetsNoNoteFromADrain(): void
    {
        CancelOrderHandler::setDraining(true);
        $this->order->update_meta_data(ShopStatusManager::TERMINAL_STATUS_META_KEY, 'REJECTED');

        $this->handler->execute(['orderId' => '123', 'wcOrderId' => 123]);

        $this->assertSame([], $this->order->notes);
    }

    public function testApplicationContextAloneDoesNotSuppressADelivery(): void
    {
        // A drain may run while another notification is applied: only the order itself decides at delivery.
        StatusApplicationContext::forScope()->apply(function (): void {
            $this->handler->execute(['orderId' => '123', 'wcOrderId' => 123]);
        });

        $this->assertSame(1, $this->apiClient->getCallCount('cancelOrder'));
    }

    public function testMissingOrderIsStillSent(): void
    {
        // The order may have been deleted in the shop: ComfinoPay must still learn about the cancellation.
        $this->handler->execute(['orderId' => '555', 'wcOrderId' => 555]);

        $this->assertSame(['555'], $this->apiClient->cancelledOrderIds);
    }

    public function testPayloadWithoutOrderIdIsRefusedForGood(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->handler->execute(['wcOrderId' => 123]);
    }

    public function testDefaultClientIsTheShortTimeoutClient(): void
    {
        $source = file_get_contents(__DIR__ . '/../../src/Queue/CancelOrderHandler.php');

        $this->assertContains('ApiClient::getMinimalTimeoutInstance()', $source);
        $this->assertNotContains('ApiClient::getInstance()', $source);
    }
}
