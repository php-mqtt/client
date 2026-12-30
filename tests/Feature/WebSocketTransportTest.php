<?php

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\WebSocketTransport;
use Psr\Log\NullLogger;
use Tests\TestCase;

/**
 * Integration tests for MQTT over WebSocket and secure WebSocket.
 *
 * @package Tests\Feature
 */
class WebSocketTransportTest extends TestCase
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

        $client   = $this->createClient('wss', $this->mqttBrokerWebSocketTlsPort);
        $settings = (new ConnectionSettings())
            ->setUseTls(true)
            ->setTlsSelfSignedAllowed(false)
            ->setTlsVerifyPeer(true)
            ->setTlsVerifyPeerName(true)
            ->setTlsCertificateAuthorityFile($this->tlsCertificateDirectory . '/ca.crt');

        $client->connect($settings, true);
        $this->assertTrue($client->isConnected());
        $client->publish($this->uniqueTopic('websocket-tls'), 'secure', 1);
        $client->loop(true, true);
        $client->disconnect();
    }

    private function createClient(string $prefix, ?int $port = null): Mqtt3Client
    {
        $port      = $port ?? $this->mqttBrokerWebSocketPort;
        $transport = new WebSocketTransport(
            webSocketHost: $this->mqttBrokerHost,
            webSocketPort: $port,
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
        );

        return new Mqtt3Client(
            host: $this->mqttBrokerHost,
            port: $port,
            clientId: $this->uniqueClientId($prefix),
            transport: $transport,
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
