<?php

namespace Comfino\Queue;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Decides whether an ordinary site request should send the waiting queue at its end.
 *
 * The scheduled drain (Action Scheduler or WP-Cron) is run by WordPress, so it does not run where WP-Cron is disabled
 * without a system cron, or where the loopback request that starts it is blocked. A request that looks at the queue
 * costs one transient read, so the look itself is limited to one per interval; only when requests are waiting does the
 * request schedule a drain, and the drain keeps its own cooldown after a failed attempt.
 */
final class TrafficDrainGate
{
    /** @var callable(): bool */
    private $claimLook;
    /** @var callable(): ?int */
    private $countPending;
    /** @var callable(): void */
    private $scheduleDrain;

    /**
     * @param callable(): bool $claimLook Returns true when no request looked at the queue within the interval, and
     *                                    records this look
     * @param callable(): ?int $countPending Number of waiting requests, null when the queue table cannot be read
     * @param callable(): void $scheduleDrain Sends the waiting requests at the end of the current request
     */
    public function __construct(callable $claimLook, callable $countPending, callable $scheduleDrain)
    {
        $this->claimLook = $claimLook;
        $this->countPending = $countPending;
        $this->scheduleDrain = $scheduleDrain;
    }

    /**
     * Never throws: the request that runs it must end the same way with or without the queue.
     *
     * @return bool Whether a drain was scheduled
     */
    public function run(): bool
    {
        try {
            if (!($this->claimLook)()) {
                return false;
            }

            if ((int) ($this->countPending)() <= 0) {
                return false;
            }

            ($this->scheduleDrain)();

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
