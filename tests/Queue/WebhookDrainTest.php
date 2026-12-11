<?php

namespace Comfino\Tests\Queue;

use Comfino\Common\Backend\Queue\QueuedRequest;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Queue\QueueBootstrap;
use Comfino\Tests\Stub\InMemoryQueueStorage;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;

/**
 * The opportunistic drain after a transactionstatus notification: it takes over the printing of that route's response
 * only (rest_pre_serve_request), prints exactly the JSON WordPress would print, and drains only once the client has the
 * whole response. Any other case leaves the response to WordPress.
 */
class WebhookDrainTest extends \PHPUnit_Framework_TestCase
{
    /** @var InMemoryQueueStorage */
    private $storage;
    /** @var object */
    private $server;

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

        $this->storage = new InMemoryQueueStorage();
        QueueBootstrap::setStorage($this->storage);

        // WP_REST_Server::response_to_data() without links or embedding.
        $this->server = new class {
            public function response_to_data($response, $embed)
            {
                return $response->get_data();
            }
        };
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testOtherRoutesAreLeftToWordPress(): void
    {
        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));

        foreach (['/comfino/configuration', '/comfino/processqueue', '/wc/store/v1/checkout'] as $route) {
            $this->assertFalse(
                QueueBootstrap::serveTransactionStatusThenDrain(
                    false,
                    $this->response(200),
                    $this->request($route),
                    $this->server
                )
            );
        }

        $this->assertCount(1, $this->storage->rows, 'No drain outside the transactionstatus route.');
    }

    public function testServedResponseIsNeverTouched(): void
    {
        $this->assertTrue(
            QueueBootstrap::serveTransactionStatusThenDrain(
                true,
                $this->response(200),
                $this->request('/comfino/transactionstatus'),
                $this->server
            )
        );
    }

    public function testHeadAndJsonpRequestsAreLeftToWordPress(): void
    {
        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));

        $head = $this->request('/comfino/transactionstatus');
        $head->set_method('HEAD');
        $jsonp = $this->request('/comfino/transactionstatus');
        $jsonp->set_param('_jsonp', 'callback');

        foreach ([$head, $jsonp] as $request) {
            $this->assertFalse(
                QueueBootstrap::serveTransactionStatusThenDrain(false, $this->response(200), $request, $this->server)
            );
        }
    }

    public function testNoDrainWithoutRowsOrWithTheQueueOff(): void
    {
        $request = $this->request('/comfino/transactionstatus');

        // Empty queue: WordPress prints the response itself.
        $this->assertFalse(
            QueueBootstrap::serveTransactionStatusThenDrain(false, $this->response(200), $request, $this->server)
        );

        $this->storage->enqueue(QueuedRequest::create('cancel_order', ['orderId' => '1'], 1));
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED', false);

        $this->assertFalse(
            QueueBootstrap::serveTransactionStatusThenDrain(false, $this->response(200), $request, $this->server)
        );
        $this->assertCount(1, $this->storage->rows);
    }

    public function testUnreadableQueueLeavesTheResponseToWordPress(): void
    {
        $this->storage->failOnCount = true;

        $this->assertFalse(QueueBootstrap::respondThenDrain('{"status":"ok"}'));
    }

    public function testStatusNotificationBodyIsEncodedAsWordPressPrintsIt(): void
    {
        $data = [
            'orderId' => '123',
            'cart' => ['totalAmount' => 12999, 'products' => [['name' => 'Kurtka "zimowa" <XL>', 'quantity' => 1]]],
            'url' => 'https://comfino-wc-store.test/sklep/',
        ];

        $this->assertSame(wp_json_encode($data), $this->encode($this->response(200, $data)));
        $this->assertSame('', $this->encode($this->response(204)));
        $this->assertSame('"Not Found"', $this->encode($this->response(404, 'Not Found')));
    }

    public function testResponseIsSentBeforeTheDrainOnAnyServer(): void
    {
        $bootstrap = file_get_contents(__DIR__ . '/../../src/Queue/QueueBootstrap.php');
        $respondThenDrain = substr(
            $bootstrap,
            strpos($bootstrap, 'public static function respondThenDrain('),
            strpos($bootstrap, 'public static function getPendingCount(') -
                strpos($bootstrap, 'public static function respondThenDrain(')
        );

        // The drain runs only after the response has been sent, inside a discarded output buffer.
        $this->assertLessThan(
            strpos($respondThenDrain, 'self::drainQuietly();'),
            strpos($respondThenDrain, 'if (!self::sendResponseAndCloseConnection($responseBody)) {')
        );
        $this->assertLessThan(
            strpos($respondThenDrain, 'self::drainQuietly();'),
            strpos($respondThenDrain, 'ob_start();')
        );
        $this->assertContains('ob_end_clean();', $respondThenDrain);
        $this->assertContains('ignore_user_abort(true);', $respondThenDrain);

        // No server API is a precondition: PHP-FPM and LiteSpeed are fast paths, the rest get a complete response.
        $this->assertNotContains('fastcgi_finish_request', $respondThenDrain);
        $this->assertContains("header('Content-Length: ' . strlen(\$output));", $bootstrap);
        $this->assertContains("header('Connection: close');", $bootstrap);
        $this->assertContains("ini_set('zlib.output_compression', '0');", $bootstrap);
        $this->assertContains("apache_setenv('no-gzip', '1');", $bootstrap);
        // Output already started: no drain in this request.
        $this->assertContains('if (headers_sent() || ob_get_level() > 0) {', $bootstrap);
    }

    public function testFilterIsRegisteredWithAllFourArguments(): void
    {
        $this->assertContains(
            "add_filter('rest_pre_serve_request', [self::class, 'serveTransactionStatusThenDrain'], 10, 4);",
            file_get_contents(__DIR__ . '/../../src/Queue/QueueBootstrap.php')
        );
    }

    private function encode(\WP_REST_Response $response): string
    {
        $method = new \ReflectionMethod(QueueBootstrap::class, 'encodeRestResponse');
        $method->setAccessible(true);

        return $method->invoke(null, $response, $this->request('/comfino/transactionstatus'), $this->server);
    }

    /**
     * @param mixed $data
     */
    private function response(int $status, $data = null): \WP_REST_Response
    {
        return new \WP_REST_Response($data, $status);
    }

    private function request(string $route): \WP_REST_Request
    {
        $request = new \WP_REST_Request();
        $request->set_method('POST');
        $request->set_route($route);

        return $request;
    }
}
