<?php

namespace Comfino\Tests\View;

use Comfino\Configuration\SettingsManager;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;
use Comfino\Main;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;
use Comfino\View\SettingsForm;

/**
 * E6: the gateway's form fields are built on every request that loads it; outside the ComfinoPay settings screen they
 * must not fetch the API-backed lists (product types, widget types). E15: one product type filter manager per list
 * type.
 */
class StorefrontFormFieldsTest extends \PHPUnit_Framework_TestCase
{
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
    }

    public function tearDown(): void
    {
        unset($_GET['page'], $_GET['section']);

        TestState::reset();

        parent::tearDown();
    }

    public function testStorefrontRequestFetchesNoApiList(): void
    {
        $formFields = SettingsForm::getFormFields();

        $this->assertSame(0, $this->apiClient->getCallCount('getProductTypes'));
        $this->assertSame(0, $this->apiClient->getCallCount('getWidgetTypes'));
        $this->assertSame([], $formFields['widget_offer_types']['values']);
        $this->assertSame(['CONVENIENT_INSTALLMENTS'], $formFields['widget_offer_types']['default']);
        $this->assertSame([], $formFields['widget_type']['options']);
    }

    public function testOtherAdminScreenFetchesNoApiList(): void
    {
        $GLOBALS['comfino_test_is_admin'] = true;
        $_GET['page'] = 'wc-orders';

        SettingsForm::getFormFields();

        $this->assertSame(0, $this->apiClient->getCallCount('getProductTypes'));
        $this->assertSame(0, $this->apiClient->getCallCount('getWidgetTypes'));
    }

    public function testSettingsScreenFetchesApiLists(): void
    {
        $GLOBALS['comfino_test_is_admin'] = true;
        $_GET['page'] = 'wc-settings';
        $_GET['section'] = 'comfino';

        SettingsForm::getFormFields();

        $this->assertGreaterThan(0, $this->apiClient->getCallCount('getProductTypes'));
        $this->assertGreaterThan(0, $this->apiClient->getCallCount('getWidgetTypes'));
    }

    public function testFilterManagerIsKeptPerListType(): void
    {
        $getFilterManager = new \ReflectionMethod(SettingsManager::class, 'getFilterManager');
        $getFilterManager->setAccessible(true);

        $paywallManager = $getFilterManager->invoke(null, ProductTypesListTypeEnum::LIST_TYPE_PAYWALL);
        $widgetManager = $getFilterManager->invoke(null, ProductTypesListTypeEnum::LIST_TYPE_WIDGET);

        $this->assertNotSame($paywallManager, $widgetManager);
        $this->assertSame(
            $paywallManager,
            $getFilterManager->invoke(null, ProductTypesListTypeEnum::LIST_TYPE_PAYWALL)
        );
    }
}
