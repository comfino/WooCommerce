<?php

namespace Comfino\Tests\Api;

use Comfino\Main;

/**
 * Error and log messages name the page by its path only: the order-pay URL carries the order key (guest access to the
 * order), which must not reach the debug log that ComfinoPay support can read remotely.
 */
class ErrorPrefixHasNoQueryTest extends \PHPUnit_Framework_TestCase
{
    public function tearDown(): void
    {
        $_SERVER['REQUEST_URI'] = '/test';

        parent::tearDown();
    }

    public function testCurrentPathHasNoQuery(): void
    {
        $_SERVER['REQUEST_URI'] = '/checkout/order-pay/501/?pay_for_order=true&key=wc_order_abc123';

        $path = Main::getCurrentPath();

        $this->assertSame('/checkout/order-pay/501/', $path);
        $this->assertNotContains('key=', $path);
        $this->assertNotContains('wc_order_', $path);
    }

    public function testNoErrorMessageEmbedsTheFullRequestUrl(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));
        $prefixes = 0;

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());

            $this->assertNotContains('on page "\' . Main::getCurrentUrl()', $source, $file->getPathname());

            $prefixes += substr_count($source, 'on page "\' . Main::getCurrentPath()');
        }

        $this->assertGreaterThan(0, $prefixes);
    }
}
