<?php
/**
 * State section of the Plugin diagnostics tab: connection to ComfinoPay and the request queue, plugin file releases,
 * the new release check, remote configuration changes, rejected signed requests and orders submitted without the
 * selected financing offer. Every value is escaped here: option values in the audit trail come from remote requests.
 *
 * @var array|null $queue_diagnostics QueueDiagnostics::collect() result, null when it could not be read
 * @var string $queue_drain_url URL of the signed processqueue endpoint ('' when unknown)
 * @var array $release_files Plugin file releases: consistent (bool), release_version, gateway_version
 * @var array $release_check ReleaseCheck::getDiagnostics() result (times are Unix timestamps or null)
 * @var array $config_audit_entries ConfigurationAuditTrail entries, newest first: time, changes (name => old, new)
 * @var array|null $signature_failures SignatureFailureCounter::getState() result, null when it could not be read
 * @var array $loan_selection_defaults Defaulted selections since the last report: code, count, since (Unix timestamp)
 */

use Comfino\Order\LoanSelection;
use Comfino\Queue\QueueDiagnostics;

if (!defined('ABSPATH')) {
    exit;
}

$comfino_format_time = static function ($timestamp): string {
    return is_int($timestamp) && $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) . ' UTC' : '–';
};
// Queue dates are UTC "Y-m-d H:i:s" strings, '' when unknown.
$comfino_format_date = static function ($date): string {
    return is_string($date) && $date !== '' ? $date . ' UTC' : '–';
};
$comfino_format_count = static function ($count): string {
    return $count === null ? '–' : (string) (int) $count;
};
$comfino_queue = is_array($queue_diagnostics ?? null) ? $queue_diagnostics : null;
$comfino_release_check = is_array($release_check ?? null) ? $release_check : null;
$comfino_signature_failures = is_array($signature_failures ?? null) ? $signature_failures : null;
?>
<tr valign="top" class="comfino-diagnostics-connection">
    <th scope="row" class="titledesc">
        <label><?php echo esc_html__('Connection and request queue', 'comfino-payment-gateway'); ?></label>
    </th>
    <td>
        <?php if ($comfino_queue === null): ?>
            <p><?php echo esc_html__(
                'The connection and queue state cannot be read.',
                'comfino-payment-gateway'
            ); ?></p>
        <?php else: ?>
            <?php if (!empty($comfino_queue['circuit_open'])): ?>
                <div class="notice notice-error inline"><p>
                    <?php echo esc_html__(
                        'ComfinoPay did not answer several times in a row. The ComfinoPay payment option is hidden from the checkout for a few minutes and comes back on its own.',
                        'comfino-payment-gateway'
                    ); ?>
                </p></div>
            <?php endif; ?>
            <?php if (($comfino_queue['pause_reason'] ?? null) === QueueDiagnostics::PAUSE_CREDENTIALS): ?>
                <div class="notice notice-warning inline"><p>
                    <?php echo esc_html__(
                        'Order cancellations are on hold: ComfinoPay rejected the API key. Check the API key in the payment settings.',
                        'comfino-payment-gateway'
                    ); ?>
                </p></div>
            <?php elseif (($comfino_queue['pause_reason'] ?? null) === QueueDiagnostics::PAUSE_FAILURES): ?>
                <div class="notice notice-warning inline"><p>
                    <?php echo esc_html__(
                        'Order cancellations are on hold: ComfinoPay could not be reached. The cancellations will be sent again automatically.',
                        'comfino-payment-gateway'
                    ); ?>
                </p></div>
            <?php endif; ?>
            <table class="widefat striped" style="max-width: 900px;">
                <tbody>
                    <tr>
                        <td><?php echo esc_html__(
                            'Last successful connection to ComfinoPay',
                            'comfino-payment-gateway'
                        ); ?></td>
                        <td><?php echo esc_html($comfino_format_date($comfino_queue['last_success'])); ?></td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__('Failed connections in a row', 'comfino-payment-gateway'); ?></td>
                        <td>
                            <?php echo esc_html((string) (int) $comfino_queue['consecutive_failures']); ?>
                            <?php if ($comfino_queue['last_failure'] !== ''): ?>
                                (<?php echo esc_html(sprintf(
                                    /* translators: %s: date and time of the last failed connection (UTC) */
                                    __('last: %s UTC', 'comfino-payment-gateway'),
                                    $comfino_queue['last_failure']
                                )); ?>)
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__(
                            'Retries of order cancellations and error reports',
                            'comfino-payment-gateway'
                        ); ?></td>
                        <td>
                            <?php
                            echo !empty($comfino_queue['queue_enabled'])
                                ? esc_html__('enabled', 'comfino-payment-gateway')
                                : esc_html__('disabled', 'comfino-payment-gateway');
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__(
                            'Order cancellations waiting to be sent',
                            'comfino-payment-gateway'
                        ); ?></td>
                        <td>
                            <?php
                            echo $comfino_queue['pending_cancellations'] === null
                                ? esc_html__(
                                    'unknown (the queue table cannot be read; use Plugin reset)',
                                    'comfino-payment-gateway'
                                )
                                : esc_html((string) (int) $comfino_queue['pending_cancellations']);
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__(
                            'Error reports waiting to be sent',
                            'comfino-payment-gateway'
                        ); ?></td>
                        <td><?php echo esc_html($comfino_format_count($comfino_queue['pending_reports'])); ?></td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__('Next scheduled sending', 'comfino-payment-gateway'); ?></td>
                        <td><?php echo esc_html($comfino_format_date($comfino_queue['next_scheduled_drain'])); ?></td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__(
                            'Last sending of waiting requests',
                            'comfino-payment-gateway'
                        ); ?></td>
                        <td>
                            <?php
                            if (is_array($comfino_queue['last_drain'])) {
                                echo esc_html(sprintf(
                                    /* translators: 1: date and time (UTC) 2-6: numbers of requests */
                                    __(
                                        '%1$s UTC: sent %2$d, to retry %3$d, not due yet %4$d, given up %5$d, still waiting %6$d',
                                        'comfino-payment-gateway'
                                    ),
                                    $comfino_queue['last_drain']['at'],
                                    $comfino_queue['last_drain']['processed'],
                                    $comfino_queue['last_drain']['requeued'],
                                    $comfino_queue['last_drain']['not_due'],
                                    $comfino_queue['last_drain']['dead_lettered'],
                                    $comfino_queue['last_drain']['remaining']
                                ));
                            } else {
                                echo esc_html('–');
                            }
                            ?>
                        </td>
                    </tr>
                </tbody>
            </table>
            <?php if (!empty($comfino_queue['queue_enabled'])): ?>
                <p class="description">
                    <?php echo esc_html__(
                        'Waiting requests are sent automatically by a scheduled task every few minutes, after the next status update from ComfinoPay, or on a signed call to:',
                        'comfino-payment-gateway'
                    ); ?>
                    <code><?php echo esc_html($queue_drain_url ?? ''); ?></code>
                </p>
            <?php endif; ?>
        <?php endif; ?>
    </td>
