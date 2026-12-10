<?php

declare(strict_types=1);

namespace Comfino\Common\Backend\Sdk;

use Comfino\Common\Backend\Clock\ClockInterface;
use Comfino\Common\Backend\Clock\SystemClock;
use ComfinoExternal\Psr\Cache\CacheItemInterface;
use ComfinoExternal\Psr\Cache\CacheItemPoolInterface;
use ComfinoExternal\Psr\Log\LoggerInterface;

final class SdkAvailabilityMonitor
{
    /**
     * @var CacheItemPoolInterface
     */
    private $cachePool;
    /**
     * @var SdkAvailabilityReporterInterface
     */
    private $reporter;
    /**
     * @var int
     */
    private $windowSeconds = 600;
    /**
     * @var int
     */
    private $minFlagAgeForRecoverySeconds = 60;
    /**
     * @var LoggerInterface|null
     */
    private $logger;
    public const CACHE_KEY_UNAVAILABLE = 'comfino_sdk_unavailable';
    public const CACHE_KEY_FAILED_REPORTED = 'comfino_sdk_failed_reported';
    public const CACHE_KEY_RECOVERED_REPORTED = 'comfino_sdk_recovered_reported';
    public const CACHE_KEY_INIT_FAILURES = 'comfino_sdk_init_failures';
    public const CACHE_KEY_INIT_REPORTED = 'comfino_sdk_init_reported';
    public const CACHE_KEY_URL_REFUSED = 'comfino_sdk_url_refused';
    public const CACHE_KEY_URL_REFUSED_REPORTED = 'comfino_sdk_url_refused_reported';

    public const URL_REFUSED_WINDOW_SECONDS = 86400;

    /**
     * @var \Comfino\Common\Backend\Clock\ClockInterface
     */
    private $clock;

