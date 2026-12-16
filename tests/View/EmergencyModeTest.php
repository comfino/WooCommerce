<?php

namespace Comfino\Tests\View;

use Comfino\Api\ApiService;
use Comfino\Main;
use Comfino\Tests\TestState;

/**
 * Checkout markup and local assets that keep ComfinoPay selectable when shoppers cannot load the ComfinoPay CDN
 * (classic checkout, order-pay and Blocks), and the report of a widget script that cannot be loaded.
 */
class EmergencyModeTest extends \PHPUnit_Framework_TestCase
{
    private const SHOP_URL = 'https://comfino-wc-store.test';

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/checkout/';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(self::getRoot());
        Main::setPluginFile(self::getRoot() . '/comfino-payment-gateway.php');

        TestState::reset();
        // Sets the route paths of the endpoint URLs.
        ApiService::registerEndpoints();
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testTemplateRendersEachConfigElementOnce(): void
    {
        $template = $this->read('/views/front/payment.php');

        $this->assertSame(1, substr_count($template, '<script type="application/json" id="comfino-checkout-config">'));
        $this->assertSame(1, substr_count($template, '<script type="application/json" id="comfino-emergency-config">'));
        $this->assertContains('Main::encodeCheckoutConfig($comfino_emergency_config)', $template);
    }

    public function testTemplateCarriesTheFlagInputAndTheNote(): void
    {
        $template = $this->read('/views/front/payment.php');

        $this->assertContains('name="comfino_sdk_unavailable" type="hidden" value=""', $template);
        $this->assertContains(
            "<p class=\"comfino-emergency-note\"><?php esc_html_e('The financing offer will be chosen after you go " .
            "to the ComfinoPay website.', 'comfino-payment-gateway'); ?></p>",
            $template
        );
    }

    public function testEmergencyConfigOfTheCheckout(): void
    {
        $config = Main::getEmergencyConfig(true, true);

        $this->assertTrue($config['checkout']);
        $this->assertTrue($config['sdkUnavailable']);
        $this->assertSame(self::SHOP_URL . '/wp-json/comfino/sdkstatus', $config['statusUrl']);
        $this->assertStringEndsWith('/comfino-payment-gateway/resources/img/comfino_logo.svg', $config['logoUrl']);
        $this->assertNotContains('//resources', $config['logoUrl']);
    }

    public function testEmergencyConfigOfTheProductPageHasNoLogo(): void
    {
        $config = Main::getEmergencyConfig(false, false);

        $this->assertFalse($config['checkout']);
        $this->assertFalse($config['sdkUnavailable']);
        $this->assertArrayNotHasKey('logoUrl', $config);
    }

    public function testProductPageElementNeverCarriesTheFlag(): void
    {
        $element = Main::renderEmergencyConfigElement(false);

        $this->assertStringStartsWith('<script type="application/json" id="comfino-emergency-config">', $element);
        $this->assertSame(
            [
                'checkout' => false,
                'sdkUnavailable' => false,
                'statusUrl' => self::SHOP_URL . '/wp-json/comfino/sdkstatus',
            ],
            json_decode(strip_tags($element), true)
        );
    }

    public function testEmergencyConfigCannotCloseTheScriptElement(): void
    {
        $json = Main::encodeCheckoutConfig(['statusUrl' => 'https://shop.test/</script><script>alert(1)</script>']);

        $this->assertNotContains('</script>', $json);
        $this->assertNotContains('<', $json);
    }

    public function testEmergencyAssetsAreEnqueuedInTheHead(): void
    {
        Main::enqueueEmergencyAssets(true);

        $script = $GLOBALS['comfino_test_enqueued']['script']['comfino-emergency'];

        $this->assertStringEndsWith('/resources/js/front/comfino-emergency.min.js', $script['src']);
        $this->assertSame([], $script['deps']);
        $this->assertFalse($script['in_footer']);
        $this->assertStringEndsWith(
            '/resources/css/front/comfino-emergency.css',
            $GLOBALS['comfino_test_enqueued']['style']['comfino-emergency']['src']
        );
    }

    public function testProductPageGetsNoStylesheet(): void
    {
        Main::enqueueEmergencyAssets(false);

        $this->assertArrayHasKey('comfino-emergency', $GLOBALS['comfino_test_enqueued']['script']);
        $this->assertArrayNotHasKey('style', $GLOBALS['comfino_test_enqueued']);
    }

    /**
     * Classic checkout and order-pay: the emergency script is a dependency of the CDN checkout script (printed before
     * it), and in the page head through wp_enqueue_scripts.
     */
    public function testClassicCheckoutEnqueuesTheEmergencyScriptBeforeTheCdnScript(): void
    {
        $source = $this->getMethodSource(Main::class, 'renderPaywallIframe');

        $emergency = strpos($source, 'self::enqueueEmergencyAssets(true);');
        $checkout = strpos($source, "'comfino-checkout',");

        $this->assertNotFalse($emergency);
        $this->assertNotFalse($checkout);
        $this->assertLessThan($checkout, $emergency);
        $this->assertRegExp(
            "/'comfino-checkout',\s*ConfigManager::getCheckoutScriptUrl\(\),\s*\['comfino-emergency'\]/",
            $source
        );
        $this->assertContains("'comfino_emergency_config' => \$emergencyConfig ?? null,", $source);
        $this->assertContains(
            "add_action('wp_enqueue_scripts', [self::class, 'enqueueCheckoutEmergencyAssets']);",
            $this->getMethodSource(Main::class, 'init')
        );
        $this->assertContains('is_checkout()', $this->getMethodSource(Main::class, 'enqueueCheckoutEmergencyAssets'));
    }

