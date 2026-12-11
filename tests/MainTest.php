<?php

namespace Comfino\Tests;

use Comfino\Main;
use Comfino\PaymentGateway;
use Comfino\View\FrontendManager;

class MainTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // Mock $_SERVER variables.
        $_SERVER['REQUEST_URI'] = '/test-path';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';
        $_SERVER['HTTP_REFERER'] = 'https://comfino-wc-store.test/referer';

        // Set plugin directory and file for testing.
        Main::setPluginDirectory('/test/plugin/dir');
        Main::setPluginFile('/test/plugin/dir/plugin.php');
    }

    public function testInitializesOnlyOnce(): void
    {
        // Reset the initialized state for testing.
        $reflection = new \ReflectionClass(Main::class);
        $property = $reflection->getProperty('initialized');
        $property->setAccessible(true);
        $property->setValue(false);

        // First call should initialize.
        Main::init();

        $this->assertTrue($property->getValue());

        // Second call should not re-initialize (tested by no exceptions).
        Main::init();

        $this->assertTrue($property->getValue());
    }

    public function testGetEnvironmentWarningWithOldPhpVersion(): void
    {
        /* This test would need to mock PHP_VERSION_ID constant.
          For now, we test the method exists and returns appropriate type/ */
        $warning = Main::getEnvironmentWarning();

        $this->assertTrue(is_string($warning) || is_bool($warning));
    }

    public function testGetShopDomain(): void
    {
        $this->assertEquals('comfino-wc-store.test', Main::getShopDomain());
    }

    public function testGetShopUrl(): void
    {
        $this->assertStringStartsWith('https://', Main::getShopUrl());
        $this->assertNotContains('://', Main::getShopUrl(true));
    }

    public function testGetShopLanguage(): void
    {
        $this->assertEquals('en', Main::getShopLanguage()); // Based on our mock.
    }

    public function testGetShopCurrency(): void
    {
        $this->assertEquals('PLN', Main::getShopCurrency()); // Based on our mock.
    }

    public function testGetCurrentUrl(): void
    {
        $this->assertEquals('/test-path', Main::getCurrentUrl());
    }

    public function testGetCacheRootPath(): void
    {
        $this->assertStringEndsWith('/var', Main::getCacheRootPath());
    }

    public function testGetPluginDirectory(): void
    {
        $this->assertEquals('/test/plugin/dir', Main::getPluginDirectory());
    }

    public function testSetAndGetPluginDirectory(): void
    {
        $testDir = '/new/test/dir';
        Main::setPluginDirectory($testDir);

        $this->assertEquals($testDir, Main::getPluginDirectory());
    }

    public function testGetPluginFile(): void
    {
        $this->assertEquals('/test/plugin/dir/plugin.php', Main::getPluginFile());
    }

    public function testSetAndGetPluginFile(): void
    {
        $testFile = '/new/test/file.php';
        Main::setPluginFile($testFile);

        $this->assertEquals($testFile, Main::getPluginFile());
    }

    public function testPaymentIsAvailableWithNullCart(): void
    {
        // Returns false because plugin is not enabled/configured in test environment.
        $this->assertFalse(Main::paymentIsAvailable(null));
    }

    public function testUninstall(): void
    {
        $testDir = '/test/uninstall/dir';

        set_transient('comfino_loan_selection_warning_loan_sel_defaulted', ['since' => 1, 'count' => 2], 3600);
        set_transient('comfino_loan_selection_warning_loan_sel_sdk_unavail', ['since' => 1, 'count' => 1], 3600);
        update_user_meta(1, 'comfino_release_notice_dismissed', '4.6.0');
        update_user_meta(2, 'comfino_debug_notice_dismissed', true);
        update_user_meta(2, 'other_plugin_meta', 'kept');

        // unstall() should not throw exceptions.
        Main::uninstall($testDir);

        $this->assertEquals($testDir, Main::getPluginDirectory());

        // No shop data left behind: counters and per-user notice dismissals.
        $this->assertFalse(get_transient('comfino_loan_selection_warning_loan_sel_defaulted'));
        $this->assertFalse(get_transient('comfino_loan_selection_warning_loan_sel_sdk_unavail'));
        $this->assertSame('', get_user_meta(1, 'comfino_release_notice_dismissed', true));
        $this->assertSame('', get_user_meta(2, 'comfino_debug_notice_dismissed', true));
        $this->assertSame('kept', get_user_meta(2, 'other_plugin_meta', true));
    }

    public function testInstall(): void
    {
        // install() should not throw exceptions.
        Main::install();

        // Verify it completes without errors (no assertion needed, just checking no exception).
        $this->assertTrue(true);
    }

    public function testReset(): void
    {
        $stats = Main::reset();

        // Verify the structure of returned statistics.
        $this->assertInternalType('array', $stats);
        $this->assertArrayHasKey('config_repaired', $stats);
        $this->assertArrayHasKey('config_failed', $stats);
        $this->assertArrayHasKey('operations', $stats);
        $this->assertInternalType('array', $stats['operations']);
    }

    public function testReadInstallLog(): void
    {
        $log = Main::readInstallLog();

        // Should return string (empty if log doesn't exist).
        $this->assertInternalType('string', $log);
    }

    public function testReadUpgradeLog(): void
    {
        $log = Main::readUpgradeLog();

        // Should return string (empty if log doesn't exist).
        $this->assertInternalType('string', $log);
    }

    public function testReadUninstallLog(): void
    {
        $log = Main::readUninstallLog();

        // Should return string (empty if log doesn't exist).
        $this->assertInternalType('string', $log);
    }

    public function testUpdateUpgradeLog(): void
    {
        $testContent = 'Test upgrade log entry';

        // Should not throw exceptions.
        Main::updateUpgradeLog($testContent);

        $this->assertTrue(true);
    }

    public function testRenderGuardedPassesOutputThrough(): void
    {
        ob_start();
        Main::renderGuarded(static function (): void { echo '<script type="application/json"></script>'; }, 'Test');

        $this->assertSame('<script type="application/json"></script>', ob_get_clean());
    }

    public function testFailingWidgetRendererLeavesPageOutputIntact(): void
    {
        TestState::reset();

        $bufferLevel = ob_get_level();

        ob_start();
        echo '<meta name="before">';

        // Stub renderer failing like a half-updated installation, after printing part of its output.
        Main::renderGuarded(
            static function (): void {
                echo '<script type="application/json" id="comfino-widget-config">{"partial":';

                throw new \Error('Class "Comfino\\View\\FrontendManager" not found');
            },
            'Widget rendering error'
        );

        echo '<meta name="after">';

        $this->assertSame('<meta name="before"><meta name="after">', ob_get_clean());
        $this->assertSame($bufferLevel, ob_get_level());

        TestState::reset();
    }

    public function testRenderingErrorWithoutFrontendManagerGoesToPhpErrorLogOnceAnHour(): void
    {
        TestState::reset();

        $logFile = tempnam(sys_get_temp_dir(), 'comfino-error-log');
        $previousErrorLog = ini_set('error_log', $logFile);
        TestState::setStatic(Main::class, 'renderingErrorHandler', 'Comfino\\Tests\\MissingFrontendManager');

        try {
            ob_start();

            for ($i = 0; $i < 3; $i++) {
                Main::renderGuarded(
                    static function (): void {
                        throw new \Error('Call to undefined method isPaywallTrackingEnabled()');
                    },
                    'Widget rendering error'
                );
            }

            $this->assertSame('', ob_get_clean());
            $this->assertSame(
                1,
                substr_count((string) file_get_contents($logFile), 'ComfinoPay: Widget rendering error')
            );
            $this->assertNotFalse(get_transient('comfino_rendering_error_logged'));
        } finally {
            TestState::setStatic(Main::class, 'renderingErrorHandler', FrontendManager::class);
            ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
            unlink($logFile);
            TestState::reset();
        }
    }

    public function testReleaseVersionsMatch(): void
    {
        // The plugin disables its storefront hooks when these differ: bump them together.
        $this->assertSame(PaymentGateway::VERSION, Main::RELEASE_VERSION);
        $mainFile = file_get_contents(dirname(__DIR__) . '/comfino-payment-gateway.php');

        $this->assertSame(1, preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $mainFile, $match));
        $this->assertSame(PaymentGateway::VERSION, $match[1]);
    }
}
