<?php

namespace Comfino\Tests\Api;

use Comfino\Api\ApiHealth;
use Comfino\Api\Exception\AccessDenied;
use Comfino\Api\Exception\AuthorizationError;
use Comfino\Api\Exception\ServiceUnavailable;
use Comfino\Common\Backend\Queue\QueueDrainResult;
use Comfino\Common\Exception\ConnectionTimeout;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Tests\TestState;

/**
 * The health record is the circuit breaker of the payment option: only failures a later attempt can fix open it, it
 * closes on success or after the open window, and the last drain result is kept for the diagnostics tab.
 */
class ApiHealthTest extends \PHPUnit_Framework_TestCase
{
    private const NOW = 1800000000;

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

    public function testThreeTransientFailuresOpenTheCircuit(): void
    {
        ApiHealth::recordFailure(new ConnectionTimeout('timeout'), self::NOW);
        ApiHealth::recordFailure(new ServiceUnavailable('down'), self::NOW + 1);

        $this->assertFalse(ApiHealth::isCircuitOpen(self::NOW + 2));

        ApiHealth::recordFailure(new ConnectionTimeout('timeout'), self::NOW + 2);

        $this->assertTrue(ApiHealth::isCircuitOpen(self::NOW + 3));
    }

    public function testCircuitClosesAfterTheOpenWindow(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            ApiHealth::recordFailure(new ServiceUnavailable('down'), self::NOW);
        }

        $this->assertTrue(ApiHealth::isCircuitOpen(self::NOW + ApiHealth::CIRCUIT_OPEN_SECONDS - 1));
        $this->assertFalse(ApiHealth::isCircuitOpen(self::NOW + ApiHealth::CIRCUIT_OPEN_SECONDS));
    }

    public function testSuccessClosesTheCircuit(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            ApiHealth::recordFailure(new ServiceUnavailable('down'), self::NOW);
        }

        ApiHealth::recordSuccess(self::NOW + 10);

        $this->assertFalse(ApiHealth::isCircuitOpen(self::NOW + 11));
        $this->assertSame(0, ApiHealth::getHealth()['consecutive_failures']);
        $this->assertSame(self::NOW + 10, ApiHealth::getHealth()['last_success']);
    }

    public function testConfigurationErrorsNeverOpenTheCircuit(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            ApiHealth::recordFailure(new AuthorizationError('401'), self::NOW);
            ApiHealth::recordFailure(new AccessDenied('403'), self::NOW);
            ApiHealth::recordFailure(new \RuntimeException('cart error'), self::NOW);
        }

        $this->assertFalse(ApiHealth::isCircuitOpen(self::NOW + 1));
        $this->assertSame(0, ApiHealth::getHealth()['consecutive_failures']);
    }

    public function testRecordIsStoredInAnOption(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            ApiHealth::recordFailure(new ConnectionTimeout('timeout'), self::NOW);
        }

        // Another request reads the stored record.
        ApiHealth::reset();

        $this->assertTrue(ApiHealth::isCircuitOpen(self::NOW + 1));
        $this->assertSame(3, get_option(ApiHealth::HEALTH_OPTION)['consecutive_failures']);
    }

    public function testClearDeletesTheStoredRecords(): void
    {
        ApiHealth::recordFailure(new ConnectionTimeout('timeout'), self::NOW);
        ApiHealth::recordDrain(new QueueDrainResult(1), self::NOW);

        ApiHealth::clear();

        $this->assertFalse(get_option(ApiHealth::HEALTH_OPTION));
        $this->assertFalse(get_option(ApiHealth::LAST_DRAIN_OPTION));
        $this->assertSame(0, ApiHealth::getHealth()['consecutive_failures']);
    }

    public function testSuccessWritesAreThrottledWhileHealthy(): void
    {
        ApiHealth::recordSuccess(self::NOW);
        ApiHealth::recordSuccess(self::NOW + 30);

        $this->assertSame(self::NOW, ApiHealth::getHealth()['last_success']);

        ApiHealth::recordSuccess(self::NOW + 61);

        $this->assertSame(self::NOW + 61, ApiHealth::getHealth()['last_success']);
    }

    public function testDrainResultKeepsPausesWithReason(): void
    {
        ApiHealth::recordDrain(
            new QueueDrainResult(1, 0, 2, 3, false, false, [null], 4, ['' => 'credentials_rejected']),
            self::NOW
        );

        $lastDrain = ApiHealth::getLastDrain();

        $this->assertSame(self::NOW, $lastDrain['at']);
        $this->assertSame(1, $lastDrain['processed']);
        $this->assertSame(2, $lastDrain['requeued']);
        $this->assertSame(4, $lastDrain['not_due']);
        $this->assertSame([['tenant' => '', 'reason' => 'credentials_rejected']], $lastDrain['paused_tenants']);
        $this->assertSame(self::NOW, ApiHealth::getHealth()['last_success']);
    }

    public function testSkippedDrainIsNotRecorded(): void
    {
        ApiHealth::recordDrain(QueueDrainResult::skipped(3), self::NOW);

        $this->assertNull(ApiHealth::getLastDrain());
    }

    public function testOpenCircuitWithdrawsThePaymentOption(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_ENABLED', true);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', 'TEST_API_KEY_0123456789');

        $this->assertTrue(Main::paymentIsAvailable(null));

        for ($i = 0; $i < 3; ++$i) {
            ApiHealth::recordFailure(new ServiceUnavailable('down'));
        }

        $this->assertFalse(Main::paymentIsAvailable(null));

        ApiHealth::recordSuccess();

        $this->assertTrue(Main::paymentIsAvailable(null));
    }
}
