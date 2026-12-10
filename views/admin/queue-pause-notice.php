<?php
/**
 * Admin notice about order cancellations held by the request queue. Not dismissable: it disappears once the waiting
 * cancellations have been sent. Escaped server-side markup only, no script.
 *
 * @var string $pause_reason "credentials" (ComfinoPay refused the API key) or "failures" (ComfinoPay not reachable)
 * @var string $diagnostics_url URL of the Plugin diagnostics tab
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="notice notice-warning" id="comfino-queue-pause-notice">
    <p>
        <strong><?php echo esc_html__('ComfinoPay: order cancellations on hold', 'comfino-payment-gateway'); ?></strong>
    </p>
    <p>
        <?php
        if ($pause_reason === 'credentials') {
            echo esc_html__(
                'ComfinoPay rejected the API key. Check the API key in the payment settings.',
                'comfino-payment-gateway'
            );
        } else {
            echo esc_html__(
                'ComfinoPay could not be reached. The cancellations will be sent again automatically.',
                'comfino-payment-gateway'
            );
        }
        ?>
        <a href="<?php echo esc_url($diagnostics_url); ?>">
            <?php echo esc_html__('Plugin diagnostics', 'comfino-payment-gateway'); ?>
        </a>
    </p>
</div>
