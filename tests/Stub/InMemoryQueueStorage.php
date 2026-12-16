<?php

namespace Comfino\Tests\Stub;

use Comfino\Common\Backend\Queue\QueuedRequest;
use Comfino\Common\Backend\Queue\RetryQueueStorageInterface;

/**
 * Request queue storage in memory: keeps rows by ID, honours the tenant filter, the due-at gate and
 * RetryQueueStorageInterface::UNSCOPED_TENANT, and can fail every write like a missing table.
 */
class InMemoryQueueStorage implements RetryQueueStorageInterface
{
    /** @var array<int, QueuedRequest> */
    public $rows = [];
    /** @var bool Every enqueue() throws, like a missing table */
    public $failOnEnqueue = false;
    /** @var bool Every count() throws, like a missing table */
    public $failOnCount = false;
    /** @var int */
    private $nextId = 1;

    public function enqueue($request): void
    {
        if ($this->failOnEnqueue) {
            throw new \RuntimeException('Table wp_comfino_request_queue does not exist.');
        }

        foreach ($this->rows as $row) {
            if ($row->dedupKey() === $request->dedupKey()) {
                return;
            }
        }

        $this->rows[$this->nextId] = $request->withId($this->nextId);
        ++$this->nextId;
    }

    public function peekBatch($limit, $tenantKey = null, $dueAt = null): array
    {
        $batch = [];

        foreach ($this->rows as $row) {
            if ($this->matches($row, $tenantKey) && ($dueAt === null || $row->availableAt <= $dueAt)) {
                $batch[] = $row;
            }
        }

        return array_slice($batch, 0, $limit);
    }

    public function update($request): void
    {
        $this->rows[$request->id] = $request;
    }

    public function remove($request): void
    {
        unset($this->rows[$request->id]);
    }

    public function count($tenantKey = null): int
    {
        if ($this->failOnCount) {
            throw new \RuntimeException('Table wp_comfino_request_queue does not exist.');
        }

        $count = 0;

        foreach ($this->rows as $row) {
            if ($this->matches($row, $tenantKey)) {
                ++$count;
            }
        }

        return $count;
    }

    public function pendingTenantKeys($dueAt = null): array
    {
        $keys = [];

        foreach ($this->rows as $row) {
            if (($dueAt === null || $row->availableAt <= $dueAt) && !in_array($row->tenantKey, $keys, true)) {
                $keys[] = $row->tenantKey;
            }
        }

        return $keys;
    }

    /**
     * @return QueuedRequest[]
     */
    public function getRowsOfType(string $operationType): array
    {
        return array_values(array_filter($this->rows, static function (QueuedRequest $row) use ($operationType): bool {
            return $row->operationType === $operationType;
        }));
    }

    private function matches(QueuedRequest $row, $tenantKey): bool
    {
        if ($tenantKey === null) {
            return true;
        }

        if ($tenantKey === RetryQueueStorageInterface::UNSCOPED_TENANT) {
            return $row->tenantKey === null || $row->tenantKey === '';
        }

        return $row->tenantKey === $tenantKey;
    }
}
