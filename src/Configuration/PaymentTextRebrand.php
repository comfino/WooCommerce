<?php

namespace Comfino\Configuration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The payment method text defaults shipped before the ComfinoPay rebrand. The upgrade rewrites a stored text to
 * ComfinoPay only when it is one of them (compared trimmed); a merchant's own wording is never touched.
 */
final class PaymentTextRebrand
{
    public const NEW_TEXT = 'ComfinoPay';

    public const OLD_DEFAULT_TEXTS = [
        'Comfino',
        '(Raty | Kup Teraz, Zapłać Później | Finansowanie dla Firm)',
        'Comfino (Raty | Kup Teraz, Zapłać Później | Finansowanie dla Firm)',
    ];

    /**
     * @param mixed $storedText
     */
    public static function isOldDefault($storedText): bool
    {
        return is_string($storedText) && in_array(trim($storedText), self::OLD_DEFAULT_TEXTS, true);
    }
}
