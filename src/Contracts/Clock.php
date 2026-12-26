<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Contracts;

/**
 * Provides the time sources used by the client runtime.
 *
 * Implementing this interface allows tests to control time without sleeping
 * and is required for deterministic timer, resend and reconnect tests.
 *
 * @package PhpMqtt\Client\Contracts
 */
interface Clock
{
    /**
     * Returns the current wall-clock time as a Unix timestamp in seconds
     * including microseconds, equivalent to {@see microtime(true)}.
     */
    public function now(): float;

    /**
     * Returns a monotonic timestamp in nanoseconds, equivalent to {@see hrtime(true)}.
     */
    public function monotonicNanoseconds(): int;

    /**
     * Sleeps for the given amount of microseconds.
     */
    public function sleepMicroseconds(int $microseconds): void;
}
