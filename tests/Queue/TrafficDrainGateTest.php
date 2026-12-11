<?php

namespace Comfino\Tests\Queue;

use Comfino\Queue\TrafficDrainGate;

/**
 * An ordinary site request sends the waiting queue only when it is the first to look within the interval and requests
 * are waiting, and never lets a failure reach the page.
 */
class TrafficDrainGateTest extends \PHPUnit_Framework_TestCase
{
    public function testWaitingRequestsScheduleADrain()
    {
        $scheduled = 0;

        $gate = new TrafficDrainGate(
            static function () {
                return true;
            },
            static function () {
                return 2;
            },
            static function () use (&$scheduled) {
                ++$scheduled;
            }
        );

        $this->assertTrue($gate->run());
        $this->assertSame(1, $scheduled);
    }

    public function testEmptyQueueSchedulesNothing()
    {
        $scheduled = 0;

        $gate = new TrafficDrainGate(
            static function () {
                return true;
            },
            static function () {
                return 0;
            },
            static function () use (&$scheduled) {
                ++$scheduled;
            }
        );

        $this->assertFalse($gate->run());
        $this->assertSame(0, $scheduled);
    }

    public function testUnreadableQueueTableSchedulesNothing()
    {
        $scheduled = 0;

        $gate = new TrafficDrainGate(
            static function () {
                return true;
            },
            static function () {
                return null;
            },
            static function () use (&$scheduled) {
                ++$scheduled;
            }
        );

        $this->assertFalse($gate->run());
        $this->assertSame(0, $scheduled);
    }

    public function testLookWithinTheIntervalDoesNotTouchTheQueue()
    {
        $counted = 0;

        $gate = new TrafficDrainGate(
            static function () {
                return false;
            },
            static function () use (&$counted) {
                ++$counted;

                return 5;
            },
            function () {
                $this->fail('No drain expected.');
            }
        );

        $this->assertFalse($gate->run());
        $this->assertSame(0, $counted);
    }

    public function testOnlyTheFirstRequestOfTheIntervalLooks()
    {
        $lookedAt = null;
        $scheduled = 0;

        $gate = new TrafficDrainGate(
            static function () use (&$lookedAt) {
                if ($lookedAt !== null) {
                    return false;
                }

                $lookedAt = 1;

                return true;
            },
            static function () {
                return 1;
            },
            static function () use (&$scheduled) {
                ++$scheduled;
            }
        );

        $this->assertTrue($gate->run());
        $this->assertFalse($gate->run());
        $this->assertFalse($gate->run());
        $this->assertSame(1, $scheduled);
    }

    public function testFailureNeverReachesThePage()
    {
        $gate = new TrafficDrainGate(
            static function () {
                throw new \RuntimeException('Cache unavailable.');
            },
            static function () {
                return 1;
            },
            function () {
                $this->fail('No drain expected.');
            }
        );

        $this->assertFalse($gate->run());

        $gate = new TrafficDrainGate(
            static function () {
                return true;
            },
            static function () {
                throw new \RuntimeException('Table missing.');
            },
            function () {
                $this->fail('No drain expected.');
            }
        );

        $this->assertFalse($gate->run());
    }
}
