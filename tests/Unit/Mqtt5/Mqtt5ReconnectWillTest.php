<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\WillOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Tests\Fakes\FakeClock;
use Tests\Fakes\RecordingLogger;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests MQTT 5 will properties, will delay interactions and reconnect session policy.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5ReconnectWillTest extends TestCase
{
    public function testBinaryWillPayloadIsNotUtf8ValidatedAndAllWillPropertiesAreEncoded(): void
    {
        $logger   = new RecordingLogger();
        $peer     = new ScriptedPeer();
        $client   = $this->createClient($peer, 'will-payload-client', $logger);
        $payload  = "\xFF\x00\xFEbinary\x80payload";
        $settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            sessionExpiryInterval: 120,
            will: new WillOptions(
                'clients/binary/offline',
                $payload,
                2,
                true,
                30,
                null,
                60,
                'application/octet-stream',
                'responses/will',
                "\x01\x02correlation",
                []
            )
        ));

        $client->connect($settings);

        $this->assertTrue($client->isConnected());

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;

        $this->assertNotNull($connect['will']);
        $this->assertSame($payload, $connect['will']['payload']);
        $this->assertSame(2, $connect['will']['qos']);
        $this->assertTrue($connect['will']['retain']);
        $this->assertSame(30, $connect['will']['properties']['willDelayInterval']);
        $this->assertSame(60, $connect['will']['properties']['messageExpiryInterval']);
        $this->assertSame('application/octet-stream', $connect['will']['properties']['contentType']);
        $this->assertSame('responses/will', $connect['will']['properties']['responseTopic']);
        $this->assertSame("\x01\x02correlation", $connect['will']['properties']['correlationData']);
        $this->assertStringNotContainsString('binary', $logger->allText());
    }

    public function testWillDelayIsReportedAsIgnoredWhenSessionExpiryIsZero(): void
    {
        $logger = new RecordingLogger();
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'will-delay-zero-session-client', $logger);

        $client->connect((new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            sessionExpiryInterval: 0,
            will: new WillOptions('clients/will/offline', 'offline', willDelayInterval: 30)
        )));

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;

        $this->assertSame(30, $connect['will']['properties']['willDelayInterval']);
        $this->assertStringContainsString(
            'will delay interval is ignored',
            implode("\n", $logger->messagesAtLevel(LogLevel::DEBUG))
        );
    }

    public function testAutoReconnectUsesCleanStartZeroPreservesNegotiatedSessionExpiryAndWill(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['sessionExpiryInterval' => 300];

        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
            $peer->connackProperties    = ['sessionExpiryInterval' => 300];
        });

        $client   = $this->createClient($peer, 'reconnect-session-client');
        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(
                cleanStart: true,
                sessionExpiryInterval: 120,
                will: new WillOptions('clients/reconnect/offline', "\xFFoffline\x00", 1, true, 30)
            ));

        $client->connect($settings);

        $this->assertNotNull($client->getConnectionInfo());
        $this->assertSame(300, $client->getConnectionInfo()->sessionExpiryInterval);

        $peer->dropConnection();

        // A QoS 0 publish triggers the automatic reconnect.
        $client->publishWithOptions('events/trigger', 'go', 0);

        $this->assertTrue($client->isConnected());
        $this->assertSame(2, $peer->connectionCount());
        $this->assertNotNull($client->getConnectionInfo());
        $this->assertTrue($client->getConnectionInfo()->sessionPresent);

        $connects = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT);

        $this->assertCount(2, $connects);
        $this->assertTrue($connects[0]->decoded['cleanStart']);
        $this->assertSame(120, $connects[0]->decoded['properties']['sessionExpiryInterval']);

        $this->assertSame(2, $connects[1]->connectionIndex);
        $this->assertFalse($connects[1]->decoded['cleanStart']);
        $this->assertSame(300, $connects[1]->decoded['properties']['sessionExpiryInterval']);
        $this->assertSame("\xFFoffline\x00", $connects[1]->decoded['will']['payload']);
        $this->assertSame(30, $connects[1]->decoded['will']['properties']['willDelayInterval']);
    }

    public function testNegotiatedExpirySurvivesFailedAndRepeatedReconnects(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['sessionExpiryInterval' => 300];
        $client = $this->createClient($peer, 'expiry-client');
        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(2)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(sessionExpiryInterval: 120));

        $client->connect($settings);
        $peer->connackProperties = [];
        $peer->failNextConnects(1);

        for ($i = 0; $i < 2; $i++) {
            $peer->dropConnection();
            $client->publish('events/trigger', 'go');
        }

        $client->connect($settings);
        $intervals = [];
        foreach ($peer->receivedPacketsOfType(Mqtt5Wire::CONNECT) as $connect) {
            $intervals[] = $connect->decoded['properties']['sessionExpiryInterval'];
        }

        $this->assertSame([120, 300, 300, 120], $intervals);
    }

    public function testReconnectRestoresLocalSubscriptionsWhenBrokerReportsNoSession(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'reconnect-session-loss-client');
        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 60));

        $client->connect($settings);

        $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/+', 1)));
        $client->loopOnce(0.0, false);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));

        $peer->dropConnection();

        $client->publishWithOptions('events/trigger', 'go', 0);

        $this->assertTrue($client->isConnected());
        $this->assertNotNull($client->getConnectionInfo());
        $this->assertFalse($client->getConnectionInfo()->sessionPresent);

        $subscribes = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);

        $this->assertCount(2, $subscribes);
        $this->assertSame(2, $subscribes[1]->connectionIndex);
        $this->assertSame('events/+', $subscribes[1]->decoded['subscriptions'][0]['filter']);
        $this->assertSame(1, $subscribes[1]->decoded['subscriptions'][0]['qos']);

        $client->loopOnce(0.0, false);

        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE));
    }

    public function testReconnectWithSessionPresentDoesNotResubscribe(): void
    {
        $peer = new ScriptedPeer();
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $client   = $this->createClient($peer, 'reconnect-session-present-client');
        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60));

        $client->connect($settings);

        $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/+', 1)));
        $client->loopOnce(0.0, false);

        $peer->dropConnection();

        $client->publishWithOptions('events/trigger', 'go', 0);

        $this->assertTrue($client->isConnected());
        $this->assertTrue($client->getConnectionInfo()?->sessionPresent);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
    }

    public function testManualConnectWithCleanStartResetsLocalSessionState(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'manual-clean-start-client');

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)
        ));
        $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/+', 1)));
        $client->loopOnce(0.0, false);
        $client->disconnect();

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 60)
        ));

        $connects = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT);

        $this->assertCount(2, $connects);
        $this->assertTrue($connects[1]->decoded['cleanStart']);
        // A clean start discards the local session, so there is nothing to restore on this connection.
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
    }

    public function testReconnectDoesNotAttemptRedirectWhenBrokerSendsUseAnotherServer(): void
    {
        $peer = new ScriptedPeer();
        $client = $this->createClient($peer, 'reconnect-no-redirect-client');
        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(5)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 60)));

        $peer->sendDisconnect(ReasonCode::USE_ANOTHER_SERVER->value, [
            'serverReference' => 'other.example:1883',
        ]);

        $client->loopOnce(0.0, false);

        $this->assertFalse($client->isConnected());
        $this->assertSame(1, $peer->connectionCount());
        $this->assertSame('other.example:1883', $client->getLastServerDisconnect()?->serverReference);
    }

    public function testReconnectDuringCoalescedBatchDoesNotProcessStalePackets(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $client               = $this->createClient($peer, 'coalesced-reconnect-client');
        $settings             = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 60));

        $client->connect($settings);

        $deliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService,
            bool $retained,
            MessageContext $context
        ) use (&$deliveries): void {
            $deliveries[] = [$topic, $message];
        });

        $handle = $client->publishWithOptions('events/qos2', 'payload', 2);

        $this->assertNotNull($handle);

        $stalePublish = Mqtt5Wire::publish('events/stale', 'stale', qos: 1, packetId: 77);

        $peer->sendRaw(Mqtt5Wire::pubrec($handle->packetIdentifier) . $stalePublish);
        $peer->dropConnection();

        $client->loopOnce(0.0, false);

        $this->assertSame(2, $peer->connectionCount());
        $this->assertTrue($client->isConnected());
        $this->assertSame([], $deliveries);

        $peer->sendRaw(Mqtt5Wire::publish('events/fresh', 'fresh', qos: 1, packetId: 78));
        $client->loopOnce(0.0, false);

        $this->assertSame([['events/fresh', 'fresh']], $deliveries);
    }

    private function createClient(
        ScriptedPeer $peer,
        string $clientId,
        ?RecordingLogger $logger = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(),
            logger: $logger
        );
    }
}
