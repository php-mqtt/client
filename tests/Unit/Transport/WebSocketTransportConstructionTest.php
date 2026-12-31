<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use InvalidArgumentException;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ProtocolVersion;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\StreamTransport;
use PhpMqtt\Client\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeProtocolDriver;
use Tests\Fakes\FakeTransport;
use Tests\Fakes\RecordingLogger;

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
            Endpoint::createWebSocket('localhost', 8083),
            new NullLogger(),
            new SystemClock(),
        );

        $this->assertSame('/', (new \ReflectionProperty($transport, 'path'))->getValue($transport));
        $this->assertSame([], (new \ReflectionProperty($transport, 'headers'))->getValue($transport));
    }

    public function testNamedArgumentsUseEndpoint(): void
    {
        $endpoint  = Endpoint::createWebSocket('broker.example.com', 8083);
        $transport = new WebSocketTransport(
            endpoint: $endpoint,
            logger: new NullLogger(),
            clock: new SystemClock(),
        );

        $this->assertSame($endpoint, (new \ReflectionProperty($transport, 'endpoint'))->getValue($transport));
        $this->assertSame('broker.example.com', $transport->getEndpoint()->getHost());
        $this->assertSame(8083, $transport->getEndpoint()->getPort());
    }

    public function testAcceptsExplicitPathAndHeaders(): void
    {
        $headers   = ['Origin' => 'https://app.example.com', 'X-Tenant' => 'acme'];
        $transport = new WebSocketTransport(
            Endpoint::createWebSocket('localhost', 8083, '/custom?tenant=a', $headers),
            new NullLogger(),
            new SystemClock(),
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
            Endpoint::createWebSocket('localhost', 8083, '/', $headers),
            new NullLogger(),
            new SystemClock(),
        );

        $this->assertSame($headers, (new \ReflectionProperty($transport, 'headers'))->getValue($transport));
    }

    public function testRejectsNonWebSocketEndpoint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The WebSocket transport requires a ws or wss endpoint.');

        new WebSocketTransport(Endpoint::createTcp('localhost', 1883), new NullLogger(), new SystemClock()); // NOSONAR
    }

    public function testStreamTransportRejectsWebSocketEndpoint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream transport requires a tcp or tls endpoint.');

        new StreamTransport(Endpoint::createWebSocket('localhost', 8083), new NullLogger(), new SystemClock()); // NOSONAR
    }

    public function testCanBeInjectedIntoBothClients(): void
    {
        $endpoint  = Endpoint::createWebSocket('localhost', 8083);
        $transport = new WebSocketTransport($endpoint, new NullLogger(), new SystemClock());

        $mqtt3 = new Mqtt3Client(
            endpoint: $endpoint,
            clientId: 'mqtt3',
            transport: $transport,
        );
        $mqtt5 = new Mqtt5Client(
            endpoint: $endpoint,
            clientId: 'mqtt5',
            transport: $transport,
        );

        $this->assertSame($transport, $this->transportOf($mqtt3));
        $this->assertSame($transport, $this->transportOf($mqtt5));
    }

    public function testMqtt3WithWebSocketEndpointConfiguresClientAndTransport(): void
    {
        $clock    = new FakeClock();
        $logger   = new RecordingLogger();
        $endpoint = Endpoint::createWebSocket('broker.example.com', 8083, '/custom', ['Authorization' => 'Bearer token']);

        $client = new Mqtt3Client(
            endpoint: $endpoint,
            clientId: 'mqtt3-websocket-client',
            protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
            logger: $logger,
            clock: $clock,
        );

        $transport = $this->transportOf($client);
        $this->assertInstanceOf(WebSocketTransport::class, $transport);
        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('broker.example.com', $client->getHost());
        $this->assertSame(8083, $client->getPort());
        $this->assertSame('mqtt3-websocket-client', $client->getClientId());
        $this->assertInstanceOf(
            Mqtt311MessageProcessor::class,
            (new \ReflectionProperty($client, 'messageProcessor'))->getValue($client)
        );
        $this->assertSame('broker.example.com', $transport->getEndpoint()->getHost());
        $this->assertSame(8083, $transport->getEndpoint()->getPort());
        $this->assertSame('/custom', (new \ReflectionProperty($transport, 'path'))->getValue($transport));
        $this->assertSame(
            ['Authorization' => 'Bearer token'],
            (new \ReflectionProperty($transport, 'headers'))->getValue($transport)
        );
        $this->assertInstanceOf(Logger::class, (new \ReflectionProperty($transport, 'webSocketLogger'))->getValue($transport));
        $this->assertSame($clock, (new \ReflectionProperty($transport, 'webSocketClock'))->getValue($transport));
    }

    public function testMqtt5WithWebSocketEndpointConfiguresClientAndTransport(): void
    {
        $clock          = new FakeClock();
        $logger         = new RecordingLogger();
        $driver         = new FakeProtocolDriver();
        $authentication = static fn (): string => 'secret';
        $endpoint       = Endpoint::createWebSocket('broker.example.com', 8084, '/mqtt5', ['X-Tenant' => 'acme']);

        $client = new Mqtt5Client(
            endpoint: $endpoint,
            clientId: 'mqtt5-websocket-client',
            protocol: Mqtt5ProtocolVersion::MQTT_5_0,
            logger: $logger,
            clock: $clock,
            driver: $driver,
            authenticationHandler: $authentication,
        );

        $transport = $this->transportOf($client);
        $this->assertInstanceOf(WebSocketTransport::class, $transport);
        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('broker.example.com', $client->getHost());
        $this->assertSame(8084, $client->getPort());
        $this->assertSame('mqtt5-websocket-client', $client->getClientId());
        $this->assertSame(Mqtt5ProtocolVersion::MQTT_5_0, $client->getProtocolVersion());
        $this->assertSame($driver, (new \ReflectionProperty($client, 'driver'))->getValue($client));
        $this->assertSame($authentication, $driver->authenticationHandler);
        $this->assertSame('broker.example.com', $transport->getEndpoint()->getHost());
        $this->assertSame(8084, $transport->getEndpoint()->getPort());
        $this->assertSame('/mqtt5', (new \ReflectionProperty($transport, 'path'))->getValue($transport));
        $this->assertSame(
            ['X-Tenant' => 'acme'],
            (new \ReflectionProperty($transport, 'headers'))->getValue($transport)
        );
        $this->assertInstanceOf(Logger::class, (new \ReflectionProperty($transport, 'webSocketLogger'))->getValue($transport));
        $this->assertSame($clock, (new \ReflectionProperty($transport, 'webSocketClock'))->getValue($transport));
    }

    public function testWebSocketEndpointsUseDefaultPathAndNoHeaders(): void
    {
        $mqtt3      = new Mqtt3Client(Endpoint::createWebSocket('localhost', 8083));
        $mqtt5      = new Mqtt5Client(Endpoint::createWebSocket('localhost', 8083));
        $transport3 = $this->transportOf($mqtt3);
        $transport5 = $this->transportOf($mqtt5);

        $this->assertSame('/', (new \ReflectionProperty($transport3, 'path'))->getValue($transport3));
        $this->assertSame([], (new \ReflectionProperty($transport3, 'headers'))->getValue($transport3));
        $this->assertSame('/', (new \ReflectionProperty($transport5, 'path'))->getValue($transport5));
        $this->assertSame([], (new \ReflectionProperty($transport5, 'headers'))->getValue($transport5));
    }

    public function testEndpointValidatesWebSocketOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Endpoint::createWebSocket('localhost', 8083, 'mqtt');
    }

    public function testWebSocketFactoryWasRemoved(): void
    {
        $this->assertFalse(method_exists(Mqtt3Client::class, 'createWithWebSockets'));
        $this->assertFalse(method_exists(Mqtt5Client::class, 'createWithWebSockets'));
    }

    public function testClientsKeepStreamTransportByDefault(): void
    {
        $mqtt3 = new Mqtt3Client(Endpoint::createTcp('localhost', 1883), 'client');
        $mqtt5 = new Mqtt5Client(Endpoint::createTcp('localhost', 1883), 'mqtt5');

        $this->assertInstanceOf(StreamTransport::class, $this->transportOf($mqtt3));
        $this->assertInstanceOf(StreamTransport::class, $this->transportOf($mqtt5));
    }

    public function testCustomTransportInjectionStillWorks(): void
    {
        $transport = new FakeTransport();
        $mqtt3     = new Mqtt3Client(Endpoint::createTcp('localhost', 1883), 'client', transport: $transport);

        $this->assertSame($transport, $this->transportOf($mqtt3));
    }

    /**
     * @param array<mixed, mixed> $headers
     */
    private function createTransport(string $path = '/mqtt', array $headers = [], string $host = 'localhost'): WebSocketTransport
    {
        return new WebSocketTransport(
            Endpoint::createWebSocket($host, 8083, $path, $headers),
            new NullLogger(),
            new SystemClock(),
        );
    }

    private function transportOf(object $client): object
    {
        $runtime = (new \ReflectionProperty($client, 'runtime'))->getValue($client);

        return (new \ReflectionProperty($runtime, 'transport'))->getValue($runtime);
    }
}
