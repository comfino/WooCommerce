<?php

namespace Comfino\Order;

use Comfino\Api\Exception\NotFound;
use Comfino\Api\Exception\RequestValidationError;
use Comfino\Api\Exception\ServiceUnavailable;
use Comfino\Common\Shop\Order\OrderSnapshot;
use Comfino\Common\Shop\Order\OrderSnapshotProviderInterface;
use Comfino\Common\Shop\Order\StatusApplicationContext;
use Comfino\Common\Shop\Order\StatusManager;
use Comfino\Common\Shop\OrderStatusAdapterInterface;
use Comfino\Configuration\ConfigManager;
use Comfino\DebugLogger;
use Comfino\ErrorLogger;
use Comfino\Extended\Api\Dto\Plugin\ErrorCategory;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\PaymentGateway;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Adapter for handling order status updates from ComfinoPay API webhooks.
 *
 * This class implements the OrderStatusAdapterInterface from the shared library
 * and provides WooCommerce-specific logic for updating order statuses based on
 * payment status changes received from ComfinoPay API.
 *
 * Supports two order identification modes:
 * - Legacy: Numeric order ID (e.g., "12345")
 * - Modern: Order reference string (e.g., "XKTARQXWV")
 *
 * Status update flow:
 * 1. Loads order by ID or reference.
 * 2. Validates order is paid via ComfinoPay.
 * 3. For "accepted", checks the amounts first: on a mismatch the order is left unchanged.
 * 4. Maps ComfinoPay status to internal WooCommerce status and applies it.
 *
 * It also answers the status notification with the order's cart and totals (OrderSnapshotProviderInterface).
 */
class StatusAdapter implements OrderStatusAdapterInterface, OrderSnapshotProviderInterface
{
    private static $loggedStates = [
        StatusManager::STATUS_ACCEPTED,
        StatusManager::STATUS_CANCELLED,
        StatusManager::STATUS_CANCELLED_BY_SHOP,
        StatusManager::STATUS_REJECTED,
        StatusManager::STATUS_RESIGN,
    ];

    /** @var callable|null function (string $code, string $message): void */
    private $mismatchReporter;

    /**
     * @param callable|null $mismatchReporter Sends an amount mismatch report (code, message); ComfinoPay error
     *                                        reporting by default
     */
    public function __construct(?callable $mismatchReporter = null)
    {
        $this->mismatchReporter = $mismatchReporter;
    }

