<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Contracts\TransportFactory;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\EndpointScheme;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt5Client;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;
use Tests\Fakes\RecordingLogger;

/**
 * Tests client construction from a single Endpoint and transport factory wiring.
 *
 * @package Tests\Unit
 */
class ClientEndpointConstructionTest extends TestCase
{
    public function testMqtt3ClientDerivesHostPortEndpointAndLoggerMetadataFromEndpoint(): void
    {
        $endpoint = Endpoint::createTls('broker.example.com');
        $client   = new Mqtt3Client($endpoint, 'client-id', logger: new RecordingLogger());

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('broker.example.com', $client->getHost());
        $this->assertSame(8883, $client->getPort());

        $logger = $this->loggerOf($client);
        $this->assertSame('broker.example.com', (new \ReflectionProperty($logger, 'host'))->getValue($logger));
        $this->assertSame(8883, (new \ReflectionProperty($logger, 'port'))->getValue($logger));
        $this->assertSame('client-id', (new \ReflectionProperty($logger, 'clientId'))->getValue($logger));
    }

    public function testMqtt5ClientDerivesHostPortEndpointAndLoggerMetadataFromEndpoint(): void
    {
        $endpoint = Endpoint::createWebSocket('broker.example.com');
        $client   = new Mqtt5Client($endpoint, 'mqtt5-client', logger: new RecordingLogger());

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('broker.example.com', $client->getHost());
        $this->assertSame(80, $client->getPort());

        $logger = $this->loggerOf($client);
        $this->assertSame('broker.example.com', (new \ReflectionProperty($logger, 'host'))->getValue($logger));
        $this->assertSame(80, (new \ReflectionProperty($logger, 'port'))->getValue($logger));
        $this->assertSame('mqtt5-client', (new \ReflectionProperty($logger, 'clientId'))->getValue($logger));
    }

    public function testCustomTransportFactoryReceivesEndpointLoggerAndClock(): void
    {
        $factory  = new class () implements TransportFactory {
            public ?Endpoint $endpoint = null;
            public ?LoggerInterface $logger = null;
            public ?Clock $clock = null;
            public ?Transport $transport = null;

            public function create(Endpoint $endpoint, LoggerInterface $logger, Clock $clock): Transport
            {
                $this->endpoint  = $endpoint;
                $this->logger    = $logger;
                $this->clock     = $clock;
                $this->transport = new FakeTransport();

                return $this->transport;
            }
        };
        $endpoint = Endpoint::createTcp('broker.example.com', 1884);
        $clock    = new FakeClock();
        $client   = new Mqtt3Client(
            endpoint: $endpoint,
            clientId: 'factory-client',
            transport: $factory,
            clock: $clock,
        );

        $this->assertSame($endpoint, $factory->endpoint);
        $this->assertInstanceOf(Logger::class, $factory->logger);
        $this->assertSame($clock, $factory->clock);
        $this->assertSame($factory->transport, $this->transportOf($client));
    }

    public function testMqtt5CustomTransportFactoryReceivesEndpointLoggerAndClock(): void
    {
        $factory  = new class () implements TransportFactory {
            public ?Endpoint $endpoint = null;
            public ?LoggerInterface $logger = null;
            public ?Clock $clock = null;
            public ?Transport $transport = null;

            public function create(Endpoint $endpoint, LoggerInterface $logger, Clock $clock): Transport
            {
                $this->endpoint  = $endpoint;
                $this->logger    = $logger;
                $this->clock     = $clock;
                $this->transport = new FakeTransport();

                return $this->transport;
            }
        };
        $endpoint = Endpoint::createTcp('broker.example.com', 1884);
        $clock    = new FakeClock();
        $client   = new Mqtt5Client(
            endpoint: $endpoint,
            clientId: 'mqtt5-factory-client',
            transport: $factory,
            clock: $clock,
        );

        $this->assertSame($endpoint, $factory->endpoint);
        $this->assertInstanceOf(Logger::class, $factory->logger);
        $this->assertSame($clock, $factory->clock);
        $this->assertSame($factory->transport, $this->transportOf($client));
    }

