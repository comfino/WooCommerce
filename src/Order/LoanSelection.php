<?php

namespace Comfino\Order;

use Comfino\Api\Dto\Payment\LoanTypeEnum;
use Comfino\Common\Shop\Cart;
use Comfino\Configuration\SettingsManager;
use Comfino\DebugLogger;
use Comfino\ErrorLogger;
use Comfino\Extended\Api\Dto\Plugin\ErrorCategory;
use Comfino\Extended\Api\Dto\Plugin\OperationContext;
use Comfino\FinancialProduct\ProductTypesListTypeEnum;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Validation of the financing product (type and term) a shopper picked in the paywall, the safe default product used
 * when the checkout posts no valid selection, and the summary report of such checkouts.
 *
 * A selection is also checked against the offers for the order amount: a type that is not offered is replaced like a
 * missing selection, and a term that is not offered by the closest offered term. An order is never refused because of
 * the selection (custom templates and checkout plugins can lose it on the way); every replacement is recorded on the
 * order, and the shopper still sees and confirms the real offer on the ComfinoPay application pages.
 */
final class LoanSelection
{
    public const MAX_TERM = 120;
    /** Report codes are stored in a 20-character column by ComfinoPay: keep every code at most 20 characters long. */
    public const CODE_DEFAULTED = 'LOAN_SEL_DEFAULTED';
    /** The checkout could not load the ComfinoPay payment window (emergency mode): the default offer was used. */
    public const CODE_SDK_UNAVAILABLE = 'LOAN_SEL_SDK_UNAVAIL';

    /* Why a selection was replaced, for the order note. */
    public const REASON_TERM_NOT_OFFERED = 'term_not_offered';
    public const REASON_TYPE_NOT_OFFERED = 'type_not_offered';
    public const REASON_DEFAULTED = 'defaulted';
    public const REASON_SDK_UNAVAILABLE = 'sdk_unavailable';

    /** Order meta: the offer sent to ComfinoPay is not the one the checkout submitted (requested, used, reason). */
    public const SUBSTITUTION_META_KEY = '_comfino_selection_substituted';

    /** Offers for one amount are reused this long, so a retried order does not ask the API again. */
    public const OFFERS_CACHE_TTL = 300;

    private const REPORT_INTERVAL = 86400;
    private const STATE_TTL = 2592000;
    private const STATE_TRANSIENT_PREFIX = 'comfino_loan_selection_warning_';
    private const EXCLUDED_DEFAULT_TYPES = ['INSTANT_PAYMENTS', 'BLIK'];

    /**
     * Product types a selection may use for this cart. getAllowedProductTypes() returns null both for "no filter" and
     * for a failed product type lookup, so null falls back to the full paywall type list; an empty result means that
     * nothing can be validated and every selection is rejected (fail closed).
     *
     * @return string[]
     */
    public static function getAllowedProductTypes(Cart $shopCart): array
    {
        try {
            $allowedProductTypes = SettingsManager::getAllowedProductTypes(
                ProductTypesListTypeEnum::LIST_TYPE_PAYWALL,
                $shopCart
            );
        } catch (\Throwable $e) {
            $allowedProductTypes = null;
        }

        if ($allowedProductTypes === null) {
            return SettingsManager::getProductTypesStrings(ProductTypesListTypeEnum::LIST_TYPE_PAYWALL);
        }

        return array_map('strval', $allowedProductTypes);
    }

    /**
     * Validates a selection against the loan type enum, the allowed product types, the per-type term bounds of the
     * allowed products configuration and a hard 1..MAX_TERM sanity cap.
     *
     * @param string[] $allowedProductTypes
     * @param array[]|null $allowedProductsConfig Normalized entries of SettingsManager::getAllowedProductsConfigForFrontend()
     *
     * @return array{0: string, 1: int}|null [type, term] or null when the selection is not acceptable
     */
    public static function validate(
        string $loanType,
        int $loanTerm,
        array $allowedProductTypes,
        ?array $allowedProductsConfig = null
    ): ?array {
        $loanType = trim($loanType);

        if ($loanType === '' || $loanTerm < 1 || $loanTerm > self::MAX_TERM || preg_match('/^[A-Z_]{1,40}$/', $loanType) !== 1) {
            return null;
        }

        try {
            new LoanTypeEnum($loanType);
        } catch (\Throwable $e) {
            return null;
        }

        if (!in_array($loanType, $allowedProductTypes, true)) {
            return null;
        }

        foreach ($allowedProductsConfig ?? [] as $entry) {
            if (($entry['type'] ?? null) !== $loanType) {
                continue;
            }

            if ((isset($entry['minTerm']) && $loanTerm < $entry['minTerm']) ||
                (isset($entry['maxTerm']) && $loanTerm > $entry['maxTerm']) ||
                (!empty($entry['terms']) && !in_array($loanTerm, $entry['terms'], true))
            ) {
                return null;
            }
        }

        return [$loanType, $loanTerm];
    }

