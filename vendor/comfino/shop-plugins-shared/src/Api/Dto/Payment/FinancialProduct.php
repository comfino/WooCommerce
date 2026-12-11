<?php

declare(strict_types=1);

namespace Comfino\Api\Dto\Payment;

class FinancialProduct
{
    /**
     * @var string
     */
    public $name;
    /**
     * @var LoanTypeEnum
     */
    public $type;
    /**
     * @var string
     */
    public $creditorName;
    /**
     * @var string
     */
    public $description;
    /**
     * @var string
     */
    public $icon;
    /**
     * @var int
     */
    public $instalmentAmount;
    /**
     * @var int
     */
    public $toPay;
    /**
     * @var int
     */
    public $loanTerm;
    /**
     * @var float
     */
    public $rrso;
    /**
     * @var string
     */
    public $representativeExample;
    /**
     * @var string|null
     */
    public $remarks;
    /**
     * @var LoanParameters[]
     */
    public $loanParameters;
    /**
     * @var int|null
     */
    public $initialPaymentValue;
    /**
     * @var float|null
     */
    public $initialPaymentRate;
    /**
     * @var int|null
     */
    public $redemptionPaymentValue;
    /**
     * @var float|null
     */
    public $redemptionPaymentRate;
    /**
     * @var float|null
     */
    public $offerRate;

    /**
     * @param string $name
     * @param LoanTypeEnum $type
     * @param string $creditorName
     * @param string $description
     * @param string $icon
     * @param int $instalmentAmount
     * @param int $toPay
     * @param int $loanTerm
     * @param float $rrso
     * @param string $representativeExample
     * @param string|null $remarks
     * @param LoanParameters[] $loanParameters
     * @param int|null $initialPaymentValue
     * @param float|null $initialPaymentRate
     * @param int|null $redemptionPaymentValue
     * @param float|null $redemptionPaymentRate
     * @param float|null $offerRate
     */
    public function __construct(
        string $name,
        LoanTypeEnum $type,
        string $creditorName,
        string $description,
        string $icon,
        int $instalmentAmount,
        int $toPay,
        int $loanTerm,
        float $rrso,
        string $representativeExample,
        ?string $remarks,
        array $loanParameters,
        ?int $initialPaymentValue = null,
        ?float $initialPaymentRate = null,
        ?int $redemptionPaymentValue = null,
        ?float $redemptionPaymentRate = null,
        ?float $offerRate = null
    ) {
        $this->name = $name;
        $this->type = $type;
        $this->creditorName = $creditorName;
        $this->description = $description;
        $this->icon = $icon;
        $this->instalmentAmount = $instalmentAmount;
        $this->toPay = $toPay;
        $this->loanTerm = $loanTerm;
        $this->rrso = $rrso;
        $this->representativeExample = $representativeExample;
        $this->remarks = $remarks;
        $this->loanParameters = $loanParameters;
        $this->initialPaymentValue = $initialPaymentValue;
        $this->initialPaymentRate = $initialPaymentRate;
        $this->redemptionPaymentValue = $redemptionPaymentValue;
        $this->redemptionPaymentRate = $redemptionPaymentRate;
        $this->offerRate = $offerRate;
    }
}