    public function testTransportFactoryTakesPrecedenceWhenObjectImplementsBothInterfaces(): void
    {
        $created = new FakeTransport();
        $both    = new class ($created) extends FakeTransport implements TransportFactory {
            public int $factoryCalls = 0;

            public function __construct(private Transport $created)
            {
            }

            public function create(Endpoint $endpoint, LoggerInterface $logger, Clock $clock): Transport
            {
                $this->factoryCalls++;

                return $this->created;
            }
        };
        $endpoint = Endpoint::createTcp('broker.example.com');

        $mqtt3 = new Mqtt3Client($endpoint, transport: $both);
        $mqtt5 = new Mqtt5Client($endpoint, transport: $both);

        $this->assertSame($created, $this->transportOf($mqtt3));
        $this->assertSame($created, $this->transportOf($mqtt5));
        $this->assertSame(2, $both->factoryCalls);
    }

    public function testInjectedTransportIsUsedWithEndpointMetadata(): void
    {
        $transport = new FakeTransport();
        $endpoint  = Endpoint::createTcp('broker.example.com', 1884);

        $mqtt3 = new Mqtt3Client(
            endpoint: $endpoint,
            clientId: 'injected-mqtt3',
            transport: $transport,
        );
        $mqtt5 = new Mqtt5Client(
            endpoint: $endpoint,
            clientId: 'injected-mqtt5',
            transport: $transport,
        );

        $this->assertSame($transport, $this->transportOf($mqtt3));
        $this->assertSame($transport, $this->transportOf($mqtt5));
        $this->assertSame($endpoint, $mqtt3->getEndpoint());
        $this->assertSame($endpoint, $mqtt5->getEndpoint());
    }

    public function testTransportOnlyInjectionWorksWithoutFactory(): void
    {
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            Endpoint::createTcp('broker.example.com'),
            transport: $transport,
        );

        $this->assertSame($transport, $this->transportOf($client));
    }

    public function testConstructorParametersExposeEndpointAndFactoryInsteadOfHostAndPort(): void
    {
        $mqtt3Params = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod(Mqtt3Client::class, '__construct'))->getParameters()
        );
        $mqtt5Params = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod(Mqtt5Client::class, '__construct'))->getParameters()
        );

        $this->assertSame(
            ['endpoint', 'clientId', 'protocol', 'repository', 'logger', 'transport', 'clock'],
            $mqtt3Params
        );
        $this->assertSame(
            [
                'endpoint',
                'clientId',
                'protocol',
                'repository',
                'logger',
                'transport',
                'clock',
                'driver',
                'authenticationHandler',
            ],
            $mqtt5Params
        );
        $this->assertNotContains('host', $mqtt3Params);
        $this->assertNotContains('port', $mqtt3Params);
        $this->assertNotContains('host', $mqtt5Params);
        $this->assertNotContains('port', $mqtt5Params);
    }

    public function testDefaultFactoryUsesSchemeSpecificTransport(): void
    {
        $wsClient = new Mqtt5Client(Endpoint::createSecureWebSocket('broker.example.com'), 'wss-client');
        $transport = $this->transportOf($wsClient);

        $this->assertInstanceOf(\PhpMqtt\Client\Transport\WebSocketTransport::class, $transport);
        $this->assertSame(EndpointScheme::WSS, $transport->getEndpoint()->getScheme());
    }

    private function loggerOf(object $client): Logger
    {
        $logger = (new \ReflectionProperty($client, 'logger'))->getValue($client);

        $this->assertInstanceOf(Logger::class, $logger);

        return $logger;
    }

    private function transportOf(object $client): object
    {
        $runtime = (new \ReflectionProperty($client, 'runtime'))->getValue($client);

        return (new \ReflectionProperty($runtime, 'transport'))->getValue($runtime);
    }
}
