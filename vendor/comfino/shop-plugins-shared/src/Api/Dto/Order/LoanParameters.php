<?php

declare(strict_types=1);

namespace Comfino\Api\Dto\Order;

use Comfino\Api\Dto\Payment\LoanTypeEnum;

class LoanParameters
{
    /**
     * @var int
     */
    public $amount;
    /**
     * @var int|null
     */
    public $maxAmount;
    /**
     * @var int
     */
    public $term;
    /**
     * @var LoanTypeEnum
     */
    public $type;
    /**
     * @var LoanTypeEnum[]|null
     */
    public $allowedProductTypes;

    /**
     * @param int $amount
     * @param int|null $maxAmount
     * @param int $term
     * @param LoanTypeEnum $type
     * @param LoanTypeEnum[]|null $allowedProductTypes
     */
    public function __construct(
        int $amount,
        ?int $maxAmount,
        int $term,
        LoanTypeEnum $type,
        ?array $allowedProductTypes
    ) {
        $this->amount = $amount;
        $this->maxAmount = $maxAmount;
        $this->term = $term;
        $this->type = $type;
        $this->allowedProductTypes = $allowedProductTypes;
    }
}