</tr>
<tr valign="top" class="comfino-diagnostics-files">
    <th scope="row" class="titledesc">
        <label><?php echo esc_html__('Plugin files', 'comfino-payment-gateway'); ?></label>
    </th>
    <td>
        <?php if (!empty($release_files['consistent'])): ?>
            <b style="color: green;"><?php echo esc_html(sprintf(
                /* translators: %s: plugin release */
                __('All plugin files come from release %s.', 'comfino-payment-gateway'),
                $release_files['release_version']
            )); ?></b>
        <?php else: ?>
            <b style="color: red;"><?php echo esc_html(sprintf(
                /* translators: 1: release of one group of plugin files 2: release of the other group */
                __(
                    'Plugin files from different releases detected (%1$s and %2$s). Upload the plugin package again.',
                    'comfino-payment-gateway'
                ),
                $release_files['release_version'] ?? '?',
                $release_files['gateway_version'] ?? '?'
            )); ?></b>
        <?php endif; ?>
    </td>
</tr>
<tr valign="top" class="comfino-diagnostics-release-check">
    <th scope="row" class="titledesc">
        <label><?php echo esc_html__('New release check', 'comfino-payment-gateway'); ?></label>
    </th>
    <td>
        <?php if ($comfino_release_check === null): ?>
            <p>–</p>
        <?php elseif (empty($comfino_release_check['enabled'])): ?>
            <p><?php echo esc_html__(
                'Disabled on this site (COMFINO_DISABLE_RELEASE_CHECK constant or comfino_release_check_enabled filter).',
                'comfino-payment-gateway'
            ); ?></p>
        <?php else: ?>
            <table class="widefat striped" style="max-width: 900px;">
                <tbody>
                    <tr>
                        <td><?php echo esc_html__('Last check', 'comfino-payment-gateway'); ?></td>
                        <td><?php echo esc_html($comfino_format_time($comfino_release_check['last_check_at'])); ?></td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__('Last successful check', 'comfino-payment-gateway'); ?></td>
                        <td>
                            <?php echo esc_html($comfino_format_time($comfino_release_check['last_success_at'])); ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__('Next check', 'comfino-payment-gateway'); ?></td>
                        <td>
                            <?php echo esc_html($comfino_format_time($comfino_release_check['next_check_at'])); ?>
                            <?php if (!empty($comfino_release_check['pending'])): ?>
                                (<?php echo esc_html__('scheduled', 'comfino-payment-gateway'); ?>)
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__('Failed checks in a row', 'comfino-payment-gateway'); ?></td>
                        <td><?php echo esc_html((string) (int) $comfino_release_check['failures']); ?></td>
                    </tr>
                    <tr>
                        <td><?php echo esc_html__(
                            'Transients kept between requests',
                            'comfino-payment-gateway'
                        ); ?></td>
                        <td>
                            <?php
                            if ($comfino_release_check['transients_persist'] === null) {
                                echo esc_html__('not checked yet', 'comfino-payment-gateway');
                            } elseif ($comfino_release_check['transients_persist']) {
                                echo esc_html__('yes', 'comfino-payment-gateway');
                            } else {
                                echo esc_html__('no (the check relies on its own option)', 'comfino-payment-gateway');
                            }
                            ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        <?php endif; ?>
    </td>
