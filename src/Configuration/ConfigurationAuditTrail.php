<?php

namespace Comfino\Configuration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Audit trail of remote configuration writes (signed requests of the ComfinoPay API to the "configuration" endpoint).
 *
 * Debug mode, service mode and the timeouts stay remotely writable for support, so every write that changed something
 * is recorded: UTC time, changed option names, old and new values. Kept in a non-autoloaded option, last 50 entries.
 */
final class ConfigurationAuditTrail
{
    public const OPTION_NAME = 'comfino_remote_config_audit';
    public const MAX_ENTRIES = 50;

    /** Longest stored value representation; longer values are cut. */
    private const MAX_VALUE_LENGTH = 300;

    /**
     * Compares the remotely writable options before and after a write and appends an entry when anything changed.
     *
     * @param array $before Remotely writable options before the write
     * @param array $after Remotely writable options after the write
     *
     * @return array<string, array{old: string, new: string}> Recorded changes (empty when nothing changed)
     */
    public static function record(array $before, array $after): array
    {
        $changes = self::diff($before, $after);

        if (empty($changes)) {
            return [];
        }

        $entries = self::getEntries();
        $entries[] = ['time' => gmdate('Y-m-d\TH:i:s\Z'), 'changes' => $changes];

        update_option(self::OPTION_NAME, array_slice($entries, -self::MAX_ENTRIES), false);

        return $changes;
    }

    /**
     * @return array<int, array{time: string, changes: array<string, array{old: string, new: string}>}> Oldest first
     */
    public static function getEntries(): array
    {
        $entries = get_option(self::OPTION_NAME, []);

        return is_array($entries) ? array_values($entries) : [];
    }

    public static function clear(): void
    {
        delete_option(self::OPTION_NAME);
    }

    /**
     * @return array<string, array{old: string, new: string}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $optionName) {
            $oldValue = self::formatValue($before[$optionName] ?? null);
            $newValue = self::formatValue($after[$optionName] ?? null);

            if ($oldValue !== $newValue) {
                $changes[(string) $optionName] = ['old' => $oldValue, 'new' => $newValue];
            }
        }

        return $changes;
    }

    /**
     * @param mixed $value
     */
    private static function formatValue($value): string
    {
        if (is_bool($value)) {
            $formattedValue = $value ? 'true' : 'false';
        } elseif ($value === null) {
            $formattedValue = 'null';
        } elseif (is_scalar($value)) {
            $formattedValue = (string) $value;
        } else {
            $formattedValue = (string) wp_json_encode($value);
        }

        if (strlen($formattedValue) > self::MAX_VALUE_LENGTH) {
            $formattedValue = substr($formattedValue, 0, self::MAX_VALUE_LENGTH) . '…';
        }

        return $formattedValue;
    }
}
