<?php

namespace Comfino\Queue;

use Comfino\Common\Backend\Queue\QueueDatabaseAdapterInterface;
use Comfino\Common\Backend\Queue\QueueSchema;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WordPress database layer ($wpdb) of the shared SqlRetryQueueStorage, which writes the SQL of the request queue and
 * wraps every failure thrown here in a QueueStorageException.
 *
 * The storage builds its statements with integers formatted by sprintf('%d') and every other value passed through
 * quote(), which is $wpdb->prepare('%s'). The table name comes from $wpdb->prefix and the fixed QueueSchema::TABLE; it
 * cannot be a placeholder, so the statements are run as built (the phpcs exceptions below).
 *
 * Database errors are not printed (the queue runs inside webhooks and storefront requests): they are suppressed for the
 * call and turned into exceptions.
 */
final class WpdbQueueDatabaseAdapter implements QueueDatabaseAdapterInterface
{
    private const VALID_IDENTIFIER = '/^[A-Za-z0-9_]+$/';

    /** @var \wpdb|object|null */
    private $wpdb;

    /**
     * @param \wpdb|object|null $wpdb Database object, the global $wpdb when null
     */
    public function __construct($wpdb = null)
    {
        $this->wpdb = $wpdb;
    }

    public function fetchAll($sql): array
    {
        $db = $this->getDb();
        $suppressErrors = $db->suppress_errors(true);
        $db->last_error = '';

        try {
            // Queue SQL of SqlRetryQueueStorage: values through quote(), table name from $wpdb->prefix.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
            $rows = $db->get_results((string) $sql, ARRAY_A);
            $lastError = (string) $db->last_error;
        } finally {
            $db->suppress_errors($suppressErrors);
        }

        if ($lastError !== '') {
            throw new \RuntimeException(esc_html('Queue query failed: ' . $lastError));
        }

        return is_array($rows) ? array_values($rows) : [];
    }

    public function execute($sql): int
    {
        $db = $this->getDb();
        $suppressErrors = $db->suppress_errors(true);
        $db->last_error = '';

        try {
            // Queue SQL of SqlRetryQueueStorage: values through quote(), table name from $wpdb->prefix.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
            $result = $db->query((string) $sql);
            $lastError = (string) $db->last_error;
        } finally {
            $db->suppress_errors($suppressErrors);
        }

        if ($result === false || $lastError !== '') {
            throw new \RuntimeException(esc_html('Queue statement failed: ' . $lastError));
        }

        return (int) $db->rows_affected;
    }

    public function insertIgnore($table, $row): ?int
    {
        if (!is_string($table) || preg_match(self::VALID_IDENTIFIER, $table) !== 1 || empty($row)) {
            throw new \InvalidArgumentException('Invalid queue insert.');
        }

        foreach (array_keys($row) as $column) {
            if (preg_match(self::VALID_IDENTIFIER, (string) $column) !== 1) {
                throw new \InvalidArgumentException('Invalid queue column name.');
            }
        }

        $affectedRows = $this->execute(sprintf(
            'INSERT IGNORE INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', array_keys($row)),
            implode(', ', array_map([$this, 'quote'], array_values($row)))
        ));

        // Nothing inserted: a row with the same dedup key is already queued.
        return $affectedRows > 0 ? (int) $this->getDb()->insert_id : null;
    }

    public function quote($value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return $this->getDb()->prepare('%s', (string) $value);
    }

    public function tableName(): string
    {
        return $this->getDb()->prefix . QueueSchema::TABLE;
    }

    /**
     * @return \wpdb|object
     */
    private function getDb()
    {
        if ($this->wpdb !== null) {
            return $this->wpdb;
        }

        global $wpdb;

        return $wpdb;
    }
}
