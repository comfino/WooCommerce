<?php

declare(strict_types=1);

namespace Comfino\Common\Shop\Order;

interface OrderSnapshotProviderInterface
{
    /**
     * @param string $externalId
     */
    public function getOrderSnapshot($externalId): ?OrderSnapshot;
}
