<?php

namespace Comfino\Tests\Log;

use Comfino\Log\WooCommerceLogHandler;
use ComfinoExternal\Monolog\Logger;

class WooCommerceLogHandlerTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $GLOBALS['comfino_test_did_actions'] = ['woocommerce_loaded' => 1];
        $GLOBALS['comfino_test_wc_log'] = [];
        $GLOBALS['comfino_test_wc_log_cleared'] = [];
    }

    public function tearDown(): void
    {
        unset($GLOBALS['comfino_test_did_actions'], $GLOBALS['comfino_test_wc_log'], $GLOBALS['comfino_test_wc_log_cleared']);

        parent::tearDown();
    }

    public function testForwardsRecordWithLevelAndSource(): void
    {
        $logger = new Logger('test');
        $logger->pushHandler(new WooCommerceLogHandler(WooCommerceLogHandler::ERROR_SOURCE));

        $logger->error('[API][OrderCreation]: Connection refused', ['error_code' => '7']);
        $logger->debug('[PAYWALL]: Rendered');

        $this->assertCount(2, $GLOBALS['comfino_test_wc_log']);

        [$level, $message, $context] = $GLOBALS['comfino_test_wc_log'][0];

        $this->assertSame('error', $level);
        $this->assertSame('[API][OrderCreation]: Connection refused {"error_code":"7"}', $message);
        $this->assertSame(['source' => 'comfino-payment-gateway'], $context);
        $this->assertSame('debug', $GLOBALS['comfino_test_wc_log'][1][0]);
        $this->assertSame('[PAYWALL]: Rendered', $GLOBALS['comfino_test_wc_log'][1][1]);
    }

    public function testRunsAfterLoggerProcessors(): void
    {
        $logger = new Logger('test');
        $logger->pushHandler(new WooCommerceLogHandler(WooCommerceLogHandler::DEBUG_SOURCE));
        $logger->pushProcessor(static function (array $record): array {
            $record['message'] = str_replace('secret-key', '[REDACTED]', $record['message']);

            return $record;
        });

        $logger->debug('Api-Key: secret-key');

        $this->assertSame('Api-Key: [REDACTED]', $GLOBALS['comfino_test_wc_log'][0][1]);
        $this->assertSame(['source' => 'comfino-payment-gateway-debug'], $GLOBALS['comfino_test_wc_log'][0][2]);
    }

    public function testSkipsRecordsBeforeWooCommerceIsLoaded(): void
    {
        $GLOBALS['comfino_test_did_actions'] = [];

        $logger = new Logger('test');
        $logger->pushHandler(new WooCommerceLogHandler(WooCommerceLogHandler::ERROR_SOURCE));
        $logger->error('Early error');

        WooCommerceLogHandler::clear(WooCommerceLogHandler::ERROR_SOURCE);

        $this->assertSame([], $GLOBALS['comfino_test_wc_log']);
        $this->assertSame([], $GLOBALS['comfino_test_wc_log_cleared']);
    }

    public function testClearDeletesSourceEntries(): void
    {
        WooCommerceLogHandler::clear(WooCommerceLogHandler::DEBUG_SOURCE);

        $this->assertSame(['comfino-payment-gateway-debug'], $GLOBALS['comfino_test_wc_log_cleared']);
    }

    public function testRegisterAddsHandlerToBothChannelsOnce(): void
    {
        \Comfino\Common\Backend\Log\LoggerFactory::resetHandlerFactories();
        WooCommerceLogHandler::forgetRegistration();

        WooCommerceLogHandler::register();
        WooCommerceLogHandler::register();

        $factories = new \ReflectionProperty(\Comfino\Common\Backend\Log\LoggerFactory::class, 'handlerFactories');
        $factories->setAccessible(true);
        $registered = $factories->getValue();

        $this->assertCount(1, $registered, 'Registered once per request.');
        $this->assertInstanceOf(
            WooCommerceLogHandler::class,
            $registered[0](\Comfino\Common\Backend\Log\LoggerFactory::CHANNEL_ERROR)
        );
        $this->assertInstanceOf(
            WooCommerceLogHandler::class,
            $registered[0](\Comfino\Common\Backend\Log\LoggerFactory::CHANNEL_DEBUG)
        );
        $this->assertNull($registered[0]('other'));

        \Comfino\Common\Backend\Log\LoggerFactory::resetHandlerFactories();
        WooCommerceLogHandler::forgetRegistration();
    }
}
