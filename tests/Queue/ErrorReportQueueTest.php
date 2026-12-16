<?php

namespace Comfino\Tests\Queue;

use Comfino\Api\ApiHealth;
use Comfino\Api\Serializer\Json;
use Comfino\Common\Backend\Factory\OutboundRequestQueueFactory;
use Comfino\Common\Backend\Queue\OutboundRequestQueue;
use Comfino\Common\Backend\Queue\QueueDrainResult;
use Comfino\Common\Backend\Queue\QueuedRequest;
use Comfino\Common\Backend\Queue\ReportErrorHandler;
use Comfino\Configuration\ConfigManager;
use Comfino\ErrorLogger;
use Comfino\Extended\Api\Client;
use Comfino\Extended\Api\Dto\Plugin\ErrorCategory;
use Comfino\Extended\Api\Dto\Plugin\ErrorSeverity;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\Extended\Api\Dto\Plugin\ShopPluginError;
use Comfino\Main;
use Comfino\Queue\CancelOrderHandler;
use Comfino\Queue\ErrorReportQueueStorage;
use Comfino\Queue\QueueBootstrap;
use Comfino\Queue\QueueDiagnostics;
use Comfino\Tests\Stub\InMemoryQueueStorage;
use Comfino\Tests\Stub\WpdbDouble;
use Comfino\Tests\TestState;

/**
 * Error reports go through the request queue: stored without ever failing the reporting request, at most 200 waiting,
 * sent by the drains of the main queue with the report handler (occurred_at kept), never reported again when given up.
 */
