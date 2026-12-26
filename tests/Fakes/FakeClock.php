<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\Contracts\Clock;

/**
 * A deterministic clock double for tests.
 *
 * @package Tests\Fakes
 */
class FakeClock implements Clock
{
    public float $now;
    public int $monotonicNanoseconds;

    /** @var int[] */
    public array $sleeps = [];

    /**
     * FakeClock constructor.
     *
     * @param float $now                  Initial wall-clock time as a Unix timestamp in seconds.
     * @param int   $monotonicNanoseconds Initial monotonic timestamp in nanoseconds.
     */
    public function __construct(float $now = 0.0, int $monotonicNanoseconds = 0)
    {
        $this->now                  = $now;
        $this->monotonicNanoseconds = $monotonicNanoseconds;
    }

    public function now(): float
    {
        return $this->now;
    }

    public function monotonicNanoseconds(): int
    {
        return $this->monotonicNanoseconds;
    }

    public function sleepMicroseconds(int $microseconds): void
    {
        $this->sleeps[] = $microseconds;

        if ($microseconds > 0) {
            $this->advanceMicroseconds($microseconds);
        }
    }

    /**
     * Sets the wall-clock time without moving the monotonic clock.
     */
    public function setNow(float $now): void
    {
        $this->now = $now;
    }

    /**
     * Advances both the wall clock and the monotonic clock by the given number of seconds.
     */
    public function advance(float $seconds): void
    {
        $this->now += $seconds;
        $this->monotonicNanoseconds += (int) round($seconds * 1_000_000_000);
    }

    /**
     * Advances both clocks by the given number of milliseconds.
     */
    public function advanceMilliseconds(int $milliseconds): void
    {
        $this->advance($milliseconds / 1_000);
    }

    /**
     * Advances both clocks by the given number of microseconds.
     */
    public function advanceMicroseconds(int $microseconds): void
    {
        $this->now += $microseconds / 1_000_000;
        $this->monotonicNanoseconds += $microseconds * 1_000;
    }

    /**
     * Returns the total number of microseconds passed to {@see sleepMicroseconds()}.
     */
    public function totalSleptMicroseconds(): int
    {
        return array_sum($this->sleeps);
    }
}
