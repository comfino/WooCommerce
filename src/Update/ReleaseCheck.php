<?php

namespace Comfino\Update;

use Comfino\Api\ApiClient;
use Comfino\Configuration\ConfigManager;
use Comfino\PaymentGateway;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Daily check for a newer plugin release (information only: the plugin never downloads or installs anything).
 *
 * The throttle lives in a normal non-autoloaded option (STATE_OPTION), not in a transient: on shops where transients
 * are written and not read back (a plugin or host purging them, a non-persistent object cache) a transient-only
 * throttle let the check run on every admin request. The next check time is written before the request is made, a
 * failed or empty reply backs off (1 h, 6 h, 24 h, then daily) and never shortens the interval.
 *
 * An admin screen of a WooCommerce manager only schedules the check (one single cron event with a fixed hook name), so
 * it never delays the page; AJAX (Heartbeat), cron, REST and WP-CLI requests never schedule it. The request itself runs
 * from WP-Cron and carries the update notice usage summary (UpdateNoticeLog).
 *
 * Hosts that want no outbound check define COMFINO_DISABLE_RELEASE_CHECK as true or return false from the
 * "comfino_release_check_enabled" filter.
 */
final class ReleaseCheck
{
    /** Throttle state and last known release (non-autoloaded option). */
    public const STATE_OPTION = 'comfino_release_check_state';
    /** Cache of the last release data (kept for compatibility; the option is the source of truth). */
    /* Changelog of the plugin on WordPress.org: the release notice never points to downloads outside WordPress.org
       (WordPress.org plugin guideline 8). */
    public const WORDPRESS_ORG_CHANGELOG_URL = 'https://wordpress.org/plugins/comfino-payment-gateway/#developers';
    public const CACHE_TRANSIENT = 'comfino_github_version_check';
    /** Lock transient of plugin versions before 4.5.0 (deleted on uninstall only). */
    public const LEGACY_LOCK_TRANSIENT = 'comfino_github_version_check_lock';
    /** WP-Cron hook running the check. */
    public const CRON_HOOK = 'comfino_release_check';
    /** Constant disabling the check when defined as true. */
    public const DISABLE_CONSTANT = 'COMFINO_DISABLE_RELEASE_CHECK';
    /** Filter deciding whether the check runs (default true). */
    public const ENABLED_FILTER = 'comfino_release_check_enabled';

    /** Platform slug sent to the ComfinoPay release API. */
    private const PLATFORM = 'woocommerce';
    /** Back-off after 1, 2 and 3 failures in a row; later failures wait the regular (daily) interval. */
    private const FAILURE_BACKOFF = [3600, 21600, 86400];
    /* Jittered ~1 day interval (20-28 h): shops install and update around the same moments, so a fixed 24 h interval
       would make every installation check at the same clustered hour. */
    private const INTERVAL_MIN = 72000;
    private const INTERVAL_MAX = 100800;

    public static function isEnabled(): bool
    {
        if (defined(self::DISABLE_CONSTANT) && constant(self::DISABLE_CONSTANT)) {
            return false;
        }

        return (bool) apply_filters(self::ENABLED_FILTER, true);
    }

    /**
     * Whether the current request is a regular admin screen of a WooCommerce manager: not AJAX (Heartbeat), cron, REST
     * or WP-CLI.
     */
    public static function isInteractiveAdminRequest(): bool
    {
        if (wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST) || defined('WP_CLI')) {
            return false;
        }

