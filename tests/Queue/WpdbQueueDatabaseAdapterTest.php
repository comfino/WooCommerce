<?php

namespace Comfino\Tests\Queue;

use Comfino\Common\Backend\Queue\QueuedRequest;
use Comfino\Common\Backend\Queue\QueueStorageException;
use Comfino\Common\Backend\Queue\SqlRetryQueueStorage;
use Comfino\Queue\WpdbQueueDatabaseAdapter;
use Comfino\Tests\Stub\WpdbDouble;

/**
 * The $wpdb layer of the shared queue storage: prefixed table name, prepared values, the affected-row count of the
 * insert and the lease claim, and database errors turned into exceptions without any output.
 */
class WpdbQueueDatabaseAdapterTest extends \PHPUnit_Framework_TestCase
{
    /** @var WpdbDouble */
    private $wpdb;
    /** @var WpdbQueueDatabaseAdapter */
    private $adapter;

    public function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new WpdbDouble();
        $this->wpdb->prefix = 'wp_3_';
        $this->adapter = new WpdbQueueDatabaseAdapter($this->wpdb);
    }

    public function testTableNameCarriesTheSitePrefix(): void
    {
        $this->assertSame('wp_3_comfino_request_queue', $this->adapter->tableName());
    }

    public function testValuesAreQuotedThroughPrepare(): void
    {
        $this->assertSame('NULL', $this->adapter->quote(null));
        $this->assertSame('42', $this->adapter->quote(42));
        $this->assertSame("'O\\'Reilly; DROP TABLE x'", $this->adapter->quote("O'Reilly; DROP TABLE x"));
    }

    public function testInsertReturnsTheNewId(): void
    {
        $this->wpdb->queryResolver = static function (string $sql, WpdbDouble $db): int {
            $db->insert_id = 17;

            return 1;
        };

        $id = $this->adapter->insertIgnore(
            'wp_3_comfino_request_queue',
            [
                'operation_type' => 'cancel_order',
                'payload' => '{"orderId":"1\'2"}',
                'tenant_key' => null,
                'attempts' => 0,
            ]
        );

        $this->assertSame(17, $id);
        $this->assertSame(
            "INSERT IGNORE INTO `wp_3_comfino_request_queue` (`operation_type`, `payload`, `tenant_key`, `attempts`) " .
            "VALUES ('cancel_order', '{\\\"orderId\\\":\\\"1\\'2\\\"}', NULL, 0)",
            $this->wpdb->queries[0]
        );
    }

    public function testDuplicateInsertReturnsNull(): void
    {
        // INSERT IGNORE of an existing dedup key: no row affected.
        $this->wpdb->queryResolver = static function (string $sql, WpdbDouble $db): int {
            $db->insert_id = 99;

            return 0;
        };

        $this->assertNull($this->adapter->insertIgnore('wp_3_comfino_request_queue', ['dedup_key' => 'k']));
    }

    public function testInvalidIdentifiersAreRefused(): void
    {
        foreach ([['wp_x`; DROP', ['a' => 1]], ['wp_ok', ['a`b' => 1]], ['wp_ok', []]] as list($table, $row)) {
            try {
                $this->adapter->insertIgnore($table, $row);
                $this->fail('An invalid identifier must be refused.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame([], $this->wpdb->queries);
            }
        }
    }

    public function testLeaseClaimReturnsTheAffectedRowCount(): void
    {
        $this->wpdb->queryResolver = static function (): int {
            return 3;
        };

        $this->assertSame(3, $this->adapter->execute('UPDATE `wp_3_comfino_request_queue` SET locked_at = 1'));
    }

    public function testDatabaseErrorsBecomeExceptionsWithErrorsSuppressed(): void
    {
        $this->wpdb->queryResolver = static function () {
            return false;
        };
        $this->wpdb->resultsResolver = static function () {
            return false;
        };

        foreach (['execute', 'fetchAll'] as $method) {
            try {
                $this->adapter->$method('SELECT 1');
                $this->fail("$method() must throw on a database error.");
            } catch (\RuntimeException $e) {
                $this->assertContains('Simulated database error', $e->getMessage());
            }
        }

        // Suppressed for each call, then restored.
        $this->assertSame([true, false, true, false], $this->wpdb->suppressErrorsCalls);
    }

    public function testSharedStorageClaimsRowsThroughTheAdapter(): void
    {
        $now = time();
        $row = [
            'request_id' => '5',
            'operation_type' => 'cancel_order',
            'payload' => '{"orderId":"123","wcOrderId":123}',
            'attempts' => '1',
            'dedup_key' => 'x',
            'tenant_key' => null,
            'last_error' => null,
            'created_at' => (string) $now,
            'available_at' => '0',
            'locked_at' => (string) $now,
        ];
        $this->wpdb->resultsResolver = static function (string $sql) use ($row): array {
            return strpos($sql, 'SELECT request_id FROM') === 0 ? [['request_id' => '5']] : [$row];
        };
        $this->wpdb->queryResolver = static function (): int {
            return 1;
        };

        $batch = (new SqlRetryQueueStorage($this->adapter))->peekBatch(10);

        $this->assertCount(1, $batch);
        $this->assertInstanceOf(QueuedRequest::class, $batch[0]);
        $this->assertSame(['orderId' => '123', 'wcOrderId' => 123], $batch[0]->payload);
        $this->assertSame(1, $batch[0]->attempts);
        $this->assertContains('UPDATE `wp_3_comfino_request_queue` SET locked_at =', $this->wpdb->queries[1]);
    }

    public function testSharedStorageWrapsAdapterFailures(): void
    {
        $this->wpdb->resultsResolver = static function () {
            return false;
        };

        $this->expectException(QueueStorageException::class);

        (new SqlRetryQueueStorage($this->adapter))->count();
    }
}
