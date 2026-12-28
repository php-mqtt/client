<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt3Client;
use PHPUnit\Framework\TestCase;

function stream_socket_client($address, &$error_code = null, &$error_message = null, $timeout = null, $flags = 0, $context = null)
{
    if (!StreamTransportConnectionStringTest::$interceptConnectionAttempts) {
        return \stream_socket_client($address, $error_code, $error_message, $timeout, $flags, $context);
    }

    StreamTransportConnectionStringTest::$connectionStrings[] = $address;

    $error_code    = 111;
    $error_message = 'Connection refused';

    return false;
}

/**
 * Tests construction of the stream URI used to connect to the broker.
 *
 * @package PhpMqtt\Client\Transport
 */
class StreamTransportConnectionStringTest extends TestCase
{
    public static bool $interceptConnectionAttempts = false;

    /** @var string[] */
    public static array $connectionStrings = [];

    protected function tearDown(): void
    {
        self::$interceptConnectionAttempts = false;
        self::$connectionStrings           = [];
    }

    /**
     * @dataProvider connectionStringProvider
     */
    public function testConnectionStringFormatsHostForUri(string $host, int $port, string $expected): void
    {
        self::$connectionStrings           = [];
        self::$interceptConnectionAttempts = true;

        $client = new Mqtt3Client($host, $port, 'test-client');

        try {
            $client->connect();
            $this->fail('Expected the connection attempt to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // The intercepted stream_socket_client() call always fails.
        } finally {
            self::$interceptConnectionAttempts = false;
        }

        $this->assertSame([$expected], self::$connectionStrings);
        $this->assertSame($host, $client->getHost());
    }

    public function testNullByteHostUsesExistingSocketErrorHandling(): void
    {
        $this->expectException(ConnectingToBrokerFailedException::class);

        $client = new Mqtt3Client("::1\0", 1883, 'test-client');
        $client->connect();
    }

    public function connectionStringProvider(): array
    {
        return [
            'IPv6 loopback' => ['::1', 1883, 'tcp://[::1]:1883'],
            'compressed IPv6 address' => ['2001:db8::', 1883, 'tcp://[2001:db8::]:1883'],
            'full IPv6 address' => ['2001:0db8:0000:0000:0000:0000:0000:0001', 1884, 'tcp://[2001:0db8:0000:0000:0000:0000:0000:0001]:1884'],
            'unspecified IPv6 address' => ['::', 1883, 'tcp://[::]:1883'],
            'IPv4-mapped IPv6 address' => ['::ffff:127.0.0.1', 1883, 'tcp://[::ffff:127.0.0.1]:1883'],
            'IPv6 address with zone identifier' => ['fe80::%eth0', 1883, 'tcp://[fe80::%eth0]:1883'],
            'IPv6 address with numeric zone identifier' => ['fe80::1%2', 1883, 'tcp://[fe80::1%2]:1883'],
            'bracketed IPv6 address' => ['[::1]', 1883, 'tcp://[::1]:1883'],
            'bracketed IPv6 address with zone identifier' => ['[fe80::%eth0]', 1883, 'tcp://[fe80::%eth0]:1883'],
            'IPv4 address' => ['127.0.0.1', 1883, 'tcp://127.0.0.1:1883'],
            'hostname' => ['broker.example.com', 8883, 'tcp://broker.example.com:8883'],
            'IPv6 address with empty zone identifier' => ['fe80::%', 1883, 'tcp://fe80::%:1883'],
            'malformed IPv6 address' => ['fe80::gg%eth0', 1883, 'tcp://fe80::gg%eth0:1883'],
            'IPv6 loopback with null byte' => ["::1\0", 1883, "tcp://::1\0:1883"],
            'hostname with null byte' => ["broker\0example.com", 8883, "tcp://broker\0example.com:8883"],
            'IPv4 address with null byte' => ["127.0.0.1\0", 1883, "tcp://127.0.0.1\0:1883"],
        ];
    }
}
