<?php

namespace Comfino\Tests\Queue;

use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Queue\QueueBootstrap;
use Comfino\Tests\Stub\WpdbDouble;
use Comfino\Tests\TestState;

/**
 * The queue table and the scheduled drain over the plugin's life: created once per schema version (activation,
 * upgrade, first request after an update), retried at most hourly when creation fails, the drain scheduled while the
 * queue is on, and everything removed on uninstall.
 */
class QueueSchemaLifecycleTest extends \PHPUnit_Framework_TestCase
{
    /** @var WpdbDouble */
    private $wpdb;
    /** @var mixed */
    private $originalWpdb;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();

        $this->originalWpdb = $GLOBALS['wpdb'] ?? null;
        $this->wpdb = new WpdbDouble();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    public function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->originalWpdb;
        unset($GLOBALS['comfino_test_did_actions']);

        TestState::reset();

        parent::tearDown();
    }

    public function testTableIsCreatedOnceWithTheSiteCharset(): void
    {
        $this->assertTrue(QueueBootstrap::ensureTable());
        $this->assertTrue(QueueBootstrap::ensureTable());
        $this->assertTrue(QueueBootstrap::ensureTable(true));

        $this->assertCount(1, $this->wpdb->queries, 'The schema version option gates every later call.');
        $this->assertStringStartsWith(
            'CREATE TABLE IF NOT EXISTS `wp_comfino_request_queue`',
            $this->wpdb->queries[0]
        );
        $this->assertContains('utf8mb4', $this->wpdb->queries[0]);
        $this->assertStringEndsWith(' COLLATE=utf8mb4_unicode_ci', $this->wpdb->queries[0]);
        $this->assertTrue(QueueBootstrap::isTableReady());
        $this->assertSame(QueueBootstrap::SCHEMA_VERSION, get_option(QueueBootstrap::SCHEMA_VERSION_OPTION));
    }

    public function testMultisiteTableUsesTheSitePrefix(): void
    {
        $this->wpdb->prefix = 'wp_7_';

        $this->assertSame('wp_7_comfino_request_queue', QueueBootstrap::getTableName());
    }

    public function testFailedCreationIsRetriedAtMostHourlyUnlessForced(): void
    {
        $this->wpdb->queryResolver = static function () {
            return false;
        };

        $this->assertFalse(QueueBootstrap::ensureTable());
        $this->assertFalse(QueueBootstrap::ensureTable());
        $this->assertCount(1, $this->wpdb->queries, 'Within the hour no further attempt on page loads.');
        $this->assertFalse(QueueBootstrap::isTableReady());

        // Activation and upgrade force an attempt.
        $this->wpdb->queryResolver = null;

        $this->assertTrue(QueueBootstrap::ensureTable(true));
        $this->assertCount(2, $this->wpdb->queries);
        $this->assertFalse(get_transient(QueueBootstrap::TABLE_RETRY_TRANSIENT));
    }

    public function testInvalidCollationIsNotAppended(): void
    {
        $this->wpdb->collate = "utf8mb4_bin'; DROP TABLE wp_users; --";

        QueueBootstrap::ensureTable(true);

        $this->assertNotContains('DROP TABLE wp_users', $this->wpdb->queries[0]);
        $this->assertNotContains(' COLLATE=', $this->wpdb->queries[0]);
    }

    public function testDrainIsScheduledThroughWpCronWithoutActionScheduler(): void
    {
        // Before init nothing is scheduled.
        QueueBootstrap::ensureDrainScheduled(true);

        $this->assertArrayNotHasKey(QueueBootstrap::DRAIN_HOOK, $GLOBALS['comfino_test_cron_events'] ?? []);

        $GLOBALS['comfino_test_did_actions'] = ['init' => 1];

        QueueBootstrap::ensureDrainScheduled(true);

        $this->assertArrayHasKey(QueueBootstrap::DRAIN_HOOK, $GLOBALS['comfino_test_cron_events']);
        $this->assertSame(
            QueueBootstrap::CRON_SCHEDULE,
            $GLOBALS['comfino_test_cron_recurrences'][QueueBootstrap::DRAIN_HOOK]
        );
        $this->assertNotNull(QueueBootstrap::getNextScheduledDrain());
    }

    public function testQueueOffRemovesTheScheduledDrain(): void
    {
        $GLOBALS['comfino_test_did_actions'] = ['init' => 1];

        QueueBootstrap::ensureDrainScheduled(true);
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_RETRY_QUEUE_ENABLED', false);
        QueueBootstrap::ensureDrainScheduled(true);

        $this->assertArrayNotHasKey(QueueBootstrap::DRAIN_HOOK, $GLOBALS['comfino_test_cron_events']);
        $this->assertNull(QueueBootstrap::getNextScheduledDrain());
    }

    public function testDeactivationRemovesTheScheduledDrain(): void
    {
        $GLOBALS['comfino_test_did_actions'] = ['init' => 1];

        QueueBootstrap::ensureDrainScheduled(true);
        QueueBootstrap::unscheduleDrain();

        $this->assertArrayNotHasKey(QueueBootstrap::DRAIN_HOOK, $GLOBALS['comfino_test_cron_events']);
        $this->assertFalse(get_transient(QueueBootstrap::SCHEDULE_CHECK_TRANSIENT));
    }

    public function testUninstallDropsTheTableAndForgetsTheSchema(): void
    {
        $GLOBALS['comfino_test_did_actions'] = ['init' => 1];

        QueueBootstrap::ensureTable(true);
        QueueBootstrap::ensureDrainScheduled(true);

        QueueBootstrap::uninstall();

        $this->assertContains('DROP TABLE IF EXISTS `wp_comfino_request_queue`;', $this->wpdb->queries);
        $this->assertArrayNotHasKey(QueueBootstrap::DRAIN_HOOK, $GLOBALS['comfino_test_cron_events']);
        $this->assertFalse(get_option(QueueBootstrap::SCHEMA_VERSION_OPTION));
        $this->assertFalse(QueueBootstrap::isTableReady());
    }

    public function testUninstallWithoutActionSchedulerRemovesItsPendingDrains(): void
    {
        $this->wpdb->resultsResolver = static function (string $sql): array {
            return strpos($sql, 'SHOW TABLES LIKE') === 0 ? [['name' => 'wp_actionscheduler_actions']] : [];
        };

        QueueBootstrap::uninstall();

        $this->assertContains(
            'DELETE FROM `wp_actionscheduler_actions` ' .
                "WHERE hook = 'comfino_process_request_queue' AND status = 'pending'",
            $this->wpdb->queries
        );
    }

    public function testLifecycleIsWiredIntoTheEntryPoints(): void
    {
        $entry = file_get_contents(__DIR__ . '/../../comfino-payment-gateway.php');
        $main = file_get_contents(__DIR__ . '/../../src/Main.php');

        $this->assertContains('QueueBootstrap::ensureTable()', $entry);
        $this->assertContains('QueueBootstrap::ensureTable(true)', $entry);
        $this->assertContains(
            "register_deactivation_hook(__FILE__, [\$comfino_payment_gateway, 'deactivation'])",
            $entry
        );
        $this->assertContains('QueueBootstrap::unscheduleDrain()', $entry);
        $this->assertContains('QueueBootstrap::uninstall()', $main);
        $this->assertContains('QueueBootstrap::registerHooks()', $main);
    }
}
