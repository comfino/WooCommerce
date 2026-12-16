<?php

namespace Comfino\Tests\Configuration;

use Comfino\Common\Backend\ConfigurationManager;
use Comfino\Common\Frontend\ProductWidgetScriptHelper;
use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Tests\TestState;

/**
 * The merchant switch that lets the ComfinoPay SDK show shoppers its statistics consent control: a local option,
 * effective only together with the paywall statistics, sent to the SDK in the widget and both checkout configs.
 */
class ConsentControlConfigTest extends \PHPUnit_Framework_TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(self::ROOT);
        Main::setPluginFile(self::ROOT . '/comfino-payment-gateway.php');

        TestState::reset();
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    /**
     * The merchant decides whether shoppers are asked, so ComfinoPay can never switch it remotely.
     */
    public function testOptionIsLocalAndOffByDefault(): void
    {
        $this->assertSame(
            'tracking_consent_control',
            ConfigManager::CONFIG_OPTIONS_MAP['COMFINO_TRACKING_CONSENT_CONTROL']
        );
        $this->assertSame(
            ConfigurationManager::OPT_VALUE_TYPE_BOOL,
            ConfigManager::CONFIG_OPTIONS['payment_settings']['COMFINO_TRACKING_CONSENT_CONTROL']
        );
        $this->assertNotContains('COMFINO_TRACKING_CONSENT_CONTROL', ConfigManager::ACCESSIBLE_CONFIG_OPTIONS);
        $this->assertFalse(ConfigManager::getDefaultConfigurationValues()['COMFINO_TRACKING_CONSENT_CONTROL']);
        $this->assertFalse(ConfigManager::getDefaultValue('tracking_consent_control'));
        $this->assertFalse(ConfigManager::isConsentControlEnabled());
    }

    /**
     * @dataProvider switchesProvider
     */
    public function testControlNeedsPaywallStatistics(bool $trackingConsent, bool $consentControl, bool $expected): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_PAYWALL_TRACKING_CONSENT', $trackingConsent);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_TRACKING_CONSENT_CONTROL', $consentControl);

        $this->assertSame($expected, ConfigManager::isConsentControlEnabled());
    }

    public function switchesProvider(): array
    {
        return [
            'both on' => [true, true, true],
            'statistics off' => [false, true, false],
            'control off' => [true, false, false],
            'both off' => [false, false, false],
        ];
    }

    public function testAllFrontendConfigsCarryTheSetting(): void
    {
        foreach (['src/Main.php', 'src/View/FrontendManager.php', 'src/View/Block/PaymentGateway.php'] as $file) {
            $this->assertContains(
                "'consentControl' => ConfigManager::isConsentControlEnabled(),",
                file_get_contents(self::ROOT . '/' . $file),
                $file
            );
        }
    }

    /**
     * The widget config is filtered by the shared key allowlist, which must keep the setting.
     */
    public function testWidgetConfigAllowlistKeepsTheSetting(): void
    {
        $this->assertSame(
            ['consentControl' => true],
            ProductWidgetScriptHelper::buildConfig(['consentControl' => true])
        );
    }

    public function testUpgradeAddsTheOption(): void
    {
        $this->assertContains(
            "ConfigManager::initConfigurationValues(['COMFINO_TRACKING_CONSENT_CONTROL' => false]);",
            file_get_contents(self::ROOT . '/comfino-payment-gateway.php')
        );
    }
}
