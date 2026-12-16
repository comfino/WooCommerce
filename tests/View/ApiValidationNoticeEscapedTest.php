<?php

namespace Comfino\Tests\View;

use Comfino\Api\ApiClient;
use Comfino\Api\Exception\AccessDenied;
use Comfino\Api\Exception\NotFound;
use Comfino\Api\Exception\TooManyRequests;
use Comfino\Api\HttpErrorExceptionInterface;
use Comfino\Main;
use Comfino\PaymentGateway;
use Comfino\View\PaymentErrorCatalogue;

/**
 * Text that comes from the ComfinoPay API is never shown to the shopper as markup: validation messages are escaped,
 * and failed calls are shown with a fixed message.
 */
class ApiValidationNoticeEscapedTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/checkout/';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');
    }

    public function testValidationErrorsAreShownAsText(): void
    {
        $notices = PaymentGateway::escapeApiMessages(['phone' => '<a href="https://x">pay here</a>', 'other' => 'Plain text']);

        $this->assertSame(['&lt;a href=&quot;https://x&quot;&gt;pay here&lt;/a&gt;', 'Plain text'], $notices);
        $this->assertNotContains('<a', implode('', $notices));
    }

    public function testValidationErrorsAreEscapedWherePaymentDataIsValidated(): void
    {
        $method = new \ReflectionMethod(PaymentGateway::class, 'validatePaymentData');
        $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);

        $this->assertContains('self::escapeApiMessages($validationResult->errors)', implode('', $lines));
    }

    /**
     * @dataProvider exceptionProvider
     */
    public function testFailedCallsMapToTheFixedCatalogue(\Throwable $exception, string $expectedCode): void
    {
        $this->assertSame($expectedCode, PaymentErrorCatalogue::getCodeForException($exception));
    }

    public function exceptionProvider(): array
    {
        return [
            'generic exception' => [new \RuntimeException('<b>boom</b>'), PaymentErrorCatalogue::TECHNICAL],
            'not found' => [new NotFound('<a href="https://x">pay here</a>', 404), PaymentErrorCatalogue::TECHNICAL],
            'access denied' => [new AccessDenied('denied', 403), PaymentErrorCatalogue::CONFIGURATION],
            'bad request' => [self::httpError(400), PaymentErrorCatalogue::CONFIGURATION],
            'rate limited' => [new TooManyRequests('slow down', 429), PaymentErrorCatalogue::OUTAGE],
            'bad gateway' => [self::httpError(502), PaymentErrorCatalogue::OUTAGE],
            'gateway timeout' => [self::httpError(504), PaymentErrorCatalogue::TECHNICAL],
        ];
    }

    public function testApiMessageOfANotFoundErrorIsNotShown(): void
    {
        $result = ApiClient::processApiError('Test', new NotFound('<a href="https://x">pay here</a>', 404));

        $this->assertSame(PaymentErrorCatalogue::getMessage(PaymentErrorCatalogue::TECHNICAL), $result['title']);
        $this->assertNotContains('pay here', $result['title']);
    }

    public function testEveryCodeHasAMessage(): void
    {
        foreach ([PaymentErrorCatalogue::TECHNICAL, PaymentErrorCatalogue::CONFIGURATION, PaymentErrorCatalogue::OUTAGE] as $code) {
            $this->assertTrue(PaymentErrorCatalogue::isKnownCode($code));
            $this->assertNotSame('', PaymentErrorCatalogue::getMessage($code));
        }

        $this->assertFalse(PaymentErrorCatalogue::isKnownCode('<script>'));
        $this->assertSame(
            PaymentErrorCatalogue::getMessage(PaymentErrorCatalogue::TECHNICAL),
            PaymentErrorCatalogue::getMessage('<script>')
        );
    }

    private static function httpError(int $statusCode): \Exception
    {
        return new class('HTTP error', $statusCode) extends \Exception implements HttpErrorExceptionInterface {
            public function getStatusCode(): int { return $this->getCode(); }
            public function getUrl(): string { return 'https://api.comfino.test/test'; }
            public function getRequestBody(): string { return ''; }
            public function setRequestBody($requestBody): void {}
            public function getResponseBody(): string { return ''; }
            public function setResponseBody($responseBody): void {}
        };
    }
}
