<?php

namespace Comfino\Api;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Counter of signed requests rejected by the signature check (401/403 from RestEndpointManager::verifyRequest()),
 * kept for the diagnostics tab: total count, time of the last rejection and counts per endpoint. Neither the received
 * nor the calculated signature is ever stored. Kept in a non-autoloaded option.
 */
final class SignatureFailureCounter
{
    public const OPTION_NAME = 'comfino_signature_failures';

    public static function increment(string $endpointName): void
    {
        $state = self::getState();

        $state['count']++;
        $state['last_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $state['last_endpoint'] = $endpointName;
        $state['endpoints'][$endpointName] = ($state['endpoints'][$endpointName] ?? 0) + 1;

        update_option(self::OPTION_NAME, $state, false);
    }

    /**
     * @return array{count: int, last_at: string|null, last_endpoint: string|null, endpoints: array<string, int>}
     */
    public static function getState(): array
    {
        $state = get_option(self::OPTION_NAME, []);

        if (!is_array($state)) {
            $state = [];
        }

        return [
            'count' => (int) ($state['count'] ?? 0),
            'last_at' => isset($state['last_at']) ? (string) $state['last_at'] : null,
            'last_endpoint' => isset($state['last_endpoint']) ? (string) $state['last_endpoint'] : null,
            'endpoints' => isset($state['endpoints']) && is_array($state['endpoints'])
                ? array_map('intval', $state['endpoints'])
                : [],
        ];
    }

    public static function clear(): void
    {
        delete_option(self::OPTION_NAME);
    }
}