class ErrorReportQueueTest extends \PHPUnit_Framework_TestCase
{
    /** @var InMemoryQueueStorage */
    private $storage;
    /** @var int */
    private $drainsScheduled;
    /** @var mixed */
    private $originalWpdb;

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
        $this->drainsScheduled = 0;
        $this->originalWpdb = $GLOBALS['wpdb'] ?? null;
    }

    public function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->originalWpdb;

        TestState::reset();

        parent::tearDown();
    }

    public function testStoredReportSchedulesADrain(): void
    {
        $this->createDecorator(0)->enqueue($this->createReportRequest());

        $this->assertCount(1, $this->storage->rows);
        $this->assertSame(1, $this->drainsScheduled);
    }

    public function testReportOverTheLimitIsNotStored(): void
    {
        $this->createDecorator(ErrorReportQueueStorage::MAX_PENDING_REPORTS)->enqueue($this->createReportRequest());

        $this->assertSame([], $this->storage->rows);
        $this->assertSame(0, $this->drainsScheduled);
    }

    public function testUnreadableQueueTableStoresNothing(): void
    {
        $this->createDecorator(null)->enqueue($this->createReportRequest());

        $this->assertSame([], $this->storage->rows);
        $this->assertSame(0, $this->drainsScheduled);
    }

    public function testStorageFailureNeverReachesTheReportingRequest(): void
    {
        $this->storage->failOnEnqueue = true;

        $this->createDecorator(0)->enqueue($this->createReportRequest());

        $countFails = new ErrorReportQueueStorage(
            $this->storage,
            static function () {
                throw new \RuntimeException('Table missing.');
            },
            function () {
                ++$this->drainsScheduled;
            }
        );
        $countFails->enqueue($this->createReportRequest());

        $this->assertSame([], $this->storage->rows);
        $this->assertSame(0, $this->drainsScheduled);
    }

    public function testQueuedReportIsSentByTheReportHandler(): void
    {
        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->setMethods(['sendLoggedError'])
            ->getMock();

        $sent = [];
        $client->expects($this->once())
            ->method('sendLoggedError')
            ->willReturnCallback(function (ShopPluginError $error) use (&$sent) {
                $sent[] = $error;
            });

        $queue = (new OutboundRequestQueueFactory())->create(
            $this->createDecorator(0),
            [ReportErrorHandler::OPERATION_TYPE => new ReportErrorHandler($client)]
        );

        $queue->enqueue(
            ReportErrorHandler::OPERATION_TYPE,
            ReportErrorHandler::toQueuePayload($this->createShopPluginError(), new Json())
        );

        $result = $queue->process(10);

        $this->assertSame(1, $result->processed);
        $this->assertSame([], $this->storage->rows);
        $this->assertSame('SDK_UNAVAILABLE', $sent[0]->errorCode);
        $this->assertSame(1796333312, $sent[0]->occurredAt);
    }

    public function testMainQueueSendsBothCancellationsAndReports(): void
    {
        QueueBootstrap::setStorage($this->storage);

        $queue = QueueBootstrap::getOutboundQueue();

        // enqueue() refuses an operation without a registered handler.
        $queue->enqueue(ReportErrorHandler::OPERATION_TYPE, ['errorCode' => 'X']);
        $queue->enqueue(CancelOrderHandler::OPERATION_TYPE, ['orderId' => '7', 'wcOrderId' => 7]);

        $this->assertCount(1, $this->storage->getRowsOfType(ReportErrorHandler::OPERATION_TYPE));
        $this->assertCount(1, $this->storage->getRowsOfType(CancelOrderHandler::OPERATION_TYPE));
        $this->assertNull(array_values($this->storage->rows)[0]->tenantKey);
        $this->assertInstanceOf(OutboundRequestQueue::class, QueueBootstrap::getErrorReportQueue());
    }

    public function testGivenUpReportIsNotReportedAgain(): void
    {
        $reporter = file_get_contents(__DIR__ . '/../../src/Queue/DeadLetterReporter.php');

        $operationCheck = strpos($reporter, '$request->operationType !== CancelOrderHandler::OPERATION_TYPE');
        $reporting = strpos($reporter, 'ApiClient::reportApiError(');

        $this->assertNotFalse($operationCheck);
        $this->assertNotFalse($reporting);
        $this->assertLessThan($reporting, $operationCheck);
    }

    public function testErrorLoggerUsesTheReportQueueOnlyWhileTheQueueIsOn(): void
    {
        $method = new \ReflectionMethod(ErrorLogger::class, 'getReportQueue');
        $method->setAccessible(true);

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED', false);
        $this->assertNull($method->invoke(null));

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED', true);
        $this->assertSame(QueueBootstrap::getErrorReportQueue(), $method->invoke(null));
    }

    public function testPendingCountFiltersByOperation(): void
    {
        $wpdb = new WpdbDouble();
        $wpdb->resultsResolver = static function (): array {
            return [['cnt' => '3']];
        };
        $GLOBALS['wpdb'] = $wpdb;

        $this->assertSame(3, QueueBootstrap::getPendingCount(ReportErrorHandler::OPERATION_TYPE));
        $this->assertSame(
            "SELECT COUNT(*) AS cnt FROM `wp_comfino_request_queue` WHERE operation_type = 'report_error'",
            $wpdb->queries[0]
        );

        $wpdb->resultsResolver = static function () {
            return false;
        };

        $this->assertNull(QueueBootstrap::getPendingCount(CancelOrderHandler::OPERATION_TYPE));
    }

    public function testDiagnosticsCountCancellationsAndReportsApart(): void
    {
        $wpdb = new WpdbDouble();
        $cancellations = 2;
        $wpdb->resultsResolver = static function (string $sql) use (&$cancellations): array {
            return [['cnt' => (string) (strpos($sql, "'cancel_order'") !== false ? $cancellations : 5)]];
        };
        $GLOBALS['wpdb'] = $wpdb;

        ApiHealth::recordDrain(
            new QueueDrainResult(0, 0, 0, 7, true, false, [null], 0, ['' => 'credentials_rejected']),
            time()
        );

        $diagnostics = QueueDiagnostics::collect();

        $this->assertSame(2, $diagnostics['pending_cancellations']);
        $this->assertSame(5, $diagnostics['pending_reports']);
        $this->assertSame(QueueDiagnostics::PAUSE_CREDENTIALS, $diagnostics['pause_reason']);

        // A paused queue holding only error reports shows no cancellation notice.
        $cancellations = 0;

        $this->assertNull(QueueDiagnostics::getPauseReason());
    }

    /**
     * @param int|null $pendingReports Reports already waiting (null = the table cannot be read)
     */
    private function createDecorator($pendingReports): ErrorReportQueueStorage
    {
        return new ErrorReportQueueStorage(
            $this->storage,
            static function () use ($pendingReports) {
                return $pendingReports;
            },
            function () {
                ++$this->drainsScheduled;
            }
        );
    }

    private function createReportRequest(): QueuedRequest
    {
        return QueuedRequest::create(
            ReportErrorHandler::OPERATION_TYPE,
            ReportErrorHandler::toQueuePayload($this->createShopPluginError(), new Json()),
            1800000000
        );
    }

    private function createShopPluginError(): ShopPluginError
    {
        return new ShopPluginError(
            'comfino-wc-store.test',
            'WooCommerce',
            '4.5.0',
            '9.6.0',
            '7.4.33',
            ErrorCategory::from(ErrorCategory::Other),
            ErrorSeverity::from(ErrorSeverity::Warning),
            OperationContext::from(OperationContext::PaywallRendering),
            'SDK_UNAVAILABLE',
            'Web Frontend SDK unavailable for shoppers.',
            [],
            null,
            null,
            null,
            null,
            null,
            1796333312
        );
    }
}
