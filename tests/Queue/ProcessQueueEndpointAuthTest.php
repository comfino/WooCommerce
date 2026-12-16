<?php

namespace Comfino\Tests\Queue;

use Comfino\Api\ApiService;
use Comfino\Api\SignatureFailureCounter;
use Comfino\Common\Backend\Auth\HmacRequestVerifier;
use Comfino\Common\Backend\Clock\ClockInterface;
use Comfino\Common\Backend\Queue\QueueDrainResult;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Queue\ProcessQueueEndpoint;
use Comfino\Queue\QueueBootstrap;
use Comfino\Tests\Stub\InMemoryQueueStorage;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;
use Comfino\PluginShared\CacheManager;

/**
 * POST /wp-json/comfino/processqueue: HMAC-SHA3-256 over the raw body with the filtered API keys (shared
 * HmacRequestVerifier), 300 s timestamp window, POST only, tenantKey null only, cooldown answered with 204, no error
 * detail and no plugin version header in any answer, rejected signatures counted.
 */
class ProcessQueueEndpointAuthTest extends \PHPUnit_Framework_TestCase
{
    private const API_KEY = 'PRODUCTION_KEY_1234567890';
    private const SANDBOX_API_KEY = 'SANDBOX_KEY_0987654321';
    private const NOW = 1800000000;

    /** @var bool */
    private $drained = false;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();
        TestState::setApiClient(new StubApiClient());

        $this->drained = false;
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testValidSignatureDrainsAndReturnsCountsOnly(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        [$status, $response] = $this->respond('POST', $body, HmacRequestVerifier::sign($body, self::API_KEY));

        $this->assertSame(200, $status);
        $this->assertTrue($this->drained);
        $this->assertSame(
            ['processed' => 2, 'requeued' => 1, 'deadLettered' => 0, 'notDue' => 3, 'paused' => 1, 'remaining' => 4],
            $response
        );
    }

    public function testGetIsRejected(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        $this->assertSame([405, []], $this->respond('GET', $body, HmacRequestVerifier::sign($body, self::API_KEY)));
        $this->assertFalse($this->drained);
    }

    public function testMissingSignatureIsUnauthorized(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        $this->assertSame([401, []], $this->respond('POST', $body, null));
        $this->assertFalse($this->drained);
    }

    public function testSecretPrefixSignatureIsRejected(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        $this->assertSame([403, []], $this->respond('POST', $body, hash('sha3-256', self::API_KEY . $body)));
        $this->assertFalse($this->drained);
    }

    public function testEmptyKeySignatureIsRejected(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        // An unconfigured key slot: the signature an outsider can compute without a secret.
        $this->assertSame(
            [403, []],
            $this->respond('POST', $body, HmacRequestVerifier::sign($body, ''), ApiService::filterApiKeys([null, '']))
        );
        $this->assertFalse($this->drained);
    }

    public function testShortKeyNeverVerifies(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        $this->assertSame(
            [403, []],
            $this->respond('POST', $body, HmacRequestVerifier::sign($body, 'SHORT_KEY'), ['SHORT_KEY'])
        );
        $this->assertSame([], ApiService::filterApiKeys(['SHORT_KEY']));
        $this->assertFalse($this->drained);
    }

