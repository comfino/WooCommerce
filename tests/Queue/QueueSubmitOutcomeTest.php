<?php

namespace Comfino\Tests\Queue;

use Comfino\Api\ApiClient;
use Comfino\Api\ApiHealth;
use Comfino\Api\Exception\AccessDenied;
use Comfino\Api\Exception\AuthorizationError;
use Comfino\Api\Exception\Conflict;
use Comfino\Api\Exception\NotFound;
use Comfino\Api\Exception\RequestValidationError;
use Comfino\Api\Exception\ServiceUnavailable;
use Comfino\Common\Backend\Clock\ClockInterface;
use Comfino\Common\Backend\Factory\OutboundRequestQueueFactory;
use Comfino\Common\Backend\Queue\DeadLetterReporterInterface;
use Comfino\Common\Backend\Queue\OutboundRequestQueue;
use Comfino\Common\Backend\Queue\QueuedRequest;
use Comfino\Common\Backend\Queue\RetryableOperationHandlerInterface;
use Comfino\Common\Backend\Queue\SubmitResult;
use Comfino\Common\Backend\Queue\TenantPauseReporterInterface;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Order\ShopStatusManager;
use Comfino\Queue\CancelOrderHandler;
use Comfino\Queue\DeadLetterReporter;
use Comfino\Queue\QueueBootstrap;
use Comfino\Queue\QueueLogger;
use Comfino\Queue\TenantPauseReporter;
use Comfino\Tests\Stub\InMemoryQueueStorage;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;

/**
 * What happens to an order cancellation for each kind of API answer, and how the queue's reporters and logger record
 * it: already done at ComfinoPay (404/409), refused as invalid (other 4xx), credentials refused (401/403) or a
 * temporary failure. Also the cancel call site: the redundant-cancel guard stays in front of submit(), a storage
 * failure falls back to the direct cancellation, and each outcome gets its order note.
 */
class QueueSubmitOutcomeTest extends \PHPUnit_Framework_TestCase
{
    /** @var InMemoryQueueStorage */
    private $storage;
    /** @var ScriptedCancelHandler */
    private $handler;
    /** @var RecordingDeadLetters */
    private $deadLetters;
    /** @var RecordingPauses */
    private $pauses;
    /** @var MovableClock */
    private $clock;
    /** @var OutboundRequestQueue */
    private $queue;
    /** @var StubApiClient */
    private $apiClient;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();

