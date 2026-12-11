<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Queue;

interface NotDueCountingStorageInterface
{
    /**
     * @param string|null $tenantKey
     * @param int $now
     */
    public function countNotDue($now, $tenantKey = null): int;
}