    public function testSandboxKeyIsRejectedOutsideSandboxMode(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', self::API_KEY);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_SANDBOX_API_KEY', self::SANDBOX_API_KEY);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_IS_SANDBOX', false);

        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);
        $sandboxSignature = HmacRequestVerifier::sign($body, self::SANDBOX_API_KEY);

        $this->assertSame([self::API_KEY], ApiService::getSignatureKeys());
        $this->assertSame([403, []], $this->respond('POST', $body, $sandboxSignature, ApiService::getSignatureKeys()));

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_IS_SANDBOX', true);

        $this->assertSame([200], array_slice(
            $this->respond('POST', $body, $sandboxSignature, ApiService::getSignatureKeys()),
            0,
            1
        ));
    }

    public function testStaleTimestampIsRejected(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW - 301);

        $this->assertSame([403, []], $this->respond('POST', $body, HmacRequestVerifier::sign($body, self::API_KEY)));
        $this->assertFalse($this->drained);
    }

    public function testTenantKeyIsRefused(): void
    {
        $body = HmacRequestVerifier::createRequestBody('s1', self::NOW);

        $this->assertSame([400, []], $this->respond('POST', $body, HmacRequestVerifier::sign($body, self::API_KEY)));
        $this->assertFalse($this->drained);
    }

    public function testDisabledQueueAnswersNoContent(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        $this->assertSame(
            [204, []],
            $this->respond('POST', $body, HmacRequestVerifier::sign($body, self::API_KEY), [self::API_KEY], false)
        );
        $this->assertFalse($this->drained);
    }

    public function testCooldownAnswersNoContent(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        $this->assertSame(
            [204, []],
            ProcessQueueEndpoint::respond(
                'POST',
                $body,
                HmacRequestVerifier::sign($body, self::API_KEY),
                [self::API_KEY],
                true,
                static function (): QueueDrainResult {
                    return QueueDrainResult::skipped(5);
                },
                $this->clock()
            )
        );
    }

    public function testDrainInsideTheCooldownSendsNothing(): void
    {
        $storage = new InMemoryQueueStorage();
        QueueBootstrap::setStorage($storage);
        QueueBootstrap::getOutboundQueue()->enqueue('cancel_order', ['orderId' => '1', 'wcOrderId' => 1]);

        // A failed drain started the cooldown (the processor keeps it in the plugin cache).
        $cachePool = CacheManager::getCachePool();
        $item = $cachePool->getItem('outbound_queue_cooldown_until');
        $item->set(time() + 600);
        $cachePool->save($item);

        $result = QueueBootstrap::drain();

        $this->assertTrue($result->skipped);
        $this->assertCount(1, $storage->rows);
    }

    public function testDrainFailureRevealsNothing(): void
    {
        $body = HmacRequestVerifier::createRequestBody(null, self::NOW);

        $this->assertSame(
            [500, []],
            ProcessQueueEndpoint::respond(
                'POST',
                $body,
                HmacRequestVerifier::sign($body, self::API_KEY),
                [self::API_KEY],
                true,
                static function (): QueueDrainResult {
                    throw new \RuntimeException('Table wp_comfino_request_queue does not exist');
                },
                $this->clock()
            )
        );
    }

    public function testRestCallbackCountsRejectionsAndAnswersWithoutDetail(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', self::API_KEY);

        $body = HmacRequestVerifier::createRequestBody(null, time());

        $unsigned = $this->callRoute('POST', $body, null);
        $wronglySigned = $this->callRoute('POST', $body, hash('sha3-256', self::API_KEY . $body));

        foreach ([[$unsigned, 401], [$wronglySigned, 403]] as list($response, $status)) {
            $this->assertSame($status, $response->get_status());
            $this->assertNull($response->get_data());
            $this->assertArrayNotHasKey('Comfino-Plugin', $response->get_headers());
            $this->assertContains('no-store', $response->get_headers()['Cache-Control'][0]);
        }

        $failures = SignatureFailureCounter::getState();

        $this->assertSame(2, $failures['count']);
        $this->assertSame(['processQueue' => 2], $failures['endpoints']);
    }

    public function testRestCallbackDrainsWithAValidSignature(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', self::API_KEY);
        QueueBootstrap::setStorage(new InMemoryQueueStorage());

        $body = HmacRequestVerifier::createRequestBody(null, time());
        $response = $this->callRoute('POST', $body, HmacRequestVerifier::sign($body, self::API_KEY));

        $this->assertSame(200, $response->get_status());
        $this->assertSame(0, $response->get_data()['remaining']);
        $this->assertArrayNotHasKey('Comfino-Plugin', $response->get_headers());
        $this->assertSame(0, SignatureFailureCounter::getState()['count']);
    }

    public function testRouteIsPostOnlyAndOutsideTheSecretPrefixManager(): void
    {
        $this->assertContains(
            "'processQueue' => '/processqueue'",
            file_get_contents(__DIR__ . '/../../src/Api/ApiService.php')
        );

        $endpoint = file_get_contents(__DIR__ . '/../../src/Queue/ProcessQueueEndpoint.php');

        // The signature is checked by the shared verifier only: no hashing code and no CR-Signature here.
        $this->assertNotRegExp('/hash(_hmac|_equals)?\s*\(/', $endpoint);
        $this->assertNotContains('verifyRequest', $endpoint);
        $this->assertNotContains('Comfino-Plugin', $endpoint);

        $apiService = file_get_contents(__DIR__ . '/../../src/Api/ApiService.php');
        $registration = substr($apiService, strpos($apiService, "'processQueue',"), 400);

        $this->assertContains("'methods' => \\WP_REST_Server::CREATABLE", $registration);
        $this->assertNotContains('registerEndpoint(', $registration);
    }

    /**
     * @param string[] $apiKeys
     */
    private function respond(
        string $method,
        string $body,
        ?string $signature,
        array $apiKeys = [self::API_KEY],
        bool $queueEnabled = true
    ): array {
        return ProcessQueueEndpoint::respond(
            $method,
            $body,
            $signature,
            $apiKeys,
            $queueEnabled,
            function (): QueueDrainResult {
                $this->drained = true;

                return new QueueDrainResult(2, 0, 1, 4, false, false, [null], 3);
            },
            $this->clock()
        );
    }

    private function callRoute(string $method, string $body, ?string $signature): \WP_REST_Response
    {
        $request = new \WP_REST_Request();
        $request->set_method($method);
        $request->set_body($body);
        $request->set_headers($signature !== null ? ['CR-HMAC-Signature' => [$signature]] : []);

        $callback = new \ReflectionMethod(ApiService::class, 'getProcessQueueResponse');
        $callback->setAccessible(true);

        return $callback->invoke(null, $request);
    }

    private function clock(): ClockInterface
    {
        return new class(self::NOW) implements ClockInterface {
            private $now;

            public function __construct(int $now)
            {
                $this->now = $now;
            }

            public function now(): int
            {
                return $this->now;
            }
        };
    }
}
