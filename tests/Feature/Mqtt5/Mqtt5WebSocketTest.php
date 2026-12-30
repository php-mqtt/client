<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\WebSocketTransport;
use Psr\Log\NullLogger;
use Tests\TestCase;

/**
 * MQTT 5 integration tests over WebSocket.
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5WebSocketTest extends TestCase
{
    public function testConnectsPublishesAndSubscribesOverWebSocket(): void
    {
        if ($this->mqttBrokerWebSocketPort <= 0) {
            $this->markTestSkipped('WebSocket broker port is not configured.');
        }

        $topic      = $this->uniqueTopic('mqtt5-websocket');
        $payload    = 'hello mqtt5 websocket';
        $subscriber = $this->createClient('subscriber');
        $publisher  = $this->createClient('publisher');

        $settings = (new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true)
        );

        $subscriber->connect($settings);
        $this->assertTrue($subscriber->isConnected());
        $info = $subscriber->getConnectionInfo();
        $this->assertNotNull($info);
        $this->assertSame(ReasonCode::SUCCESS, $info->reasonCode);

        $subscriber->subscribe(
            $topic,
            function (string $receivedTopic, string $message) use ($subscriber, $topic, $payload): void {
                $this->assertSame($topic, $receivedTopic);
                $this->assertSame($payload, $message);
                $subscriber->interrupt();
            },
            1
        );

        $publisher->connect($settings);
        $publisher->publish($topic, $payload, 1);
        $publisher->loop(true, true);
        $subscriber->loop(true, true);

        $publisher->disconnect();
        $subscriber->disconnect();
    }

    private function createClient(string $prefix): Mqtt5Client
    {
        $transport = new WebSocketTransport(
            webSocketHost: $this->mqttBrokerHost,
            webSocketPort: $this->mqttBrokerWebSocketPort,
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
        );

        return new Mqtt5Client(
            host: $this->mqttBrokerHost,
            port: $this->mqttBrokerWebSocketPort,
            clientId: $this->uniqueClientId($prefix),
            transport: $transport,
        );
    }
}
