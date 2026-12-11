<?php

namespace Comfino\Order;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Decides whether the amounts allow an order to be marked paid.
 *
 * The total sent when the ComfinoPay order was created and the amount and currency reported with the status update
 * are compared with the order total. Statuses other than "accepted" are never checked.
 */
final class AmountCheck
{
    /** Report code of a mismatch. */
    public const REPORT_CODE = 'AMOUNT_MISMATCH';

    /** Site option: Unix time the check started (set by install and upgrade). */
    public const OPTION_SINCE = 'comfino_amount_check_since';

    /** Order meta: total sent to ComfinoPay with the create-order request, in minor units. */
    public const LOAN_AMOUNT_META_KEY = '_comfino_loan_amount';

    /** Order meta: the mismatch was already noted and reported (a repeated notification adds nothing). */
    public const MISMATCH_REPORTED_META_KEY = '_comfino_amount_mismatch_reported';

    /** Allowed difference in minor units. */
    public const TOLERANCE = 1;

    /**
     * Records when the check started, once: orders placed later must carry the amount sent to ComfinoPay.
     */
    public static function markStart(): void
    {
        if ((int) get_option(self::OPTION_SINCE, 0) <= 0) {
            update_option(self::OPTION_SINCE, time(), false);
        }
    }

    public static function getStartTime(): int
    {
        return max(0, (int) get_option(self::OPTION_SINCE, 0));
    }

    /**
     * @param int|null $sentAmount Total sent at order creation (minor units), null when not recorded
     * @param int $orderTotal Order total now (minor units)
     * @param int|null $notifiedAmount Order amount reported with the status update, null when absent
     * @param string|null $notifiedCurrency Currency reported with the status update, null when absent
     * @param string $orderCurrency ISO code of the order currency
     * @param bool $placedAfterCheckStart The order was placed after the check started, so its amount must be recorded
     * @param bool $checkStarted The check has a start time at all
     *
     * @return array{ok: bool, checked: bool}
     */
    public static function evaluate(
        ?int $sentAmount,
        int $orderTotal,
        ?int $notifiedAmount,
        ?string $notifiedCurrency,
        string $orderCurrency,
        bool $placedAfterCheckStart,
        bool $checkStarted
    ): array {
        $checked = false;

        if ($sentAmount !== null) {
            $checked = true;

            if (abs($sentAmount - $orderTotal) > self::TOLERANCE) {
                return ['ok' => false, 'checked' => true];
            }
        } elseif ($checkStarted && $placedAfterCheckStart) {
            // Placed after the check started but nothing was recorded (the write failed): a mismatch.
            return ['ok' => false, 'checked' => true];
        }

        if ($notifiedAmount !== null) {
            $checked = true;

            if (abs($notifiedAmount - $orderTotal) > self::TOLERANCE) {
                return ['ok' => false, 'checked' => true];
            }
        }

        if ($notifiedCurrency !== null && $notifiedCurrency !== '') {
            $checked = true;

            if (strcasecmp($notifiedCurrency, $orderCurrency) !== 0) {
                return ['ok' => false, 'checked' => true];
            }
        }

        return ['ok' => true, 'checked' => $checked];
    }

    /**
     * Report message: amounts only, no customer data.
     */
    public static function getReportMessage(
        string $externalId,
        ?int $sent,
        int $total,
        ?int $notifiedAmount,
        string $currency,
        ?string $notifiedCurrency = null
    ): string {
        return sprintf(
            'externalId=%s; sent=%s; total=%d; orderAmount=%s; currency=%s; notifiedCurrency=%s',
            $externalId,
            $sent !== null ? (string) $sent : 'none',
            $total,
            $notifiedAmount !== null ? (string) $notifiedAmount : 'none',
            $currency,
            $notifiedCurrency !== null && $notifiedCurrency !== '' ? $notifiedCurrency : 'none'
        );
    }

    /**
     * Private order note for the merchant.
     */
    public static function getOrderNote(
        ?int $sent,
        int $total,
        ?int $notifiedAmount,
        string $currency,
        ?string $notifiedCurrency = null
    ): string {
        $format = static function (?int $minorUnits, string $amountCurrency): string {
            if ($minorUnits === null) {
                return __('not recorded', 'comfino-payment-gateway');
            }

            return sprintf(
                '%s%d.%02d %s',
                $minorUnits < 0 ? '-' : '',
                intdiv(abs($minorUnits), 100),
                abs($minorUnits) % 100,
                $amountCurrency
            );
        };

        return sprintf(
            /* translators: 1: Amount sent to ComfinoPay 2: Order amount now 3: Amount reported by ComfinoPay */
            __(
                'ComfinoPay: the order was not marked as paid because the amounts differ. Amount sent to ComfinoPay: %1$s. Order amount now: %2$s. Amount reported by ComfinoPay: %3$s. Check the order before shipping it.',
                'comfino-payment-gateway'
            ),
            $format($sent, $currency),
            $format($total, $currency),
            // The amount reported by ComfinoPay in its own currency: a currency mismatch must be visible.
            $format($notifiedAmount, $notifiedCurrency !== null && $notifiedCurrency !== '' ? $notifiedCurrency : $currency)
        );
    }
}
