<?php

declare(strict_types=1);

namespace Comfino\Common\Shop\Order;

use Comfino\Shop\Order\CartInterface;
use Comfino\Shop\Order\CartTrait;

final class OrderSnapshot
{
    /**
     * @var \Comfino\Shop\Order\CartInterface
     */
    private $cart;
    /**
     * @var int
     */
    private $totalAmount;
    /**
     * @var string
     */
    private $currency;
    /**
     * @var string|null
     */
    private $loanType;
    /**
     * @var int|null
     */
    private $loanTerm;
    /**
     * @var string|null
     */
    private $orderStatus;
    use CartTrait;

    public function __construct(CartInterface $cart, int $totalAmount, string $currency, ?string $loanType = null, ?int $loanTerm = null, ?string $orderStatus = null)
    {
        $this->cart = $cart;
        $this->totalAmount = $totalAmount;
        $this->currency = $currency;
        $this->loanType = $loanType;
        $this->loanTerm = $loanTerm;
        $this->orderStatus = $orderStatus;
    }

    /**
     * @return array{orderStatus: string|null, order: array, cart: array}
     */
    public function toArray(): array
    {
        return [
            'orderStatus' => $this->orderStatus,
            'order' => [
                'totalAmount' => $this->totalAmount,
                'currency' => $this->currency,
                'loanType' => $this->loanType,
                'loanTerm' => $this->loanTerm,
            ],
            'cart' => $this->getCartAsArray($this->cart),
        ];
    }
}