    /**
     * Picks the safe default financial product when the shopper's selection is unavailable: the first offer, skipping
     * INSTANT_PAYMENTS and BLIK. INSTANT_PAYMENTS starts a completely different payment path that cannot be changed
     * later, and BLIK is excluded as a default as well. When only excluded types are offered, nothing is chosen.
     *
     * @param object[] $financialProducts Offers in the order returned by the financial products endpoint.
     *
     * @return object|null
     */
    public static function selectDefaultProduct(array $financialProducts)
    {
        foreach ($financialProducts as $financialProduct) {
            if (!in_array((string) $financialProduct->type, self::EXCLUDED_DEFAULT_TYPES, true)) {
                return $financialProduct;
            }
        }

        return null;
    }

    /**
     * Reduces the financial products returned for an amount to what the selection check needs, in the API's order.
     *
     * @param object[] $financialProducts Offers as returned by the financial products endpoint
     *
     * @return array<int, array{type: string, loanTerm: int, terms: int[]}> Terms ascending, without duplicates
     */
    public static function normalizeOffers(array $financialProducts): array
    {
        $offers = [];

        foreach ($financialProducts as $financialProduct) {
            if (!is_object($financialProduct) || !isset($financialProduct->type)) {
                continue;
            }

            $terms = [(int) ($financialProduct->loanTerm ?? 0)];
            $loanParameters = $financialProduct->loanParameters ?? null;

            foreach (is_array($loanParameters) ? $loanParameters : [] as $parameters) {
                if (is_object($parameters) && isset($parameters->loanTerm)) {
                    $terms[] = (int) $parameters->loanTerm;
                }
            }

            $terms = array_values(array_unique(array_filter(
                $terms,
                static function (int $term): bool {
                    return $term > 0;
                }
            )));

            sort($terms);

            $offers[] = [
                'type' => (string) $financialProduct->type,
                'loanTerm' => (int) ($financialProduct->loanTerm ?? 0),
                'terms' => $terms,
            ];
        }

        return $offers;
    }

    /**
     * Cache key of the offers for one amount, product type filter and term limits.
     *
     * @param string[]|null $allowedProductTypes
     * @param mixed $termLimits Term limits sent with the query
     */
    public static function getOffersCacheKey(int $amount, ?array $allowedProductTypes, $termLimits): string
    {
        return 'loan_selection_offers.' . md5((string) wp_json_encode([$amount, $allowedProductTypes, $termLimits]));
    }

    /**
     * Checks a selection against the offers for the order amount.
     *
     * @param array{0: string, 1: int} $selection Validated [type, term]
     * @param array<int, array{type: string, loanTerm: int, terms: int[]}> $offers From normalizeOffers()
     *
     * @return array{0: string, 1: int}|null The selection, the same type with its closest offered term (the shorter one
     *                                       on a tie), or null when the type is not offered
     */
    public static function matchOffer(array $selection, array $offers): ?array
    {
        [$loanType, $loanTerm] = $selection;
        $offeredTerms = null;

        foreach ($offers as $offer) {
            if ($offer['type'] === $loanType) {
                $offeredTerms = array_merge($offeredTerms ?? [], $offer['terms']);
            }
        }

        if ($offeredTerms === null) {
            return null;
        }

        if ($offeredTerms === [] || in_array($loanTerm, $offeredTerms, true)) {
            return $selection;
        }

        $offeredTerms = array_values(array_unique($offeredTerms));

        sort($offeredTerms);

        $closestTerm = $offeredTerms[0];

        foreach ($offeredTerms as $offeredTerm) {
            // Ascending, so on equal distance the shorter term found first is kept.
            if (abs($offeredTerm - $loanTerm) < abs($closestTerm - $loanTerm)) {
                $closestTerm = $offeredTerm;
            }
        }

        return [$loanType, $closestTerm];
    }

