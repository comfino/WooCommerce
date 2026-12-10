<?php

namespace Comfino\Update;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * admin-ajax handlers of the new release notice and the notice usage it records (UpdateNoticeLog).
 *
 * The notice is closed per user and release (user meta DISMISSED_META), so it comes back only for a newer release.
 * Both handlers require a valid nonce and the manage_woocommerce capability.
 */
final class ReleaseNotice
{
    public const DISMISS_ACTION = 'comfino_dismiss_release_notice';
    public const DISMISS_NONCE = 'comfino-dismiss-release-notice';
    public const EVENT_ACTION = 'comfino_release_notice_event';
    public const EVENT_NONCE = 'comfino-release-notice-event';
    public const DISMISSED_META = 'comfino_release_notice_dismissed';

    /**
     * Records that the notice offering $version was rendered (counted at most once per UTC day and version).
     */
    public static function recordShown(string $version): void
    {
        UpdateNoticeLog::record(UpdateNoticeLog::EVENT_SHOWN, $version);
    }

    /**
     * Closes the notice for the current user and release, and records the dismissal. Answers with JSON.
     */
    public static function handleDismissal(): void
    {
        if (!self::isAuthorized(self::DISMISS_NONCE)) {
            return;
        }

        $version = self::getPostedVersion();

        if ($version !== '') {
            update_user_meta(get_current_user_id(), self::DISMISSED_META, $version);
            UpdateNoticeLog::record(UpdateNoticeLog::EVENT_DISMISSED, $version);
        }

        wp_send_json_success(['message' => __('Notice dismissed.', 'comfino-payment-gateway')]);
    }

    /**
     * Records that the release notes link of the notice was opened. Answers with JSON.
     */
    public static function handleEvent(): void
    {
        if (!self::isAuthorized(self::EVENT_NONCE)) {
            return;
        }

        $event = isset($_POST['event']) ? sanitize_key(wp_unslash($_POST['event'])) : '';

        if ($event !== UpdateNoticeLog::EVENT_RELEASE_NOTES ||
            !UpdateNoticeLog::record($event, self::getPostedVersion())
        ) {
            wp_send_json_error(null, 400);

            return;
        }

        wp_send_json_success();
    }

    private static function isAuthorized(string $nonceAction): bool
    {
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['nonce'])), $nonceAction)) {
            wp_send_json_error(['message' => __('Invalid nonce.', 'comfino-payment-gateway')]);

            return false;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'comfino-payment-gateway')]);

            return false;
        }

        return true;
    }

    private static function getPostedVersion(): string
    {
        return isset($_POST['version']) ? sanitize_text_field(wp_unslash($_POST['version'])) : '';
    }
}
