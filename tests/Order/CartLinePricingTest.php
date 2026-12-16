<?php

namespace Comfino\Tests\Order;

use Comfino\Order\OrderManager;
use Comfino\View\PaywallCartSerializer;

/**
 * Items sent to ComfinoPay are priced from the cart line (after coupons and price filters), not from the product's
 * list price, so the item list explains the total. Only fees and rounding are left to the library's balancing item.
 */
class CartLinePricingTest extends \PHPUnit_Framework_TestCase
{
    public function testLinePricesArePerUnitInMinorUnits(): void
    {
        $this->assertSame([4400, 4000, 400], OrderManager::getLinePrices(['line_total' => 80.0, 'line_tax' => 8.0, 'quantity' => 2]));
        $this->assertSame([1000, 1000, 0], OrderManager::getLinePrices(['line_total' => '10.00', 'line_tax' => 0, 'quantity' => 1]));
    }

    public function testLinePricesOfAnUnevenLineStayWithinRounding(): void
    {
        // 100.00 gross for 3 units: 33.33 each, 1 minor unit short of the line in total (left to the balancing item).
        [$gross, $net, $tax] = OrderManager::getLinePrices(['line_total' => 81.30, 'line_tax' => 18.70, 'quantity' => 3]);

        $this->assertSame(3333, $gross);
        $this->assertSame($gross - $net, $tax);
        $this->assertLessThanOrEqual(1, abs(10000 - $gross * 3));
    }

    public function testLineWithoutUsableValuesFallsBackToProductPrice(): void
    {
        $this->assertNull(OrderManager::getLinePrices(['line_total' => 10.0, 'line_tax' => 1.0, 'quantity' => 0]));
        $this->assertNull(OrderManager::getLinePrices(['line_tax' => 1.0, 'quantity' => 1]));
        $this->assertNull(OrderManager::getLinePrices(['line_total' => 'abc', 'quantity' => 1]));
        $this->assertNull(OrderManager::getLinePrices([]));

        // The bootstrap cart has no line values: the product price is used (wc_get_price_including_tax() stub: 100.00).
        $shopCart = OrderManager::getShopCart(new \WC_Cart());

        $this->assertSame(10000, $shopCart->getCartItems()[0]->getProduct()->getPrice());
    }

    public function testCouponDiscountedLineIsPricedFromTheLine(): void
    {
        // List price 100.00 gross; a 10% coupon makes the line 2 x 90.00 gross (81.82 net + 8.18 tax each).
        $shopCart = OrderManager::getShopCart($this->createCart(
            [['data' => new \WC_Product(), 'quantity' => 2, 'line_total' => 163.64, 'line_tax' => 16.36]],
            192.00
        ));

        $product = $shopCart->getCartItems()[0]->getProduct();

        $this->assertSame(9000, $product->getPrice());
        $this->assertSame(8182, $product->getNetPrice());
        $this->assertSame(818, $product->getTaxValue());
        $this->assertSame(10, $product->getTaxRate(), 'The tax rate keeps coming from the tax class.');
        $this->assertSame(16364, $shopCart->getTotalNetValue());
        $this->assertSame(1636, $shopCart->getTotalTaxValue());
    }

    public function testVariationIsPricedFromItsLine(): void
    {
        // A per-line price filter (dynamic pricing) set the variation to 55.00 gross.
        $shopCart = OrderManager::getShopCart($this->createCart(
            [['data' => new \WC_Product_Variation(), 'quantity' => 1, 'line_total' => 50.0, 'line_tax' => 5.0]],
            67.00
        ));

        $this->assertSame(5500, $shopCart->getCartItems()[0]->getProduct()->getPrice());
    }

    public function testSerializedCartHasNoCorrectionItemWhenTheLinesExplainTheTotal(): void
    {
        // 2 x 44.00 + delivery 12.00 (10.00 + 2.00 tax) = 100.00.
        $cart = PaywallCartSerializer::toArray(OrderManager::getShopCart($this->createCart(
            [['data' => new \WC_Product(), 'quantity' => 2, 'line_total' => 80.0, 'line_tax' => 8.0]],
            100.00
        )));

        $this->assertCount(1, $cart['products']);
        $this->assertSame(4400, $cart['products'][0]['price']);
        $this->assertSame([], $this->getCorrectionItems($cart));
    }

    public function testFeeIsCarriedByOneCorrectionItem(): void
    {
        // The same cart with a 5.00 fee: the fee is only in the cart total.
        $cart = PaywallCartSerializer::toArray(OrderManager::getShopCart($this->createCart(
            [['data' => new \WC_Product(), 'quantity' => 2, 'line_total' => 80.0, 'line_tax' => 8.0]],
            105.00
        )));

        $corrections = $this->getCorrectionItems($cart);

        $this->assertCount(1, $corrections);
        $this->assertSame('Korekta', $corrections[0]['name']);
        $this->assertSame(500, $corrections[0]['price']);
    }

    /**
     * @param array[] $items
     */
    private function createCart(array $items, float $total): \WC_Cart
    {
        return new class($items, $total) extends \WC_Cart {
            private $items;
            private $total;

            public function __construct(array $items, float $total)
            {
                $this->items = $items;
                $this->total = $total;
            }

            public function get_total($context = 'view'): float
            {
                return $this->total;
            }

            public function get_cart(): array
            {
                return $this->items;
            }
        };
    }

    private function getCorrectionItems(array $cart): array
    {
        return array_values(array_filter($cart['products'], static function (array $product): bool {
            return in_array($product['name'], ['Rabat', 'Korekta'], true);
        }));
    }
}
