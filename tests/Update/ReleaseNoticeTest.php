<?php

namespace Comfino\Tests\Update;

use Comfino\Tests\TestState;
use Comfino\Update\ReleaseNotice;
use Comfino\Update\UpdateNoticeLog;

/**
 * admin-ajax handlers of the new release notice: nonce and manage_woocommerce checks, per-user dismissal and the
 * notice usage they record (UN2, UN3).
 */
class ReleaseNoticeTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        TestState::reset();

        $GLOBALS['comfino_test_user_caps'] = ['manage_woocommerce'];
    }

    public function tearDown(): void
    {
        $_POST = [];

        TestState::reset();

        parent::tearDown();
    }

    public function testDismissalNeedsAValidNonce(): void
    {
        $_POST = ['nonce' => 'forged', 'version' => '9.9.9'];

        ReleaseNotice::handleDismissal();

        $this->assertRefused();
        $this->assertSame('', get_user_meta(get_current_user_id(), ReleaseNotice::DISMISSED_META, true));
    }

    public function testDismissalNeedsManageWooCommerce(): void
    {
        $GLOBALS['comfino_test_user_caps'] = ['read'];
        $_POST = ['nonce' => wp_create_nonce(ReleaseNotice::DISMISS_NONCE), 'version' => '9.9.9'];

        ReleaseNotice::handleDismissal();

        $this->assertRefused();
        $this->assertSame('', get_user_meta(get_current_user_id(), ReleaseNotice::DISMISSED_META, true));
    }

    public function testDismissalIsStoredPerUserAndRecorded(): void
    {
        $_POST = ['nonce' => wp_create_nonce(ReleaseNotice::DISMISS_NONCE), 'version' => '9.9.9'];

        ReleaseNotice::handleDismissal();

        $this->assertTrue($GLOBALS['comfino_test_json_responses'][0]['success']);
        $this->assertSame('9.9.9', get_user_meta(get_current_user_id(), ReleaseNotice::DISMISSED_META, true));
        $this->assertNotNull(UpdateNoticeLog::load()['notices']['9.9.9']['dismissedAt']);
    }

    /**
     * The dismissal nonce does not authorize the event action and vice versa.
     */
    public function testEventNeedsItsOwnNonce(): void
    {
        $_POST = [
            'nonce' => wp_create_nonce(ReleaseNotice::DISMISS_NONCE),
            'event' => UpdateNoticeLog::EVENT_RELEASE_NOTES,
            'version' => '9.9.9',
        ];

        ReleaseNotice::handleEvent();

        $this->assertRefused();
    }

    public function testEventNeedsManageWooCommerce(): void
    {
        $GLOBALS['comfino_test_user_caps'] = [];
        $_POST = [
            'nonce' => wp_create_nonce(ReleaseNotice::EVENT_NONCE),
            'event' => UpdateNoticeLog::EVENT_RELEASE_NOTES,
            'version' => '9.9.9',
        ];

        ReleaseNotice::handleEvent();

        $this->assertRefused();
    }

    public function testReleaseNotesOpeningIsRecorded(): void
    {
        $_POST = [
            'nonce' => wp_create_nonce(ReleaseNotice::EVENT_NONCE),
            'event' => UpdateNoticeLog::EVENT_RELEASE_NOTES,
            'version' => '9.9.9',
        ];

        ReleaseNotice::handleEvent();

        $this->assertTrue($GLOBALS['comfino_test_json_responses'][0]['success']);
        $this->assertNotNull(UpdateNoticeLog::load()['notices']['9.9.9']['releaseNotesOpenedAt']);
    }

    /**
     * "shown" is recorded server-side when the notice is rendered and "dismissed" by the dismissal handler only.
     */
    public function testOtherEventsAndMalformedVersionsAreRefused(): void
    {
        $nonce = wp_create_nonce(ReleaseNotice::EVENT_NONCE);

        foreach ([['shown', '9.9.9'], ['dismissed', '9.9.9'], ['release_notes', '9.9']] as list($event, $version)) {
            $_POST = ['nonce' => $nonce, 'event' => $event, 'version' => $version];

            ReleaseNotice::handleEvent();
        }

        $this->assertCount(3, $GLOBALS['comfino_test_json_responses']);

        foreach ($GLOBALS['comfino_test_json_responses'] as $response) {
            $this->assertFalse($response['success']);
            $this->assertSame(400, $response['status']);
        }

        $this->assertSame(UpdateNoticeLog::emptyState(), UpdateNoticeLog::load());
    }

    public function testShownIsRecordedOncePerDay(): void
    {
        ReleaseNotice::recordShown('9.9.9');
        ReleaseNotice::recordShown('9.9.9');

        $this->assertSame(1, UpdateNoticeLog::load()['notices']['9.9.9']['shownDays']);
    }

    private function assertRefused(): void
    {
        $this->assertCount(1, $GLOBALS['comfino_test_json_responses']);
        $this->assertFalse($GLOBALS['comfino_test_json_responses'][0]['success']);
        $this->assertSame(UpdateNoticeLog::emptyState(), UpdateNoticeLog::load());
    }
}
