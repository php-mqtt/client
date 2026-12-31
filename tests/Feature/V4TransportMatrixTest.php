<?php

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\TlsSettings;
use Tests\Feature\Concerns\UsesBrokerTransportMatrix;
use Tests\TestCase;

/**
 * Broker-backed v4 transport matrix for the MQTT 3 client.
 *
 * Runs every supported endpoint scheme directly and through the HTTP CONNECT proxy,
 * plus IPv4/IPv6 literal hosts, scheme default ports, TLS peer-name verification and
 * reconnect handling on the same client and transport instance.
 *
 * See `tests/TransportMatrix.md` for the full matrix and intentionally unsupported combinations.
 *
 * @package Tests\Feature
 */
class V4TransportMatrixTest extends TestCase
{
    use UsesBrokerTransportMatrix;

    /**
     * @medium
     *
     * @dataProvider transportMatrixProvider
     */
    public function testConnectsPublishesReconnectsAndDisconnectsOverEveryTransport(string $scheme, bool $throughProxy): void
    {
        $this->requireScheme($scheme);

        if ($throughProxy) {
            $this->requireProxy();
        }

        $endpoint = $this->endpointFor($scheme);
        $settings = $this->connectionSettings($throughProxy);
        $client   = new Mqtt3Client(
            endpoint: $endpoint,
            clientId: $this->uniqueClientId('matrix-mqtt3-' . $scheme . ($throughProxy ? '-proxy' : '')),
        );

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $client->connect($settings, true);
            $this->assertTrue($client->isConnected());

            $topic = $this->uniqueTopic('matrix-mqtt3-' . $scheme . '-' . $attempt);
            $client->publish($topic, 'matrix payload ' . $attempt, 1);
            $client->loop(true, true);

            $client->disconnect();
            $this->assertFalse($client->isConnected());
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public function transportMatrixProvider(): array
    {
        $cases = [];

        foreach (['tcp', 'tls', 'ws', 'wss'] as $scheme) {
            $cases[$scheme . ' direct']        = [$scheme, false];
            $cases[$scheme . ' through proxy'] = [$scheme, true];
        }

        return $cases;
    }

    public function testConnectsUsingDefaultTcpPort(): void
    {
        if ($this->mqttBrokerPort !== 1883) {
            $this->markTestSkipped('The broker is not listening on the default MQTT TCP port 1883.');
        }

        $tcpClient = new Mqtt3Client(
            endpoint: Endpoint::createTcp($this->mqttBrokerHost),
            clientId: $this->uniqueClientId('matrix-mqtt3-default-tcp'),
        );

        $this->assertSame(1883, $tcpClient->getEndpoint()->getPort());
        $tcpClient->connect(new ConnectionSettings(), true);
        $this->assertTrue($tcpClient->isConnected());
        $tcpClient->disconnect();
    }

    public function testConnectsUsingDefaultTlsPort(): void
    {
        if ($this->skipTlsTests || $this->mqttBrokerTlsPort !== 8883) {
            $this->markTestSkipped('The broker is not listening on the default MQTT TLS port 8883 or TLS tests are disabled.');
        }

        $tlsClient = new Mqtt3Client(
            endpoint: Endpoint::createTls(
                $this->mqttBrokerHost,
                tls: new TlsSettings(certificateAuthorityFile: $this->tlsCertificateDirectory . '/ca.crt'),
            ),
            clientId: $this->uniqueClientId('matrix-mqtt3-default-tls'),
        );

        $this->assertSame(8883, $tlsClient->getEndpoint()->getPort());
        $tlsClient->connect(new ConnectionSettings(), true);
        $this->assertTrue($tlsClient->isConnected());
        $tlsClient->disconnect();
    }

    public function testConnectsWithIpv4LiteralHostDirectly(): void
    {
        $directClient = new Mqtt3Client(
            endpoint: Endpoint::createTcp('127.0.0.1', $this->mqttBrokerPort),
            clientId: $this->uniqueClientId('matrix-mqtt3-ipv4-direct'),
        );
        $directClient->connect(new ConnectionSettings(), true);
        $this->assertTrue($directClient->isConnected());
        $directClient->disconnect();
    }

    public function testConnectsWithIpv4LiteralHostThroughProxy(): void
    {
        $this->requireProxy();

        $proxiedClient = new Mqtt3Client(
            endpoint: Endpoint::createTcp('127.0.0.1', $this->mqttBrokerPort),
            clientId: $this->uniqueClientId('matrix-mqtt3-ipv4-proxy'),
        );
        $proxiedClient->connect($this->connectionSettings(true), true);
        $this->assertTrue($proxiedClient->isConnected());
        $proxiedClient->disconnect();
    }

    /**
     * @dataProvider ipv6HostProvider
     */
    public function testConnectsWithIpv6LiteralHost(string $host): void
    {
        $this->requireIpv6Broker($this->mqttBrokerPort);

        $client = new Mqtt3Client(
            endpoint: Endpoint::createTcp($host, $this->mqttBrokerPort),
            clientId: $this->uniqueClientId('matrix-mqtt3-ipv6'),
        );

        $this->assertSame($host, $client->getEndpoint()->getHost());
        $client->connect(new ConnectionSettings(), true);
        $this->assertTrue($client->isConnected());

        $topic = $this->uniqueTopic('matrix-mqtt3-ipv6');
        $client->publish($topic, 'ipv6 payload', 1);
        $client->loop(true, true);

        $client->disconnect();
    }

    /**
     * @return array<string, array{string}>
     */
    public function ipv6HostProvider(): array
    {
        return [
            'bare IPv6 loopback' => ['::1'],
            'bracketed IPv6 loopback' => ['[::1]'],
        ];
    }

    /**
     * @dataProvider ipv6HostProvider
     */
    public function testConnectsWithIpv6LiteralHostThroughProxy(string $host): void
    {
        $this->requireProxy();

        if ($this->mqttBrokerPort !== 1883) {
            $this->markTestSkipped('The test proxy only allows CONNECT to port 1883, 8883, 9001 and 9002.');
        }

        $this->requireIpv6Broker($this->mqttBrokerPort);

        $client = new Mqtt3Client(
            endpoint: Endpoint::createTcp($host, $this->mqttBrokerPort),
            clientId: $this->uniqueClientId('matrix-mqtt3-ipv6-proxy'),
        );

        $this->assertSame($host, $client->getEndpoint()->getHost());
        $client->connect($this->connectionSettings(true), true);
        $this->assertTrue($client->isConnected());
        $client->disconnect();
    }

    public function testIpv6TlsPeerNameVerificationAndOverride(): void
    {
        if ($this->skipTlsTests || $this->mqttBrokerTlsPort <= 0) {
            $this->markTestSkipped('TLS tests are disabled.');
        }

        $this->requireIpv6Broker($this->mqttBrokerTlsPort);

        $certificateAuthorityFile = $this->tlsCertificateDirectory . '/ca.crt';

        // The broker certificate only covers localhost and 127.0.0.1, so verifying
        // the IPv6 literal without a peerName override must fail.
        $mismatchClient = new Mqtt3Client(
            endpoint: Endpoint::createTls(
                '::1',
                $this->mqttBrokerTlsPort,
                new TlsSettings(certificateAuthorityFile: $certificateAuthorityFile),
            ),
            clientId: $this->uniqueClientId('matrix-mqtt3-ipv6-tls-mismatch'),
        );

        try {
            $mismatchClient->connect((new ConnectionSettings())->setConnectTimeout(2)->setSocketTimeout(2), true);
            $this->fail('Expected TLS verification of the IPv6 literal to fail without a peerName override.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_TLS_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('TLS error', $exception->getMessage());
        }

        $this->assertFalse($mismatchClient->isConnected());

        $overrideClient = new Mqtt3Client(
            endpoint: Endpoint::createTls(
                '::1',
                $this->mqttBrokerTlsPort,
                new TlsSettings(
                    certificateAuthorityFile: $certificateAuthorityFile,
                    peerName: 'localhost',
                ),
            ),
            clientId: $this->uniqueClientId('matrix-mqtt3-ipv6-tls-override'),
        );

        $overrideClient->connect(new ConnectionSettings(), true);
        $this->assertTrue($overrideClient->isConnected());
        $overrideClient->disconnect();
    }

    public function testTlsPeerNameVerificationThroughProxy(): void
    {
        if ($this->skipTlsTests || $this->mqttBrokerTlsPort <= 0) {
            $this->markTestSkipped('TLS tests are disabled.');
        }

        $this->requireProxy();

        $settings                 = $this->connectionSettings(true)
            ->setConnectTimeout(2)
            ->setSocketTimeout(2);
        $certificateAuthorityFile = $this->tlsCertificateDirectory . '/ca.crt';

        $mismatchClient = new Mqtt3Client(
            endpoint: Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsPort,
                new TlsSettings(
                    certificateAuthorityFile: $certificateAuthorityFile,
                    peerName: 'wrong.example',
                ),
            ),
            clientId: $this->uniqueClientId('matrix-mqtt3-proxy-tls-mismatch'),
        );

        try {
            $mismatchClient->connect($settings, true);
            $this->fail('Expected TLS verification through the proxy to fail for a mismatching peerName.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_TLS_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('TLS error', $exception->getMessage());
        }

        $this->assertFalse($mismatchClient->isConnected());

        $overrideClient = new Mqtt3Client(
            endpoint: Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsPort,
                new TlsSettings(
                    certificateAuthorityFile: $certificateAuthorityFile,
                    peerName: 'localhost',
                ),
            ),
            clientId: $this->uniqueClientId('matrix-mqtt3-proxy-tls-override'),
        );

        $overrideClient->connect($settings, true);
        $this->assertTrue($overrideClient->isConnected());
        $overrideClient->disconnect();
    }

    public function testConnectsWithCustomWebSocketHeadersDirectly(): void
    {
        $this->requireScheme('ws');

        $client = new Mqtt3Client(
            endpoint: Endpoint::createWebSocket(
                $this->mqttBrokerHost,
                $this->mqttBrokerWebSocketPort,
                '/mqtt',
                ['X-Matrix-Test' => 'headers', 'Authorization' => 'Bearer matrix-token'],
            ),
            clientId: $this->uniqueClientId('matrix-mqtt3-ws-headers'),
        );

        $client->connect($this->connectionSettings(false), true);
        $this->assertTrue($client->isConnected());
        $client->disconnect();
    }

    public function testConnectsWithCustomWebSocketHeadersThroughProxy(): void
    {
        $this->requireScheme('ws');
        $this->requireProxy();

        $client = new Mqtt3Client(
            endpoint: Endpoint::createWebSocket(
                $this->mqttBrokerHost,
                $this->mqttBrokerWebSocketPort,
                '/mqtt',
                ['X-Matrix-Test' => 'headers', 'Authorization' => 'Bearer matrix-token'],
            ),
            clientId: $this->uniqueClientId('matrix-mqtt3-ws-headers-proxy'),
        );

        $client->connect($this->connectionSettings(true), true);
        $this->assertTrue($client->isConnected());
        $client->disconnect();
    }

    private function connectionSettings(bool $throughProxy): ConnectionSettings
    {
        $settings = new ConnectionSettings();

        if ($throughProxy) {
            $settings->setProxy($this->proxySettings());
        }

        return $settings;
    }
}
