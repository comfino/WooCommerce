<?php

namespace Comfino\Tests\Order;

use Comfino\Main;
use Comfino\PaymentGateway;
use Comfino\Tests\TestState;

/**
 * Paying an existing order (order-pay page) sends the order's total and items to ComfinoPay, whatever the shopper's
 * session cart holds, and leaves the session cart alone.
 */
class OrderPayUsesOrderCartTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/checkout/order-pay/501/?pay_for_order=true&key=wc_order_TESTKEY123';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();
    }

    public function tearDown(): void
    {
        TestState::reset();
        unset($_GET['key'], $_POST['woocommerce_pay']);

        parent::tearDown();
    }

    public function testPaymentCartIsTheOrderNotTheSessionCart(): void
    {
        $order = OrderShopCartTest::createOrder();
        // The bootstrap session cart holds a different product and total (150.00).
        $sessionCart = new \WC_Cart();

        foreach ([null, $sessionCart] as $cart) {
            $shopCart = PaymentGateway::getPaymentShopCart($order, $cart);

            $this->assertSame(13800, $shopCart->getTotalValue());
            $this->assertSame(
                ['Order line name', 'Payment fee'],
                array_map(static function ($item): string {
                    return $item->getProduct()->getName();
                }, $shopCart->getCartItems())
            );
        }
    }

    public function testEmptySessionCartDoesNotMatter(): void
    {
        $emptyCart = new class extends \WC_Cart {
            public function get_cart(): array
            {
                return [];
            }

            public function get_total($context = 'view'): float
            {
                return 0.0;
            }
        };

        $this->assertSame(13800, PaymentGateway::getPaymentShopCart(OrderShopCartTest::createOrder(), $emptyCart)->getTotalValue());
    }

    public function testCheckoutCartOfTheOrderPayPageIsTheOrder(): void
    {
        $order = OrderShopCartTest::createOrder();

        $this->assertSame(13800, Main::getCheckoutShopCart(new \WC_Cart(), $order)->getTotalValue());
        $this->assertSame(15000, Main::getCheckoutShopCart(new \WC_Cart())->getTotalValue());
    }

    public function testOrderPayOrderIsCheckedLikeWooCommerce(): void
    {
        $order = OrderShopCartTest::createOrder();
        $GLOBALS['comfino_test_orders'][501] = $order;

        // Not on the order-pay page.
        $this->assertNull(Main::getOrderPayOrder());

        $GLOBALS['comfino_test_wc_endpoint'] = 'order-pay';
        $GLOBALS['comfino_test_query_vars']['order-pay'] = '501';

        // No order key.
        $this->assertNull(Main::getOrderPayOrder());

        $_GET['key'] = 'wc_order_OTHER';
        $this->assertNull(Main::getOrderPayOrder(), 'Wrong order key.');

        $_GET['key'] = 'wc_order_TESTKEY123';
        $this->assertSame($order, Main::getOrderPayOrder());

        $order->needs_payment = false;
        $this->assertNull(Main::getOrderPayOrder(), 'An order that needs no payment.');
    }

    public function testOrderPayRequestIsDetected(): void
    {
        $this->assertFalse(Main::isOrderPayRequest());

        $_POST['woocommerce_pay'] = '1';
        $this->assertTrue(Main::isOrderPayRequest());

        unset($_POST['woocommerce_pay']);
        $GLOBALS['comfino_test_wc_endpoint'] = 'order-pay';
        $this->assertTrue(Main::isOrderPayRequest());
    }

    /**
     * process_payment() builds the cart from the order and empties the session cart only on the regular checkout.
     */
    public function testProcessPaymentUsesTheOrderAndKeepsTheSessionCartOnOrderPay(): void
    {
        $source = $this->getMethodSource(PaymentGateway::class, 'process_payment');

        $this->assertContains('self::getPaymentShopCart($wcOrder, $isOrderPay ? null : $cart)', $source);
        $this->assertNotContains('OrderManager::getShopCart(', $source);
        $this->assertRegExp('/if \(!\$isOrderPay && \$cart !== null\) \{\s+\$cart->empty_cart\(\);/', $source);
        $this->assertSame(1, substr_count($source, 'empty_cart()'));
    }

    public function testAvailabilityAndPaywallFollowTheOrderPayOrder(): void
    {
        $this->assertContains(
            'Main::paymentIsAvailable(WC()->cart, Main::getOrderPayOrder())',
            $this->getMethodSource(PaymentGateway::class, 'is_available')
        );
        $this->assertContains(
            'Main::renderPaywallIframe(WC()->cart, $this->get_order_total(), $isPaymentBlock, $orderPayOrder)',
            $this->getMethodSource(PaymentGateway::class, 'generatePaywallIframe')
        );
        $this->assertContains(
            'Main::getCheckoutShopCart($wcCart, $orderPayOrder)',
            $this->getMethodSource(\Comfino\View\Block\PaymentGateway::class, 'get_payment_method_data')
        );
        $this->assertContains(
            'Main::paymentIsAvailable(null, $wcOrder)',
            $this->getMethodSource(PaymentGateway::class, 'validatePaymentData')
        );
    }

    private function getMethodSource(string $className, string $methodName): string
    {
        $method = new \ReflectionMethod($className, $methodName);
        $lines = file($method->getFileName());

        return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }
}