    /**
     * Checks a validated selection against the offers. Without offers (API unavailable or nothing offered) the
     * selection is kept as it is: the check never adds a refusal of its own.
     *
     * @param array{0: string, 1: int} $selection
     * @param array<int, array{type: string, loanTerm: int, terms: int[]}>|null $offers From normalizeOffers()
     *
     * @return array{0: array{0: string, 1: int}|null, 1: string|null} [selection to use, or null when its type is not
     *                                                                 offered; replacement reason or null]
     */
    public static function checkAgainstOffers(array $selection, ?array $offers): array
    {
        if (empty($offers)) {
            return [$selection, null];
        }

        $matched = self::matchOffer($selection, $offers);

        if ($matched === null) {
            return [null, self::REASON_TYPE_NOT_OFFERED];
        }

        return [$matched, $matched[1] !== $selection[1] ? self::REASON_TERM_NOT_OFFERED : null];
    }

    /**
     * Decides the financing offer of an order: the posted selection, else the default offer, checked against the
     * offers for the order amount.
     *
     * @param array{0: string, 1: int}|null $posted Validated selection posted with the order
     * @param array<int, array{type: string, loanTerm: int, terms: int[]}>|null $offers From normalizeOffers(), null
     *                                                                                  when the API could not be asked
     *
     * @return array<string, mixed> Keys: selection ([type, term] or null, only when no default offer exists either),
     *                              requested (the posted selection or null), reason (REASON_* constant or null),
     *                              source ("posted" or "default")
     */
    public static function resolve(?array $posted, ?array $offers): array
    {
        if ($posted !== null) {
            [$selection, $reason] = self::checkAgainstOffers($posted, $offers);

            if ($selection !== null) {
                return ['selection' => $selection, 'requested' => $posted, 'reason' => $reason, 'source' => 'posted'];
            }
        }

        $defaultProduct = self::selectDefaultProduct(array_map(
            static function (array $offer) {
                return (object) $offer;
            },
            $offers ?? []
        ));

        return [
            'selection' => $defaultProduct !== null
                ? [(string) $defaultProduct->type, (int) $defaultProduct->loanTerm]
                : null,
            'requested' => $posted,
            'reason' => $posted !== null ? self::REASON_TYPE_NOT_OFFERED : self::REASON_DEFAULTED,
            'source' => 'default',
        ];
    }

    /**
     * Private order note recording that the financing offer sent to ComfinoPay is not the one the shopper's checkout
     * submitted, and why.
     *
     * @param array{0: string, 1: int}|null $requested What the checkout submitted (null when nothing usable arrived)
     * @param array{0: string, 1: int} $used What was sent to ComfinoPay
     * @param string $reason One of the REASON_* constants
     */
    public static function getSubstitutionMessage(?array $requested, array $used, string $reason): string
    {
        $formatOffer = static function (array $offer): string {
            return sprintf(
                /* translators: 1: Financing type code 2: Loan term in months */
                __('%1$s, %2$d months', 'comfino-payment-gateway'),
                $offer[0],
                $offer[1]
            );
        };

        switch ($reason) {
            case self::REASON_TERM_NOT_OFFERED:
                $reasonText = __(
                    'The selected term is not offered for the order amount, so the closest offered term was used.',
                    'comfino-payment-gateway'
                );
                break;

            case self::REASON_TYPE_NOT_OFFERED:
                $reasonText = __(
                    'The selected financing type is not offered for the order amount, so another offer was used.',
                    'comfino-payment-gateway'
                );
                break;

            case self::REASON_SDK_UNAVAILABLE:
                $reasonText = __(
                    'The ComfinoPay payment window could not be loaded for the shopper, so the default financing offer was used. The shopper chooses the offer on the ComfinoPay pages.',
                    'comfino-payment-gateway'
                );
                break;

            default:
                $reasonText = __(
                    'No usable selection arrived with the order, so the default financing offer was used.',
                    'comfino-payment-gateway'
                );
        }

        return sprintf(
            /* translators: 1: Financing offer the checkout submitted 2: Financing offer sent to ComfinoPay 3: Reason */
            __(
                'ComfinoPay: the offer sent with the order differs from the shopper\'s selection. Selected: %1$s. Used: %2$s. %3$s',
                'comfino-payment-gateway'
            ),
            $requested !== null ? $formatOffer($requested) : __('none', 'comfino-payment-gateway'),
            $formatOffer($used),
            $reasonText
        );
    }

    /**
     * Removes the substitution record of an earlier application, when the order is sent again without a substitute.
     */
    public static function clearSubstitution(\WC_Order $order): void
    {
        if ($order->get_meta(self::SUBSTITUTION_META_KEY) === '') {
            return;
        }

        $order->delete_meta_data(self::SUBSTITUTION_META_KEY);
        $order->save();
    }