    /**
     * Updates WooCommerce order status based on ComfinoPay payment status.
     *
     * This method is called by StatusNotification REST endpoint when receiving
     * status update webhooks from ComfinoPay API. It:
     * - Determines order lookup method (by ID or reference).
     * - Validates order belongs to ComfinoPay payment module.
     * - Checks the amounts before the order is marked paid (see AmountCheck).
     * - Converts ComfinoPay status to WooCommerce internal status.
     * - Applies standard statuses if not already in history.
     *
     * @param string|int $orderId Order identifier - either numeric ID or reference string
     * @param string $status ComfinoPay payment status (e.g., "ACCEPTED", "REJECTED", "CANCELLED")
     *
     * @return void
     *
     * @throws NotFound If order not found by provided ID or reference
     * @throws RequestValidationError If order exists but is not a ComfinoPay order
     * @throws ServiceUnavailable If database error occurs during order loading
     */
    public function setStatus($orderId, $status): void
    {
        DebugLogger::logEvent(
            '[ORDER_STATUS_UPDATE]',
            'StatusAdapter::setStatus: Order status update from ComfinoPay API.',
            ['orderId' => $orderId, 'status' => $status]
        );

        $order = $this->loadOrder($orderId);
        $inputStatus = strtoupper($status);

        DebugLogger::logEvent(
            '[ORDER_STATUS_UPDATE]',
            sprintf(
                "StatusAdapter::setStatus (order %s: %s, status: \"%s\", internal ID: %d)",
                self::isLoadedById($orderId) ? 'ID' : 'reference',
                $orderId,
                $inputStatus,
                $order->get_id()
            )
        );

        if (!in_array($inputStatus, StatusManager::STATUSES, true)) {
            return;
        }

        if ($inputStatus === StatusManager::STATUS_ACCEPTED && !$this->amountsMatch($order, (string) $orderId)) {
            // The order stays in its current state; the notification is still answered with success.
            return;
        }

        if (in_array($inputStatus, self::$loggedStates, true)) {
            $order->add_order_note(__('ComfinoPay status', 'comfino-payment-gateway') . ": $inputStatus");
        }

        if (in_array($inputStatus, ShopStatusManager::TERMINAL_STATUSES, true)) {
            /* ComfinoPay already treats the order as closed - remember it on the order, so a later shop cancellation
               (separate request, any site language) is never sent back. */
            $order->update_meta_data(ShopStatusManager::TERMINAL_STATUS_META_KEY, $inputStatus);
            $order->save();
        }

        DebugLogger::logEvent(
            '[ORDER_STATUS_UPDATE]',
            "current internal status ID: {$order->get_status()}, new custom status ID: $inputStatus"
        );

        $statusMap = ConfigManager::getStatusMap();

        if (!array_key_exists($inputStatus, $statusMap)) {
            return;
        }

        $wcStatus = $statusMap[$inputStatus];

        DebugLogger::logEvent('[ORDER_STATUS_UPDATE]', "new internal status ID: $wcStatus");

        if ($wcStatus === 'completed') {
            $order->payment_complete();
        } elseif ($wcStatus === 'cancelled') {
            $order->update_status('cancelled');
        }
    }

    /**
     * Cart, totals and the stored financing offer of the order, answered to a status notification. No customer data.
     *
     * @param string|int $externalId Order identifier - either numeric ID or reference string
     *
     * @throws NotFound If order not found by provided ID or reference
     * @throws RequestValidationError If order exists but is not a ComfinoPay order
     * @throws ServiceUnavailable If database error occurs during order loading
     */
    public function getOrderSnapshot($externalId): ?OrderSnapshot
    {
        $order = $this->loadOrder($externalId);
        $loanType = (string) $order->get_meta(OrderManager::LOAN_TYPE_META_KEY);
        $loanTerm = (int) $order->get_meta(OrderManager::LOAN_TERM_META_KEY);
        $orderStatus = (string) $order->get_status();

        return new OrderSnapshot(
            OrderManager::getShopCartFromOrder($order),
            self::toMinorUnits($order->get_total('edit')),
            (string) $order->get_currency(),
            $loanType !== '' ? $loanType : null,
            $loanTerm > 0 ? $loanTerm : null,
            $orderStatus !== '' ? $orderStatus : null
        );
    }

    /**
     * Loads a ComfinoPay order by numeric ID or by order number (reference), the same way for the status update and
     * the snapshot, so the snapshot is always of the order the status went to.
     *
     * @param string|int $orderId
     *
     * @throws NotFound If the order is not found
     * @throws RequestValidationError If the order was not paid with ComfinoPay
     * @throws ServiceUnavailable If a database error occurs
     */
    private function loadOrder($orderId): \WC_Order
    {
        // Determine if orderId is numeric (legacy) or reference (new) and order sequential numbers are active.
        $loadById = self::isLoadedById($orderId);

        if ($loadById) {
            // Legacy path: Load by numeric ID using HPOS-compatible method.
            try {
                $order = OrderManager::loadOrder($orderId);
            } catch (\RuntimeException $e) {
                throw new ServiceUnavailable(esc_html(sprintf('Order %s loading error.', $orderId)));
            }
        } else {
            // New path: Load by reference (order number) using comprehensive plugin support.
            try {
                $order = OrderManager::loadOrderByNumber((string) $orderId);
            } catch (\RuntimeException $e) {
                throw new ServiceUnavailable(esc_html(sprintf('Order "%s" loading error.', $orderId)));
            }
        }

        if ($order === null) {
            throw new NotFound(
                esc_html(sprintf('Order not found by %s: %s', $loadById ? 'id' : 'reference', $orderId))
            );
        }

        if ($order->get_payment_method() !== PaymentGateway::GATEWAY_ID) {
            // Process orders paid by ComfinoPay only.
            throw new RequestValidationError(esc_html(sprintf('Order %s is not a valid ComfinoPay order.', $orderId)));
        }

        return $order;
    }

