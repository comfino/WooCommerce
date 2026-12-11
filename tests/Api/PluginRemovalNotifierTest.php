<?php

namespace Comfino\Tests\Api;

use Comfino\Api\PluginRemovalNotifier;
use Comfino\Main;

class PluginRemovalNotifierTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Main::setPluginDirectory('/test/plugin/dir');
        Main::setPluginFile('/test/plugin/dir/comfino-payment-gateway.php');
    }

    public function tearDown(): void
    {
        unset($GLOBALS['comfino_test_options']);
        putenv('COMFINO_DEV_ENV');
        putenv('COMFINO_DEV_API_HOST');

        parent::tearDown();
    }

    public function testNoNotifierWithoutSettings(): void
    {
        $this->assertNull(PluginRemovalNotifier::create('/test/plugin/dir/comfino-payment-gateway.php'));
    }

    public function testNoNotifierWithoutApiKey(): void
    {
        $this->setSettings(['sandbox_mode' => 'no', 'production_key' => '  ', 'sandbox_key' => 'sandbox-key']);

        $this->assertNull(PluginRemovalNotifier::create('/test/plugin/dir/comfino-payment-gateway.php'));
    }

    public function testProductionKeyAndHost(): void
    {
        $this->setSettings(['sandbox_mode' => 'no', 'production_key' => 'production-key', 'sandbox_key' => 'sandbox-key']);

        $apiClient = PluginRemovalNotifier::create('/test/plugin/dir/comfino-payment-gateway.php')->getApiClient();

        $this->assertSame('production-key', $apiClient->getApiKey());
        $this->assertSame('https://api-ecommerce.comfino.pl', $apiClient->getApiHost());
    }

    public function testSandboxKeyAndHost(): void
    {
        $this->setSettings(['sandbox_mode' => 'yes', 'production_key' => 'production-key', 'sandbox_key' => 'sandbox-key']);

        $apiClient = PluginRemovalNotifier::create('/test/plugin/dir/comfino-payment-gateway.php')->getApiClient();

        $this->assertSame('sandbox-key', $apiClient->getApiKey());
        $this->assertSame('https://api-ecommerce.craty.pl', $apiClient->getApiHost());
    }

    public function testDevApiHostNeedsDevEnvAndDevEnvVarsOption(): void
    {
        putenv('COMFINO_DEV_ENV=TRUE');
        putenv('COMFINO_DEV_API_HOST=http://ecommerce');

        $this->setSettings(['sandbox_mode' => 'no', 'production_key' => 'production-key', 'dev_env_vars' => 'no']);

        $this->assertSame(
            'https://api-ecommerce.comfino.pl',
            PluginRemovalNotifier::create('/test/plugin/dir/comfino-payment-gateway.php')->getApiClient()->getApiHost()
        );

        $this->setSettings(['sandbox_mode' => 'no', 'production_key' => 'production-key', 'dev_env_vars' => 'yes']);

        $this->assertSame(
            'http://ecommerce',
            PluginRemovalNotifier::create('/test/plugin/dir/comfino-payment-gateway.php')->getApiClient()->getApiHost()
        );
    }

    private function setSettings(array $settings): void
    {
        $GLOBALS['comfino_test_options'][PluginRemovalNotifier::SETTINGS_OPTION] = $settings;
    }
}