    /**
     * Records a replaced selection on the order: meta for support and diagnostics and a private note for the merchant.
     *
     * @param array{0: string, 1: int}|null $requested
     * @param array{0: string, 1: int} $used
     */
    public static function recordSubstitution(\WC_Order $order, ?array $requested, array $used, string $reason): void
    {
        $order->update_meta_data(self::SUBSTITUTION_META_KEY, [
            'requested_type' => $requested !== null ? $requested[0] : null,
            'requested_term' => $requested !== null ? $requested[1] : null,
            'used_type' => $used[0],
            'used_term' => $used[1],
            'reason' => $reason,
        ]);
        $order->save();
        $order->add_order_note(self::getSubstitutionMessage($requested, $used, $reason));

        DebugLogger::logEvent('[PAYMENT]', 'Financing offer replaced before the order was sent.', [
            'order_id' => $order->get_id(),
            'requested' => $requested,
            'used' => $used,
            'reason' => $reason,
        ]);
    }

    /**
     * Counts one occurrence of a code and tells whether a report is due: the first occurrence is due at once, then one
     * report per interval. The counter keeps accumulating between reports, so a due report carries the number of
     * occurrences since the previous report and its start time.
     *
     * @param string $code One of the CODE_* constants.
     *
     * @return array{count: int, since: int}|null Summary to report, or null when the interval has not elapsed yet.
     */
    public static function recordOccurrence(string $code): ?array
    {
        $transientName = self::STATE_TRANSIENT_PREFIX . strtolower($code);
        $now = time();
        $state = get_transient($transientName);

        if (!is_array($state) || !isset($state['since'], $state['count'])) {
            $state = ['since' => $now, 'count' => 0, 'reported' => false];
        }

        $state['count'] = (int) $state['count'] + 1;

        if (empty($state['reported']) || $now - (int) $state['since'] >= self::REPORT_INTERVAL) {
            $summary = ['count' => $state['count'], 'since' => (int) $state['since']];
            $state = ['since' => $now, 'count' => 0, 'reported' => true];
        } else {
            $summary = null;
        }

        set_transient($transientName, $state, self::STATE_TTL);

        return $summary;
    }

    /**
     * Removes the occurrence counters of all report codes (plugin uninstall).
     */
    public static function clearOccurrenceState(): void
    {
        foreach ([self::CODE_DEFAULTED, self::CODE_SDK_UNAVAILABLE] as $code) {
            delete_transient(self::STATE_TRANSIENT_PREFIX . strtolower($code));
        }
    }

    /**
     * Occurrences of a code counted since the last report to ComfinoPay (diagnostics tab). Read-only.
     *
     * @param string $code One of the CODE_* constants.
     *
     * @return array{count: int, since: int}|null Null when nothing was counted in the last 30 days.
     */
    public static function getOccurrenceState(string $code): ?array
    {
        $state = get_transient(self::STATE_TRANSIENT_PREFIX . strtolower($code));

        if (!is_array($state) || !isset($state['since'], $state['count'])) {
            return null;
        }

        return ['count' => max(0, (int) $state['count']), 'since' => (int) $state['since']];
    }

    /**
     * Logs the missing selection locally and reports it to ComfinoPay at most once per code per 24 hours. The report
     * is a summary without order or customer data: the number of occurrences since the previous report shows the scale
     * of the problem in the shop. It is sent from the plugin because only process_payment sees a POST that arrives
     * without the selection.
     *
     * @param string $code One of the CODE_* constants.
     * @param string[] $missingFields
     */
    public static function reportNotPosted(string $code, array $missingFields, bool $blocksCheckout): void
    {
        $checkoutKind = $blocksCheckout ? 'blocks' : 'classic';

        DebugLogger::logEvent('[PAYMENT]', 'Loan selection not posted', [
            'code' => $code,
            'missing_fields' => $missingFields,
            'checkout' => $checkoutKind,
        ]);

        if (($summary = self::recordOccurrence($code)) === null) {
            return;
        }

        try {
            ErrorLogger::sendWarning(
                ErrorCategory::ConfigurationError,
                OperationContext::OrderCreation,
                $code,
                sprintf(
                    'Orders submitted without the selected financing offer: %d since %s (missing or invalid in the latest: %s), checkout %s, %s.',
                    $summary['count'],
                    /* No colons: the ComfinoPay log redactor takes "hh:mm:ss" for an IPv6 address. */
                    gmdate('Y-m-d\\TH.i.s', $summary['since']) . 'Z',
                    implode(', ', $missingFields),
                    $checkoutKind,
                    $code === self::CODE_SDK_UNAVAILABLE
                        ? 'payment window not loaded, safe default financing offer used'
                        : 'safe default financing offer used'
                )
            );
        } catch (\Throwable $e) {
            // Reporting is best-effort.
        }
    }
}
