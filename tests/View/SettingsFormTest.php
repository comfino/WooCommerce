<?php

namespace Comfino\Tests\View;

use Comfino\Api\Exception\AccessDenied;
use Comfino\Api\Exception\AuthorizationError;
use Comfino\Api\Exception\Forbidden;
use Comfino\Api\Exception\NotFound;
use Comfino\Common\Backend\ConfigurationManager;
use Comfino\Configuration\ConfigManager;
use Comfino\Configuration\StorageAdapter;
use Comfino\Main;
use Comfino\Tests\TestState;
use Comfino\View\SettingsForm;

/**
 * "API key is not valid" only for a 401 or the API's own JSON 403; the tracking consent switches are shown and saved;
 * the checkout label product types have no upper bound.
 */
class SettingsFormTest extends \PHPUnit_Framework_TestCase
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

    public function testUnauthorizedShowsInvalidKeyMessage(): void
    {
        $this->assertSame('API key is not valid.', $this->getKeyMessage(new AuthorizationError('Unauthorized', 401)));
    }

    public function testApiJsonForbiddenShowsInvalidKeyMessage(): void
    {
        $forbidden = new AccessDenied('Forbidden', 403, null, 'https://api/test', '', '{"errors":["Access denied."]}');

        $this->assertSame('API key is not valid.', $this->getKeyMessage($forbidden));
    }

    public function testHtmlForbiddenOrNotFoundShowsConnectionMessage(): void
    {
        $htmlForbidden = new Forbidden('Forbidden', 403, null, 'https://api/test', '', '<html><body>WAF</body></html>');
        $notFound = new NotFound('Not Found', 404, null, 'https://api/test', '', '{"errors":[]}');

        foreach ([$htmlForbidden, $notFound] as $exception) {
            $this->assertContains('could not be reached', $this->getKeyMessage($exception), get_class($exception));
        }
    }

    public function testTrackingConsentFieldsAreShown(): void
    {
        $fields = SettingsForm::getFormFields('payment_settings');
        $fieldNames = array_keys($fields);

        $this->assertArrayHasKey('paywall_direct_redirect', $fields);
        $this->assertSame('checkbox', $fields['paywall_tracking_consent']['type']);
        $this->assertSame('checkbox', $fields['tracking_consent_control']['type']);
        $this->assertSame('no', $fields['paywall_tracking_consent']['default']);
        $this->assertSame('no', $fields['tracking_consent_control']['default']);
        // The consent control switch follows the tracking consent switch it depends on.
        $this->assertSame(
            array_search('paywall_tracking_consent', $fieldNames, true) + 1,
            array_search('tracking_consent_control', $fieldNames, true)
        );
    }

    /**
     * Both switches are bool options of the payment settings tab, so the form saves them as yes/no; neither is
     * remotely writable.
     */
    public function testTrackingConsentSwitchesPersistYesAndNo(): void
    {
        foreach (['COMFINO_PAYWALL_TRACKING_CONSENT', 'COMFINO_TRACKING_CONSENT_CONTROL'] as $optionName) {
            $this->assertSame(
                ConfigurationManager::OPT_VALUE_TYPE_BOOL,
                ConfigManager::CONFIG_OPTIONS['payment_settings'][$optionName]
            );
            $this->assertNotContains($optionName, ConfigManager::ACCESSIBLE_CONFIG_OPTIONS);
        }

        $adapter = new StorageAdapter();

        $adapter->save(['COMFINO_PAYWALL_TRACKING_CONSENT' => true, 'COMFINO_TRACKING_CONSENT_CONTROL' => true]);

        $this->assertSame('yes', $adapter->settings['paywall_tracking_consent']);
        $this->assertSame('yes', $adapter->settings['tracking_consent_control']);

        $adapter->save(['COMFINO_PAYWALL_TRACKING_CONSENT' => false, 'COMFINO_TRACKING_CONSENT_CONTROL' => false]);

        $this->assertSame('no', $adapter->settings['paywall_tracking_consent']);
        $this->assertSame('no', $adapter->settings['tracking_consent_control']);
    }

    /**
     * The checkout label shows the names of every selected financial product type: no cut on save, no max-select.
     */
    public function testCheckoutProductTypesHaveNoUpperBound(): void
    {
        $fields = SettingsForm::getFormFields('payment_settings');

        $this->assertArrayNotHasKey('custom_attributes', $fields['checkout_product_types']);

        $source = file_get_contents(dirname(__DIR__, 2) . '/src/View/SettingsForm.php');

        $this->assertNotContains('array_slice(', $source);
        $this->assertNotContains('max-select', $source);
        $this->assertNotContains(
            'max-select',
            file_get_contents(dirname(__DIR__, 2) . '/resources/js/admin/payment-settings.min.js')
        );

        $productTypes = ['PAY_LATER', 'INSTALLMENTS_ZERO_PERCENT', 'CONVENIENT_INSTALLMENTS', 'LEASING'];
        $adapter = new StorageAdapter();

        $adapter->save(['COMFINO_CHECKOUT_PRODUCT_TYPES' => $productTypes]);

        $this->assertSame($productTypes, $adapter->settings['checkout_product_types']);
    }

    private function getKeyMessage(\Throwable $exception): string
    {
        $method = new \ReflectionMethod(SettingsForm::class, 'getApiKeyCheckErrorMessage');
        $method->setAccessible(true);

        return $method->invoke(null, $exception, 'Test');
    }
}
