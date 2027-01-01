<?php

declare(strict_types=1);

namespace Tests\Unit;

use Error;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ProtocolVersion;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\CountingMemoryRepository;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeProtocolDriver;
use Tests\Fakes\FakeTransport;
use Tests\Fakes\RecordingLogger;

/**
 * Migration compatibility tests for the v4 constructor and removed 3.x APIs.
 *
 * The positional and named constructor forms from MIGRATE_2.x_to_4.x.md are exercised
 * for both clients, including the parameter order that stays unchanged after `host` and
 * `port` were replaced by the single `endpoint` argument.
 *
 * @package Tests\Unit
 */
class V4MigrationCompatibilityTest extends TestCase
{
    public function testMqtt3ClientSupportsPositionalConstruction(): void
    {
        $endpoint   = Endpoint::createTls('broker.example.com', 8883);
        $repository = new CountingMemoryRepository();
        $logger     = new RecordingLogger();
        $transport  = new FakeTransport();
        $clock      = new FakeClock(1_700_000_000.0);

        $client = new Mqtt3Client(
            $endpoint,
            'positional-mqtt3',
            Mqtt3ProtocolVersion::MQTT_3_1_1,
            $repository,
            $logger,
            $transport,
            $clock,
        );

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('broker.example.com', $client->getHost());
        $this->assertSame(8883, $client->getPort());
        $this->assertSame('positional-mqtt3', $client->getClientId());
        $this->assertSame($repository, $this->propertyOf($client, 'repository'));
        $this->assertSame($transport, $this->runtimePropertyOf($client, 'transport'));
        $this->assertSame($clock, $this->runtimePropertyOf($client, 'clock'));
        $this->assertInstanceOf(
            \PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor::class,
            $this->propertyOf($client, 'messageProcessor')
        );
        $this->assertLoggerMetadata($client, 'broker.example.com', 8883, 'positional-mqtt3');
    }

    public function testMqtt5ClientSupportsPositionalConstruction(): void
    {
        $endpoint              = Endpoint::createSecureWebSocket('broker.example.com', 9002);
        $repository            = new CountingMemoryRepository();
        $logger                = new RecordingLogger();
        $transport             = new FakeTransport();
        $clock                 = new FakeClock(1_700_000_000.0);
        $driver                = new FakeProtocolDriver();
        $authenticationHandler = static function (): string {
            return 'auth-data';
        };

        $client = new Mqtt5Client(
            $endpoint,
            'positional-mqtt5',
            Mqtt5ProtocolVersion::MQTT_5_0,
            $repository,
            $logger,
            $transport,
            $clock,
            $driver,
            $authenticationHandler,
        );

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('broker.example.com', $client->getHost());
        $this->assertSame(9002, $client->getPort());
        $this->assertSame('positional-mqtt5', $client->getClientId());
        $this->assertSame(Mqtt5ProtocolVersion::MQTT_5_0, $client->getProtocolVersion());
        $this->assertSame($repository, $this->propertyOf($client, 'repository'));
        $this->assertSame($transport, $this->runtimePropertyOf($client, 'transport'));
        $this->assertSame($clock, $this->runtimePropertyOf($client, 'clock'));
        $this->assertSame($driver, $this->propertyOf($client, 'driver'));
        $this->assertSame($authenticationHandler, $driver->authenticationHandler);
        $this->assertLoggerMetadata($client, 'broker.example.com', 9002, 'positional-mqtt5');
    }

    public function testMqtt3ClientSupportsNamedConstructionWithLegacyParameterNames(): void
    {
        $endpoint   = Endpoint::createTcp('broker.example.com', 1884);
        $repository = new CountingMemoryRepository();
        $logger     = new RecordingLogger();
        $transport  = new FakeTransport();
        $clock      = new FakeClock();

        $client = new Mqtt3Client(
            endpoint: $endpoint,
            clientId: 'named-mqtt3',
            protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
            repository: $repository,
            logger: $logger,
            transport: $transport,
            clock: $clock,
        );

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('named-mqtt3', $client->getClientId());
        $this->assertSame($repository, $this->propertyOf($client, 'repository'));
        $this->assertSame($transport, $this->runtimePropertyOf($client, 'transport'));
        $this->assertSame($clock, $this->runtimePropertyOf($client, 'clock'));
        $this->assertInstanceOf(
            \PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor::class,
            $this->propertyOf($client, 'messageProcessor')
        );
    }

    public function testMqtt5ClientSupportsNamedConstructionWithLegacyParameterNames(): void
    {
        $endpoint              = Endpoint::createTls('broker.example.com');
        $repository            = new CountingMemoryRepository();
        $logger                = new RecordingLogger();
        $transport             = new FakeTransport();
        $clock                 = new FakeClock();
        $driver                = new FakeProtocolDriver();
        $authenticationHandler = static function (): string {
            return 'auth-data';
        };

        $client = new Mqtt5Client(
            endpoint: $endpoint,
            clientId: 'named-mqtt5',
            protocol: Mqtt5ProtocolVersion::MQTT_5_0,
            repository: $repository,
            logger: $logger,
            transport: $transport,
            clock: $clock,
            driver: $driver,
            authenticationHandler: $authenticationHandler,
        );

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertSame('named-mqtt5', $client->getClientId());
        $this->assertSame($repository, $this->propertyOf($client, 'repository'));
        $this->assertSame($transport, $this->runtimePropertyOf($client, 'transport'));
        $this->assertSame($clock, $this->runtimePropertyOf($client, 'clock'));
        $this->assertSame($driver, $this->propertyOf($client, 'driver'));
        $this->assertSame($authenticationHandler, $driver->authenticationHandler);
    }

