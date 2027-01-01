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

        $this->runtime->getReceiveBuffer()->append('abcdef');
        $this->runtime->getReceiveBuffer()->consume(2);
        $this->assertSame('cdef', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame(4, $this->runtime->getReceiveBuffer()->length());
    }

    public function testBufferCursorTracksConsumedBytesAndCompactsOnAppend(): void
    {
        $this->runtime->getReceiveBuffer()->append('abcdef');
        $this->runtime->getReceiveBuffer()->consume(2);

        $this->assertSame('cdef', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame(4, $this->runtime->getReceiveBuffer()->length());
        $this->assertSame('abcdef', $this->runtime->getReceiveBuffer()->raw());
        $this->assertSame(2, $this->runtime->getReceiveBuffer()->offset());

        $this->runtime->getReceiveBuffer()->append('gh');

        $this->assertSame('cdefgh', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame('cdefgh', $this->runtime->getReceiveBuffer()->raw());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->offset());
        $this->assertSame(6, $this->runtime->getReceiveBuffer()->length());
    }

    public function testConsumingEntireBufferResetsStorageAndCursor(): void
    {
        $this->runtime->getReceiveBuffer()->append('abc');
        $this->runtime->getReceiveBuffer()->consume(3);

        $this->assertSame('', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame('', $this->runtime->getReceiveBuffer()->raw());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->offset());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->length());
    }

    public function testConsumingNegativeLengthIsRejectedWithoutMutatingBuffer(): void
    {
        $this->runtime->getReceiveBuffer()->append('abcdef');

        try {
            $this->runtime->getReceiveBuffer()->consume(-2);
            $this->fail('Expected a negative consume length to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('must not be negative', $exception->getMessage());
        }

        $this->assertSame('abcdef', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame(6, $this->runtime->getReceiveBuffer()->length());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->offset());
    }

    public function testConsumingMoreThanBufferedResetsStorageAndCursor(): void
    {
        $this->runtime->getReceiveBuffer()->append('abc');
        $this->runtime->getReceiveBuffer()->consume(5);

        $this->assertSame('', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame('', $this->runtime->getReceiveBuffer()->raw());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->offset());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->length());
    }

    public function testConsumingHugeLengthAfterPartialConsumptionResetsWithoutOverflow(): void
    {
        $this->runtime->getReceiveBuffer()->append('abc');
        $this->runtime->getReceiveBuffer()->consume(1);
        $this->runtime->getReceiveBuffer()->consume(PHP_INT_MAX);

        $this->assertSame('', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame('', $this->runtime->getReceiveBuffer()->raw());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->offset());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->length());
    }

    public function testReplacingBufferResetsCursor(): void
    {
        $this->runtime->getReceiveBuffer()->append('abcdef');
        $this->runtime->getReceiveBuffer()->consume(2);
        $this->runtime->getReceiveBuffer()->replace('xyz');

        $this->assertSame('xyz', $this->runtime->getReceiveBuffer()->contents());
        $this->assertSame('xyz', $this->runtime->getReceiveBuffer()->raw());
        $this->assertSame(0, $this->runtime->getReceiveBuffer()->offset());
        $this->assertSame(3, $this->runtime->getReceiveBuffer()->length());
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

        $this->assertFalse($this->runtime->getPingTimer()->shouldSendPing());
        $this->clock->advance(10);
        $this->assertTrue($this->runtime->getPingTimer()->shouldSendPing());

        $this->runtime->getPingTimer()->expectPingResponse();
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
        $runtime->getPingTimer()->setConnectionKeepAliveInterval(3);

        $this->assertSame(3, $runtime->getPingTimer()->getEffectiveKeepAliveInterval());
        $this->assertSame(10, $settings->getKeepAliveInterval());
        $this->assertSame(3.0, $runtime->getPingTimer()->nextPingAt());
    }

    public function testZeroNegotiatedKeepAliveDisablesPingRequests(): void
    {
        $this->runtime->openTransport();
        $this->runtime->markConnected();
        $this->runtime->getPingTimer()->setConnectionKeepAliveInterval(0);

        $this->clock->advance(1000);

        $this->assertFalse($this->runtime->getPingTimer()->shouldSendPing());
        $this->assertSame(INF, $this->runtime->getPingTimer()->nextPingAt());
    }

    public function testOpeningAndClosingAConnectionClearsTheNegotiatedKeepAlive(): void
    {
        $this->runtime->getPingTimer()->setConnectionKeepAliveInterval(4);
        $this->runtime->openTransport();
        $this->assertNull($this->runtime->getPingTimer()->getConnectionKeepAliveInterval());
        $this->assertSame(10, $this->runtime->getPingTimer()->getEffectiveKeepAliveInterval());

        $this->runtime->getPingTimer()->setConnectionKeepAliveInterval(4);
        $this->runtime->closeTransport();
        $this->assertNull($this->runtime->getPingTimer()->getConnectionKeepAliveInterval());
        $this->assertSame(10, $this->runtime->getPingTimer()->getEffectiveKeepAliveInterval());
    }
}
