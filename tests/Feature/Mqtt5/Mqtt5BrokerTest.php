<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use Tests\Harness\BrokerConnection;
use Tests\Harness\Mqtt5Wire;
use Tests\TestCase;

/**
 * MQTT 5 broker feature tests against a real Mosquitto 2.x broker.
 *
 * These tests use the raw-socket harness instead of the library client so the
 * broker integration environment (CONNACK capabilities, reason codes, aliases,
 * session behavior, wills and server-initiated disconnects) is verified
 * independently of the client implementation. They require a Mosquitto 2.x
 * broker and are selected through the dedicated Mqtt5Feature test suite.
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5BrokerTest extends TestCase
{
    /** @var BrokerConnection[] */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }

        $this->connections = [];

        parent::tearDown();
    }

    public function testBrokerAcceptsMqtt5ConnectAndReportsCapabilities(): void
    {
        $connection = $this->openConnection();
        $connack    = $this->connectClient($connection, $this->uniqueClientId('mqtt5-capabilities'));

        $this->assertSame(0, $connack['reasonCode']);
        $this->assertFalse($connack['sessionPresent']);

        $properties = $connack['properties'];

        $this->assertArrayHasKey('receiveMaximum', $properties);
        $this->assertArrayHasKey('topicAliasMaximum', $properties);
        $this->assertArrayHasKey('maximumPacketSize', $properties);
        $this->assertGreaterThanOrEqual(1, $properties['receiveMaximum']);
        $this->assertGreaterThanOrEqual(1, $properties['topicAliasMaximum']);
        $this->assertGreaterThanOrEqual(1048576, $properties['maximumPacketSize']);

        $connection->disconnect();
    }

    public function testBrokerAcceptsValidCredentialsOnAuthenticatedListener(): void
    {
        $connection = $this->openConnection($this->mqttBrokerPortWithAuthentication);
        $connack    = $this->connectClient($connection, $this->uniqueClientId('mqtt5-auth'), [
            'username' => $this->mqttBrokerUsername,
            'password' => $this->mqttBrokerPassword,
        ]);

        $this->assertSame(0, $connack['reasonCode']);
        $this->assertFalse($connack['sessionPresent']);

        $connection->disconnect();
    }

    /**
     * @return array<string, array{0: string|null, 1: string|null}>
     */
    public function invalidCredentialsProvider(): array
    {
        return [
            'wrong password' => ['ci-test-user', 'definitely-wrong-password'],
            'anonymous'      => [null, null],
        ];
    }

    /**
     * @dataProvider invalidCredentialsProvider
     */
    public function testBrokerRejectsInvalidCredentialsWithErrorConnack(?string $username, ?string $password): void
    {
        $connection = $this->openConnection($this->mqttBrokerPortWithAuthentication);
        $connack    = $this->connectClient($connection, $this->uniqueClientId('mqtt5-auth-fail'), [
            'username' => $username,
            'password' => $password,
        ]);

        $this->assertGreaterThanOrEqual(0x80, $connack['reasonCode']);
        $this->assertContains($connack['reasonCode'], [0x86, 0x87]);
        $this->assertFalse($connack['sessionPresent']);
    }

    public function testBrokerReportsSessionPresentOnReconnectWithSessionExpiry(): void
    {
        $clientId   = $this->uniqueClientId('mqtt5-session');
        $properties = ['sessionExpiryInterval' => 120];

        $first = $this->openConnection();
        $connack = $this->connectClient($first, $clientId, [
            'cleanStart' => true,
            'properties' => $properties,
        ]);

        $this->assertFalse($connack['sessionPresent']);

        $first->disconnect();

        $second = $this->openConnection();
        $connack = $this->connectClient($second, $clientId, [
            'cleanStart' => false,
            'properties' => $properties,
        ]);

        $this->assertTrue($connack['sessionPresent']);
        $this->assertSame(0, $connack['reasonCode']);

        $second->disconnect();
    }

    public function testBrokerPublishQos1ReturnsNoMatchingSubscribersThenSuccess(): void
    {
        $topic    = $this->uniqueTopic('qos1');
        $publisher = $this->openConnection();
        $this->connectClient($publisher, $this->uniqueClientId('mqtt5-publisher'));

        $publisher->send(Mqtt5Wire::publish($topic, 'hello', qos: 1, packetId: 1));

        $puback = Mqtt5Wire::decodeAck($publisher->readPacket());

        $this->assertSame(Mqtt5Wire::PUBACK, $puback['type']);
        $this->assertSame(1, $puback['packetId']);
        $this->assertSame(0x10, $puback['reasonCode']);

        $subscriber = $this->openConnection();
        $this->connectClient($subscriber, $this->uniqueClientId('mqtt5-subscriber'));
        $subscriber->send(Mqtt5Wire::subscribe(2, [[$topic, Mqtt5Wire::subscriptionOptions(1)]]));

        $suback = Mqtt5Wire::decodeSuback($subscriber->readPacket());

        $this->assertSame([0x01], $suback['reasonCodes']);

        $publisher->send(Mqtt5Wire::publish($topic, 'hello again', qos: 1, packetId: 3));

        $puback = Mqtt5Wire::decodeAck($publisher->readPacket());

        $this->assertSame(3, $puback['packetId']);
        $this->assertSame(0x00, $puback['reasonCode']);

        $incoming = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $incoming['topic']);
        $this->assertSame('hello again', $incoming['payload']);
        $this->assertSame(1, $incoming['qos']);
        $this->assertNotNull($incoming['packetId']);

        $subscriber->send(Mqtt5Wire::puback($incoming['packetId']));
        $publisher->disconnect();
        $subscriber->disconnect();
    }

    public function testBrokerCompletesQos2PublishFlow(): void
    {
        $topic = $this->uniqueTopic('qos2');

        $subscriber = $this->openConnection();
        $this->connectClient($subscriber, $this->uniqueClientId('mqtt5-qos2-subscriber'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(2)]]));

        $this->assertSame([0x02], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $publisher = $this->openConnection();
        $this->connectClient($publisher, $this->uniqueClientId('mqtt5-qos2-publisher'));

        $publisher->send(Mqtt5Wire::publish($topic, 'exactly once', qos: 2, packetId: 10));

        $pubrec = Mqtt5Wire::decodeAck($publisher->readPacket());

        $this->assertSame(Mqtt5Wire::PUBREC, $pubrec['type']);
        $this->assertSame(10, $pubrec['packetId']);
        $this->assertSame(0x00, $pubrec['reasonCode']);

        $publisher->send(Mqtt5Wire::pubrel(10));

        $pubcomp = Mqtt5Wire::decodeAck($publisher->readPacket());

        $this->assertSame(Mqtt5Wire::PUBCOMP, $pubcomp['type']);
        $this->assertSame(10, $pubcomp['packetId']);

        $incoming = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $incoming['topic']);
        $this->assertSame('exactly once', $incoming['payload']);
        $this->assertSame(2, $incoming['qos']);

        $subscriber->send(Mqtt5Wire::pubrec($incoming['packetId']));

        $pubrel = Mqtt5Wire::decodeAck($subscriber->readPacket());

        $this->assertSame(Mqtt5Wire::PUBREL, $pubrel['type']);
        $this->assertSame($incoming['packetId'], $pubrel['packetId']);

        $subscriber->send(Mqtt5Wire::pubcomp($incoming['packetId']));

        $publisher->disconnect();
        $subscriber->disconnect();
    }

    public function testBrokerSubscribeAndUnsubscribeReturnReasonCodes(): void
    {
        $topicA     = $this->uniqueTopic('sub-a');
        $topicB     = $this->uniqueTopic('sub-b');
        $connection = $this->openConnection();
        $this->connectClient($connection, $this->uniqueClientId('mqtt5-subscriptions'));

        $connection->send(Mqtt5Wire::subscribe(1, [
            [$topicA, Mqtt5Wire::subscriptionOptions(1)],
            [$topicB, Mqtt5Wire::subscriptionOptions(2)],
        ]));

        $suback = Mqtt5Wire::decodeSuback($connection->readPacket());

        $this->assertSame(1, $suback['packetId']);
        $this->assertSame([0x01, 0x02], $suback['reasonCodes']);

        $connection->send(Mqtt5Wire::unsubscribe(2, [$topicA]));

        $unsuback = Mqtt5Wire::decodeUnsuback($connection->readPacket());

        $this->assertSame(2, $unsuback['packetId']);
        $this->assertSame([0x00], $unsuback['reasonCodes']);

        $connection->send(Mqtt5Wire::unsubscribe(3, [$topicA, $this->uniqueTopic('never-subscribed')]));

        $unsuback = Mqtt5Wire::decodeUnsuback($connection->readPacket());

        $this->assertSame(3, $unsuback['packetId']);
        $this->assertSame([0x11, 0x11], $unsuback['reasonCodes']);

        $connection->disconnect();
    }

    public function testBrokerResolvesTopicAliasForSubscriber(): void
    {
        $topic = $this->uniqueTopic('alias');

        $subscriber = $this->openConnection();
        $this->connectClient($subscriber, $this->uniqueClientId('mqtt5-alias-subscriber'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));

        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $publisher = $this->openConnection();
        $this->connectClient($publisher, $this->uniqueClientId('mqtt5-alias-publisher'));

        $publisher->send(Mqtt5Wire::publish($topic, 'first', properties: ['topicAlias' => 1]));
        $publisher->send(Mqtt5Wire::publish('', 'second', properties: ['topicAlias' => 1]));

        $first  = Mqtt5Wire::decodePublish($subscriber->readPacket());
        $second = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $first['topic']);
        $this->assertSame('first', $first['payload']);
        $this->assertSame($topic, $second['topic']);
        $this->assertSame('second', $second['payload']);

        $publisher->disconnect();
        $subscriber->disconnect();
    }

    public function testBrokerDisconnectsClientOnSessionTakeover(): void
    {
        $clientId = $this->uniqueClientId('mqtt5-takeover');

        $first = $this->openConnection();
        $this->assertSame(0, $this->connectClient($first, $clientId)['reasonCode']);

        $second = $this->openConnection();
        $this->assertSame(0, $this->connectClient($second, $clientId)['reasonCode']);

        $disconnect = Mqtt5Wire::decodeDisconnect($first->readPacket());

        $this->assertSame(0x8E, $disconnect['reasonCode']);

        $second->disconnect();
    }

    public function testBrokerDisconnectsOnInvalidTopicAlias(): void
    {
        $connection = $this->openConnection();
        $this->connectClient($connection, $this->uniqueClientId('mqtt5-invalid-alias'));

        $connection->send(Mqtt5Wire::publish($this->uniqueTopic('alias-invalid'), 'payload', properties: ['topicAlias' => 99]));

        $disconnect = Mqtt5Wire::decodeDisconnect($connection->readPacket());

        $this->assertSame(0x94, $disconnect['reasonCode']);
    }

    public function testBrokerDisconnectsOnUnsupportedAuthPacket(): void
    {
        $connection = $this->openConnection();
        $this->connectClient($connection, $this->uniqueClientId('mqtt5-auth-packet'));

        $connection->send(Mqtt5Wire::auth(0x18, ['authenticationMethod' => 'TEST']));

        $disconnect = Mqtt5Wire::decodeDisconnect($connection->readPacket());

        $this->assertSame(0x82, $disconnect['reasonCode']);
    }

    public function testBrokerDisconnectsOnMalformedPublishFlags(): void
    {
        $connection = $this->openConnection();
        $this->connectClient($connection, $this->uniqueClientId('mqtt5-malformed'));

        $connection->send(chr((Mqtt5Wire::PUBLISH << 4) | 0x06) . "\x00");

        $disconnect = Mqtt5Wire::decodeDisconnect($connection->readPacket());

        $this->assertSame(0x81, $disconnect['reasonCode']);
    }

    public function testBrokerPublishesWillMessageWhenClientDisconnectsAbruptly(): void
    {
        $topic = $this->uniqueTopic('will');

        $subscriber = $this->openConnection();
        $this->connectClient($subscriber, $this->uniqueClientId('mqtt5-will-subscriber'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));

        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $willClient = $this->openConnection();
        $connack    = $this->connectClient($willClient, $this->uniqueClientId('mqtt5-will-client'), [
            'will' => [
                'topic'      => $topic,
                'payload'    => 'goodbye',
                'qos'        => 0,
                'retain'     => false,
                'properties' => ['willDelayInterval' => 0],
            ],
        ]);

        $this->assertSame(0, $connack['reasonCode']);

        // Close the socket without sending a DISCONNECT packet to trigger the will.
        $willClient->close();

        $will = Mqtt5Wire::decodePublish($subscriber->readPacket(3.0));

        $this->assertSame($topic, $will['topic']);
        $this->assertSame('goodbye', $will['payload']);

        $subscriber->disconnect();
    }

    /**
     * @large
     */
    public function testBrokerDelaysWillMessageUntilTheWillDelayIntervalElapses(): void
    {
        $topic = $this->uniqueTopic('delayed-will');

        $subscriber = $this->openConnection();
        $this->connectClient($subscriber, $this->uniqueClientId('mqtt5-delayed-will-subscriber'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));

        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $willClient = $this->openConnection();
        $connack    = $this->connectClient($willClient, $this->uniqueClientId('mqtt5-delayed-will-client'), [
            'properties' => ['sessionExpiryInterval' => 60],
            'will'       => [
                'topic'      => $topic,
                'payload'    => 'delayed goodbye',
                'qos'        => 0,
                'retain'     => false,
                'properties' => ['willDelayInterval' => 2],
            ],
        ]);

        $this->assertSame(0, $connack['reasonCode']);

        $willClient->close();

        // The will must not be published immediately when a will delay is configured.
        $this->assertNull($subscriber->tryReadPacket(0.4));

        $will = Mqtt5Wire::decodePublish($subscriber->readPacket(5.0));

        $this->assertSame($topic, $will['topic']);
        $this->assertSame('delayed goodbye', $will['payload']);

        $subscriber->disconnect();
    }

    /**
     * @large
     */
    public function testBrokerCancelsDelayedWillOnReconnectAndDiscardsWillOnNormalDisconnect(): void
    {
        $topic = $this->uniqueTopic('will-lifecycle');

        $subscriber = $this->openConnection();
        $this->connectClient($subscriber, $this->uniqueClientId('mqtt5-will-lifecycle-subscriber'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));

        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $clientId   = $this->uniqueClientId('mqtt5-will-lifecycle-client');
        $willClient = $this->openConnection();
        $connack    = $this->connectClient($willClient, $clientId, [
            'properties' => ['sessionExpiryInterval' => 60],
            'will'       => [
                'topic'      => $topic,
                'payload'    => 'should not be published',
                'qos'        => 0,
                'retain'     => false,
                'properties' => ['willDelayInterval' => 2],
            ],
        ]);

        $this->assertSame(0, $connack['reasonCode']);

        $willClient->close();

        // Give the broker a moment to observe the dropped socket before reconnecting.
        usleep(100_000);

        // Reconnect the same client id before the will delay elapses, which cancels the delayed will.
        $reconnected = $this->openConnection();
        $this->connectClient($reconnected, $clientId, [
            'cleanStart' => false,
            'properties' => ['sessionExpiryInterval' => 60],
        ]);

        $this->assertNull($subscriber->tryReadPacket(2.5));

        // A normal DISCONNECT discards the will message even when one is configured.
        $reconnected->disconnect(0x00);

        $this->assertNull($subscriber->tryReadPacket(0.5));

        $subscriber->disconnect();
    }

    public function testBrokerAcceptsMessageExpiryPropertyAndForwardsIt(): void
    {
        $topic = $this->uniqueTopic('expiry');

        $subscriber = $this->openConnection();
        $this->connectClient($subscriber, $this->uniqueClientId('mqtt5-expiry-subscriber'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));

        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $publisher = $this->openConnection();
        $this->connectClient($publisher, $this->uniqueClientId('mqtt5-expiry-publisher'));
        $publisher->send(Mqtt5Wire::publish($topic, 'expiring', qos: 1, packetId: 5, properties: ['messageExpiryInterval' => 30]));

        $puback = Mqtt5Wire::decodeAck($publisher->readPacket());

        $this->assertSame(5, $puback['packetId']);
        $this->assertSame(0x00, $puback['reasonCode']);

        $incoming = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $incoming['topic']);
        $this->assertSame('expiring', $incoming['payload']);
        $this->assertArrayHasKey('messageExpiryInterval', $incoming['properties']);
        $this->assertGreaterThanOrEqual(1, $incoming['properties']['messageExpiryInterval']);
        $this->assertLessThanOrEqual(30, $incoming['properties']['messageExpiryInterval']);

        $publisher->disconnect();
        $subscriber->disconnect();
    }

    public function testBrokerRespondsToPingRequest(): void
    {
        $connection = $this->openConnection();
        $this->connectClient($connection, $this->uniqueClientId('mqtt5-ping'));

        $connection->send(Mqtt5Wire::pingreq());

        $this->assertSame(Mqtt5Wire::PINGRESP, Mqtt5Wire::parsePacket($connection->readPacket())['type']);

        $connection->disconnect();
    }

    private function openConnection(?int $port = null): BrokerConnection
    {
        $connection = new BrokerConnection($this->mqttBrokerHost, $port ?? $this->mqttBrokerPort);
        $connection->open();

        $this->connections[] = $connection;

        return $connection;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function connectClient(BrokerConnection $connection, string $clientId, array $options = []): array
    {
        $connection->send(Mqtt5Wire::connect(
            $clientId,
            cleanStart: $options['cleanStart'] ?? true,
            keepAlive: $options['keepAlive'] ?? 60,
            properties: $options['properties'] ?? [],
            will: $options['will'] ?? null,
            username: $options['username'] ?? null,
            password: $options['password'] ?? null,
        ));

        return Mqtt5Wire::decodeConnack($connection->readPacket());
    }
}
