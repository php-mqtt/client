<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Runtime;

use PhpMqtt\Client\Contracts\Clock;

/**
 * The default clock implementation backed by the system clock.
 *
 * @internal
 * @package PhpMqtt\Client\Runtime
 */
class SystemClock implements Clock
{
    /**
     * {@inheritDoc}
     */
    public function now(): float
    {
        return microtime(true);
    }

    /**
     * {@inheritDoc}
     */
    public function monotonicNanoseconds(): int
    {
        return hrtime(true);
    }

    /**
     * {@inheritDoc}
     */
    public function sleepMicroseconds(int $microseconds): void
    {
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    }
}
