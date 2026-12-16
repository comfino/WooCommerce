<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Sdk;

final class SdkStatusRequestHandler
{
    /**
     * @var \Comfino\Common\Backend\Sdk\SdkAvailabilityMonitor
     */
    private $monitor;
    public const STATUS_NO_CONTENT = 204;
    public const STATUS_BAD_REQUEST = 400;
    public const STATUS_FORBIDDEN = 403;
    public const STATUS_METHOD_NOT_ALLOWED = 405;
    public const STATUS_PAYLOAD_TOO_LARGE = 413;

    public const MAX_BODY_BYTES = 1024;
    public const PROTOCOL_VERSION = 1;
    public const STATE_FAILED = 'failed';
    public const STATE_RECOVERED = 'recovered';

    public function __construct(SdkAvailabilityMonitor $monitor)
    {
        $this->monitor = $monitor;
    }

    /**
     * @param string $method
     * @param string $body
     * @param string|null $origin
     * @param string|null $referer
     * @param string|null $secFetchSite
     * @param string[] $allowedHosts
     * @return int
     */
    public function handle(
        string $method,
        string $body,
        ?string $origin,
        ?string $referer,
        ?string $secFetchSite,
        array $allowedHosts
    ): int {
        if (strtoupper($method) !== 'POST') {
            return self::STATUS_METHOD_NOT_ALLOWED;
        }

        if (strlen($body) > self::MAX_BODY_BYTES) {
            return self::STATUS_PAYLOAD_TOO_LARGE;
        }

        if (!$this->isSameOrigin($origin, $referer, $secFetchSite, $allowedHosts)) {
            return self::STATUS_FORBIDDEN;
        }

        $report = $this->parseBody($body);

        if ($report === null) {
            return self::STATUS_BAD_REQUEST;
        }

        if ($report['state'] === self::STATE_FAILED) {
            $this->monitor->reportFailure($report['asset'], $report['emergency'], $report['online'], $report['reason']);
        } else {
            $this->monitor->reportRecovery();
        }

        return self::STATUS_NO_CONTENT;
    }

    /**
     * @return array{state: string, asset: int, reason: string, emergency: bool, online: bool|null}|null
     */
    private function parseBody(string $body): ?array
    {
        if ($body === '') {
            return null;
        }

        $data = json_decode($body, true, 4);

        if (!is_array($data) || $data === [] || array_keys($data) === range(0, count($data) - 1)) {
            return null;
        }

        if (($data['v'] ?? null) !== self::PROTOCOL_VERSION) {
            return null;
        }

        $state = $data['state'] ?? null;

        if ($state !== self::STATE_FAILED && $state !== self::STATE_RECOVERED) {
            return null;
        }

        $asset = $data['asset'] ?? null;

        if (!is_int($asset) || !SdkAsset::isValid($asset)) {
            return null;
        }

        $reason = $data['reason'] ?? SdkFailureReason::LOAD;

        if ($state === self::STATE_RECOVERED) {
            $reason = SdkFailureReason::LOAD;
        } elseif (!is_string($reason) || !SdkFailureReason::isValid($reason)) {
            return null;
        }

        $online = $data['online'] ?? null;
        $emergency = $data['emergency'] ?? false;

        if (($online !== null && !is_bool($online)) || !is_bool($emergency)) {
            return null;
        }

        return [
            'state' => $state,
            'asset' => $asset,
            'reason' => $reason,
            'emergency' => $emergency,
            'online' => $online,
        ];
    }

    /**
     * @param string[] $allowedHosts
     */
    private function isSameOrigin(?string $origin, ?string $referer, ?string $secFetchSite, array $allowedHosts): bool
    {
        $secFetchSite = $secFetchSite !== null ? strtolower(trim($secFetchSite)) : '';

        if ($secFetchSite !== '') {
            return $secFetchSite === 'same-origin';
        }

        $origin = $origin !== null ? trim($origin) : '';

        $source = $origin !== '' && strtolower($origin) !== 'null' ? $origin : trim((string) $referer);

        if ($source === '') {
            return false;
        }

        $requestHost = $this->normalizeHost($source);

        if ($requestHost === '') {
            return false;
        }

        foreach ($allowedHosts as $allowedHost) {
            if (is_string($allowedHost) && $this->normalizeHost($allowedHost) === $requestHost) {
                return true;
            }
        }

        return false;
    }

    private function normalizeHost(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $host = parse_url(strpos($value, '://') !== false ? $value : 'http://' . $value, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return '';
        }

        $host = rtrim(strtolower($host), '.');

        return strncmp($host, 'www.', strlen('www.')) === 0 ? substr($host, 4) : $host;
    }
}
