<?php

namespace Comfino\Queue;

use Comfino\Api\Exception\AccessDenied;
use Comfino\Api\Exception\AuthorizationError;
use Comfino\Common\Backend\Auth\HmacRequestVerifier;
use Comfino\Common\Backend\Clock\ClockInterface;
use Comfino\Common\Backend\Queue\QueueDrainResult;
use Comfino\DebugLogger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Decides the response of POST /wp-json/comfino/processqueue, which sends the queued requests that are due.
 *
 * The request is a POST whose JSON body holds an integer "timestamp" (accepted within 300 s of the shop's clock) and an
 * optional "tenantKey", which must be null (WooCommerce has no tenants), signed with the shop's API key in the
 * CR-HMAC-Signature header: HMAC-SHA3-256 over the raw body. The signature check is the shared HmacRequestVerifier's:
 * this class holds no hashing code, and it does not go through RestEndpointManager::verifyRequest() (secret-prefix
 * CR-Signature). No response carries an error detail or the plugin version.
 */
final class ProcessQueueEndpoint
{
    /**
     * @param string[] $apiKeys Signature keys of the shop (ApiService::getSignatureKeys()); the verifier also drops empty and short ones
     * @param callable $drain Returns a QueueDrainResult
     *
     * @return array{0: int, 1: array<string, int>} HTTP status and response body (empty for every status but 200)
     */
    public static function respond(
        string $requestMethod,
        string $rawBody,
        ?string $signatureHeader,
        array $apiKeys,
        bool $queueEnabled,
        callable $drain,
        ?ClockInterface $clock = null
    ): array {
        if (strtoupper($requestMethod) !== 'POST') {
            return [405, []];
        }

        try {
            $verified = (new HmacRequestVerifier($apiKeys, $clock))->verify($rawBody, $signatureHeader);
        } catch (AuthorizationError $e) {
            return [401, []];
        } catch (AccessDenied $e) {
            return [403, []];
        } catch (\Throwable $e) {
            return [403, []];
        }

        // Accepted for contract parity with the multi-shop platforms; a WooCommerce site has no tenant to select.
        if (($verified['tenantKey'] ?? null) !== null) {
            return [400, []];
        }

        if (!$queueEnabled) {
            return [204, []];
        }

        try {
            $result = $drain();
        } catch (\Throwable $e) {
            // The caller gets a bare 500; the reason stays on the server, without the message text.
            DebugLogger::logEvent(
                '[QUEUE]',
                'Request queue drain by processqueue failed.',
                ['exception' => get_class($e), 'code' => $e->getCode()]
            );

            return [500, []];
        }

        if (!$result instanceof QueueDrainResult || $result->skipped) {
            // Inside the cooldown after a failed drain: nothing was sent.
            return [204, []];
        }

        return [
            200,
            [
                'processed' => $result->processed,
                'requeued' => $result->requeued,
                'deadLettered' => $result->deadLettered,
                'notDue' => $result->notDue,
                'paused' => count($result->pausedTenants),
                'remaining' => $result->remaining,
            ],
        ];
    }
}
