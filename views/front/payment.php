<?php
/**
 * Template for the ComfinoPay payment method fields in checkout.
 *
 * Rendered by Main::renderPaywallIframe() as the container for the paywall. The CDN-hosted checkout glue script
 * (comfino-woocommerce.min.js) locates #comfino-paywall-container and renders the paywall iframe inside it.
 * Hidden inputs carry the selected loan type and term to the order submit handler.
 * Config is passed as a <script type="application/json"> element — not an executable script, no CSP issues.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** @var int $comfino_total_amount */
/** @var array<string, mixed>|null $comfino_checkout_config */
/** @var array<string, mixed>|null $comfino_emergency_config */
?>
<?php if (!empty($comfino_emergency_config)) : ?>
<script type="application/json" id="comfino-emergency-config"><?php echo \Comfino\Main::encodeCheckoutConfig($comfino_emergency_config); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></script>
<?php endif; ?>
<?php if (!empty($comfino_checkout_config)) : ?>
<?php /* Hex-encoded like the widget config, so backend-supplied strings (e.g. "</script>") can't close the element. */ ?>
<script type="application/json" id="comfino-checkout-config"><?php echo wp_json_encode($comfino_checkout_config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></script>
<?php endif; ?>
<!-- Cart total in minor units; initial value set server-side, refreshed on cart/shipping changes via WooCommerce checkout fragments. -->
<input id="comfino-loan-amount" name="comfino_loan_amount" type="hidden" value="<?php echo esc_attr($comfino_total_amount); ?>" />
<!-- Loan parameters written by WooCommerceAdapter.updatePaymentState(), read on order placement. -->
<input id="comfino-loan-type" name="comfino_loan_type" type="hidden" value="" />
<input id="comfino-loan-term" name="comfino_loan_term" type="hidden" value="" />
<input id="comfino-promo-code" name="comfino_promo_code" type="hidden" value="" />
<!-- Set to 1 by comfino-emergency.js when the payment window cannot be loaded: the order then gets the default offer. -->
<input id="comfino-sdk-unavailable" name="comfino_sdk_unavailable" type="hidden" value="" />
<!-- Shown only in emergency mode (comfino-emergency.css). -->
<p class="comfino-emergency-note"><?php esc_html_e('The financing offer will be chosen after you go to the ComfinoPay website.', 'comfino-payment-gateway'); ?></p>
<!-- ComfinoPay web frontend SDK renders paywall iframe here. -->
<div id="comfino-paywall-container"></div>
