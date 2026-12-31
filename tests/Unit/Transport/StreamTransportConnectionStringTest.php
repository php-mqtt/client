<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use InvalidArgumentException;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\ProxySettings;
use PhpMqtt\Client\TlsSettings;
use PHPUnit\Framework\TestCase;

function stream_socket_client($address, &$error_code = null, &$error_message = null, $timeout = null, $flags = 0, $context = null)
{
    if (!StreamTransportConnectionStringTest::$interceptConnectionAttempts) {
        return \stream_socket_client($address, $error_code, $error_message, $timeout, $flags, $context);
    }

    StreamTransportConnectionStringTest::$connectionStrings[] = $address;
    StreamTransportConnectionStringTest::$contexts[]          = $context;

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

    /** @var array<int, resource|null> */
    public static array $contexts = [];

    protected function tearDown(): void
    {
        self::$interceptConnectionAttempts = false;
        self::$connectionStrings           = [];
        self::$contexts                    = [];
    }

    public function testProxyConnectionUsesProxyEndpointAndBrokerHostForTlsPeerName(): void
    {
        self::$connectionStrings           = [];
        self::$contexts                    = [];
        self::$interceptConnectionAttempts = true;

        $client = new Mqtt3Client(Endpoint::createTls('broker.example.com', 8883), 'test-client');

        try {
            $client->connect(
                (new ConnectionSettings())
                    ->setProxy(new ProxySettings('proxy.example.com', 3128))
            );
            $this->fail('Expected the connection attempt to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // The intercepted stream_socket_client() call always fails.
        } finally {
            self::$interceptConnectionAttempts = false;
        }

        $this->assertSame(['tcp://proxy.example.com:3128'], self::$connectionStrings);
        $this->assertCount(1, self::$contexts);
        $this->assertIsResource(self::$contexts[0]);

        $options = stream_context_get_options(self::$contexts[0]);
        $this->assertSame('broker.example.com', $options['ssl']['peer_name']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
    }

    public function testDirectConnectionUsesBrokerHostForTlsPeerName(): void
    {
        self::$connectionStrings           = [];
        self::$contexts                    = [];
        self::$interceptConnectionAttempts = true;

        $client = new Mqtt3Client(Endpoint::createTls('broker.example.com', 8883), 'test-client');

        try {
            $client->connect(new ConnectionSettings());
            $this->fail('Expected the connection attempt to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // The intercepted stream_socket_client() call always fails.
        } finally {
            self::$interceptConnectionAttempts = false;
        }

        $this->assertSame(['tcp://broker.example.com:8883'], self::$connectionStrings);
        $this->assertCount(1, self::$contexts);
        $this->assertIsResource(self::$contexts[0]);

        $options = stream_context_get_options(self::$contexts[0]);
        $this->assertSame('broker.example.com', $options['ssl']['peer_name']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
    }

    public function testDirectConnectionUsesConfiguredTlsPeerNameOverride(): void
    {
        self::$connectionStrings           = [];
        self::$contexts                    = [];
        self::$interceptConnectionAttempts = true;

        $client = new Mqtt3Client(
            Endpoint::createTls('broker.example.com', 8883, new TlsSettings(peerName: 'cert.example.com')),
            'test-client'
        );

        try {
            $client->connect(new ConnectionSettings());
            $this->fail('Expected the connection attempt to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // The intercepted stream_socket_client() call always fails.
        } finally {
            self::$interceptConnectionAttempts = false;
        }

        $this->assertSame(['tcp://broker.example.com:8883'], self::$connectionStrings);
        $this->assertCount(1, self::$contexts);
        $this->assertIsResource(self::$contexts[0]);

        $options = stream_context_get_options(self::$contexts[0]);
        $this->assertSame('cert.example.com', $options['ssl']['peer_name']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
    }

    public function testProxyConnectionUsesConfiguredTlsPeerNameOverride(): void
    {
        self::$connectionStrings           = [];
        self::$contexts                    = [];
        self::$interceptConnectionAttempts = true;

        $client = new Mqtt3Client(
            Endpoint::createTls('broker.example.com', 8883, new TlsSettings(peerName: 'cert.example.com')),
            'test-client'
        );

        try {
            $client->connect(
                (new ConnectionSettings())
                    ->setProxy(new ProxySettings('proxy.example.com', 3128))
            );
            $this->fail('Expected the connection attempt to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // The intercepted stream_socket_client() call always fails.
        } finally {
            self::$interceptConnectionAttempts = false;
        }

        $this->assertSame(['tcp://proxy.example.com:3128'], self::$connectionStrings);
        $this->assertCount(1, self::$contexts);
        $this->assertIsResource(self::$contexts[0]);

        $options = stream_context_get_options(self::$contexts[0]);
        $this->assertSame('cert.example.com', $options['ssl']['peer_name']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
    }

    public function testScopedIpv6BrokerUsesAddressWithoutZoneForTlsPeerName(): void
    {
        self::$connectionStrings           = [];
        self::$contexts                    = [];
        self::$interceptConnectionAttempts = true;

        $client = new Mqtt3Client(Endpoint::createTls('[fe80::1%eth0]', 8883), 'test-client');

        try {
            $client->connect(
                (new ConnectionSettings())
                    ->setProxy(new ProxySettings('proxy.example.com', 3128))
            );
            $this->fail('Expected the connection attempt to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // The intercepted stream_socket_client() call always fails.
        } finally {
            self::$interceptConnectionAttempts = false;
        }

        $this->assertSame(['tcp://proxy.example.com:3128'], self::$connectionStrings);
        $this->assertCount(1, self::$contexts);
        $this->assertIsResource(self::$contexts[0]);

        $options = stream_context_get_options(self::$contexts[0]);
        $this->assertSame('fe80::1', $options['ssl']['peer_name']);
    }

    /**
     * @dataProvider connectionStringProvider
     */
    public function testConnectionStringFormatsHostForUri(string $host, int $port, string $expected): void
    {
        self::$connectionStrings           = [];
        self::$interceptConnectionAttempts = true;

        $client = new Mqtt3Client(Endpoint::createTcp($host, $port), 'test-client');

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

    /**
     * @dataProvider invalidHostProvider
     */
    public function testInvalidHostIsRejectedAtEndpointConstruction(string $host): void
    {
        $this->expectException(InvalidArgumentException::class);

        Endpoint::createTcp($host, 1883);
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
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidHostProvider(): array
    {
        return [
            'IPv6 address with empty zone identifier' => ['fe80::%'],
            'malformed IPv6 address' => ['fe80::gg%eth0'],
            'IPv6 loopback with null byte' => ["::1\0"],
            'hostname with null byte' => ["broker\0example.com"],
            'IPv4 address with null byte' => ["127.0.0.1\0"],
        ];
    }
}
