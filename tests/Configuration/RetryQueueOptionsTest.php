<?php

namespace Comfino\Tests\Configuration;

use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Tests\TestState;

/**
 * The 8 request queue options are local only (never remotely writable), hidden from the settings form, have their
 * defaults, and are clamped on read.
 */
class RetryQueueOptionsTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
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

    public function testQueueOptionsAreNotRemotelyWritable(): void
    {
        $this->assertCount(8, ConfigManager::RETRY_QUEUE_CONFIG_OPTIONS);
        $this->assertSame(
            [],
            array_intersect(ConfigManager::RETRY_QUEUE_CONFIG_OPTIONS, ConfigManager::ACCESSIBLE_CONFIG_OPTIONS)
        );
        $this->assertCount(44, ConfigManager::ACCESSIBLE_CONFIG_OPTIONS);
    }

    public function testDefaults(): void
    {
        $this->assertTrue(ConfigManager::isRetryQueueEnabled());
        $this->assertSame(
            ['max_attempts' => 10, 'batch_size' => 20, 'cooldown' => 300, 'base_delay' => 60, 'max_delay' => 3600],
            ConfigManager::getRetryQueueOptions()
        );
        $this->assertSame([1, 2, 1], ConfigManager::getQueueTransportOptions());
    }

    public function testValuesAreClampedOnRead(): void
    {
        $config = ConfigManager::getInstance();
        $config->setConfigurationValue('COMFINO_RETRY_QUEUE_MAX_ATTEMPTS', 0);
        $config->setConfigurationValue('COMFINO_RETRY_QUEUE_BATCH_SIZE', 100000);
        $config->setConfigurationValue('COMFINO_RETRY_QUEUE_COOLDOWN', -5);
        $config->setConfigurationValue('COMFINO_RETRY_QUEUE_BASE_DELAY', 600);
        $config->setConfigurationValue('COMFINO_RETRY_QUEUE_MAX_DELAY', 30);
        $config->setConfigurationValue('COMFINO_API_QUEUE_CONNECT_TIMEOUT', 60);
        $config->setConfigurationValue('COMFINO_API_QUEUE_TIMEOUT', 1);

        $this->assertSame(
            ['max_attempts' => 1, 'batch_size' => 100, 'cooldown' => 0, 'base_delay' => 600, 'max_delay' => 600],
            ConfigManager::getRetryQueueOptions()
        );
        // One attempt, transfer timeout above the connect timeout.
        $this->assertSame([5, 6, 1], ConfigManager::getQueueTransportOptions());
    }

    public function testQueueCanBeSwitchedOff(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED', false);

        $this->assertFalse(ConfigManager::isRetryQueueEnabled());
    }
}