        return current_user_can('manage_woocommerce');
    }

    /**
     * Runs on admin_init: schedules the check when it is due. The next check time is written before the event is
     * scheduled, so concurrent or repeated admin requests schedule it at most once.
     *
     * @return bool Whether the check was scheduled
     */
    public static function maybeSchedule(?int $now = null): bool
    {
        if (!self::isEnabled() || !self::isInteractiveAdminRequest() || empty(ConfigManager::getApiKey())) {
            return false;
        }

        $now = $now ?? time();
        $state = self::getState();

        self::detectTransientLoss($state, $now);

        if ($state['next_check_at'] !== null && $now < $state['next_check_at']) {
            return false;
        }

        // Claimed as if the request were to fail: a check that never completes waits out the failure back-off.
        $state['next_check_at'] = $now + self::failureInterval($state['failures'] + 1);
        $state['pending'] = true;

        self::storeState($state);

        if (wp_next_scheduled(self::CRON_HOOK) === false) {
            wp_schedule_single_event($now, self::CRON_HOOK);
        }

        return true;
    }

    /**
     * WP-Cron callback: asks the ComfinoPay API for the latest release and sends the update notice usage summary
     * with it. Runs only for a check scheduled by maybeSchedule().
     */
    public static function run(?int $now = null): void
    {
        $state = self::getState();

        if (!$state['pending'] || !self::isEnabled() || empty(ConfigManager::getApiKey())) {
            return;
        }

        $now = $now ?? time();

        // Written before the request: a request that hangs or a fatal error must not leave the check pending.
        $state['pending'] = false;
        $state['last_check_at'] = $now;
        $state['next_check_at'] = max(
            (int) $state['next_check_at'],
            $now + self::failureInterval($state['failures'] + 1)
        );

        self::storeState($state);

        try {
            // The update notice summary rides on this check (UpdateNoticeLog).
            $release = ApiClient::getInstance()->getLatestPluginRelease(
                self::PLATFORM,
                UpdateNoticeLog::getReport(PaymentGateway::VERSION, $now)
            );
        } catch (\Throwable $e) {
            $release = null;
        }

        if ($release === null || empty($release->version) || !is_string($release->version)) {
            // A failed or empty reply backs off and never shortens the interval; the last known release is kept.
            $state['failures']++;
            $state['next_check_at'] = max(
                (int) $state['next_check_at'],
                $now + self::failureInterval($state['failures'])
            );

            self::storeState($state);

            return;
        }

        $interval = self::regularInterval();
        $releaseData = [
            'github_version' => $release->version,
            'current_version' => PaymentGateway::VERSION,
            'download_url' => $release->downloadUrl,
            'release_notes_url' => $release->releaseUrl,
            'description_html' => $release->descriptionHtml,
            'checked_at' => $now,
        ];

        set_transient(self::CACHE_TRANSIENT, $releaseData, $interval);

        $state['failures'] = 0;
        $state['last_success_at'] = $now;
        $state['next_check_at'] = max((int) $state['next_check_at'], $now + $interval);
        $state['release'] = $releaseData;
        // Read back: when the transient is not there, the option alone holds the result (shown in diagnostics).
        $state['transients_persist'] = get_transient(self::CACHE_TRANSIENT) !== false;

        self::storeState($state);
    }

    /**
     * The release description from the API reduced to text formatting for the admin screens. Links and images are
     * removed (link texts stay): the notice links only to the WordPress updates screen and the WordPress.org changelog
     * (WordPress.org guideline 8), and the admin page loads nothing from other hosts.
     */
    public static function sanitizeDescription(string $descriptionHtml): string
    {
        $allowedHtml = [];

        foreach (['h3', 'h4', 'h5', 'p', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'br', 'code', 'pre'] as $tag) {
            $allowedHtml[$tag] = [];
        }

        return trim(wp_kses($descriptionHtml, $allowedHtml));
    }

    /**
     * Data of the last known release (from the transient, or from the option when transients are not kept), or null.
     *
     * @return array<string, mixed>|null
     */
    public static function getReleaseData(): ?array
    {
        $releaseData = get_transient(self::CACHE_TRANSIENT);

        if (is_array($releaseData) && !empty($releaseData['github_version'])) {
            return $releaseData;
        }

        return self::getState()['release'];
    }

    /**
     * Check state for the diagnostics tab. Times are Unix timestamps; "transients_persist" is null until known.
     *
     * @return array{
     *     enabled: bool,
     *     last_check_at: int|null,
     *     last_success_at: int|null,
     *     next_check_at: int|null,
     *     failures: int,
     *     pending: bool,
     *     transients_persist: bool|null
     * }
     */
    public static function getDiagnostics(): array
    {
        $state = self::getState();

        return [
            'enabled' => self::isEnabled(),
            'last_check_at' => $state['last_check_at'],
            'last_success_at' => $state['last_success_at'],
            'next_check_at' => $state['next_check_at'],
            'failures' => $state['failures'],
            'pending' => $state['pending'],
            'transients_persist' => $state['transients_persist'],
        ];
    }

    /**
     * Normalized throttle state.
     *
     * @return array{
     *     next_check_at: int|null,
     *     last_check_at: int|null,
     *     last_success_at: int|null,
     *     failures: int,
     *     pending: bool,
     *     transients_persist: bool|null,
     *     release: array<string, mixed>|null
     * }
     */
    public static function getState(): array
    {
        $state = get_option(self::STATE_OPTION, []);

        if (!is_array($state)) {
            $state = [];
        }

        $intOrNull = static function ($value): ?int {
            return is_numeric($value) ? (int) $value : null;
        };
        $release = $state['release'] ?? null;

        return [
            'next_check_at' => $intOrNull($state['next_check_at'] ?? null),
            'last_check_at' => $intOrNull($state['last_check_at'] ?? null),
            'last_success_at' => $intOrNull($state['last_success_at'] ?? null),
            'failures' => max(0, (int) ($state['failures'] ?? 0)),
            'pending' => !empty($state['pending']),
            'transients_persist' => isset($state['transients_persist']) ? (bool) $state['transients_persist'] : null,
            'release' => is_array($release) && !empty($release['github_version']) ? $release : null,
        ];
    }

    /**
     * Removes the state, the cached release and the scheduled check (plugin uninstall).
     */
    public static function clear(): void
    {
        delete_option(self::STATE_OPTION);
        delete_transient(self::CACHE_TRANSIENT);
        delete_transient(self::LEGACY_LOCK_TRANSIENT);

        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
    }

    /**
     * Seconds to wait after $failures failed checks in a row.
     */
    public static function failureInterval(int $failures): int
    {
        if ($failures >= 1 && $failures <= count(self::FAILURE_BACKOFF)) {
            return self::FAILURE_BACKOFF[$failures - 1];
        }

        return self::regularInterval();
    }

    private static function regularInterval(): int
    {
        return (int) wp_rand(self::INTERVAL_MIN, self::INTERVAL_MAX);
    }

    /**
     * Notes in the state that the release transient was lost between requests: the last check succeeded, its result
     * should still be cached, and it is not.
     *
     * @param array<string, mixed> $state
     */
    private static function detectTransientLoss(array &$state, int $now): void
    {
        if ($state['pending'] ||
            $state['last_success_at'] === null ||
            $state['next_check_at'] === null ||
            $now >= $state['next_check_at']
        ) {
            return;
        }

        $persist = get_transient(self::CACHE_TRANSIENT) !== false;

        if ($state['transients_persist'] !== $persist) {
            $state['transients_persist'] = $persist;

            self::storeState($state);
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function storeState(array $state): void
    {
        update_option(self::STATE_OPTION, $state, false);
    }
}
