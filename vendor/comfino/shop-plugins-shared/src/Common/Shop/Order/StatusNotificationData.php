<?php

declare(strict_types=1);

namespace Comfino\Common\Shop\Order;

final class StatusNotificationData
{
    /**
     * @var int|null
     */
    public $orderAmount;
    /**
     * @var int|null
     */
    public $promotionDiscountAmount;
    /**
     * @var int|null
     */
    public $loanAmount;
    /**
     * @var int|null
     */
    public $loanTerm;
    /**
     * @var string|null
     */
    public $loanType;
    /**
     * @var string|null
     */
    public $currency;
    public function __construct(?int $orderAmount = null, ?int $promotionDiscountAmount = null, ?int $loanAmount = null, ?int $loanTerm = null, ?string $loanType = null, ?string $currency = null)
    {
        $this->orderAmount = $orderAmount;
        $this->promotionDiscountAmount = $promotionDiscountAmount;
        $this->loanAmount = $loanAmount;
        $this->loanTerm = $loanTerm;
        $this->loanType = $loanType;
        $this->currency = $currency;
    }

    /**
     * @param array<string, mixed> $payload
     * @param string[] $invalidFields
     */
    public static function fromPayload(array $payload, array &$invalidFields = []): self
    {
        $invalidFields = [];

        $int = static function (string $key) use ($payload, &$invalidFields): ?int {
            if (!isset($payload[$key])) {
                return null;
            }

            if (is_int($payload[$key])) {
                return $payload[$key];
            }

            $invalidFields[] = $key;

            return null;
        };

        $string = static function (string $key) use ($payload, &$invalidFields): ?string {
            if (!isset($payload[$key])) {
                return null;
            }

            if (is_string($payload[$key])) {
                return $payload[$key];
            }

            $invalidFields[] = $key;

            return null;
        };

        return new self(
            $int('orderAmount'),
            $int('promotionDiscountAmount'),
            $int('loanAmount'),
            $int('loanTerm'),
            $string('loanType'),
            $string('currency')
        );
    }
}
