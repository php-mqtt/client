<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PHPUnit\Framework\TestCase;

function fread($stream, int $length)
{
    if (ConnackMemoryExhaustionTest::$socket === $stream) {
        ConnackMemoryExhaustionTest::$freadLengths[] = $length;
    }

    return \fread($stream, $length);
}

/**
 * Tests that MQTT 3 handshakes and socket reads cannot trigger huge allocations.
 *
 * @package PhpMqtt\Client
 */
class ConnackMemoryExhaustionTest extends TestCase
{
    /** @var resource|null */
    public static $socket;

    /** @var int[] */
    public static array $freadLengths = [];

    protected function tearDown(): void
    {
        if (is_resource(self::$socket)) {
            fclose(self::$socket);
        }

        self::$socket       = null;
        self::$freadLengths = [];
    }

    public function testOversizedConnackRemainingLengthIsRejectedBeforeBodyRead(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $client = new class ('localhost', 1883, 'test-client', MqttClient::MQTT_3_1_1) extends MqttClient {
            /** @var resource|null */
            public $testSocket;

            protected function establishSocketConnection(): void
            {
                $this->socket = $this->testSocket;
            }
        };

        $client->testSocket = $pair[0];

        \fwrite($pair[1], "\x20\xff\xff\xff\x7f\x00");

        try {
            $client->connect();
            $this->fail('Expected the oversized CONNACK to be rejected.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $this->assertNotEmpty(self::$freadLengths);
        $this->assertLessThanOrEqual(2, max(self::$freadLengths));

        fclose($pair[1]);
    }

    public function testValidConnackIsAccepted(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $client = new class ('localhost', 1883, 'test-client', MqttClient::MQTT_3_1_1) extends MqttClient {
            /** @var resource|null */
            public $testSocket;

            protected function establishSocketConnection(): void
            {
                $this->socket = $this->testSocket;
            }
        };

        $client->testSocket = $pair[0];

        \fwrite($pair[1], "\x20\x02\x00\x00");

        $client->connect();

        $this->assertTrue($client->isConnected());

        fclose($pair[1]);
    }

    public function testBlockingReadCapsEachFread(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $client = new class ('localhost', 1883, 'test-client') extends MqttClient {
            /** @var resource|null */
            public $testSocket;

            public function attachSocket($socket): void
            {
                $this->socket = $socket;
            }

            public function readChunk(int $limit): string
            {
                return $this->readFromSocket($limit);
            }
        };

        $client->attachSocket($pair[0]);
        $payload = str_repeat('a', 20_000);

        \fwrite($pair[1], $payload);
        fclose($pair[1]);

        $data = $client->readChunk(1_000_000);

        $this->assertSame($payload, $data);
        $this->assertNotEmpty(self::$freadLengths);
        $this->assertLessThanOrEqual(8192, max(self::$freadLengths));
        $this->assertContains(8192, self::$freadLengths);
    }

    public function testTruncatedConnackIsRejected(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $client = new class ('localhost', 1883, 'test-client', MqttClient::MQTT_3_1_1) extends MqttClient {
            /** @var resource|null */
            public $testSocket;

            protected function establishSocketConnection(): void
            {
                $this->socket = $this->testSocket;
            }
        };

        $client->testSocket = $pair[0];

        \fwrite($pair[1], "\x20\x02\x00");
        fclose($pair[1]);

        try {
            $client->connect();
            $this->fail('Expected the truncated CONNACK to be rejected.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    public function testTrailingPacketAfterConnackIsProcessed(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $client = new class ('localhost', 1883, 'test-client', MqttClient::MQTT_3_1_1) extends MqttClient {
            /** @var resource|null */
            public $testSocket;

            protected function establishSocketConnection(): void
            {
                $this->socket = $this->testSocket;
            }
        };

        $client->testSocket = $pair[0];

        // CONNACK followed by a QoS 0 PUBLISH on "trailing/test" with payload "hello".
        \fwrite($pair[1], "\x20\x02\x00\x00\x30\x14\x00\x0dtrailing/testhello");

        $client->connect();

        $received = [];
        $client->registerMessageReceivedEventHandler(function (
            MqttClient $mqtt,
            string $topic,
            string $message,
            int $qualityOfService,
            bool $retained
        ) use (&$received): void {
            $received[] = [$topic, $message];
        });

        $client->loopOnce(microtime(true));

        $this->assertSame([['trailing/test', 'hello']], $received);

        fclose($pair[1]);
    }

    public function testHandshakeClearsStaleReceiveBuffer(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $client = new class ('localhost', 1883, 'test-client', MqttClient::MQTT_3_1_1) extends MqttClient {
            /** @var resource|null */
            public $testSocket;

            protected function establishSocketConnection(): void
            {
                $this->socket = $this->testSocket;
            }
        };

        $bufferProperty = new \ReflectionProperty(MqttClient::class, 'buffer');
        $bufferProperty->setAccessible(true);
        $bufferProperty->setValue($client, 'stale-packet-data');

        $client->testSocket = $pair[0];

        \fwrite($pair[1], "\x20\x02\x00\x00");

        $client->connect();

        $this->assertTrue($client->isConnected());
        $this->assertSame('', $bufferProperty->getValue($client));

        fclose($pair[1]);
    }

    public function testHandshakeHonorsConnectTimeout(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $client = new class ('localhost', 1883, 'test-client') extends MqttClient {
            /** @var resource|null */
            public $testSocket;

            protected function establishSocketConnection(): void
            {
                $this->socket = $this->testSocket;
            }
        };

        $client->testSocket = $pair[0];
        $startedAt = microtime(true);

        try {
            $client->connect((new ConnectionSettings())->setConnectTimeout(1));
            $this->fail('Expected the connection handshake to time out.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE, $exception->getCode());
            $this->assertLessThan(2.5, microtime(true) - $startedAt);
        } finally {
            fclose($pair[1]);
        }
    }
}
