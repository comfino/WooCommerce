<?php

namespace Comfino\Tests\Telemetry;

use Comfino\Main;
use Comfino\Queue\QueueBootstrap;
use Comfino\Telemetry\ShopEnvironmentReporter;
use Comfino\Tests\TestState;

/**
 * The environment report says whether WP-Cron is switched off, whether Action Scheduler is loaded and whether the
 * drain of the request queue is scheduled.
 */
class CronStatusMetaTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testDrainNotScheduled(): void
    {
        $status = $this->detectCronStatus();

        $this->assertFalse($status['queue_drain_scheduled']);
        $this->assertFalse($status['wp_cron_disabled']);
        $this->assertFalse($status['action_scheduler_available']);
    }

    public function testDrainScheduledInWpCron(): void
    {
        $GLOBALS['comfino_test_cron_events'][QueueBootstrap::DRAIN_HOOK] = time() + 300;

        $this->assertTrue($this->detectCronStatus()['queue_drain_scheduled']);
    }

    private function detectCronStatus(): array
    {
        $method = new \ReflectionMethod(ShopEnvironmentReporter::class, 'detectCronStatus');
        $method->setAccessible(true);

        return $method->invoke(null);
    }
}
