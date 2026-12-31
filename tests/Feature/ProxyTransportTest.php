<?php

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\ProxySettings;
use Tests\TestCase;

/**
 * MQTT 3 integration tests through an HTTP CONNECT proxy (Tinyproxy in CI).
 *
 * @package Tests\Feature
 */
class ProxyTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->requireProxy();
    }

    public function testPublishesAndSubscribesOverTcpThroughProxy(): void
    {
        $topic      = $this->uniqueTopic('proxy-tcp');
        $payload    = 'hello through proxy';
        $subscriber = $this->createClient('proxy-subscriber');
        $publisher  = $this->createClient('proxy-publisher');
        $settings   = $this->connectionSettings();

        $subscriber->connect($settings, true);
        $subscriber->subscribe(
            $topic,
            function (string $receivedTopic, string $message) use ($subscriber, $topic, $payload): void {
                $this->assertSame($topic, $receivedTopic);
                $this->assertSame($payload, $message);
                $subscriber->interrupt();
            },
            1
        );

        $publisher->connect($settings, true);
        $publisher->publish($topic, $payload, 1);
        $publisher->loop(true, true);
        $subscriber->loop(true, true);

        $publisher->disconnect();
        $subscriber->disconnect();
    }

    public function testConnectsAndPublishesOverTlsThroughProxy(): void
    {
        if ($this->skipTlsTests) {
            $this->markTestSkipped('TLS tests are disabled.');
        }

        $client = new Mqtt3Client(
            $this->mqttBrokerHost,
            $this->mqttBrokerTlsPort,
            $this->uniqueClientId('proxy-tls')
        );

        $client->connect($this->connectionSettings(withTls: true), true);
        $this->assertTrue($client->isConnected());
        $client->publish($this->uniqueTopic('proxy-tls'), 'secure through proxy', 1);
        $client->loop(true, true);
        $client->disconnect();
    }

    public function testConnectsAndPublishesOverWebSocketThroughProxy(): void
    {
        $client = Mqtt3Client::createWithWebSockets(
            host: $this->mqttBrokerHost,
            port: $this->mqttBrokerWebSocketPort,
            clientId: $this->uniqueClientId('proxy-ws'),
            path: '/mqtt',
        );

        $client->connect($this->connectionSettings(), true);
        $this->assertTrue($client->isConnected());
        $client->publish($this->uniqueTopic('proxy-ws'), 'websocket through proxy', 1);
        $client->loop(true, true);
        $client->disconnect();
    }

    public function testConnectsAndPublishesOverSecureWebSocketThroughProxy(): void
    {
        if ($this->skipTlsTests) {
            $this->markTestSkipped('TLS tests are disabled.');
        }

        $client = Mqtt3Client::createWithWebSockets(
            host: $this->mqttBrokerHost,
            port: $this->mqttBrokerWebSocketTlsPort,
            clientId: $this->uniqueClientId('proxy-wss'),
            path: '/mqtt',
        );

        $client->connect($this->connectionSettings(withTls: true), true);
        $this->assertTrue($client->isConnected());
        $client->publish($this->uniqueTopic('proxy-wss'), 'secure websocket through proxy', 1);
        $client->loop(true, true);
        $client->disconnect();
    }

    public function testWrongProxyCredentialsAreRejected(): void
    {
        $client = new Mqtt3Client(
            $this->mqttBrokerHost,
            $this->mqttBrokerPort,
            $this->uniqueClientId('proxy-auth')
        );

        $settings = (new ConnectionSettings())
            ->setConnectTimeout(2)
            ->setSocketTimeout(2)
            ->setProxy(new ProxySettings(
                host: $this->mqttProxyHost,
                port: $this->mqttProxyPort,
                username: 'wrong-proxy-user',
                password: 'wrong-proxy-password'
            ));

        $this->expectException(ConnectingToBrokerFailedException::class);
        $this->expectExceptionCode(ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR);

        $client->connect($settings, true);
    }

    private function createClient(string $prefix): Mqtt3Client
    {
        return new Mqtt3Client(
            $this->mqttBrokerHost,
            $this->mqttBrokerPort,
            $this->uniqueClientId($prefix)
        );
    }

    private function connectionSettings(bool $withTls = false): ConnectionSettings
    {
        $settings = (new ConnectionSettings())
            ->setProxy(new ProxySettings(
                host: $this->mqttProxyHost,
                port: $this->mqttProxyPort,
                username: $this->mqttProxyUsername,
                password: $this->mqttProxyPassword
            ));

        if ($withTls) {
            $settings = $settings
                ->setUseTls(true)
                ->setTlsSelfSignedAllowed(false)
                ->setTlsVerifyPeer(true)
                ->setTlsVerifyPeerName(true)
                ->setTlsCertificateAuthorityFile($this->tlsCertificateDirectory . '/ca.crt');
        }

        return $settings;
    }

    private function requireProxy(): void
    {
        if ($this->mqttProxyHost === '' || $this->mqttProxyPort <= 0) {
            $this->markTestSkipped('Proxy tests are disabled.');
        }
    }
}
