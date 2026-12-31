<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\EndpointScheme;
use PhpMqtt\Client\Transport\DefaultTransportFactory;
use PhpMqtt\Client\Transport\StreamTransport;
use PhpMqtt\Client\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Fakes\FakeClock;

/**
 * Tests the default endpoint scheme to transport mapping.
 *
 * @package Tests\Unit\Transport
 */
class DefaultTransportFactoryTest extends TestCase
{
    /**
     * @dataProvider factoryProvider
     */
    public function testMapsSchemeToDefaultTransport(EndpointScheme $scheme, string $expectedClass): void
    {
        $factory  = new DefaultTransportFactory();
        $endpoint = new Endpoint($scheme, 'broker.example.com');
        $logger   = new NullLogger();
        $clock    = new FakeClock();

        $transport = $factory->create($endpoint, $logger, $clock);

        $this->assertInstanceOf($expectedClass, $transport);
        $this->assertSame($endpoint, $transport->getEndpoint());
        $this->assertSame($logger, (new \ReflectionProperty($transport, 'logger'))->getValue($transport));
        $this->assertSame($clock, (new \ReflectionProperty($transport, 'clock'))->getValue($transport));
    }

    /**
     * @return array<string, array{EndpointScheme, class-string}>
     */
    public function factoryProvider(): array
    {
        return [
            'tcp uses stream transport' => [EndpointScheme::TCP, StreamTransport::class],
            'tls uses stream transport' => [EndpointScheme::TLS, StreamTransport::class],
            'ws uses WebSocket transport' => [EndpointScheme::WS, WebSocketTransport::class],
            'wss uses WebSocket transport' => [EndpointScheme::WSS, WebSocketTransport::class],
        ];
    }
}