    public function testMqtt3ClientDefaultsMatchDocumentedMigrationDefaults(): void
    {
        $endpoint = Endpoint::createTcp('broker.example.com');
        $client   = new Mqtt3Client($endpoint);

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertNotSame('', $client->getClientId());
        $this->assertInstanceOf(MemoryRepository::class, $this->propertyOf($client, 'repository'));
        $this->assertInstanceOf(StreamTransport::class, $this->runtimePropertyOf($client, 'transport'));
        $this->assertInstanceOf(SystemClock::class, $this->runtimePropertyOf($client, 'clock'));
        $this->assertInstanceOf(
            \PhpMqtt\Client\MessageProcessors\Mqtt31MessageProcessor::class,
            $this->propertyOf($client, 'messageProcessor')
        );
    }

    public function testMqtt5ClientDefaultsMatchDocumentedMigrationDefaults(): void
    {
        $endpoint = Endpoint::createTcp('broker.example.com');
        $client   = new Mqtt5Client($endpoint);

        $this->assertSame($endpoint, $client->getEndpoint());
        $this->assertNotSame('', $client->getClientId());
        $this->assertSame(Mqtt5ProtocolVersion::MQTT_5_0, $client->getProtocolVersion());
        $this->assertInstanceOf(MemoryRepository::class, $this->propertyOf($client, 'repository'));
        $this->assertInstanceOf(StreamTransport::class, $this->runtimePropertyOf($client, 'transport'));
        $this->assertInstanceOf(SystemClock::class, $this->runtimePropertyOf($client, 'clock'));
    }

    /**
     * @dataProvider clientClassProvider
     *
     * @param class-string<Mqtt3Client|Mqtt5Client> $clientClass
     */
    public function testLegacyHostAndPortNamedArgumentsAreRejected(string $clientClass): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Unknown named parameter $host');

        new $clientClass(host: 'broker.example.com', port: 1883, clientId: 'legacy-client'); // NOSONAR
    }

    /**
     * @dataProvider clientClassProvider
     *
     * @param class-string<Mqtt3Client|Mqtt5Client> $clientClass
     */
    public function testLegacyPortNamedArgumentIsRejected(string $clientClass): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Unknown named parameter $port');

        new $clientClass(Endpoint::createTcp('broker.example.com'), port: 1883); // NOSONAR
    }

    /**
     * @return array<string, array{class-string<Mqtt3Client|Mqtt5Client>}>
     */
    public function clientClassProvider(): array
    {
        return [
            'MQTT 3' => [Mqtt3Client::class],
            'MQTT 5' => [Mqtt5Client::class],
        ];
    }

    public function testRemovedWebSocketFactoriesAreNotAvailable(): void
    {
        $this->assertFalse(method_exists(Mqtt3Client::class, 'createWithWebSockets'));
        $this->assertFalse(method_exists(Mqtt5Client::class, 'createWithWebSockets'));
    }

    /**
     * @dataProvider removedConnectionSettingsTlsMethodProvider
     */
    public function testConnectionSettingsNoLongerExposesTlsConfiguration(string $method): void
    {
        $this->assertFalse(
            method_exists(ConnectionSettings::class, $method),
            sprintf('ConnectionSettings::%s() must be removed in v4.', $method)
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public function removedConnectionSettingsTlsMethodProvider(): array
    {
        $methods = [
            'setUseTls',
            'shouldUseTls',
            'setTlsVerifyPeer',
            'shouldTlsVerifyPeer',
            'setTlsVerifyPeerName',
            'shouldTlsVerifyPeerName',
            'setTlsSelfSignedAllowed',
            'isTlsSelfSignedAllowed',
            'setTlsCertificateAuthorityFile',
            'getTlsCertificateAuthorityFile',
            'setTlsCertificateAuthorityPath',
            'getTlsCertificateAuthorityPath',
            'setTlsClientCertificateFile',
            'getTlsClientCertificateFile',
            'setTlsClientCertificateKeyFile',
            'getTlsClientCertificateKeyFile',
            'setTlsClientCertificateKeyPassphrase',
            'getTlsClientCertificateKeyPassphrase',
            'setTlsAlpn',
            'getTlsAlpn',
            'setTlsCryptoMethod',
            'getTlsCryptoMethod',
        ];

        $provider = [];

        foreach ($methods as $method) {
            $provider[$method] = [$method];
        }

        return $provider;
    }

    public function testTlsConfigurationLivesOnEndpointAndTlsSettingsOnly(): void
    {
        $tls      = new \PhpMqtt\Client\TlsSettings(verifyPeer: false, peerName: 'cert.example.com');
        $endpoint = Endpoint::createTls('broker.example.com', tls: $tls);

        $this->assertTrue($endpoint->isTls());
        $this->assertSame($tls, $endpoint->getTlsSettings());
        $this->assertSame('cert.example.com', $endpoint->getTlsSettings()?->peerName);
        $this->assertNull(Endpoint::createTcp('broker.example.com')->getTlsSettings());
    }

    private function assertLoggerMetadata(object $client, string $host, int $port, string $clientId): void
    {
        $logger = $this->propertyOf($client, 'logger');

        $this->assertInstanceOf(Logger::class, $logger);
        $this->assertSame($host, $this->propertyOf($logger, 'host'));
        $this->assertSame($port, $this->propertyOf($logger, 'port'));
        $this->assertSame($clientId, $this->propertyOf($logger, 'clientId'));
    }

    private function runtimePropertyOf(object $client, string $property): mixed
    {
        return $this->propertyOf($this->propertyOf($client, 'runtime'), $property);
    }

    private function propertyOf(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }
}
