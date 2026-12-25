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
    public float $now = 0.0;
    public int $monotonicNanoseconds = 0;

    /** @var int[] */
    public array $sleeps = [];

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
            $seconds = $microseconds / 1_000_000;
            $this->now += $seconds;
            $this->monotonicNanoseconds += $microseconds * 1_000;
        }
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
        $this->monotonicNanoseconds += (int) round($seconds * 1_000_000_000);
    }
}
