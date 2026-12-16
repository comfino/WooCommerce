<?php

namespace Comfino\Tests\Order;

use Comfino\Main;
use Comfino\PaymentGateway;
use Comfino\Tests\TestState;

/**
 * Amounts and financial figures posted by the browser (the SDK fills hidden inputs with them) never reach the
 * ComfinoPay order: the amount is the order total, and ComfinoPay calculates the rest.
 */
class ClientAmountIgnoredTest extends \PHPUnit_Framework_TestCase
{
    private const CLIENT_FIELDS = ['comfino_loan_amount', 'comfino_installment_amount', 'comfino_to_pay', 'comfino_rrso'];

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/checkout/';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();
    }

    public function tearDown(): void
    {
        foreach (self::CLIENT_FIELDS as $field) {
            unset($_POST[$field]);
        }

        TestState::reset();

        parent::tearDown();
    }

    public function testTamperedClientAmountsChangeNothingInTheOrderCart(): void
    {
        $_POST['comfino_loan_amount'] = '100';
        $_POST['comfino_installment_amount'] = '1';
        $_POST['comfino_to_pay'] = '1';
        $_POST['comfino_rrso'] = '0';

        $shopCart = PaymentGateway::getPaymentShopCart(OrderShopCartTest::createOrder(), new \WC_Cart());

        $this->assertSame(13800, $shopCart->getTotalValue());
        $this->assertSame(13800, $shopCart->getTotalAmount());
    }

    public function testNoPluginCodeReadsTheClientAmounts(): void
    {
        $root = dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src'));

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());

            foreach (self::CLIENT_FIELDS as $field) {
                $this->assertSame(
                    0,
                    preg_match('/\$_(POST|REQUEST|GET)\[\s*[\'"]' . $field . '[\'"]/', $source),
                    "$field read in " . $file->getPathname()
                );
            }
        }
    }
}
