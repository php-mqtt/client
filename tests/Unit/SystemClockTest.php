<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Runtime\SystemClock;
use PHPUnit\Framework\TestCase;

/**
 * Tests the system-backed clock implementation.
 *
 * @package Tests\Unit
 */
class SystemClockTest extends TestCase
{
    public function testClockReportsCurrentWallAndMonotonicTime(): void
    {
        $clock = new SystemClock();

        $wallBefore = microtime(true);
        $wallNow    = $clock->now();
        $wallAfter  = microtime(true);

        $this->assertGreaterThanOrEqual($wallBefore, $wallNow);
        $this->assertLessThanOrEqual($wallAfter, $wallNow);

        $monotonicBefore = hrtime(true);
        $monotonicNow    = $clock->monotonicNanoseconds();
        $monotonicAfter  = hrtime(true);

        $this->assertGreaterThanOrEqual($monotonicBefore, $monotonicNow);
        $this->assertLessThanOrEqual($monotonicAfter, $monotonicNow);
    }

    public function testClockSleepsForPositiveDurations(): void
    {
        $clock = new SystemClock();

        $startedAt = hrtime(true);
        $clock->sleepMicroseconds(1_000);
        $elapsed = hrtime(true) - $startedAt;

        $this->assertGreaterThanOrEqual(500_000, $elapsed);
    }

    public function testClockAcceptsNonPositiveDurationsWithoutError(): void
    {
        $this->expectNotToPerformAssertions();

        $clock = new SystemClock();
        $clock->sleepMicroseconds(0);
        $clock->sleepMicroseconds(-1);
    }
}
