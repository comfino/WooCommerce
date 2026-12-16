<?php

namespace Comfino\Tests\Order;

use Comfino\Common\Shop\Order\StatusApplicationContext;
use Comfino\Common\Shop\Order\StatusNotificationData;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Order\AmountCheck;
use Comfino\Order\OrderManager;
use Comfino\Order\StatusAdapter;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;

/**
 * An "accepted" notification marks the order paid only for the amount sent to ComfinoPay. On a mismatch the order is
 * left unchanged, gets one private note and one report, and a repeated notification adds nothing.
 */
class AcceptedStatusAmountMismatchTest extends \PHPUnit_Framework_TestCase
{
    /** @var array[] Reports sent: [code, message] */
    private $reports = [];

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

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_ENABLED', true);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', 'TEST_API_KEY_0123456789');

        $GLOBALS['comfino_test_order_notes'] = [];
        $this->reports = [];
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testMatchingAmountCompletesTheOrder(): void
    {
        $order = $this->registerOrder(10000);

        $this->applyStatus('ACCEPTED');

        $this->assertSame(1, $order->payment_complete_calls);
        $this->assertSame([], $this->reports);
    }

    public function testOneMinorUnitDifferenceIsTolerated(): void
    {
        $order = $this->registerOrder(10001);

        $this->applyStatus('ACCEPTED');

        $this->assertSame(1, $order->payment_complete_calls);
    }

    public function testMismatchLeavesTheOrderUnchangedWithOneNoteAndOneReport(): void
    {
        $order = $this->registerOrder(500);

        $this->applyStatus('ACCEPTED');

        $this->assertSame(0, $order->payment_complete_calls);
        $this->assertSame('pending', $order->get_status());
        $this->assertCount(1, $order->notes);
        $this->assertContains('Amount sent to ComfinoPay: 5.00 PLN', $order->notes[0]);
        $this->assertContains('Order amount now: 100.00 PLN', $order->notes[0]);
        $this->assertContains('Amount reported by ComfinoPay: not recorded', $order->notes[0]);
        $this->assertSame(
            [[AmountCheck::REPORT_CODE, 'externalId=501; sent=500; total=10000; orderAmount=none; currency=PLN; notifiedCurrency=none']],
            $this->reports
        );

        // A repeated notification: still not paid, no second note or report.
        $this->applyStatus('ACCEPTED');

        $this->assertSame(0, $order->payment_complete_calls);
        $this->assertCount(1, $order->notes);
        $this->assertCount(1, $this->reports);
    }

    public function testNewComfinoPayOrderClearsTheReportMark(): void
    {
        $order = $this->registerOrder(500);

        $this->applyStatus('ACCEPTED');

        OrderManager::storeSentOrderData($order, 'PAY_LATER', 1, 10000);

        $this->assertSame('', $order->get_meta(AmountCheck::MISMATCH_REPORTED_META_KEY));

        $this->applyStatus('ACCEPTED');

        $this->assertSame(1, $order->payment_complete_calls);
    }

    public function testPromotionWithOrderAmountEqualToTotalCompletesTheOrder(): void
    {
        $order = $this->registerOrder(10000);

        // The financed amount is lower on purpose (promotion): it is never compared with the total.
        $this->applyStatus('ACCEPTED', new StatusNotificationData(10000, 1500, 8500, 12, 'INSTALLMENTS_ZERO_PERCENT', 'PLN'));

        $this->assertSame(1, $order->payment_complete_calls);
    }

    public function testReportedOrderAmountOrCurrencyMismatchBlocksPayment(): void
    {
        $order = $this->registerOrder(10000);

        $this->applyStatus('ACCEPTED', new StatusNotificationData(9000));

        $this->assertSame(0, $order->payment_complete_calls);
        $this->assertSame(
            'externalId=501; sent=10000; total=10000; orderAmount=9000; currency=PLN; notifiedCurrency=none',
            $this->reports[0][1]
        );

        $otherOrder = $this->registerOrder(10000, 502);

        $this->applyStatus('ACCEPTED', new StatusNotificationData(10000, null, null, null, null, 'EUR'), '502');

        $this->assertSame(0, $otherOrder->payment_complete_calls);
        // The amount reported by ComfinoPay is shown in its own currency.
        $this->assertContains('Amount reported by ComfinoPay: 100.00 EUR', $otherOrder->notes[0]);
        $this->assertSame(
            'externalId=502; sent=10000; total=10000; orderAmount=10000; currency=PLN; notifiedCurrency=EUR',
            $this->reports[1][1]
        );
    }

    public function testOrderWithoutStoredAmountPlacedBeforeTheCheckIsNotChecked(): void
    {
        update_option(AmountCheck::OPTION_SINCE, time());

        $order = $this->registerOrder(null);
        $order->date_created = new \DateTime('@' . (time() - 86400));

        $this->applyStatus('ACCEPTED');

        $this->assertSame(1, $order->payment_complete_calls);
        $this->assertSame([], $this->reports);
    }

    public function testOrderWithoutStoredAmountPlacedAfterTheCheckStartIsAMismatch(): void
    {
        update_option(AmountCheck::OPTION_SINCE, time() - 3600);

        $order = $this->registerOrder(null);
        $order->date_created = new \DateTime('@' . time());

        $this->applyStatus('ACCEPTED');

        $this->assertSame(0, $order->payment_complete_calls);
        $this->assertSame('externalId=501; sent=none; total=10000; orderAmount=none; currency=PLN; notifiedCurrency=none', $this->reports[0][1]);
    }

    public function testCancellationIsNeverBlocked(): void
    {
        $order = $this->registerOrder(500);

        $this->applyStatus('CANCELLED');

        $this->assertSame('cancelled', $order->get_status());
        $this->assertSame([], $this->reports);
    }

    public function testStartIsRecordedOnce(): void
    {
        AmountCheck::markStart();

        $start = AmountCheck::getStartTime();

        $this->assertGreaterThan(0, $start);

        update_option(AmountCheck::OPTION_SINCE, 1000);
        AmountCheck::markStart();

        $this->assertSame(1000, AmountCheck::getStartTime());
    }

    /**
     * @dataProvider evaluateProvider
     */
    public function testEvaluate(array $arguments, bool $ok, bool $checked): void
    {
        $this->assertSame(['ok' => $ok, 'checked' => $checked], AmountCheck::evaluate(...$arguments));
    }

    public function evaluateProvider(): array
    {
        return [
            'match' => [[10000, 10000, null, null, 'PLN', true, true], true, true],
            'tolerance' => [[9999, 10000, null, null, 'PLN', true, true], true, true],
            'local mismatch' => [[9998, 10000, null, null, 'PLN', true, true], false, true],
            'not recorded, old order' => [[null, 10000, null, null, 'PLN', false, true], true, false],
            'not recorded, new order' => [[null, 10000, null, null, 'PLN', true, true], false, true],
            'not recorded, check not started' => [[null, 10000, null, null, 'PLN', true, false], true, false],
            'backend amount match' => [[null, 10000, 10000, 'pln', 'PLN', false, true], true, true],
            'backend amount mismatch' => [[10000, 10000, 12000, null, 'PLN', true, true], false, true],
            'currency mismatch' => [[10000, 10000, null, 'EUR', 'PLN', true, true], false, true],
        ];
    }

    private function registerOrder(?int $sentAmount, int $orderId = 501): \WC_Order
    {
        $order = new \WC_Order();

        $id = new \ReflectionProperty(\WC_Order::class, 'id');
        $id->setAccessible(true);
        $id->setValue($order, $orderId);

        if ($sentAmount !== null) {
            $order->update_meta_data(AmountCheck::LOAN_AMOUNT_META_KEY, (string) $sentAmount);
        }

        $GLOBALS['comfino_test_orders'][$orderId] = $order;

        return $order;
    }

    private function applyStatus(string $status, ?StatusNotificationData $data = null, string $orderId = '501'): void
    {
        $adapter = new StatusAdapter(function (string $code, string $message): void {
            $this->reports[] = [$code, $message];
        });

        // The shared StatusManager::setOrderStatus() exposes the notification data through the application context.
        StatusApplicationContext::forScope()->apply(static function () use ($adapter, $orderId, $status): void {
            $adapter->setStatus($orderId, $status);
        }, $data);
    }
}