</tr>
<tr valign="top" class="comfino-diagnostics-signature-failures">
    <th scope="row" class="titledesc">
        <label><?php echo esc_html__('Rejected signed requests', 'comfino-payment-gateway'); ?></label>
    </th>
    <td>
        <?php if ($comfino_signature_failures === null): ?>
            <p>–</p>
        <?php elseif ($comfino_signature_failures['count'] === 0): ?>
            <p><?php echo esc_html__(
                'No request with an invalid or missing signature was received.',
                'comfino-payment-gateway'
            ); ?></p>
        <?php else: ?>
            <p>
                <?php echo esc_html(sprintf(
                    /* translators: 1: number of requests 2: date and time of the last one (UTC) 3: endpoint name */
                    __(
                        '%1$d requests with an invalid or missing signature were rejected, the last one at %2$s on the "%3$s" endpoint.',
                        'comfino-payment-gateway'
                    ),
                    $comfino_signature_failures['count'],
                    (string) $comfino_signature_failures['last_at'],
                    (string) $comfino_signature_failures['last_endpoint']
                )); ?>
            </p>
            <ul style="margin-left: 20px; list-style: disc;">
                <?php foreach ($comfino_signature_failures['endpoints'] as $comfino_endpoint => $comfino_count): ?>
                    <li>
                        <code><?php echo esc_html((string) $comfino_endpoint); ?></code>:
                        <?php echo esc_html((string) (int) $comfino_count); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="description"><?php echo esc_html__(
                'A few rejections can follow an API key change. Many of them may mean that someone is sending forged requests to the shop.',
                'comfino-payment-gateway'
            ); ?></p>
        <?php endif; ?>
    </td>
</tr>
<tr valign="top" class="comfino-diagnostics-loan-selection">
    <th scope="row" class="titledesc">
        <label><?php echo esc_html__(
            'Orders submitted without the selected financing offer',
            'comfino-payment-gateway'
        ); ?></label>
    </th>
    <td>
        <?php if (empty($loan_selection_defaults)): ?>
            <p><?php echo esc_html__('None in the last 30 days.', 'comfino-payment-gateway'); ?></p>
        <?php else: ?>
            <ul style="margin-left: 20px; list-style: disc;">
                <?php foreach ($loan_selection_defaults as $comfino_selection_default): ?>
                    <li>
                        <?php
                        echo $comfino_selection_default['code'] === LoanSelection::CODE_SDK_UNAVAILABLE
                            ? esc_html__('Payment window not loaded', 'comfino-payment-gateway')
                            : esc_html__('Selection not received from the checkout', 'comfino-payment-gateway');
                        ?>:
                        <?php echo esc_html(sprintf(
                            /* translators: 1: number of orders 2: date and time (UTC) */
                            __('%1$d since %2$s', 'comfino-payment-gateway'),
                            $comfino_selection_default['count'],
                            $comfino_format_time($comfino_selection_default['since'])
                        )); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="description"><?php echo esc_html__(
            'These orders were sent with the default financing offer. The count starts again after each daily report to ComfinoPay.',
            'comfino-payment-gateway'
        ); ?></p>
    </td>
</tr>
<tr valign="top" class="comfino-diagnostics-audit-trail">
    <th scope="row" class="titledesc">
        <label><?php echo esc_html__('Remote configuration changes', 'comfino-payment-gateway'); ?></label>
    </th>
    <td>
        <?php if (empty($config_audit_entries)): ?>
            <p><?php echo esc_html__('No remote configuration changes recorded.', 'comfino-payment-gateway'); ?></p>
        <?php else: ?>
            <p class="description"><?php echo esc_html__(
                'Settings changed by ComfinoPay through signed requests, newest first (last 50 changes).',
                'comfino-payment-gateway'
            ); ?></p>
            <table class="widefat striped" style="max-width: 900px;">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Time (UTC)', 'comfino-payment-gateway'); ?></th>
                        <th><?php echo esc_html__('Option', 'comfino-payment-gateway'); ?></th>
                        <th><?php echo esc_html__('Old value', 'comfino-payment-gateway'); ?></th>
                        <th><?php echo esc_html__('New value', 'comfino-payment-gateway'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($config_audit_entries as $comfino_audit_entry): ?>
                        <?php $comfino_audit_changes = (array) ($comfino_audit_entry['changes'] ?? []); ?>
                        <?php foreach ($comfino_audit_changes as $comfino_option_name => $comfino_change): ?>
                            <tr>
                                <td><?php echo esc_html((string) ($comfino_audit_entry['time'] ?? '')); ?></td>
                                <td><code><?php echo esc_html((string) $comfino_option_name); ?></code></td>
                                <?php foreach (['old', 'new'] as $comfino_change_side): ?>
                                    <td><code style="word-break: break-all;">
                                        <?php echo esc_html((string) ($comfino_change[$comfino_change_side] ?? '')); ?>
                                    </code></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </td>
</tr>
