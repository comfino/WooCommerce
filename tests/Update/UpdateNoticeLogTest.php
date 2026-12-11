<?php

namespace Comfino\Tests\Update;

use Comfino\Main;
use Comfino\Tests\TestState;
use Comfino\Update\UpdateNoticeLog;

/**
 * Local record of the new release notice and the summary sent with the release check (port of the PrestaShop
 * UpdateNoticeLogTest).
 */
class UpdateNoticeLogTest extends \PHPUnit_Framework_TestCase
{
    const ROOT = __DIR__ . '/../..';
    const DAY = 86400;
    const NOW = 1800000000;

    public function setUp(): void
    {
        parent::setUp();

        TestState::reset();
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testNothingToSendBeforeAnyEvent(): void
    {
        $this->assertNull(UpdateNoticeLog::getReport('4.5.0', self::NOW));
    }

    public function testShownIsCountedOncePerDay(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW);
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW + 60);
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW + self::DAY);

        $notice = UpdateNoticeLog::getReport('4.5.0', self::NOW + self::DAY)['notices'][0];

        $this->assertSame('4.5.1', $notice['version']);
        $this->assertSame(self::NOW, $notice['firstShownAt']);
        $this->assertSame(self::NOW + self::DAY, $notice['lastShownAt']);
        $this->assertSame(2, $notice['shownDays']);
    }

    public function testShownTwiceOnTheSameDayIsNotWrittenAgain(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW);

        $stored = get_option(UpdateNoticeLog::OPTION);

        // A marker: a second write on the same day would replace the stored value.
        update_option(UpdateNoticeLog::OPTION, $stored . ' ');
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW + 60);

        $this->assertSame($stored . ' ', get_option(UpdateNoticeLog::OPTION));
    }

    public function testReleaseNotesAndDismissalAreRecorded(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW);
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_RELEASE_NOTES, '4.5.1', self::NOW + 10);
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_DISMISSED, '4.5.1', self::NOW + 20);

        $notice = UpdateNoticeLog::getReport('4.5.0', self::NOW + 30)['notices'][0];

        $this->assertSame(self::NOW + 10, $notice['releaseNotesOpenedAt']);
        $this->assertSame(self::NOW + 20, $notice['dismissedAt']);
    }

    public function testUnknownEventsAndMalformedVersionsAreRefused(): void
    {
        $this->assertFalse(UpdateNoticeLog::record('clicked', '4.5.1', self::NOW));
        $this->assertFalse(UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1<script>', self::NOW));
        $this->assertFalse(UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '', self::NOW));
        $this->assertNull(UpdateNoticeLog::getReport('4.5.0', self::NOW));
    }

    /**
     * The first check only remembers the installed version; a later different version is an update.
     */
    public function testVersionChangeIsRecordedAsAnUpdate(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW);

        $first = UpdateNoticeLog::getReport('4.5.0', self::NOW);

        $this->assertSame('4.5.0', $first['installedVersion']);
        $this->assertSame([], $first['updates']);

        $second = UpdateNoticeLog::getReport('4.5.1', self::NOW + self::DAY);

        $this->assertSame('4.5.1', $second['installedVersion']);
        $this->assertSame([['from' => '4.5.0', 'to' => '4.5.1', 'at' => self::NOW + self::DAY]], $second['updates']);
        $this->assertSame(
            '4.5.1',
            $second['notices'][0]['version'],
            'The notice stays, so the update can be attributed to it.'
        );
    }

    /**
     * A resend after a failed check repeats the same values: the summary is a snapshot, not new events.
     */
    public function testSummaryIsTheSameOnResend(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW);

        $this->assertSame(
            UpdateNoticeLog::getReport('4.5.0', self::NOW + 60),
            UpdateNoticeLog::getReport('4.5.0', self::NOW + 120)
        );
    }

    public function testOldEntriesAreDroppedAndListsStaySmall(): void
    {
        UpdateNoticeLog::record(
            UpdateNoticeLog::EVENT_SHOWN,
            '4.4.9',
            self::NOW - UpdateNoticeLog::RETENTION_SECONDS - self::DAY
        );

        foreach (['4.5.1', '4.5.2', '4.5.3', '4.5.4'] as $i => $version) {
            UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, $version, self::NOW + $i * self::DAY);
        }

        $versions = array_column(
            UpdateNoticeLog::getReport('4.5.0', self::NOW + 4 * self::DAY)['notices'],
            'version'
        );

        $this->assertSame(['4.5.4', '4.5.3', '4.5.2'], $versions);
    }

    public function testMalformedStoredRecordStartsEmpty(): void
    {
        update_option(UpdateNoticeLog::OPTION, '{"v":99,"notices":"x"}');

        $this->assertSame(UpdateNoticeLog::emptyState(), UpdateNoticeLog::load());

        update_option(UpdateNoticeLog::OPTION, ['not' => 'json']);

        $this->assertSame(UpdateNoticeLog::emptyState(), UpdateNoticeLog::load());
    }

    public function testSummaryHoldsNoUserData(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW);
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_DISMISSED, '4.5.1', self::NOW);

        $report = UpdateNoticeLog::getReport('4.5.0', self::NOW);

        $this->assertSame(['v', 'installedVersion', 'notices', 'updates'], array_keys($report));
        $this->assertSame(
            ['version', 'firstShownAt', 'lastShownAt', 'shownDays', 'releaseNotesOpenedAt', 'dismissedAt'],
            array_keys($report['notices'][0])
        );
    }

    public function testRecordIsDeletedOnUninstall(): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, '4.5.1', self::NOW);

        $this->assertNotFalse(get_option(UpdateNoticeLog::OPTION));

        Main::setPluginDirectory('/test/plugin/dir');
        Main::setPluginFile('/test/plugin/dir/plugin.php');
        Main::uninstall('/test/uninstall/dir');

        $this->assertFalse(get_option(UpdateNoticeLog::OPTION));
    }

    public function testWiring(): void
    {
        $this->assertContains(
            'UpdateNoticeLog::getReport(PaymentGateway::VERSION, $now)',
            file_get_contents(self::ROOT . '/src/Update/ReleaseCheck.php')
        );
        $this->assertContains(
            'UpdateNoticeLog::record(UpdateNoticeLog::EVENT_DISMISSED, $version);',
            file_get_contents(self::ROOT . '/src/Update/ReleaseNotice.php')
        );
        $this->assertContains('UpdateNoticeLog::clear();', file_get_contents(self::ROOT . '/src/Main.php'));

        $pluginFile = file_get_contents(self::ROOT . '/comfino-payment-gateway.php');

        $this->assertContains('ReleaseNotice::recordShown($githubVersion);', $pluginFile);
        $this->assertContains("event: 'release_notes'", $pluginFile);
        $this->assertContains("'wp_ajax_' . ReleaseNotice::EVENT_ACTION", $pluginFile);
    }
}
