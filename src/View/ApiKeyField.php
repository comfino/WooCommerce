<?php

namespace Comfino\View;

use Comfino\PaymentGateway;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Masked API key fields of the settings page (same behavior in the ComfinoPay modules for PrestaShop, WooCommerce and
 * Magento):
 * - the stored key is never written into the page; the field is an empty password input;
 * - a hint below the field shows the last 4 characters of the stored key;
 * - an empty field keeps the stored key; the test environment key is removed only with its "Remove saved key" checkbox,
 *   the production key can only be replaced;
 * - a newly entered key is checked against the API before it is saved.
 */
final class ApiKeyField
{
    public const FIELD_TYPE = 'comfino_api_key';

    public const ACTION_KEEP = 'keep';
    public const ACTION_SET = 'set';
    public const ACTION_CLEAR = 'clear';

    /** Suffix of the "Remove saved key" checkbox name. */
    public const REMOVE_SUFFIX = '_remove';

    /**
     * Name of the "Remove saved key" checkbox of a key field (WooCommerce settings field key + suffix).
     *
     * @param string $fieldName Internal field name (e.g. "sandbox_key")
     */
    public static function getRemoveFieldName(string $fieldName): string
    {
        return 'woocommerce_' . PaymentGateway::GATEWAY_ID . '_' . $fieldName . self::REMOVE_SUFFIX;
    }

    /**
     * Last 4 characters of the stored key, or an empty string when nothing is stored or the key is too short.
     */
    public static function getHint(?string $storedKey): string
    {
        $storedKey = trim((string) $storedKey);

        return strlen($storedKey) > 4 ? substr($storedKey, -4) : '';
    }

    /**
     * Decides what a save does with a key field.
     *
     * @param string $submittedKey Value of the field (empty when left untouched)
     * @param string $storedKey Stored key
     * @param bool $removeRequested State of the "Remove saved key" checkbox (ignored for a required key)
     * @param bool $required Whether a key must exist after the save (the production key)
     *
     * @return array{action: string, value: string, valid: bool} action: keep, set (save and verify the new value)
     *                                                          or clear; valid: false when a required key is missing
     */
    public static function resolve(string $submittedKey, string $storedKey, bool $removeRequested, bool $required): array
    {
        $submittedKey = trim($submittedKey);
        $storedKey = trim($storedKey);

        if ($submittedKey !== '') {
            return ['action' => self::ACTION_SET, 'value' => $submittedKey, 'valid' => true];
        }

        if ($removeRequested && !$required) {
            return ['action' => self::ACTION_CLEAR, 'value' => '', 'valid' => true];
        }

        return ['action' => self::ACTION_KEEP, 'value' => $storedKey, 'valid' => !$required || $storedKey !== ''];
    }

    /**
     * Renders the settings table row of a key field: an empty password input, the hint and, for a removable key, the
     * "Remove saved key" checkbox. The stored key itself is never written into the page.
     *
     * @param string $fieldKey Form field name (WooCommerce settings field key)
     * @param string|null $storedKey Stored key (used for the hint only)
     * @param array $data Field definition ("title", "description", "placeholder", "removable")
     */
    public static function render(string $fieldKey, ?string $storedKey, array $data): string
    {
        $data = array_merge(
            ['title' => '', 'description' => '', 'placeholder' => '', 'removable' => false],
            $data
        );

        $stored = trim((string) $storedKey) !== '';
        $hint = self::getHint($storedKey);

        if ($stored) {
            $hintText = $hint !== ''
                /* translators: %s: Last 4 characters of the saved ComfinoPay API key */
                ? sprintf(__('Saved key ending in …%s.', 'comfino-payment-gateway'), $hint)
                : __('A key is saved.', 'comfino-payment-gateway');
            $hintText .= ' ' . __('Leave the field empty to keep it.', 'comfino-payment-gateway');
        } else {
            $hintText = __('No key saved.', 'comfino-payment-gateway');
        }

        $html = '<tr valign="top"><th scope="row" class="titledesc"><label for="' . esc_attr($fieldKey) . '">' .
            esc_html($data['title']) . '</label></th><td class="forminp"><fieldset>' .
            '<legend class="screen-reader-text"><span>' . esc_html($data['title']) . '</span></legend>' .
            '<input class="input-text regular-input" type="password" name="' . esc_attr($fieldKey) . '" id="' .
            esc_attr($fieldKey) . '" value="" autocomplete="new-password" spellcheck="false" placeholder="' .
            esc_attr($data['placeholder']) . '" />' .
            '<p class="description">' . esc_html($hintText) . '</p>';

        if ($data['removable'] && $stored) {
            $html .= '<label for="' . esc_attr($fieldKey . self::REMOVE_SUFFIX) . '"><input type="checkbox" name="' .
                esc_attr($fieldKey . self::REMOVE_SUFFIX) . '" id="' . esc_attr($fieldKey . self::REMOVE_SUFFIX) .
                '" value="1" /> ' . esc_html__('Remove saved key', 'comfino-payment-gateway') . '</label>';
        }

        if ($data['description'] !== '') {
            $html .= '<p class="description">' . wp_kses_post($data['description']) . '</p>';
        }

        return $html . '</fieldset></td></tr>';
    }
}
