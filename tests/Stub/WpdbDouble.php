<?php

namespace Comfino\Tests\Stub;

/**
 * $wpdb double for the request queue: records every statement, quotes prepared values like wpdb::prepare(), answers
 * reads and writes through optional resolvers and simulates database errors (a resolver returning false).
 */
class WpdbDouble
{
    public $prefix = 'wp_';
    public $charset = 'utf8mb4';
    public $collate = 'utf8mb4_unicode_ci';
    public $last_error = '';
    public $insert_id = 0;
    public $rows_affected = 0;
    /** @var string[] Every statement run through query(), get_results() or get_var() */
    public $queries = [];
    /** @var bool[] Values passed to suppress_errors() */
    public $suppressErrorsCalls = [];
    /** @var callable|null fn(string $sql): array|false - rows of a read, false for a database error */
    public $resultsResolver;
    /** @var callable|null fn(string $sql, WpdbDouble $db): int|bool - result of a write, false for a database error */
    public $queryResolver;
    /** @var bool */
    private $suppressErrors = false;

    public function prepare($query, ...$args): string
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }

        $index = 0;

        return preg_replace_callback(
            '/%[sd]/',
            static function (array $match) use ($args, &$index): string {
                $value = $args[$index++] ?? '';

                return $match[0] === '%d' ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
            },
            (string) $query
        );
    }

    public function get_results($query, $output = 'OBJECT')
    {
        $this->queries[] = (string) $query;
        $rows = $this->resultsResolver !== null ? call_user_func($this->resultsResolver, (string) $query) : [];

        if ($rows === false) {
            $this->last_error = 'Simulated database error';

            return null;
        }

        return $rows;
    }

    public function get_var($query)
    {
        $rows = $this->get_results($query);

        if (!is_array($rows) || $rows === []) {
            return null;
        }

        $firstRow = (array) reset($rows);

        return reset($firstRow);
    }

    public function query($query)
    {
        $this->queries[] = (string) $query;
        $this->rows_affected = 0;
        $result = $this->queryResolver !== null ? call_user_func($this->queryResolver, (string) $query, $this) : 0;

        if ($result === false) {
            $this->last_error = 'Simulated database error';

            return false;
        }

        if (is_int($result)) {
            $this->rows_affected = $result;
        }

        return $result;
    }

    public function suppress_errors($suppress = true): bool
    {
        $previous = $this->suppressErrors;
        $this->suppressErrors = (bool) $suppress;
        $this->suppressErrorsCalls[] = (bool) $suppress;

        return $previous;
    }

    public function esc_like($text): string
    {
        return addcslashes((string) $text, '_%\\');
    }

    public function db_version(): string
    {
        return '8.0.0';
    }
}
