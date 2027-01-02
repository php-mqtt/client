<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

/**
 * Tests that oversized MQTT 3 CONNACK headers are rejected before reading a body.
 *
 * @package Tests\Unit
 */
class Mqtt3HandshakeSecurityTest extends TestCase
{
    /**
     * @return array<string, array{0: Mqtt3ProtocolVersion}>
     */
    public static function protocolProvider(): array
    {
        return [
            'MQTT 3.1' => [Mqtt3ProtocolVersion::MQTT_3_1],
            'MQTT 3.1.1' => [Mqtt3ProtocolVersion::MQTT_3_1_1],
        ];
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testOversizedConnackRemainingLengthIsRejectedBeforeBodyRead(
        Mqtt3ProtocolVersion $protocol
    ): void {
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            host: 'localhost',
            port: 1883,
            clientId: 'test-client',
            protocol: $protocol,
            repository: new MemoryRepository(),
            logger: new NullLogger(),
            transport: $transport,
            clock: new FakeClock(1000.0),
        );

        $transport->reads = ["\x20", "\xff\xff\xff\x7f\x00"];

        try {
            $client->connect(null, false);
            $this->fail('Expected the oversized CONNACK to be rejected.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $this->assertFalse($client->isConnected());
        $this->assertNotEmpty($transport->readLimits);

        foreach ($transport->readLimits as $readLimit) {
            $this->assertLessThanOrEqual(2, $readLimit);
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testFragmentedConnackIsAccepted(Mqtt3ProtocolVersion $protocol): void
    {
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            host: 'localhost',
            port: 1883,
            clientId: 'test-client',
            protocol: $protocol,
            repository: new MemoryRepository(),
            logger: new NullLogger(),
            transport: $transport,
            clock: new FakeClock(1000.0),
        );

        $transport->reads = ["\x20", "\x02", "\x00\x00"];

        $client->connect(null, false);

        $this->assertTrue($client->isConnected());

        foreach ($transport->readLimits as $readLimit) {
            $this->assertLessThanOrEqual(2, $readLimit);
        }
    }

    public function testTruncatedConnackIsRejected(): void
    {
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            host: 'localhost',
            port: 1883,
            clientId: 'test-client',
            protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
            repository: new MemoryRepository(),
            logger: new NullLogger(),
            transport: $transport,
            clock: new FakeClock(1000.0),
        );

        $transport->reads = ["\x20", "\x02"];

        $this->expectException(ConnectingToBrokerFailedException::class);
        $client->connect(null, false);
    }

    public function testConnackReadsRespectShorterSocketTimeout(): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            host: 'localhost',
            port: 1883,
            clientId: 'test-client',
            protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
            repository: new MemoryRepository(),
            logger: new NullLogger(),
            transport: $transport,
            clock: $clock,
        );

        $transport->reads = ["\x20", "\x02\x00\x00"];
        $client->connect((new ConnectionSettings())->setConnectTimeout(60)->setSocketTimeout(2), false);

        $this->assertTrue($client->isConnected());
        $this->assertNotEmpty($transport->readTimeouts);

        foreach ($transport->readTimeouts as $timeout) {
            $this->assertNotNull($timeout);
            $this->assertGreaterThan(0.0, $timeout);
            $this->assertLessThanOrEqual(2.0, $timeout);
        }
    }

    public function testEmptyReadAfterDeadlineIsReportedAsBrokerUnavailable(): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new class ($clock) extends FakeTransport {
            public function __construct(private readonly FakeClock $clock)
            {
            }

            public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
            {
                $chunk = parent::read($limit, $withoutBlocking, $timeout);

                if ($chunk === '') {
                    $this->clock->advance(61.0);
                }

                return $chunk;
            }
        };
        $transport->reads = ["\x20", "\x02"];

        $client = new Mqtt3Client(
            host: 'localhost',
            port: 1883,
            clientId: 'test-client',
            protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
            repository: new MemoryRepository(),
            logger: new NullLogger(),
            transport: $transport,
            clock: $clock,
        );

        try {
            $client->connect(null, false);
            $this->fail('Expected the empty read after the deadline to be reported as a timeout.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                $exception->getCode()
            );
        }

        $this->assertFalse($transport->isConnected());
    }

    public function testHandshakeTimesOutWhenConnackStallsAcrossDeadline(): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new class ($clock) extends FakeTransport {
            private int $readCount = 0;

            public function __construct(private readonly FakeClock $clock)
            {
            }

            public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
            {
                $chunk = parent::read($limit, $withoutBlocking, $timeout);
                $this->readCount++;

                if ($this->readCount >= 2) {
                    $this->clock->advance(61.0);
                }

                return $chunk;
            }
        };
        $transport->reads = ["\x20", "\x02"];

        $client = new Mqtt3Client(
            host: 'localhost',
            port: 1883,
            clientId: 'test-client',
            protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
            repository: new MemoryRepository(),
            logger: new NullLogger(),
            transport: $transport,
            clock: $clock,
        );

        try {
            $client->connect(null, false);
            $this->fail('Expected the connection handshake to time out.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                $exception->getCode()
            );
        }

        $this->assertFalse($transport->isConnected());
    }

    public function testTrailingPacketAfterConnackIsProcessed(): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            host: 'localhost',
            port: 1883,
            clientId: 'test-client',
            protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
            repository: new MemoryRepository(),
            logger: new NullLogger(),
            transport: $transport,
            clock: $clock,
        );

        // CONNACK followed by a QoS 0 PUBLISH on "trailing/test" with payload "hello".
        $transport->reads = ["\x20", "\x02\x00\x00\x30\x14\x00\x0dtrailing/testhello"];

        $client->connect(null, false);

        $received = [];
        $client->registerMessageReceivedEventHandler(function (
            Mqtt3Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService,
            bool $retained
        ) use (&$received): void {
            $received[] = [$topic, $message];
        });

        $client->loopOnce($clock->now());

        $this->assertSame([['trailing/test', 'hello']], $received);
    }

    public function testHandshakeClearsStaleReceiveBuffer(): void
    {
        $transport = new FakeTransport();
        $client    = new class (
            'localhost',
            1883,
            'test-client',
            Mqtt3ProtocolVersion::MQTT_3_1_1,
            new MemoryRepository(),
            new NullLogger(),
            $transport,
            new FakeClock(1000.0),
        ) extends Mqtt3Client {
            public function setStaleBuffer(): void
            {
                $this->getRuntime()->setBuffer('stale-packet-data');
            }

            public function getReceiveBuffer(): string
            {
                return $this->getRuntime()->getBuffer();
            }
        };

        $transport->reads = ["\x20", "\x02\x00\x00"];
        $client->setStaleBuffer();
        $client->connect(null, false);

        $this->assertTrue($client->isConnected());
        $this->assertSame('', $client->getReceiveBuffer());
    }
}