        $this->apiClient = new StubApiClient();
        TestState::setApiClient($this->apiClient);

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_ENABLED', true);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', 'TEST_API_KEY_0123456789');

        $GLOBALS['comfino_test_order_notes'] = [];

        $this->storage = new InMemoryQueueStorage();
        $this->handler = new ScriptedCancelHandler();
        $this->deadLetters = new RecordingDeadLetters();
        $this->pauses = new RecordingPauses();
        $this->clock = new MovableClock(1800000000);

        // As QueueBootstrap::getOutboundQueue() builds it: default classifier, one failure pauses the queue.
        $this->queue = (new OutboundRequestQueueFactory())->create(
            $this->storage,
            [CancelOrderHandler::OPERATION_TYPE => $this->handler],
            null,
            $this->deadLetters,
            $this->clock,
            null,
            10,
            null,
            60,
            3600,
            1,
            $this->pauses
        );
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    /**
     * @dataProvider alreadyDoneProvider
     */
    public function testInlineNotFoundOrConflictCompletesTheCancellation(\Throwable $error): void
    {
        $this->handler->errors = [$error];

        $this->assertSame(SubmitResult::SENT_IMMEDIATELY, $this->submit());
        $this->assertSame([], $this->storage->rows);
        $this->assertSame([], $this->deadLetters->reports);
    }

    public function alreadyDoneProvider(): array
    {
        return [
            '404' => [new NotFound('Order not found.', 404)],
            '409' => [new Conflict('Order already cancelled.', 409)],
        ];
    }

    public function testInlineInvalidRequestIsDroppedAndReportedOnce(): void
    {
        $this->handler->errors = [new RequestValidationError('Invalid order ID.', 400)];

        $this->assertSame(SubmitResult::DROPPED_PERMANENT, $this->submit());
        $this->assertSame([], $this->storage->rows);
        $this->assertCount(1, $this->deadLetters->reports);
        $this->assertSame(['orderId' => '123', 'wcOrderId' => 123], $this->deadLetters->reports[0]['payload']);
    }

    /**
     * @dataProvider queuedProvider
     */
    public function testInlineCredentialOrTemporaryFailureIsQueued(\Throwable $error): void
    {
        $this->handler->errors = [$error];

        $this->assertSame(SubmitResult::QUEUED, $this->submit());
        $this->assertCount(1, $this->storage->rows);
        $this->assertSame(1, $this->storage->rows[1]->attempts);
        $this->assertNull($this->storage->rows[1]->tenantKey, 'WooCommerce rows carry no tenant key.');
        $this->assertGreaterThan($this->clock->now, $this->storage->rows[1]->availableAt, 'Retried with a backoff.');
        $this->assertSame([], $this->deadLetters->reports);
        $this->assertSame([], $this->pauses->reports, 'A pause is decided by a drain, not by the inline attempt.');
    }

    public function queuedProvider(): array
    {
        return [
            '401' => [new AuthorizationError('Invalid API key.', 401)],
            '403' => [new AccessDenied('Access denied.', 403)],
            '503' => [new ServiceUnavailable('Down.', 503)],
        ];
    }

    /**
     * @dataProvider credentialsProvider
     */
    public function testDrainPausesOnRefusedCredentialsWithoutUsingAnAttempt(\Throwable $error): void
    {
        $this->handler->errors = [new ServiceUnavailable('Down.', 503), $error];
        $this->submit();
        $this->clock->now += 7200;

        $result = $this->queue->process(10);

        $this->assertSame([null], $result->pausedTenants);
        $this->assertSame(TenantPauseReporterInterface::REASON_CREDENTIALS_REJECTED, $result->getPauseReason(null));
        // A refused key is a setup problem, not a failed attempt.
        $this->assertSame(1, $this->storage->rows[1]->attempts);
        $this->assertCount(1, $this->pauses->reports);
        $this->assertSame(
            TenantPauseReporterInterface::REASON_CREDENTIALS_REJECTED,
            $this->pauses->reports[0]['reason']
        );
        $this->assertSame([], $this->deadLetters->reports);

        // The admin notice reads the reason from the recorded drain.
        ApiHealth::recordDrain($result, $this->clock->now);

        $this->assertSame(
            [['tenant' => '', 'reason' => TenantPauseReporterInterface::REASON_CREDENTIALS_REJECTED]],
            ApiHealth::getLastDrain()['paused_tenants']
        );
    }

    public function credentialsProvider(): array
    {
        return [
            '401' => [new AuthorizationError('Invalid API key.', 401)],
            '403' => [new AccessDenied('Access denied.', 403)],
        ];
    }

    public function testDrainCompletesACancellationAlreadyDoneAtComfinoPay(): void
    {
        $this->handler->errors = [new ServiceUnavailable('Down.', 503), new NotFound('Order not found.', 404)];
        $this->submit();
        $this->clock->now += 7200;

        $result = $this->queue->process(10);

        $this->assertSame(1, $result->processed);
        $this->assertSame([], $this->storage->rows);
        $this->assertSame([], $this->deadLetters->reports);
    }

    public function testDrainDropsAndReportsAnInvalidCancellation(): void
    {
        $this->handler->errors = [new ServiceUnavailable('Down.', 503), new RequestValidationError('Invalid.', 400)];
        $this->submit();
        $this->clock->now += 7200;

        $result = $this->queue->process(10);

        $this->assertSame(1, $result->deadLettered);
        $this->assertSame([], $this->storage->rows);
        $this->assertCount(1, $this->deadLetters->reports);
    }

    /**
     * A request given up after its last attempt says nothing about whether ComfinoPay answers now, so its report must
     * not count toward the circuit that withdraws the payment option.
     */
    public function testDeadLetterReportDoesNotCountTowardTheCircuit(): void
    {
        $error = new ServiceUnavailable('Down.', 503);

        ApiClient::reportApiError('Order cancellation given up (ComfinoPay API)', $error);

        $this->assertSame(0, ApiHealth::getHealth()['consecutive_failures']);

        // The same failure on a live call does count.
        ApiClient::processApiError('Order cancellation (ComfinoPay API)', $error);

        $this->assertSame(1, ApiHealth::getHealth()['consecutive_failures']);

        $reporter = file_get_contents(__DIR__ . '/../../src/Queue/DeadLetterReporter.php');

        $this->assertContains('ApiClient::reportApiError(', $reporter);
        $this->assertNotContains('processApiError', $reporter);
    }

    public function testReportersNeverThrowAndLeaveTheHealthRecordAlone(): void
    {
        $request = QueuedRequest::create('cancel_order', ['orderId' => '123', 'wcOrderId' => 123], time());

        (new DeadLetterReporter())->report($request, new ServiceUnavailable('Down.', 503));
        (new TenantPauseReporter())->reportPaused(
            null,
            $request,
            new AuthorizationError('Invalid API key.', 401),
            TenantPauseReporterInterface::REASON_CREDENTIALS_REJECTED
        );

        $this->assertSame(0, ApiHealth::getHealth()['consecutive_failures']);
        // Pause reasons come from the drain result, not from the reporter.
        $this->assertNull(ApiHealth::getLastDrain());
    }

    public function testQueueLogRedactsAndCapsTheErrorText(): void
    {
        $context = QueueLogger::sanitizeContext([
            'operationType' => 'cancel_order',
            'payload' => ['orderId' => '123', 'wcOrderId' => 123],
            'error' => 'RequestValidationError: Customer jan.kowalski@example.com, phone +48 600 700 800. ' .
                str_repeat('x', 1000),
        ]);

        $this->assertNotContains('jan.kowalski@example.com', $context['error']);
        $this->assertNotContains('600 700 800', $context['error']);
        $this->assertLessThanOrEqual(512, strlen($context['error']));
        $this->assertSame(['orderId' => '123', 'wcOrderId' => 123], $context['payload']);
        $this->assertSame(['error' => null], QueueLogger::sanitizeContext(['error' => null]));
    }

    public function testShopCancellationGoesThroughTheQueue(): void
    {
        QueueBootstrap::setStorage($this->storage);

        $order = new \WC_Order();

        ShopStatusManager::orderStatusUpdateEventHandler($order, 'processing', 'cancelled');

        $this->assertSame(['123'], $this->apiClient->cancelledOrderIds, 'Sent at once with the queue client.');
        $this->assertSame([], $this->storage->rows);
        $this->assertSame(['Order cancellation sent to ComfinoPay.'], $order->notes);
    }

    public function testShopCancellationThatFailsIsQueuedWithItsOwnNote(): void
    {
        QueueBootstrap::setStorage($this->storage);
        $GLOBALS['comfino_test_did_actions'] = ['init' => 1];

        $this->apiClient->cancelOrderException = new ServiceUnavailable('Down.', 503);
        $order = new \WC_Order();

        ShopStatusManager::orderStatusUpdateEventHandler($order, 'processing', 'cancelled');

        unset($GLOBALS['comfino_test_did_actions']);

        $this->assertCount(1, $this->storage->rows);
        $this->assertSame(['orderId' => '123', 'wcOrderId' => 123], array_values($this->storage->rows)[0]->payload);
        $this->assertSame(['Order cancellation will be sent to ComfinoPay again automatically.'], $order->notes);
        // A queued cancellation needs a drain: the recurring event is scheduled (WP-Cron without Action Scheduler).
        $this->assertArrayHasKey(QueueBootstrap::DRAIN_HOOK, $GLOBALS['comfino_test_cron_events'] ?? []);
    }

    public function testStorageFailureFallsBackToTheDirectCancellation(): void
    {
        $this->storage->failOnEnqueue = true;
        QueueBootstrap::setStorage($this->storage);

        $this->apiClient->cancelOrderException = new ServiceUnavailable('Down.', 503);
        $order = new \WC_Order();

        ShopStatusManager::orderStatusUpdateEventHandler($order, 'processing', 'cancelled');

        // The inline attempt, then the direct cancellation: the status change itself never breaks.
        $this->assertSame(2, $this->apiClient->getCallCount('cancelOrder'));
        $this->assertSame(['Order cancellation could not be sent to ComfinoPay.'], $order->notes);
    }

    public function testQueueOffSendsTheCancellationDirectly(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED', false);
        QueueBootstrap::setStorage($this->storage);

        $this->assertNull(QueueBootstrap::submitCancellation('123', 123));

        $order = new \WC_Order();

        ShopStatusManager::orderStatusUpdateEventHandler($order, 'processing', 'cancelled');

        $this->assertSame(1, $this->apiClient->getCallCount('cancelOrder'));
        $this->assertSame([], $this->storage->rows);
    }

    public function testSuppressedCancellationIsNeverQueued(): void
    {
        QueueBootstrap::setStorage($this->storage);
        $GLOBALS['comfino_test_order_notes'] = [
            (object) ['added_by' => 'system', 'content' => 'ComfinoPay status: REJECTED'],
        ];

        $order = new \WC_Order();

        ShopStatusManager::orderStatusUpdateEventHandler($order, 'processing', 'cancelled');

        $this->assertSame(0, $this->apiClient->getCallCount('cancelOrder'));
        $this->assertSame([], $this->storage->rows);
        $this->assertSame([], $order->notes);

        $source = file_get_contents(__DIR__ . '/../../src/Order/ShopStatusManager.php');

        $this->assertLessThan(
            strpos($source, 'QueueBootstrap::submitCancellation('),
            strpos($source, 'self::getCancelSuppressionReason($order)'),
            'The guard stays in front of submit().'
        );
    }

    private function submit(): string
    {
        return $this->queue->submit(CancelOrderHandler::OPERATION_TYPE, ['orderId' => '123', 'wcOrderId' => 123]);
    }
}

class MovableClock implements ClockInterface
{
    /** @var int */
    public $now;

    public function __construct(int $now)
    {
        $this->now = $now;
    }

    public function now(): int
    {
        return $this->now;
    }
}

class ScriptedCancelHandler implements RetryableOperationHandlerInterface
{
    /** @var \Throwable[] Failures thrown by the next calls, in order; a call with none left succeeds */
    public $errors = [];

    public function execute($payload): void
    {
        if (($error = array_shift($this->errors)) !== null) {
            throw $error;
        }
    }
}

class RecordingDeadLetters implements DeadLetterReporterInterface
{
    /** @var array<int, array{payload: array, error: \Throwable}> */
    public $reports = [];

    public function report($request, $error): void
    {
        $this->reports[] = ['payload' => $request->payload, 'error' => $error];
    }
}

class RecordingPauses implements TenantPauseReporterInterface
{
    /** @var array<int, array{tenantKey: string|null, reason: string}> */
    public $reports = [];

    public function reportPaused($tenantKey, $request, $error, $reason): void
    {
        $this->reports[] = ['tenantKey' => $tenantKey, 'reason' => $reason];
    }
}
