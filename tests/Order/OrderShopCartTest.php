<?php

namespace Comfino\Tests\Order;

use Comfino\Order\OrderManager;
use Comfino\View\PaywallCartSerializer;

/**
 * The ComfinoPay cart of a WooCommerce order: line items priced from the order lines, fees as lines, shipping as the
 * delivery cost and the order total as the total.
 */
class OrderShopCartTest extends \PHPUnit_Framework_TestCase
{
    public function testOrderLinesShippingAndTotal(): void
    {
        $order = self::createOrder();

        $shopCart = OrderManager::getShopCartFromOrder($order);
        $items = $shopCart->getCartItems();

        $this->assertSame(13800, $shopCart->getTotalValue());
        $this->assertCount(2, $items);

        $product = $items[0]->getProduct();

        // 2 x 50.00 gross (45.45 net + 4.55 tax), not the product's list price of 100.00.
        $this->assertSame('Order line name', $product->getName());
        $this->assertSame(5000, $product->getPrice());
        $this->assertSame(4545, $product->getNetPrice());
        $this->assertSame(455, $product->getTaxValue());
        $this->assertSame(2, $items[0]->getQuantity());

        // The fee is a line of its own.
        $this->assertSame('Payment fee', $items[1]->getProduct()->getName());
        $this->assertSame(1500, $items[1]->getProduct()->getPrice());
        $this->assertSame('ADDITIONAL_FEE', $items[1]->getProduct()->getCategory());
        $this->assertSame(1, $items[1]->getQuantity());

        $this->assertSame(2300, $shopCart->getDeliveryCost());
        $this->assertSame(1870, $shopCart->getDeliveryNetCost());
        $this->assertSame(430, $shopCart->getDeliveryTaxValue());
        $this->assertSame(23, $shopCart->getDeliveryTaxRate());
    }

    public function testSerializedOrderCartHasNoCorrectionItem(): void
    {
        $cart = PaywallCartSerializer::toArray(OrderManager::getShopCartFromOrder(self::createOrder()));

        $this->assertSame(13800, $cart['totalAmount']);
        $this->assertSame(['Order line name', 'Payment fee'], array_column($cart['products'], 'name'));
    }

    public function testNegativeFeeIsADiscountLine(): void
    {
        $order = self::createOrder();
        $order->fee_items = [new \WC_Order_Item_Fee('Loyalty discount', -10.0)];
        $order->total = 113.00;

        $items = OrderManager::getShopCartFromOrder($order)->getCartItems();

        $this->assertSame(-1000, $items[1]->getProduct()->getPrice());
        $this->assertSame('DISCOUNT', $items[1]->getProduct()->getCategory());
    }

    public function testLineOfADeletedProductIsKept(): void
    {
        $order = new \WC_Order();
        $order->line_items = [new \WC_Order_Item_Product(false, 'Removed product', 1, 30.0, 0.0, 77)];
        $order->total = 30.00;

        $items = OrderManager::getShopCartFromOrder($order)->getCartItems();

        $this->assertCount(1, $items);
        $this->assertSame('Removed product', $items[0]->getProduct()->getName());
        $this->assertSame('77', $items[0]->getProduct()->getId());
        $this->assertSame(3000, $items[0]->getProduct()->getPrice());
    }

    public function testFreeShippingHasNoDeliveryBreakdown(): void
    {
        $order = new \WC_Order();
        $order->line_items = [new \WC_Order_Item_Product(new \WC_Product(), 'Item', 1, 100.0, 0.0)];
        $order->total = 100.00;

        $shopCart = OrderManager::getShopCartFromOrder($order);

        $this->assertSame(0, $shopCart->getDeliveryCost());
        $this->assertNull($shopCart->getDeliveryNetCost());
        $this->assertNull($shopCart->getDeliveryTaxRate());
    }

    public function testNegativeOrderTotalIsRejected(): void
    {
        $order = new \WC_Order();
        $order->total = -1.0;

        $this->expectException(\InvalidArgumentException::class);

        OrderManager::getShopCartFromOrder($order);
    }

    /**
     * Order of 2 x 50.00 (after a coupon), a 15.00 fee and 23.00 shipping (18.70 + 4.30 tax): 138.00.
     */
    public static function createOrder(): \WC_Order
    {
        $order = new \WC_Order();
        $order->line_items = [new \WC_Order_Item_Product(new \WC_Product(), 'Order line name', 2, 90.90, 9.10)];
        $order->fee_items = [new \WC_Order_Item_Fee('Payment fee', 15.0)];
        $order->shipping_total = 18.70;
        $order->shipping_tax = 4.30;
        $order->total = 138.00;

        return $order;
    }
}