    /**
     * @param string|int $orderId
     */
    private static function isLoadedById($orderId): bool
    {
        return is_numeric($orderId) && ctype_digit((string) $orderId) && !ConfigManager::isOrderReferenceEnabled();
    }

    /**
     * Checks the amounts before the order is marked paid (see AmountCheck). On a mismatch the order is left as it is,
     * a private order note names the amounts and one report per order goes to ComfinoPay.
     */
    private function amountsMatch(\WC_Order $order, string $externalId): bool
    {
        $storedAmount = $order->get_meta(AmountCheck::LOAN_AMOUNT_META_KEY);
        $sentAmount = is_numeric($storedAmount) ? (int) $storedAmount : null;
        $notification = StatusApplicationContext::forScope()->getNotificationData();
        $notifiedAmount = $notification !== null ? $notification->orderAmount : null;
        $notifiedCurrency = $notification !== null ? $notification->currency : null;
        $currency = (string) $order->get_currency();
        $total = self::toMinorUnits($order->get_total('edit'));
        $checkSince = AmountCheck::getStartTime();
        $dateCreated = $order->get_date_created();
        $placedAt = $dateCreated instanceof \DateTimeInterface ? $dateCreated->getTimestamp() : null;

        $result = AmountCheck::evaluate(
            $sentAmount,
            $total,
            $notifiedAmount,
            $notifiedCurrency,
            $currency,
            $checkSince > 0 && $placedAt !== null && $placedAt >= $checkSince,
            $checkSince > 0
        );

        if ($result['ok']) {
            if (!$result['checked']) {
                DebugLogger::logEvent(
                    '[ORDER_STATUS_UPDATE]',
                    'Amount check skipped: order amount not recorded.',
                    ['orderId' => $order->get_id()]
                );
            }

            return true;
        }

        DebugLogger::logEvent('[ORDER_STATUS_UPDATE]', 'Amount mismatch: the order is not marked paid.', [
            'orderId' => $order->get_id(),
            'sent' => $sentAmount,
            'total' => $total,
            'orderAmount' => $notifiedAmount,
        ]);

        if ($order->get_meta(AmountCheck::MISMATCH_REPORTED_META_KEY) !== '') {
            // Already noted and reported for this order.
            return false;
        }

        $order->add_order_note(AmountCheck::getOrderNote($sentAmount, $total, $notifiedAmount, $currency, $notifiedCurrency));
        $order->update_meta_data(AmountCheck::MISMATCH_REPORTED_META_KEY, (string) time());
        $order->save();

        $this->reportMismatch(
            AmountCheck::getReportMessage(
                $externalId,
                $sentAmount,
                $total,
                $notifiedAmount,
                $currency,
                $notifiedCurrency
            )
        );

        return false;
    }

    private function reportMismatch(string $message): void
    {
        try {
            if ($this->mismatchReporter !== null) {
                ($this->mismatchReporter)(AmountCheck::REPORT_CODE, $message);

                return;
            }

            ErrorLogger::sendWarning(
                ErrorCategory::ValidationError,
                OperationContext::OrderStatusChange,
                AmountCheck::REPORT_CODE,
                $message
            );
        } catch (\Throwable $e) {
            // Reporting is best-effort: the order note and the debug log still carry the amounts.
        }
    }

    /**
     * @param float|string|int|null $amount
     */
    private static function toMinorUnits($amount): int
    {
        return (int) round(round((float) $amount, 2) * 100);
    }
}
