<?php

declare(strict_types=1);

namespace Comfino\Shop\Order;

interface OrderInterface
{
    /**
     * @return string
     */
    public function getId(): string;

    /**
     * @return string|null
     */
    public function getNotifyUrl(): ?string;

    /**
     * @return string
     */
    public function getReturnUrl(): string;

    /**
     * @return LoanParametersInterface
     */
    public function getLoanParameters(): LoanParametersInterface;

    /**
     * @return CartInterface
     */
    public function getCart(): CartInterface;

    /**
     * @return CustomerInterface
     */
    public function getCustomer(): CustomerInterface;

    /**
     * @return SellerInterface|null
     */
    public function getSeller(): ?SellerInterface;

    /**
     * @return string|null
     */
    public function getAccountNumber(): ?string;

    /**
     * @return string|null
     */
    public function getTransferTitle(): ?string;

    /**
     * @return \Comfino\Api\Dto\Payment\AllowedProductConfig[]|null
     */
    public function getAllowedProductsConfig(): ?array;

    /**
     * @return string|null
     */
    public function getPromoCode(): ?string;

    /**
     * @return bool|null
     */
    public function getDirectRedirect(): ?bool;
}