    /**
     * Blocks: comfino-emergency.js before the CDN script, comfino-blocks-emergency.js after it; both are payment method
     * script handles, so they load before the checkout block.
     */
    public function testBlocksCheckoutEnqueuesTheEmergencyScriptsAroundTheCdnScript(): void
    {
        $source = $this->getMethodSource(
            \Comfino\View\Block\PaymentGateway::class,
            'get_payment_method_script_handles'
        );

        $this->assertContains('Main::enqueueEmergencyAssets(true);', $source);
        $this->assertRegExp(
            "/'comfino-blocks',\s*ConfigManager::getBlocksCheckoutScriptUrl\(\),\s*\[[^\]]*'comfino-emergency'\]/",
            $source
        );
        $this->assertRegExp(
            "/'comfino-blocks-emergency',\s*" .
            "FrontendManager::getLocalScriptUrl\('comfino-blocks-emergency\.min\.js'\)," .
            "\s*\['wc-blocks-registry', 'wc-settings', 'wp-element', 'comfino-emergency', 'comfino-blocks'\]/",
            $source
        );
        $this->assertContains("\$scriptIds = ['comfino-blocks', 'comfino-blocks-emergency'];", $source);

        $data = $this->getMethodSource(\Comfino\View\Block\PaymentGateway::class, 'get_payment_method_data');

        $this->assertContains("'emergency' => Main::getEmergencyConfig(true, \$sdkUnavailable) + [", $data);
        $this->assertContains("'The financing offer will be chosen after you go to the ComfinoPay website.',", $data);
    }

    public function testProductWidgetReportsAScriptThatCannotBeLoaded(): void
    {
        $source = $this->getMethodSource(Main::class, 'renderProductWidget');

        $this->assertContains('echo self::renderEmergencyConfigElement(false);', $source);
        $this->assertContains('self::enqueueEmergencyAssets(false);', $source);
        $this->assertLessThan(
            strpos($source, "'comfino-product-widget',"),
            strpos($source, 'self::enqueueEmergencyAssets(false);')
        );

        $script = $this->read('/resources/js/front/comfino-emergency.js');

        $this->assertContains("const WIDGET_SCRIPT_ID = 'comfino-product-widget-js';", $script);
        $this->assertContains('reportFailure(ASSET_WIDGET_SCRIPT, \'load\');', $script);
    }

    public function testLocalAssetsExist(): void
    {
        foreach ([
            '/resources/js/front/comfino-emergency.js',
            '/resources/js/front/comfino-emergency.min.js',
            '/resources/js/front/comfino-blocks-emergency.js',
            '/resources/js/front/comfino-blocks-emergency.min.js',
            '/resources/css/front/comfino-emergency.css',
            '/resources/img/comfino_logo.svg',
        ] as $path) {
            $this->assertFileExists(self::getRoot() . $path);
        }
    }

    public function testLogoHasNoActiveContent(): void
    {
        $this->assertNotRegExp(
            '/<script|\son[a-z]+\s*=|javascript:|<foreignObject/i',
            $this->read('/resources/img/comfino_logo.svg')
        );
    }

    public function testStylesheetAppliesOnlyInEmergencyMode(): void
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $this->read('/resources/css/front/comfino-emergency.css'));

        preg_match_all('/([^{}]+)\{/', $css, $matches);

        $this->assertNotEmpty($matches[1]);

        foreach ($matches[1] as $selectorList) {
            foreach (explode(',', $selectorList) as $selector) {
                $selector = preg_replace('/\s+/', ' ', trim($selector));

                if ($selector === '.comfino-emergency-note') {
                    // Hidden by default.
                    continue;
                }

                $this->assertStringStartsWith('body.comfino-sdk-emergency ', $selector);
            }
        }
    }

    public function testScriptsTalkOnlyToTheShopAndUseNoVar(): void
    {
        $script = $this->read('/resources/js/front/comfino-emergency.js');

        $this->assertSame(1, substr_count($script, 'window.fetch(settings.statusUrl'));
        $this->assertSame(1, substr_count($script, "request.open('POST', settings.statusUrl"));
        $this->assertContains("credentials: 'same-origin'", $script);

        foreach ([
            '/resources/js/front/comfino-emergency.js',
            '/resources/js/front/comfino-emergency.min.js',
            '/resources/js/front/comfino-blocks-emergency.js',
            '/resources/js/front/comfino-blocks-emergency.min.js',
        ] as $path) {
            $source = $this->read($path);

            $this->assertNotContains('innerHTML', $source, $path);
            $this->assertNotContains('eval(', $source, $path);
            $this->assertNotRegExp('/\bvar\s/', $source, $path);
        }
    }

    public function testBlocksFallbackSendsTheFlag(): void
    {
        $script = $this->read('/resources/js/front/comfino-blocks-emergency.js');

        $this->assertContains("comfino_sdk_unavailable: '1'", $script);
        $this->assertContains('registry.getPaymentMethods()', $script);
        $this->assertContains('registry.registerPaymentMethod({', $script);
        $this->assertContains("new CustomEvent('comfino:emergency'", $script);
    }

    private static function getRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(self::getRoot() . $path);
    }

    private function getMethodSource(string $className, string $methodName): string
    {
        $method = new \ReflectionMethod($className, $methodName);
        $lines = file($method->getFileName());

        return implode(
            '',
            array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)
        );
    }
}
