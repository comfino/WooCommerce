<?php

namespace Comfino\Tests\View;

use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Tests\TestState;

/**
 * The plugin puts as little as possible into the storefront that a third-party script could use: the product widget
 * script comes only from the fixed ComfinoPay CDN host and only when there is a widget configuration to render, and
 * the checkout data carries no CSP nonce.
 */
class ThirdPartyScriptSurfaceTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/product/test/';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testWidgetScriptComesFromTheFixedCdnHost(): void
    {
        $this->assertSame('sdk.comfino.pl', wp_parse_url(ConfigManager::getProductWidgetScriptUrl(), PHP_URL_HOST));
        $this->assertSame('https', wp_parse_url(ConfigManager::getProductWidgetScriptUrl(), PHP_URL_SCHEME));

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_IS_SANDBOX', true);

        $this->assertSame('sdk.craty.pl', wp_parse_url(ConfigManager::getProductWidgetScriptUrl(), PHP_URL_HOST));
    }

    public function testWidgetScriptIsEnqueuedOnlyAfterANonEmptyConfigElement(): void
    {
        $method = new \ReflectionMethod(Main::class, 'renderProductWidget');
        $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $source = implode('', $lines);

        $emptyCheck = strpos($source, "if (\$configElement === '') {");
        $enqueue = strpos($source, "'comfino-product-widget',");

        $this->assertNotFalse($emptyCheck);
        $this->assertNotFalse($enqueue);
        $this->assertLessThan($enqueue, $emptyCheck);
        $this->assertSame(1, substr_count($source, 'wp_enqueue_script('));
        $this->assertNotContains('wp_add_inline_script', $source);
    }

    public function testCheckoutDataCarriesNoCspNonce(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (['/src/View/Block/PaymentGateway.php', '/src/Main.php', '/views/front/payment.php'] as $file) {
            $source = file_get_contents($root . $file);

            $this->assertNotContains('scriptNonce', $source, $file);
            $this->assertNotContains('comfino_csp_script_nonce', $source, $file);
        }
    }
}
