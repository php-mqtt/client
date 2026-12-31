<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use InvalidArgumentException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\StreamTransport;
use PhpMqtt\Client\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Fakes\FakeTransport;

/**
 * Tests construction, validation and injection of the WebSocket transport.
 *
 * @package Tests\Unit\Transport
 */
class WebSocketTransportConstructionTest extends TestCase
{
    public function testDefaultsPathAndHeaders(): void
    {
        $transport = new WebSocketTransport(
            host: 'localhost',
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
        );

        $this->assertSame('/', (new \ReflectionProperty($transport, 'path'))->getValue($transport));
        $this->assertSame([], (new \ReflectionProperty($transport, 'headers'))->getValue($transport));
    }

    public function testNamedArgumentsUseHostAndPort(): void
    {
        $transport = new WebSocketTransport(
            host: 'broker.example.com',
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
        );

        $this->assertSame('broker.example.com', (new \ReflectionProperty($transport, 'host'))->getValue($transport));
        $this->assertSame(8083, (new \ReflectionProperty($transport, 'port'))->getValue($transport));
    }

    public function testAcceptsExplicitPathAndHeaders(): void
    {
        $headers   = ['Origin' => 'https://app.example.com', 'X-Tenant' => 'acme'];
        $transport = new WebSocketTransport(
            host: 'localhost',
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/custom?tenant=a',
            headers: $headers,
        );

        $this->assertSame('/custom?tenant=a', (new \ReflectionProperty($transport, 'path'))->getValue($transport));
        $this->assertSame($headers, (new \ReflectionProperty($transport, 'headers'))->getValue($transport));
    }

    /**
     * @dataProvider invalidPathProvider
     */
    public function testRejectsInvalidPath(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createTransport(path: $path);
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidPathProvider(): array
    {
        return [
            'empty' => [''],
            'missing leading slash' => ['mqtt'],
            'space' => ['/bad path'],
            'newline' => ["/bad\npath"],
            'fragment' => ['/mqtt#fragment'],
        ];
    }

    /**
     * @dataProvider invalidHostProvider
     */
    public function testRejectsInvalidHost(string $host): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createTransport(host: $host);
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidHostProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['bad host'],
            'crlf injection' => ["bad\r\nHost: evil.example.com"],
            'nul byte' => ["bad\0host"],
            'path delimiter' => ['bad/host'],
            'authority delimiter' => ['bad@host'],
        ];
    }

    /**
     * @dataProvider invalidHeadersProvider
     *
     * @param array<mixed, mixed> $headers
     */
    public function testRejectsInvalidHeaders(array $headers): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createTransport(headers: $headers);
    }

    /**
     * @return array<string, array{array<mixed, mixed>}>
     */
    public function invalidHeadersProvider(): array
    {
        return [
            'integer key' => [[0 => 'x']],
            'integer value' => [['X-Test' => 1]],
            'invalid name' => [['Bad Header' => 'x']],
            'empty name' => [['' => 'x']],
            'crlf value' => [['X-Test' => "ok\r\nInjected: yes"]],
            'nul value' => [['X-Test' => "ok\0bad"]],
            'control value' => [['X-Test' => "ok\x01bad"]],
            'duplicate case-insensitive' => [['X-Test' => 'a', 'x-test' => 'b']],
            'host override' => [['Host' => 'evil.example.com']],
            'upgrade override' => [['upgrade' => 'h2c']],
            'connection override' => [['Connection' => 'close']],
            'key override' => [['Sec-WebSocket-Key' => 'abc']],
            'version override' => [['Sec-WebSocket-Version' => '8']],
            'protocol override' => [['Sec-WebSocket-Protocol' => 'mqttv3.1']],
            'extensions override' => [['Sec-WebSocket-Extensions' => 'permessage-deflate']],
            'content length override' => [['Content-Length' => '5']],
            'transfer encoding override' => [['Transfer-Encoding' => 'chunked']],
            'te override' => [['TE' => 'trailers']],
            'trailer override' => [['Trailer' => 'X-Test']],
            'expect override' => [['Expect' => '100-continue']],
        ];
    }

    public function testAcceptsOrdinaryApplicationHeaders(): void
    {
        $headers   = [
            'Authorization' => 'Bearer token',
            'Cookie' => 'session=abc',
            'Origin' => 'https://app.example.com',
            'User-Agent' => 'php-mqtt-client',
            'X-Tenant' => 'acme',
        ];
        $transport = new WebSocketTransport(
            host: 'localhost',
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
            headers: $headers,
        );

        $this->assertSame($headers, (new \ReflectionProperty($transport, 'headers'))->getValue($transport));
    }

    public function testCanBeInjectedIntoBothClients(): void
    {
        $transport = new WebSocketTransport(
            host: 'localhost',
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
        );

        $mqtt3 = new Mqtt3Client(
            host: 'localhost',
            port: 8083,
            clientId: 'mqtt3',
            transport: $transport,
        );
        $mqtt5 = new Mqtt5Client(
            host: 'localhost',
            port: 8083,
            clientId: 'mqtt5',
            transport: $transport,
        );

        $this->assertSame($transport, $this->transportOf($mqtt3));
        $this->assertSame($transport, $this->transportOf($mqtt5));
    }

    public function testClientsKeepStreamTransportByDefault(): void
    {
        $mqtt3 = new Mqtt3Client('localhost', 1883, 'client');
        $mqtt5 = new Mqtt5Client('localhost', 1883, 'mqtt5');

        $this->assertInstanceOf(StreamTransport::class, $this->transportOf($mqtt3));
        $this->assertInstanceOf(StreamTransport::class, $this->transportOf($mqtt5));
    }

    public function testCustomTransportInjectionStillWorks(): void
    {
        $transport = new FakeTransport();
        $mqtt3     = new Mqtt3Client('localhost', 1883, 'client', transport: $transport);

        $this->assertSame($transport, $this->transportOf($mqtt3));
    }

    /**
     * @param array<mixed, mixed> $headers
     */
    private function createTransport(string $path = '/mqtt', array $headers = [], string $host = 'localhost'): WebSocketTransport
    {
        return new WebSocketTransport(
            host: $host,
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: $path,
            headers: $headers,
        );
    }

    private function transportOf(object $client): object
    {
        $runtime = (new \ReflectionProperty($client, 'runtime'))->getValue($client);

        return (new \ReflectionProperty($runtime, 'transport'))->getValue($runtime);
    }
}
