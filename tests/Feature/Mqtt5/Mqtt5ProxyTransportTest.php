<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ProxySettings;
use PhpMqtt\Client\ReasonCode;
use Tests\TestCase;

/**
 * MQTT 5 integration tests through an HTTP CONNECT proxy.
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5ProxyTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->mqttProxyHost === '' || $this->mqttProxyPort <= 0) {
            $this->markTestSkipped('Proxy tests are disabled.');
        }
    }

    public function testConnectsPublishesAndSubscribesThroughProxy(): void
    {
        $topic      = $this->uniqueTopic('mqtt5-proxy');
        $payload    = 'hello mqtt5 through proxy';
        $subscriber = $this->createClient('mqtt5-proxy-subscriber');
        $publisher  = $this->createClient('mqtt5-proxy-publisher');
        $settings   = $this->connectionSettings();

        $subscriber->connect($settings);
        $this->assertTrue($subscriber->isConnected());
        $this->assertSame(ReasonCode::SUCCESS, $subscriber->getConnectionInfo()?->reasonCode);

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

    public function testConnectsAndPublishesOverSecureWebSocketThroughProxy(): void
    {
        if ($this->skipTlsTests) {
            $this->markTestSkipped('TLS tests are disabled.');
        }

        $client = Mqtt5Client::createWithWebSockets(
            host: $this->mqttBrokerHost,
            port: $this->mqttBrokerWebSocketTlsPort,
            clientId: $this->uniqueClientId('mqtt5-proxy-wss'),
            path: '/mqtt',
        );

        $client->connect($this->connectionSettings(withTls: true));
        $this->assertTrue($client->isConnected());
        $client->publish($this->uniqueTopic('mqtt5-proxy-wss'), 'secure mqtt5 websocket through proxy', 1);
        $client->loop(true, true);
        $client->disconnect();
    }

    private function createClient(string $prefix): Mqtt5Client
    {
        return new Mqtt5Client(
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
            ))
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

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
}