    /**
     * @param CacheItemPoolInterface $cachePool
     * @param SdkAvailabilityReporterInterface $reporter
     * @param ClockInterface|null $clock
     * @param int $windowSeconds
     * @param int $minFlagAgeForRecoverySeconds
     * @param LoggerInterface|null $logger
     * @throws \InvalidArgumentException
     */
    public function __construct(
        CacheItemPoolInterface $cachePool,
        SdkAvailabilityReporterInterface $reporter,
        ?ClockInterface $clock = null,
        int $windowSeconds = 600,
        int $minFlagAgeForRecoverySeconds = 60,
        ?LoggerInterface $logger = null
    ) {
        $this->cachePool = $cachePool;
        $this->reporter = $reporter;
        $this->windowSeconds = $windowSeconds;
        $this->minFlagAgeForRecoverySeconds = $minFlagAgeForRecoverySeconds;
        $this->logger = $logger;
        if ($windowSeconds < 1) {
            throw new \InvalidArgumentException('The windowSeconds must be at least 1.');
        }

        if ($minFlagAgeForRecoverySeconds < 0) {
            throw new \InvalidArgumentException('The minFlagAgeForRecoverySeconds cannot be negative.');
        }

        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param int $asset
     * @param bool $emergency
     * @param bool|null $online
     * @param string $reason
     * @return bool
     */
    public function reportFailure(
        int $asset,
        bool $emergency,
        ?bool $online = null,
        string $reason = SdkFailureReason::LOAD
    ): bool {
        if (!SdkAsset::isValid($asset) || !SdkFailureReason::isValid($reason)) {
            return false;
        }

        if ($reason === SdkFailureReason::INIT) {
            return $this->recordWithoutFlag(
                self::CACHE_KEY_INIT_FAILURES,
                self::CACHE_KEY_INIT_REPORTED,
                $this->windowSeconds,
                $asset,
                $emergency,
                function (array $state, int $failures) use ($emergency, $online): void {
                    $this->reporter->reportUnavailable(
                        $state['since'],
                        $state['asset'],
                        $failures,
                        $emergency,
                        $online,
                        SdkFailureReason::INIT
                    );
                }
            );
        }

        if ($reason === SdkFailureReason::CONFIG) {
            return $this->recordWithoutFlag(
                self::CACHE_KEY_URL_REFUSED,
                self::CACHE_KEY_URL_REFUSED_REPORTED,
                self::URL_REFUSED_WINDOW_SECONDS,
                $asset,
                $emergency,
                function (array $state, int $failures) use ($emergency, $online): void {
                    $this->reporter->reportUrlRefused($state['since'], $state['asset'], $failures, $emergency, $online);
                }
            );
        }

        try {
            $now = $this->clock->now();
            $flagItem = $this->cachePool->getItem(self::CACHE_KEY_UNAVAILABLE);
            $flag = $this->readFlag($flagItem, $now);

            if ($flag === null) {
                $flag = [
                    'since' => $now,
                    'asset' => $asset,
                    'failures' => 1,
                    'emergency' => $emergency,
                    'reported' => 0,
                    'updated' => $now,
                ];
            } else {
                $flag['failures']++;
                $flag['emergency'] = $emergency;
                $flag['updated'] = $now;

                if ($asset === SdkAsset::SDK_CORE) {
                    $flag['asset'] = $asset;
                }
            }

            $this->saveItem($flagItem, $flag);

            if ($this->readStamp(self::CACHE_KEY_FAILED_REPORTED, $now) !== null) {
                return false;
            }

            $this->reporter->reportUnavailable(
                $flag['since'],
                $flag['asset'],
                max(1, $flag['failures'] - $flag['reported']),
                $emergency,
                $online,
                $reason
            );

            $flag['reported'] = $flag['failures'];

            $this->saveItem($flagItem, $flag);
            $this->saveItem(
                $this->cachePool->getItem(self::CACHE_KEY_FAILED_REPORTED),
                ['at' => $now, 'failuresAtReport' => $flag['failures']]
            );

            return true;
        } catch (\Throwable $e) {
            $this->logFailure('SDK failure could not be recorded or reported.', $e);

            return false;
        }
    }

    /**
     * @return bool
     */
    public function reportRecovery(): bool
    {
        try {
            $now = $this->clock->now();
            $flag = $this->readFlag($this->cachePool->getItem(self::CACHE_KEY_UNAVAILABLE), $now);

            if ($flag === null || $now - $flag['since'] < $this->minFlagAgeForRecoverySeconds) {
                return false;
            }

            $this->cachePool->deleteItems([self::CACHE_KEY_UNAVAILABLE, self::CACHE_KEY_FAILED_REPORTED]);

            if ($this->readStamp(self::CACHE_KEY_RECOVERED_REPORTED, $now) !== null) {
                return false;
            }

            $this->reporter->reportRecovered($flag['since'], $now - $flag['since'], $flag['failures']);

            $this->saveItem($this->cachePool->getItem(self::CACHE_KEY_RECOVERED_REPORTED), ['at' => $now]);

            return true;
        } catch (\Throwable $e) {
            $this->logFailure('SDK recovery could not be recorded or reported.', $e);

            return false;
        }
    }

    /**
     * @return array{since: int, asset: int, failures: int}|null
     */
    public function getUnavailability(): ?array
    {
        try {
            $flag = $this->readFlag($this->cachePool->getItem(self::CACHE_KEY_UNAVAILABLE), $this->clock->now());
        } catch (\Throwable $e) {
            $this->logFailure('SDK availability flag could not be read.', $e);

            return null;
        }

        if ($flag === null) {
            return null;
        }

        return ['since' => $flag['since'], 'asset' => $flag['asset'], 'failures' => $flag['failures']];
    }

    public function isUnavailable(): bool
    {
        return $this->getUnavailability() !== null;
    }

    /**
     * @param callable(array{since: int, asset: int, failures: int, emergency: bool, reported: int, updated: int}, int): void $forward
     */
    private function recordWithoutFlag(
        string $stateKey,
        string $stampKey,
        int $windowSeconds,
        int $asset,
        bool $emergency,
        callable $forward
    ): bool {
        try {
            $now = $this->clock->now();
            $stateItem = $this->cachePool->getItem($stateKey);
            $state = $this->readFlag($stateItem, $now, $windowSeconds);

            if ($state === null) {
                $state = [
                    'since' => $now,
                    'asset' => $asset,
                    'failures' => 1,
                    'emergency' => $emergency,
                    'reported' => 0,
                    'updated' => $now,
                ];
            } else {
                $state['failures']++;
                $state['emergency'] = $emergency;
                $state['updated'] = $now;

                if ($asset === SdkAsset::SDK_CORE) {
                    $state['asset'] = $asset;
                }
            }

            $this->saveItem($stateItem, $state, $windowSeconds);

            if ($this->readStamp($stampKey, $now, $windowSeconds) !== null) {
                return false;
            }

            $forward($state, max(1, $state['failures'] - $state['reported']));

            $state['reported'] = $state['failures'];

            $this->saveItem($stateItem, $state, $windowSeconds);
            $this->saveItem(
                $this->cachePool->getItem($stampKey),
                ['at' => $now, 'failuresAtReport' => $state['failures']],
                $windowSeconds
            );

            return true;
        } catch (\Throwable $e) {
            $this->logFailure('SDK failure could not be recorded or reported.', $e);

            return false;
        }
    }

    /**
     * @return array{since: int, asset: int, failures: int, emergency: bool, reported: int, updated: int}|null
     */
    private function readFlag(CacheItemInterface $item, int $now, ?int $windowSeconds = null): ?array
    {
        if (!$item->isHit()) {
            return null;
        }

        $value = $item->get();

        if (!is_array($value) || !isset($value['since'], $value['asset'], $value['failures'])
            || !is_int($value['since']) || !is_int($value['asset']) || !is_int($value['failures'])
        ) {
            return null;
        }

        $updated = isset($value['updated']) && is_int($value['updated']) ? $value['updated'] : $value['since'];

        if ($now - $updated >= ($windowSeconds ?? $this->windowSeconds)) {
            return null;
        }

        return [
            'since' => $value['since'],
            'asset' => SdkAsset::isValid($value['asset']) ? $value['asset'] : SdkAsset::SDK_CORE,
            'failures' => max(1, $value['failures']),
            'emergency' => !empty($value['emergency']),
            'reported' => isset($value['reported']) && is_int($value['reported']) ? $value['reported'] : 0,
            'updated' => $updated,
        ];
    }

    /**
     * @return array<string, int>|null
     */
    private function readStamp(string $key, int $now, ?int $windowSeconds = null): ?array
    {
        $item = $this->cachePool->getItem($key);

        if (!$item->isHit()) {
            return null;
        }

        $value = $item->get();

        if (!is_array($value) || !isset($value['at']) || !is_int($value['at']) || $now - $value['at'] >= ($windowSeconds ?? $this->windowSeconds)) {
            return null;
        }

        return $value;
    }

    private function saveItem(CacheItemInterface $item, array $value, ?int $windowSeconds = null): void
    {
        $item->set($value);
        $item->expiresAfter($windowSeconds ?? $this->windowSeconds);

        $this->cachePool->save($item);
    }

    private function logFailure(string $message, \Throwable $e): void
    {
        try {
            ($nullsafeVariable1 = $this->logger) ? $nullsafeVariable1->warning($message, ['exception' => get_class($e), 'message' => $e->getMessage()]) : null;
        } catch (\Throwable $exception) {
        }
    }
}
