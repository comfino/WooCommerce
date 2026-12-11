<?php

namespace Comfino\Tests\Update;

use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\PaymentGateway;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;
use Comfino\Update\ReleaseCheck;
use Comfino\Update\UpdateNoticeLog;

/**
 * Release check throttle (E21): option-based state written before the request, admin screens only, failure back-off,
 * WP-Cron single event, disable switch, and the update notice summary riding on the check (UN5).
 */
class ReleaseCheckTest extends \PHPUnit_Framework_TestCase
{
    const NOW = 1800000000;
    const HOUR = 3600;
    const DAY = 86400;

    /** @var StubApiClient */
    private $apiClient;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/wp-admin/index.php';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();

        $this->apiClient = new StubApiClient();
        $this->apiClient->latestReleaseResult = StubApiClient::createRelease('9.9.9');
        TestState::setApiClient($this->apiClient);

        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', 'TEST_API_KEY_0123456789');

        $GLOBALS['comfino_test_is_admin'] = true;
        $GLOBALS['comfino_test_user_caps'] = ['manage_woocommerce'];
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    /**
     * A site that does not keep transients: the option alone throttles, so two admin page loads make one request.
     */
    public function testTwoAdminRunsWithTransientsDisabledMakeOneRequest(): void
    {
        $GLOBALS['comfino_test_transients_disabled'] = true;

        $this->assertTrue(ReleaseCheck::maybeSchedule(self::NOW));
        $this->runCron(self::NOW);

        $this->assertFalse(ReleaseCheck::maybeSchedule(self::NOW + 10));
        $this->runCron(self::NOW + 10);

        $this->assertSame(1, $this->apiClient->getCallCount('getLatestPluginRelease'));

        $diagnostics = ReleaseCheck::getDiagnostics();

        $this->assertFalse($diagnostics['transients_persist'], 'The read-back after set_transient() failed.');
        $this->assertSame('9.9.9', ReleaseCheck::getReleaseData()['github_version'], 'The option holds the result.');
    }

    /**
     * The admin request only schedules the check; the request to ComfinoPay runs from WP-Cron.
     */
    public function testAdminRequestOnlySchedulesTheCheck(): void
    {
        $this->assertTrue(ReleaseCheck::maybeSchedule(self::NOW));

        $this->assertSame(0, $this->apiClient->getCallCount('getLatestPluginRelease'));
        $this->assertSame(self::NOW, wp_next_scheduled(ReleaseCheck::CRON_HOOK));
        $this->assertTrue(ReleaseCheck::getState()['pending']);
        $this->assertGreaterThan(self::NOW, ReleaseCheck::getState()['next_check_at'], 'Written before the request.');
    }

    public function testHeartbeatAndAjaxRequestsMakeNone(): void
    {
        $GLOBALS['comfino_test_doing_ajax'] = true;

        $this->assertNoCheck();
    }

    public function testCronRequestsMakeNone(): void
    {
        $GLOBALS['comfino_test_doing_cron'] = true;

        $this->assertNoCheck();
    }

    public function testUsersWhoDoNotManageWooCommerceMakeNone(): void
    {
        $GLOBALS['comfino_test_user_caps'] = ['read'];

        $this->assertNoCheck();
    }

    public function testNoCheckWithoutApiKey(): void
    {
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', '');

        $this->assertNoCheck();
    }

