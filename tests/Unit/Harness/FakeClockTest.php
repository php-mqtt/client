<?php

declare(strict_types=1);

namespace Tests\Unit\Harness;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\ScriptedPeer;

/**
 * Tests the deterministic clock seam used by timer, retry and expiry tests.
 *
 * @package Tests\Unit\Harness
 */
class FakeClockTest extends TestCase
{
    public function testDefaultsAndConstructorValues(): void
    {
        $default = new FakeClock();

        $this->assertSame(0.0, $default->now());
        $this->assertSame(0, $default->monotonicNanoseconds());

        $clock = new FakeClock(1700000000.5, 123456789);

        $this->assertSame(1700000000.5, $clock->now());
        $this->assertSame(123456789, $clock->monotonicNanoseconds());
    }

    public function testSleepMicrosecondsRecordsAndAdvancesWithoutRealSleeping(): void
    {
        $clock = new FakeClock(100.0, 1000);

        $startedAt = microtime(true);

        $clock->sleepMicroseconds(250000);
        $clock->sleepMicroseconds(500000);

        $this->assertSame([250000, 500000], $clock->sleeps);
        $this->assertSame(750000, $clock->totalSleptMicroseconds());
        $this->assertSame(100.75, $clock->now());
        $this->assertSame(1000 + 750000 * 1000, $clock->monotonicNanoseconds());
        $this->assertLessThan(0.5, microtime(true) - $startedAt);
    }

    public function testAdvanceHelpersMoveWallAndMonotonicClocks(): void
    {
        $clock = new FakeClock(10.0, 5000);

        $clock->advance(2.5);

        $this->assertSame(12.5, $clock->now());
        $this->assertSame(5000 + 2500000000, $clock->monotonicNanoseconds());

        $clock->advanceMilliseconds(250);

        $this->assertSame(12.75, $clock->now());
        $this->assertSame(5000 + 2750000000, $clock->monotonicNanoseconds());

        $clock->advanceMicroseconds(500);

        $this->assertSame(12.7505, $clock->now());
        $this->assertSame(5000 + 2750500000, $clock->monotonicNanoseconds());
    }

    public function testSetNowMovesOnlyTheWallClock(): void
    {
        $clock = new FakeClock(10.0, 5000);

        $clock->setNow(1700000000.0);

        $this->assertSame(1700000000.0, $clock->now());
        $this->assertSame(5000, $clock->monotonicNanoseconds());
    }

    public function testRuntimeDerivesDateTimeFromInjectedClock(): void
    {
        $clock   = new FakeClock(1700000000.25);
        $runtime = new ClientRuntime(new FakePeerTransport(new ScriptedPeer()), $clock, new Logger('localhost', 1883, 'clock-client'));

        $this->assertSame(1700000000, $runtime->currentDateTime()->getTimestamp());
    }

    public function testReconnectDelayUsesInjectedClockInsteadOfUsleep(): void
    {
        $clock   = new FakeClock();
        $runtime = new ClientRuntime(new FakePeerTransport(new ScriptedPeer()), $clock, new Logger('localhost', 1883, 'clock-client'));

        $runtime->setSettings(
            (new ConnectionSettings())
                ->setMaxReconnectAttempts(2)
                ->setDelayBetweenReconnectAttempts(1000)
        );

        $runtime->setReconnectHandler(static function (): void {
            throw new ConnectingToBrokerFailedException(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                'Simulated reconnect failure.'
            );
        });

        $startedAt = microtime(true);

        try {
            $runtime->reconnect();
            $this->fail('Expected reconnect to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // Expected.
        }

        $this->assertSame([1000000], $clock->sleeps);
        $this->assertSame(1.0, $clock->now());
        $this->assertLessThan(0.5, microtime(true) - $startedAt);
    }
}
