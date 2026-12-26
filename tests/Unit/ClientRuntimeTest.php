<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

/**
 * Tests for the protocol-neutral client runtime using fake transport and clock seams.
 *
 * @package Tests\Unit
 */
class ClientRuntimeTest extends TestCase
{
    private FakeTransport $transport;
    private FakeClock $clock;
    private ClientRuntime $runtime;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTransport();
        $this->clock     = new FakeClock();
        $this->runtime   = new ClientRuntime(
            $this->transport,
            $this->clock,
            new Logger('localhost', 1883, 'test-client')
        );
        $this->runtime->setSettings(
            (new ConnectionSettings())
                ->setKeepAliveInterval(10)
                ->setMaxReconnectAttempts(3)
                ->setDelayBetweenReconnectAttempts(250)
        );
    }

    public function testWriteAndReadAreCountedAndBuffersAreManaged(): void
    {
        $this->runtime->openTransport();
        $this->runtime->markConnected();

        $this->runtime->writeToSocket('abcdef', 5);
        $this->assertSame(['abcde'], $this->transport->written);
        $this->assertSame(5, $this->runtime->getSentBytes());

        $this->transport->reads = ['hello'];
        $this->assertSame('hello', $this->runtime->readFromSocket());
        $this->assertSame(5, $this->runtime->getReceivedBytes());

        $this->runtime->appendToBuffer('abcdef');
        $this->runtime->consumeBuffer(2);
        $this->assertSame('cdef', $this->runtime->getBuffer());
        $this->assertSame(4, $this->runtime->bufferLength());
    }

    public function testBufferCursorTracksConsumedBytesAndCompactsOnAppend(): void
    {
        $this->runtime->appendToBuffer('abcdef');
        $this->runtime->consumeBuffer(2);

        $this->assertSame('cdef', $this->runtime->getBuffer());
        $this->assertSame(4, $this->runtime->bufferLength());
        $this->assertSame('abcdef', $this->runtime->getRawBuffer());
        $this->assertSame(2, $this->runtime->getBufferOffset());

        $this->runtime->appendToBuffer('gh');

        $this->assertSame('cdefgh', $this->runtime->getBuffer());
        $this->assertSame('cdefgh', $this->runtime->getRawBuffer());
        $this->assertSame(0, $this->runtime->getBufferOffset());
        $this->assertSame(6, $this->runtime->bufferLength());
    }

    public function testConsumingEntireBufferResetsStorageAndCursor(): void
    {
        $this->runtime->appendToBuffer('abc');
        $this->runtime->consumeBuffer(3);

        $this->assertSame('', $this->runtime->getBuffer());
        $this->assertSame('', $this->runtime->getRawBuffer());
        $this->assertSame(0, $this->runtime->getBufferOffset());
        $this->assertSame(0, $this->runtime->bufferLength());
    }

    public function testConsumingNegativeLengthIsRejectedWithoutMutatingBuffer(): void
    {
        $this->runtime->appendToBuffer('abcdef');

        try {
            $this->runtime->consumeBuffer(-2);
            $this->fail('Expected a negative consume length to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('must not be negative', $exception->getMessage());
        }

        $this->assertSame('abcdef', $this->runtime->getBuffer());
        $this->assertSame(6, $this->runtime->bufferLength());
        $this->assertSame(0, $this->runtime->getBufferOffset());
    }

    public function testConsumingMoreThanBufferedResetsStorageAndCursor(): void
    {
        $this->runtime->appendToBuffer('abc');
        $this->runtime->consumeBuffer(5);

        $this->assertSame('', $this->runtime->getBuffer());
        $this->assertSame('', $this->runtime->getRawBuffer());
        $this->assertSame(0, $this->runtime->getBufferOffset());
        $this->assertSame(0, $this->runtime->bufferLength());
    }

    public function testConsumingHugeLengthAfterPartialConsumptionResetsWithoutOverflow(): void
    {
        $this->runtime->appendToBuffer('abc');
        $this->runtime->consumeBuffer(1);
        $this->runtime->consumeBuffer(PHP_INT_MAX);

        $this->assertSame('', $this->runtime->getBuffer());
        $this->assertSame('', $this->runtime->getRawBuffer());
        $this->assertSame(0, $this->runtime->getBufferOffset());
        $this->assertSame(0, $this->runtime->bufferLength());
    }

    public function testReplacingBufferResetsCursor(): void
    {
        $this->runtime->appendToBuffer('abcdef');
        $this->runtime->consumeBuffer(2);
        $this->runtime->setBuffer('xyz');

        $this->assertSame('xyz', $this->runtime->getBuffer());
        $this->assertSame('xyz', $this->runtime->getRawBuffer());
        $this->assertSame(0, $this->runtime->getBufferOffset());
        $this->assertSame(3, $this->runtime->bufferLength());
    }

    public function testReconnectSchedulingUsesClockForDelays(): void
    {
        $attempts = 0;

        $this->runtime->setReconnectHandler(function (bool $isAutoReconnect) use (&$attempts): void { // NOSONAR
            $attempts++;

            if ($attempts < 3) {
                throw new ConnectingToBrokerFailedException(
                    ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                    'Simulated reconnect failure.'
                );
            }
        });

        $this->runtime->reconnect();

        $this->assertSame(3, $attempts);
        $this->assertSame([250000, 250000], $this->clock->sleeps);
    }

    public function testPingTimersUseInjectedClock(): void
    {
        $this->runtime->openTransport();
        $this->runtime->markConnected();
        $this->runtime->writeToSocket('x');

        $this->assertFalse($this->runtime->shouldSendPing());
        $this->clock->advance(10);
        $this->assertTrue($this->runtime->shouldSendPing());

        $this->runtime->expectPingResponse();
        $this->clock->advance(9);
        $this->runtime->handlePingTimeout();
        $this->assertTrue($this->runtime->isConnected());

        $this->clock->advance(1);
        $this->expectException(DataTransferException::class);
        $this->runtime->handlePingTimeout();
    }

    public function testNegotiatedKeepAliveOverridesConfiguredIntervalWithoutMutatingSettings(): void
    {
        $settings = (new ConnectionSettings())->setKeepAliveInterval(10);
        $runtime  = new ClientRuntime(
            new FakeTransport(),
            $this->clock,
            new Logger('localhost', 1883, 'test-client')
        );
        $runtime->setSettings($settings);
        $runtime->setConnectionKeepAliveInterval(3);

        $this->assertSame(3, $runtime->getEffectiveKeepAliveInterval());
        $this->assertSame(10, $settings->getKeepAliveInterval());
        $this->assertSame(3.0, $runtime->nextPingAt());
    }

    public function testZeroNegotiatedKeepAliveDisablesPingRequests(): void
    {
        $this->runtime->openTransport();
        $this->runtime->markConnected();
        $this->runtime->setConnectionKeepAliveInterval(0);

        $this->clock->advance(1000);

        $this->assertFalse($this->runtime->shouldSendPing());
        $this->assertSame(INF, $this->runtime->nextPingAt());
    }

    public function testOpeningAndClosingAConnectionClearsTheNegotiatedKeepAlive(): void
    {
        $this->runtime->setConnectionKeepAliveInterval(4);
        $this->runtime->openTransport();
        $this->assertNull($this->runtime->getConnectionKeepAliveInterval());
        $this->assertSame(10, $this->runtime->getEffectiveKeepAliveInterval());

        $this->runtime->setConnectionKeepAliveInterval(4);
        $this->runtime->closeTransport();
        $this->assertNull($this->runtime->getConnectionKeepAliveInterval());
        $this->assertSame(10, $this->runtime->getEffectiveKeepAliveInterval());
    }
}
