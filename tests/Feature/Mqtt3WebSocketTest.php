<?php

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\TlsSettings;
use Tests\TestCase;

/**
 * MQTT 3 integration tests over WebSocket and secure WebSocket.
 *
 * @package Tests\Feature
 */
class Mqtt3WebSocketTest extends TestCase
{
    public function testPublishesAndSubscribesQos1OverWebSocket(): void
    {
        $this->requireWebSocket();

        $topic      = $this->uniqueTopic('websocket');
        $payload    = 'hello over websocket';
        $subscriber = $this->createClient('subscriber');
        $publisher  = $this->createClient('publisher');

        $subscriber->connect(null, true);
        $subscriber->subscribe(
            $topic,
            function (string $receivedTopic, string $message) use ($subscriber, $topic, $payload): void {
                $this->assertSame($topic, $receivedTopic);
                $this->assertSame($payload, $message);
                $subscriber->interrupt();
            },
            1
        );

        $publisher->connect(null, true);
        $publisher->publish($topic, $payload, 1);
        $publisher->loop(true, true);
        $subscriber->loop(true, true);

        $publisher->disconnect();
        $subscriber->disconnect();
    }

    public function testTransfersLargeBinaryPayloadOverWebSocket(): void
    {
        $this->requireWebSocket();

        $topic      = $this->uniqueTopic('websocket-large');
        $payload    = random_bytes(128 * 1024);
        $subscriber = $this->createClient('subscriber-large');
        $publisher  = $this->createClient('publisher-large');

        $subscriber->connect(null, true);
        $subscriber->subscribe(
            $topic,
            function (string $receivedTopic, string $message) use ($subscriber, $topic, $payload): void {
                $this->assertSame($topic, $receivedTopic);
                $this->assertSame($payload, $message);
                $subscriber->interrupt();
            },
            1
        );

        $publisher->connect(null, true);
        $publisher->publish($topic, $payload, 1);
        $publisher->loop(true, true);
        $subscriber->loop(true, true);

        $publisher->disconnect();
        $subscriber->disconnect();
    }

    public function testConnectsAndPublishesOverSecureWebSocket(): void
    {
        $this->requireWebSocketTls();

        $client = $this->createClient('wss', $this->mqttBrokerWebSocketTlsPort, true);

        $client->connect(new ConnectionSettings(), true);
        $this->assertTrue($client->isConnected());
        $client->publish($this->uniqueTopic('websocket-tls'), 'secure', 1);
        $client->loop(true, true);
        $client->disconnect();
    }

    private function createClient(string $prefix, ?int $port = null, bool $secure = false): Mqtt3Client
    {
        $port = $port ?? $this->mqttBrokerWebSocketPort;

        $endpoint = $secure
            ? Endpoint::createSecureWebSocket(
                $this->mqttBrokerHost,
                $port,
                new TlsSettings(certificateAuthorityFile: $this->tlsCertificateDirectory . '/ca.crt'),
                '/mqtt',
            )
            : Endpoint::createWebSocket($this->mqttBrokerHost, $port, '/mqtt');

        return new Mqtt3Client(
            endpoint: $endpoint,
            clientId: $this->uniqueClientId($prefix),
        );
    }

    private function requireWebSocket(): void
    {
        if ($this->mqttBrokerWebSocketPort <= 0) {
            $this->markTestSkipped('WebSocket broker port is not configured.');
        }
    }

    private function requireWebSocketTls(): void
    {
        if ($this->mqttBrokerWebSocketTlsPort <= 0) {
            $this->markTestSkipped('Secure WebSocket broker port is not configured.');
        }

        if ($this->skipTlsTests) {
            $this->markTestSkipped('TLS tests are disabled.');
        }
    }
}