    public function testFilterDisablesTheCheck(): void
    {
        $GLOBALS['comfino_test_filters'][ReleaseCheck::ENABLED_FILTER] = static function (): bool {
            return false;
        };

        $this->assertNoCheck();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWpCliRequestsMakeNone(): void
    {
        define('WP_CLI', true);

        $this->assertNoCheck();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRestRequestsMakeNone(): void
    {
        define('REST_REQUEST', true);

        $this->assertNoCheck();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testConstantDisablesTheCheck(): void
    {
        define(ReleaseCheck::DISABLE_CONSTANT, true);

        $this->assertNoCheck();
    }

    /**
     * Failures back off 1 h, 6 h, 24 h, then daily; a thrown exception and an empty reply count as failures.
     */
    public function testFailingApiBacksOff(): void
    {
        $this->apiClient->latestReleaseResult = null;
        $now = self::NOW;

        foreach ([self::HOUR, 6 * self::HOUR, self::DAY] as $failures => $expectedInterval) {
            $this->assertTrue(ReleaseCheck::maybeSchedule($now));
            $this->runCron($now);

            $state = ReleaseCheck::getState();

            $this->assertSame($failures + 1, $state['failures']);
            $this->assertSame($now + $expectedInterval, $state['next_check_at']);

            // Not due before the back-off ends.
            $this->assertFalse(ReleaseCheck::maybeSchedule($state['next_check_at'] - 1));

            $now = $state['next_check_at'];
        }

        $this->apiClient->latestReleaseResult = new \RuntimeException('Connection refused');

        $this->assertTrue(ReleaseCheck::maybeSchedule($now));
        $this->runCron($now);

        $state = ReleaseCheck::getState();

        $this->assertSame(4, $state['failures']);
        $this->assertGreaterThanOrEqual($now + 20 * self::HOUR, $state['next_check_at']);
        $this->assertLessThanOrEqual($now + 28 * self::HOUR, $state['next_check_at']);
        $this->assertSame(4, $this->apiClient->getCallCount('getLatestPluginRelease'));
        $this->assertNull(ReleaseCheck::getReleaseData());
    }

    /**
     * A failed reply never shortens the interval already set and keeps the last known release.
     */
    public function testFailureKeepsLastReleaseAndNeverShortensTheInterval(): void
    {
        ReleaseCheck::maybeSchedule(self::NOW);
        $this->runCron(self::NOW);

        $successNextCheck = ReleaseCheck::getState()['next_check_at'];

        $this->apiClient->latestReleaseResult = StubApiClient::createRelease('');

        $this->assertTrue(ReleaseCheck::maybeSchedule($successNextCheck));
        $this->runCron($successNextCheck);

        $state = ReleaseCheck::getState();

        $this->assertSame(1, $state['failures']);
        $this->assertSame($successNextCheck + self::HOUR, $state['next_check_at']);
        $this->assertSame('9.9.9', ReleaseCheck::getReleaseData()['github_version']);
    }

    public function testSuccessfulCheckWaitsAboutOneDay(): void
    {
        ReleaseCheck::maybeSchedule(self::NOW);
        $this->runCron(self::NOW);

        $diagnostics = ReleaseCheck::getDiagnostics();

        $this->assertSame(
            [
                'enabled',
                'last_check_at',
                'last_success_at',
                'next_check_at',
                'failures',
                'pending',
                'transients_persist',
            ],
            array_keys($diagnostics)
        );
        $this->assertTrue($diagnostics['enabled']);
        $this->assertSame(self::NOW, $diagnostics['last_check_at']);
        $this->assertSame(self::NOW, $diagnostics['last_success_at']);
        $this->assertSame(0, $diagnostics['failures']);
        $this->assertFalse($diagnostics['pending']);
        $this->assertTrue($diagnostics['transients_persist']);
        $this->assertGreaterThanOrEqual(self::NOW + 20 * self::HOUR, $diagnostics['next_check_at']);
        $this->assertLessThanOrEqual(self::NOW + 28 * self::HOUR, $diagnostics['next_check_at']);
        $this->assertSame('9.9.9', get_transient(ReleaseCheck::CACHE_TRANSIENT)['github_version']);
    }

    /**
     * The throttle survives a purge of the transients (the cause of the request flood of 4.4.x).
     */
    public function testOptionSurvivesDeleteTransient(): void
    {
        ReleaseCheck::maybeSchedule(self::NOW);
        $this->runCron(self::NOW);

        delete_transient(ReleaseCheck::CACHE_TRANSIENT);
        delete_transient(ReleaseCheck::LEGACY_LOCK_TRANSIENT);

        $this->assertFalse(ReleaseCheck::maybeSchedule(self::NOW + 60));
        $this->runCron(self::NOW + 60);

        $this->assertSame(1, $this->apiClient->getCallCount('getLatestPluginRelease'));
        $this->assertSame('9.9.9', ReleaseCheck::getReleaseData()['github_version']);
        $this->assertFalse(ReleaseCheck::getDiagnostics()['transients_persist'], 'The lost transient is noted.');
    }

    /**
     * A cron event that was not scheduled by an admin screen (or a duplicate one) makes no request.
     */
    public function testUnscheduledRunMakesNoRequest(): void
    {
        ReleaseCheck::run(self::NOW);

        $this->assertSame(0, $this->apiClient->getCallCount('getLatestPluginRelease'));
    }

    public function testSummaryRidesOnTheCheck(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '9.9.9', self::NOW - 60);

        ReleaseCheck::maybeSchedule(self::NOW);
        $this->runCron(self::NOW);

        $this->assertCount(1, $this->apiClient->latestReleaseCalls);

        list($platform, $updateNotice) = $this->apiClient->latestReleaseCalls[0];

        $this->assertSame('woocommerce', $platform);
        $this->assertSame(PaymentGateway::VERSION, $updateNotice['installedVersion']);
        $this->assertSame('9.9.9', $updateNotice['notices'][0]['version']);
        $this->assertSame(1, $updateNotice['notices'][0]['shownDays']);
    }

    public function testDescriptionKeepsTextFormattingOnly(): void
    {
        // The notice links only to WordPress screens and WordPress.org, and loads nothing from other hosts.
        $description = ReleaseCheck::sanitizeDescription(
            '<h3>ComfinoPay 4.6.0</h3><p>See the <a href="https://github.com/comfino/x">full changelog</a>.</p>' .
            '<img src="https://comfino.pl/img/logo.png" alt="logo"><ul><li><strong>Fixed</strong> things</li></ul>'
        );

        $this->assertSame(
            '<h3>ComfinoPay 4.6.0</h3><p>See the full changelog.</p><ul><li><strong>Fixed</strong> things</li></ul>',
            $description
        );
    }

    public function testClearRemovesStateAndScheduledCheck(): void
    {
        ReleaseCheck::maybeSchedule(self::NOW);

        ReleaseCheck::clear();

        $this->assertFalse(get_option(ReleaseCheck::STATE_OPTION));
        $this->assertFalse(wp_next_scheduled(ReleaseCheck::CRON_HOOK));
    }

    private function assertNoCheck(): void
    {
        $this->assertFalse(ReleaseCheck::maybeSchedule(self::NOW));
        $this->runCron(self::NOW);

        $this->assertSame(0, $this->apiClient->getCallCount('getLatestPluginRelease'));
        $this->assertFalse(wp_next_scheduled(ReleaseCheck::CRON_HOOK));
        $this->assertFalse(get_option(ReleaseCheck::STATE_OPTION));
    }

    /**
     * Runs the scheduled release check event, as WP-Cron would.
     */
    private function runCron(int $now): void
    {
        if (wp_next_scheduled(ReleaseCheck::CRON_HOOK) !== false) {
            wp_clear_scheduled_hook(ReleaseCheck::CRON_HOOK);
            ReleaseCheck::run($now);
        }
    }
}
