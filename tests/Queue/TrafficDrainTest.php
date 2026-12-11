<?php

namespace Comfino\Tests\Queue;

use Comfino\Common\Backend\Queue\QueuedRequest;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Queue\QueueBootstrap;
use Comfino\Tests\Stub\InMemoryQueueStorage;
use Comfino\Tests\TestState;

/**
 * An ordinary site request schedules a drain at its end when requests are waiting and the shop is configured, looks at
 * the queue once per interval, and leaves WP-Cron requests to the scheduled drain.
 */
class TrafficDrainTest extends \PHPUnit_Framework_TestCase
{
    /** @var InMemoryQueueStorage */
    private $storage;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();

        $this->storage = new InMemoryQueueStorage();
        QueueBootstrap::setStorage($this->storage);

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', 'TEST_API_KEY_0123456789');
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testWaitingRequestSchedulesADrainAndStartsTheInterval(): void
    {
        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));

        QueueBootstrap::scheduleTrafficDrain();

        $this->assertTrue($this->isDrainScheduled());
        $this->assertNotFalse(get_transient(QueueBootstrap::TRAFFIC_LOOK_TRANSIENT));
    }

    public function testEmptyQueueSchedulesNothing(): void
    {
        QueueBootstrap::scheduleTrafficDrain();

        $this->assertFalse($this->isDrainScheduled());
    }

    public function testLookWithinTheIntervalSchedulesNothing(): void
    {
        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));
        set_transient(QueueBootstrap::TRAFFIC_LOOK_TRANSIENT, 1, QueueBootstrap::TRAFFIC_LOOK_INTERVAL);

        QueueBootstrap::scheduleTrafficDrain();

        $this->assertFalse($this->isDrainScheduled());
    }

    public function testCronRequestSchedulesNothing(): void
    {
        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));
        $GLOBALS['comfino_test_doing_cron'] = true;

        QueueBootstrap::scheduleTrafficDrain();

        $this->assertFalse($this->isDrainScheduled());
        $this->assertFalse(get_transient(QueueBootstrap::TRAFFIC_LOOK_TRANSIENT));
    }

    public function testShopWithoutApiKeySchedulesNothing(): void
    {
        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', '');

        QueueBootstrap::scheduleTrafficDrain();

        $this->assertFalse($this->isDrainScheduled());
        $this->assertFalse(get_transient(QueueBootstrap::TRAFFIC_LOOK_TRANSIENT));
    }

    public function testQueueSwitchedOffSchedulesNothing(): void
    {
        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED', false);

        QueueBootstrap::scheduleTrafficDrain();

        $this->assertFalse($this->isDrainScheduled());
    }

    private function isDrainScheduled(): bool
    {
        $property = new \ReflectionProperty(QueueBootstrap::class, 'drainScheduled');
        $property->setAccessible(true);

        return (bool) $property->getValue();
    }
}
