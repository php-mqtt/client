<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Runtime\SystemClock;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

function fread($stream, int $length)
{
    if (StreamTransportReadChunkTest::$socket === $stream) {
        StreamTransportReadChunkTest::$lengths[] = $length;
    }

    return \fread($stream, $length);
}

/**
 * Tests that stream reads never ask fread() for a peer-controlled large allocation.
 *
 * @package PhpMqtt\Client\Transport
 */
class StreamTransportReadChunkTest extends TestCase
{
    /** @var resource|null */
    public static $socket;

    /** @var int[] */
    public static array $lengths = [];

    protected function tearDown(): void
    {
        if (is_resource(self::$socket)) {
            fclose(self::$socket);
        }

        self::$socket  = null;
        self::$lengths = [];
    }

    public function testBlockingReadCapsEachFread(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $transport = $this->transport($pair[0]);
        $payload   = str_repeat('a', 20_000);

        \fwrite($pair[1], $payload);
        fclose($pair[1]);

        $data = $transport->read(limit: 1_000_000);

        $this->assertSame($payload, $data);
        $this->assertNotEmpty(self::$lengths);
        $this->assertLessThanOrEqual(8192, max(self::$lengths));
        $this->assertContains(8192, self::$lengths);
    }

    public function testNonBlockingReadCapsFread(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);
        self::$socket = $pair[0];

        $transport = $this->transport($pair[0]);

        \fwrite($pair[1], 'abc');

        $data = $transport->read(limit: 1_000_000, withoutBlocking: true);

        $this->assertSame('abc', $data);
        $this->assertNotEmpty(self::$lengths);
        $this->assertLessThanOrEqual(8192, max(self::$lengths));
        $this->assertContains(8192, self::$lengths);
    }

    private function transport($socket): StreamTransport
    {
        $transport = new class (Endpoint::createTcp('localhost', 1883), new NullLogger(), new SystemClock()) extends StreamTransport {
            public function attach($socket, ConnectionSettings $settings): void
            {
                $this->socket   = $socket;
                $this->settings = $settings;
            }
        };

        $transport->attach($socket, (new ConnectionSettings())->setSocketTimeout(1));

        return $transport;
    }
}
