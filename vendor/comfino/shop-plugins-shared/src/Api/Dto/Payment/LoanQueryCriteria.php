<?php

declare(strict_types=1);

namespace Comfino\Api\Dto\Payment;

class LoanQueryCriteria
{
    /**
     * @var int
     */
    public $loanAmount;
    /**
     * @var int|null
     */
    public $loanTerm;
    /**
     * @var LoanTypeEnum|null
     */
    public $loanType;
    /**
     * @var int|null
     */
    public $priceModifier;
    /**
     * @var LoanTypeEnum[]|null
     */
    public $productTypes;
    /**
     * @var string|null
     */
    public $taxId;
    /**
     * @var AllowedProductConfig[]|null
     */
    public $allowedProductsConfig;

    /**
     * @param int $loanAmount
     * @param int|null $loanTerm
     * @param LoanTypeEnum|null $loanType
     * @param int|null $priceModifier
     * @param LoanTypeEnum[]|null $productTypes
     * @param string|null $taxId
     * @param AllowedProductConfig[]|null $allowedProductsConfig
     */
    public function __construct(int $loanAmount, ?int $loanTerm = null, ?LoanTypeEnum $loanType = null, ?int $priceModifier = null, ?array $productTypes = null, ?string $taxId = null, ?array $allowedProductsConfig = null)
    {
        $this->loanAmount = $loanAmount;
        $this->loanTerm = $loanTerm;
        $this->loanType = $loanType;
        $this->priceModifier = $priceModifier;
        $this->productTypes = $productTypes;
        $this->taxId = $taxId;
        $this->allowedProductsConfig = $allowedProductsConfig;
    }
}
