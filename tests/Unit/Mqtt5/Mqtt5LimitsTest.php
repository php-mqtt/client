<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Subscription;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;
use Tests\Helpers\RepositoryTestHelpers;

/**
 * Tests MQTT 5 flow control, packet-size limits, topic aliases and message expiry with a fake peer.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5LimitsTest extends TestCase
{
    use RepositoryTestHelpers;

    public function testQoS1PublishesAreLimitedByServerReceiveMaximumAndDrainInOrder(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 2];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $this->connectClient($client);

        $first  = $client->publishWithOptions('events/first', 'one', 1);
        $second = $client->publishWithOptions('events/second', 'two', 1);
        $third  = $client->publishWithOptions('events/third', 'three', 1);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($third);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(2, $publishes);

        // QoS 0 publishes do not consume receive maximum credits.
        $this->assertNull($client->publishWithOptions('events/qos0', 'fire and forget', 0));

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame(0, $publishes[2]->decoded['qos']);

        // Each acknowledgement releases one credit and drains the next queued publish in order.
        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $qos1Publishes = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->decoded['qos'] === 1
        ));

        $this->assertCount(3, $qos1Publishes);
        $this->assertSame(['events/first', 'events/second', 'events/third'], array_map(
            static fn ($packet): string => $packet->decoded['topic'],
            $qos1Publishes
        ));
        $this->assertSame([1, 2, 3], array_map(
            static fn ($packet): int => $packet->decoded['packetId'],
            $qos1Publishes
        ));
        $this->assertTrue($first->isSettled());
        $this->assertFalse($second->isSettled());
        $this->assertFalse($third->isSettled());

        $peer->sendPubAck($second->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($second->isSettled());
        $this->assertFalse($third->isSettled());

        $peer->sendPubAck($third->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($third->isSettled());
        $this->assertSame(4, count($peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)));
    }

    public function testQoS2CreditIsHeldUntilPubCompAndReleasedOnNegativePubRec(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 1];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $this->connectClient($client);

        $first  = $client->publishWithOptions('events/first', 'one', 2);
        $second = $client->publishWithOptions('events/second', 'two', 2);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        // PUBREC keeps the credit held until the QoS 2 flow completes.
        $peer->sendPubRec($first->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $this->assertFalse($second->isSettled());

        $peer->sendPubComp($first->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($first->isSettled());
        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        // A negative PUBREC is a terminal acknowledgement and releases the credit as well.
        $peer->sendPubRec($second->packetIdentifier, ReasonCode::NOT_AUTHORIZED->value);
        $client->loopOnce(0.0);

        $this->assertTrue($second->isSettled());
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $second->getResult()?->reasonCode);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));

        $third = $client->publishWithOptions('events/third', 'three', 1);
        $this->assertNotNull($third);
        $this->assertCount(3, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
    }

    public function testNegativePubAckReleasesCreditAndDrainsQueuedPublish(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 1];

        $client = $this->createClient($peer);
        $this->connectClient($client);

        $first  = $client->publishWithOptions('events/first', 'one', 1);
        $second = $client->publishWithOptions('events/second', 'two', 1);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $peer->sendPubAck($first->packetIdentifier, ReasonCode::NOT_AUTHORIZED->value);
        $client->loopOnce(0.0);

        $this->assertTrue($first->isSettled());
        $this->assertTrue($first->getResult()?->isError() ?? false);
        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $this->assertFalse($second->isSettled());
    }

    public function testNonPublishPacketsDoNotConsumeReceiveMaximumCredits(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 1];

        $clock  = new FakeClock(1_700_000_000.0);
        $client = $this->createClient($peer, null, $clock);

        $client->connect((new ConnectionSettings())
            ->setKeepAliveInterval(5)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $first = $client->publishWithOptions('events/first', 'one', 1);
        $this->assertNotNull($first);

        $clock->advance(5);
        $client->loopOnce(0.0);

        $this->assertContains(Mqtt5Wire::PINGREQ, $peer->receivedTypes());

        // An inbound QoS 1 publish triggers an outbound PUBACK, which must not consume a credit.
        $peer->sendPublish('inbound/topic', 'hello', qos: 1, packetId: 9);
        $client->loopOnce(0.0);

        $this->assertContains(Mqtt5Wire::PUBACK, $peer->receivedTypes());

        $second = $client->publishWithOptions('events/second', 'two', 1);
        $this->assertNotNull($second);

        $qos1Publishes = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->decoded['qos'] === 1
        ));

        $this->assertCount(1, $qos1Publishes);
        $this->assertSame('events/first', $qos1Publishes[0]->decoded['topic']);
    }

    public function testOutboundPacketSizeBoundaryIncludesFixedHeader(): void
    {
        $payload = str_repeat('x', 10);
        $raw     = Mqtt5Wire::publish('a/b', $payload);

        $peer = new ScriptedPeer();
        $peer->connackProperties = ['maximumPacketSize' => strlen($raw)];

        $client = $this->createClient($peer);
        $this->connectClient($client);

        $this->assertNull($client->publishWithOptions('a/b', $payload, 0));

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertCount(1, $publishes);
        $this->assertSame(strlen($raw), strlen($publishes[0]->raw));

        try {
            $client->publishWithOptions('a/b', $payload . 'x', 0);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
    }

    public function testQoS1PublishExceedingMaximumPacketSizeLeavesNoPendingState(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['maximumPacketSize' => 32];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $this->connectClient($client);

        try {
            $client->publishWithOptions('a/b', str_repeat('x', 100), 1);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException) {
            $this->assertSame(0, $repository->countPendingOutgoing());
            $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        }
    }

    public function testInboundPacketExceedingMaximumPacketSizeIsRejectedAtRemainingLength(): void
    {
        $peer = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client, new Mqtt5ConnectionOptions(cleanStart: true, maximumPacketSize: 100));

        $raw = Mqtt5Wire::publish('t', str_repeat('x', 300));

        // Only the fixed header with the complete remaining length is delivered; the body never arrives.
        $this->assertNotSame(0, ord($raw[1]) & 0x80);
        $peer->sendRaw(substr($raw, 0, 3));

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PACKET_TOO_LARGE->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    public function testInboundPacketExactlyAtMaximumPacketSizeIsAccepted(): void
    {
        $raw = Mqtt5Wire::publish('t', 'exact');

        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client, new Mqtt5ConnectionOptions(
            cleanStart: true,
            maximumPacketSize: strlen($raw)
        ));

        $received = [];
        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message
        ) use (&$received): void {
            $received[] = [$topic, $message];
        });

        $peer->sendRaw($raw);
        $client->loopOnce(0.0);

        $this->assertSame([['t', 'exact']], $received);
    }

    public function testInboundTopicAliasResolvesBeforeMatchingCallbacksAndQoS2Storage(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $this->connectClient($client, new Mqtt5ConnectionOptions(cleanStart: true, topicAliasMaximum: 4));

        $delivered = [];

        $this->seedSubscription($client, $repository, new Subscription('sensors/+', 2, static function (
            string $topic,
            string $message,
            bool $retained,
            array $wildcards
        ) use (&$delivered): void {
            $delivered[] = [$topic, $message, $wildcards];
        }));

        $peer->sendPublishWithAlias(1, 'sensors/temp', '21.5', qos: 1, packetId: 3);
        $client->loopOnce(0.0);

        $peer->sendPublish('', '22.0', qos: 1, packetId: 4, properties: ['topicAlias' => 1]);
        $client->loopOnce(0.0);

        $this->assertSame([
            ['sensors/temp', '21.5', ['temp']],
            ['sensors/temp', '22.0', ['temp']],
        ], $delivered);

        // QoS 2 PUBLISH packets with an empty topic resolve the alias before pending storage.
        $peer->sendPublish('', '23.0', qos: 2, packetId: 5, properties: ['topicAlias' => 1]);
        $client->loopOnce(0.0);

        $pending = $repository->getPendingIncoming(5);
        $this->assertInstanceOf(PendingIncomingPublish::class, $pending);
        $this->assertSame('sensors/temp', $pending->message->topic);

        $peer->sendPubRel(5);
        $client->loopOnce(0.0);

        $this->assertSame(['sensors/temp', '23.0', ['temp']], $delivered[2]);
        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREC));
    }

    public function testInboundTopicAliasOverNegotiatedMaximumIsAProtocolError(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client, new Mqtt5ConnectionOptions(cleanStart: true, topicAliasMaximum: 2));

        $peer->sendPublish('sensors/temp', '21.5', properties: ['topicAlias' => 3]);

        $this->expectException(ProtocolViolationException::class);
        $client->loopOnce(0.0);
    }

    public function testInboundUnknownTopicAliasIsAProtocolError(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client, new Mqtt5ConnectionOptions(cleanStart: true, topicAliasMaximum: 2));

        $peer->sendPublish('', '21.5', properties: ['topicAlias' => 1]);

        $this->expectException(ProtocolViolationException::class);
        $client->loopOnce(0.0);
    }

    public function testInboundTopicAliasAtNegotiatedMaximumIsAccepted(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client, new Mqtt5ConnectionOptions(cleanStart: true, topicAliasMaximum: 2));

        $delivered = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message
        ) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        });

        $peer->sendPublish('sensors/max-alias', '21.5', properties: ['topicAlias' => 2]);
        $client->loopOnce(0.0);

        $this->assertSame([['sensors/max-alias', '21.5']], $delivered);
        $this->assertTrue($client->isConnected());
    }

    public function testInboundTopicAliasWithoutNegotiatedMaximumIsRejected(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        // The default Mqtt5ConnectionOptions topic alias maximum is zero.
        $this->connectClient($client);

        $peer->sendPublish('sensors/no-alias', '21.5', properties: ['topicAlias' => 1]);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a topic alias protocol violation.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('topic alias', strtolower($e->getMessage()));
        }

        $this->assertFalse($client->isConnected());
    }

    public function testInboundTopicAliasWithExplicitZeroMaximumIsRejected(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client, new Mqtt5ConnectionOptions(cleanStart: true, topicAliasMaximum: 0));

        $peer->sendPublish('sensors/zero-alias', '21.5', properties: ['topicAlias' => 1]);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a topic alias protocol violation.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('topic alias', strtolower($e->getMessage()));
        }

        $this->assertFalse($client->isConnected());
    }

    public function testInboundZeroTopicAliasIsAProtocolError(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client, new Mqtt5ConnectionOptions(cleanStart: true, topicAliasMaximum: 2));

        $peer->sendRaw(Mqtt5Wire::publish('sensors/temp', '21.5', properties: ['topicAlias' => 0]));

        $this->expectException(ProtocolViolationException::class);
        $client->loopOnce(0.0);
    }

    public function testOutboundTopicAliasMustNotExceedNegotiatedMaximum(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 2];

        $client = $this->createClient($peer);
        $this->connectClient($client);

        $client->publishWithOptions('sensors/temp', '21.5', 0, false, new PublishOptions(topicAlias: 2));

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertCount(1, $publishes);
        $this->assertSame(2, $publishes[0]->decoded['properties']['topicAlias']);

        try {
            $client->publishWithOptions('sensors/temp', '22.0', 0, false, new PublishOptions(topicAlias: 3));
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('topic alias', $e->getMessage());
        }

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
    }

    public function testOutboundTopicAliasWithoutBrokerMaximumIsAProtocolError(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $this->connectClient($client);

        $this->expectException(ProtocolViolationException::class);
        $client->publishWithOptions('sensors/temp', '21.5', 0, false, new PublishOptions(topicAlias: 1));
    }

    public function testInboundTopicAliasesAreResetOnReconnect(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 2];

        $client = $this->createClient($peer);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(
                cleanStart: false,
                sessionExpiryInterval: 60,
                topicAliasMaximum: 2
            )));

        $peer->sendPublishWithAlias(1, 'sensors/temp', '21.5');
        $client->loopOnce(0.0);

        $peer->dropConnection();

        // Trigger an automatic reconnect with a QoS 0 publish.
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());

        // The alias mapping from the previous connection is gone, so an empty-topic publish is invalid.
        $peer->sendPublish('', '22.0', properties: ['topicAlias' => 1]);

        $this->expectException(ProtocolViolationException::class);
        $client->loopOnce(0.0);
    }

    public function testOutboundTopicAliasMaximumIsRenegotiatedOnReconnect(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 2];
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackProperties = ['topicAliasMaximum' => 0];
        });

        $client = $this->createClient($peer);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(
                cleanStart: false,
                sessionExpiryInterval: 60,
                topicAliasMaximum: 2
            )));

        $client->publishWithOptions('sensors/temp', '21.5', 0, false, new PublishOptions(topicAlias: 2));

        $peer->dropConnection();
        $client->publishWithOptions('events/trigger', 'go', 0);
        $this->assertSame(2, $peer->connectionCount());

        $this->expectException(ProtocolViolationException::class);
        $client->publishWithOptions('sensors/temp', '22.0', 0, false, new PublishOptions(topicAlias: 1));
    }

    public function testQueuedPublishExpiresWhileWaitingForCredit(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 1];

        $clock      = new FakeClock(1_700_000_000.0);
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository, $clock);

        $this->connectClient($client);

        $first = $client->publishWithOptions('events/first', 'one', 1);
        $second = $client->publishWithOptions(
            'events/second',
            'two',
            1,
            false,
            new PublishOptions(messageExpiryInterval: 5)
        );

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $clock->advance(5);
        $client->loopOnce(0.0);

        $this->assertTrue($second->isSettled());
        $this->assertTrue($second->getResult()?->isError() ?? false);
        $this->assertSame(ReasonCode::UNSPECIFIED_ERROR, $second->getResult()?->reasonCode);
        $this->assertSame(1, $repository->countPendingOutgoing());

        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($first->isSettled());
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testQueuedPublishSendsReducedRemainingMessageExpiry(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 1];

        $clock  = new FakeClock(1_700_000_000.0);
        $client = $this->createClient($peer, null, $clock);

        $this->connectClient($client);

        $first = $client->publishWithOptions('events/first', 'one', 1);
        $client->publishWithOptions(
            'events/second',
            'two',
            1,
            false,
            new PublishOptions(messageExpiryInterval: 10)
        );

        $this->assertNotNull($first);

        $clock->advance(4);
        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertCount(2, $publishes);
        $this->assertSame('events/second', $publishes[1]->decoded['topic']);
        $this->assertSame(6, $publishes[1]->decoded['properties']['messageExpiryInterval']);
    }

    public function testReconnectReplayPreservesPreviouslySentPublishesEvenAfterMessageExpiry(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $clock      = new FakeClock(1_700_000_000.0);
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository, $clock);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)));

        $first  = $client->publishWithOptions(
            'events/first',
            'one',
            1,
            false,
            new PublishOptions(messageExpiryInterval: 10)
        );
        $second = $client->publishWithOptions(
            'events/second',
            'two',
            1,
            false,
            new PublishOptions(messageExpiryInterval: 3)
        );

        $this->assertNotNull($first);
        $this->assertNotNull($second);

        $peer->dropConnection();
        $clock->advance(4);

        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());

        // Both PUBLISH packets were already sent and are unacknowledged; they MUST be resent
        // even though the second message's expiry deadline has passed in the meantime.
        $this->assertFalse($first->isSettled());
        $this->assertFalse($second->isSettled());

        $replayed = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(2, $replayed);
        $this->assertSame('events/first', $replayed[0]->decoded['topic']);
        $this->assertTrue($replayed[0]->decoded['dup']);
        $this->assertSame(6, $replayed[0]->decoded['properties']['messageExpiryInterval']);
        $this->assertSame('events/second', $replayed[1]->decoded['topic']);
        $this->assertTrue($replayed[1]->decoded['dup']);
        $this->assertSame(2, $repository->countPendingOutgoing());
    }

    public function testReconnectReplayRetransmitsSentQoS2PublishAfterMessageExpiryPassed(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $clock      = new FakeClock(1_700_000_000.0);
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository, $clock);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)));

        $handle = $client->publishWithOptions(
            'events/qos2',
            'payload',
            2,
            false,
            new PublishOptions(messageExpiryInterval: 1)
        );
        $this->assertNotNull($handle);

        $initial = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertCount(1, $initial);
        $packetId = $initial[0]->decoded['packetId'];

        $peer->dropConnection();
        $clock->advance(5);

        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());

        $replayed = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(1, $replayed);
        $this->assertSame('events/qos2', $replayed[0]->decoded['topic']);
        $this->assertSame($packetId, $replayed[0]->decoded['packetId']);
        $this->assertTrue($replayed[0]->decoded['dup']);
        $this->assertFalse($handle->isSettled());

        $pending = $repository->getPendingOutgoing($packetId);
        $this->assertNotNull($pending);
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testInboundQoS2PendingMessageExpiresBeforePubRelDelivery(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $clock      = new FakeClock(1_700_000_000.0);
        $client     = $this->createClient($peer, $repository, $clock);

        $this->connectClient($client);

        $delivered = [];

        $this->seedSubscription($client, $repository, new Subscription('events/#', 2, static function (
            string $topic,
            string $message
        ) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        }));

        $peer->sendPublish('events/expiring', 'payload', qos: 2, packetId: 9, properties: ['messageExpiryInterval' => 5]);
        $client->loopOnce(0.0);

        $this->assertSame([], $delivered);
        $this->assertSame(1, $repository->countPendingIncoming());

        $clock->advance(5);
        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $this->assertSame([], $delivered);
        $this->assertSame(0, $repository->countPendingIncoming());

        $pubcomps = $peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP);
        $this->assertCount(1, $pubcomps);
        $this->assertSame(ReasonCode::SUCCESS->value, $pubcomps[0]->decoded['reasonCode']);
    }

    public function testInboundQoS2PendingMessageIsDeliveredBeforeExpiry(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $clock      = new FakeClock(1_700_000_000.0);
        $client     = $this->createClient($peer, $repository, $clock);

        $this->connectClient($client);

        $delivered = [];

        $this->seedSubscription($client, $repository, new Subscription('events/#', 2, static function (
            string $topic,
            string $message
        ) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        }));

        $peer->sendPublish('events/expiring', 'payload', qos: 2, packetId: 9, properties: ['messageExpiryInterval' => 5]);
        $client->loopOnce(0.0);

        $clock->advance(4);
        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $this->assertSame([['events/expiring', 'payload']], $delivered);
        $this->assertSame(0, $repository->countPendingIncoming());
    }

    public function testIncompatibleInFlightPublishSurvivesUntilCompatibleReconnect(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $client = $this->createClient($peer);
        $settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(sessionExpiryInterval: 60));
        $client->connect($settings);
        $handle = $client->publishWithOptions('events', 'one', 2);

        $peer->connackSessionPresent = true;
        $peer->connackProperties = ['maximumQos' => 1];
        try {
            $client->connect($settings);
            $this->fail('The outstanding QoS 2 PUBLISH cannot be replayed at Maximum QoS 1.');
        } catch (ConnectingToBrokerFailedException $e) {
            $this->assertFalse($client->isConnected());
        }

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $this->assertFalse($handle->isSettled());

        $peer->connackProperties = [];
        $client->connect($settings);
        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $peer->sendPubRec($handle->packetIdentifier);
        $client->loopOnce(0.0);

        // Only PUBREL remains, so the new Maximum QoS no longer restricts replay.
        $peer->connackProperties = ['maximumQos' => 1];
        $client->connect($settings);
        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));
    }

    public function testQueuedPublishesRespectRenegotiatedCapabilities(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 1];
        $client = $this->createClient($peer);
        $settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(sessionExpiryInterval: 60));
        $client->connect($settings);

        $first = $client->publishWithOptions('first', 'one', 1);
        $highQos = $client->publishWithOptions('high', 'two', 2);
        $retained = $client->publishWithOptions('retained', 'three', 1, true);
        $last = $client->publishWithOptions('last', 'four', 1);

        $peer->connackSessionPresent = true;
        $peer->connackProperties = ['receiveMaximum' => 1, 'maximumQos' => 1, 'retainAvailable' => 0];
        $client->connect($settings);
        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertSame('last', $publishes[2]->decoded['topic']);
        $this->assertSame(ReasonCode::QOS_NOT_SUPPORTED, $highQos->getResult()->reasonCode);
        $this->assertSame(ReasonCode::RETAIN_NOT_SUPPORTED, $retained->getResult()->reasonCode);
        $peer->sendPubAck($last->packetIdentifier);
        $client->loopOnce(0.0);
        $this->assertTrue($last->isSettled());
    }

    public function testReconnectReplayRespectsReceiveMaximum(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->connackProperties = ['receiveMaximum' => 1];
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $client = $this->createClient($peer);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)));

        $first  = $client->publishWithOptions('events/first', 'one', 1);
        $second = $client->publishWithOptions('events/second', 'two', 1);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $peer->dropConnection();
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());

        $replayed = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(1, $replayed);
        $this->assertSame('events/first', $replayed[0]->decoded['topic']);
        $this->assertTrue($replayed[0]->decoded['dup']);

        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $secondReplay = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 2 && $packet->decoded['topic'] === 'events/second'
        ));

        $this->assertCount(1, $secondReplay);
        $this->assertFalse($secondReplay[0]->decoded['dup']);
        $this->assertFalse($second->isSettled());
    }

    public function testRepeatedAliasOnlyPublishesPreserveEstablishedTopicMapping(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $this->connectClient($client);

        $alias = new PublishOptions(topicAlias: 1);

        $client->publishWithOptions('events/alias', 'one', 0, false, $alias);
        $client->publishWithOptions('', 'two', 0, false, $alias);
        $client->publishWithOptions('', 'three', 0, false, $alias);

        $handle = $client->publishWithOptions('', 'four', 1, false, $alias);
        $this->assertNotNull($handle);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(4, $publishes);
        $this->assertSame(
            ['events/alias', '', '', ''],
            array_map(static fn ($packet): string => $packet->decoded['topic'], $publishes)
        );
        $this->assertSame(
            [null, 'events/alias', 'events/alias', 'events/alias'],
            array_map(static fn ($packet): ?string => $packet->decoded['resolvedTopic'] ?? null, $publishes)
        );

        $pending = $repository->getPendingOutgoing($handle->packetIdentifier);

        $this->assertInstanceOf(PendingPublish::class, $pending);
        $this->assertSame('events/alias', $pending->topicName);
    }

    public function testQueuedAliasOnlyPublishPreservesTopicAfterEarlierAliasOnlySend(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['receiveMaximum' => 2, 'topicAliasMaximum' => 5];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $this->connectClient($client);

        $alias  = new PublishOptions(topicAlias: 1);
        $first  = $client->publishWithOptions('events/alias', 'one', 1, false, $alias);
        $second = $client->publishWithOptions('', 'two', 1, false, $alias);
        $third  = $client->publishWithOptions('', 'three', 2, false, $alias);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($third);

        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $pending = $repository->getPendingOutgoing($third->packetIdentifier);

        $this->assertInstanceOf(PendingPublish::class, $pending);
        $this->assertSame('events/alias', $pending->topicName);

        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame('events/alias', $publishes[2]->decoded['topic']);
        $this->assertSame(1, $publishes[2]->decoded['properties']['topicAlias']);
        $this->assertSame('events/alias', $peer->resolveClientTopicAlias(1));
    }

    public function testReconnectReplayReestablishesTopicAliasMappingForRepeatedAliasOnlyPublishes(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['receiveMaximum' => 5, 'topicAliasMaximum' => 2];
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $client = $this->createClient($peer);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)));

        $alias = new PublishOptions(topicAlias: 1);

        $first  = $client->publishWithOptions('events/alias', 'one', 1, false, $alias);
        $second = $client->publishWithOptions('', 'two', 1, false, $alias);
        $third  = $client->publishWithOptions('', 'three', 2, false, $alias);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($third);

        $peer->dropConnection();
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());

        $replayedAliasPublishes = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 2
                && ($packet->decoded['properties']['topicAlias'] ?? null) === 1
        ));

        $this->assertCount(3, $replayedAliasPublishes);
        $this->assertSame(
            ['events/alias', 'events/alias', 'events/alias'],
            array_map(static fn ($packet): string => $packet->decoded['topic'], $replayedAliasPublishes)
        );
        $this->assertSame(
            ['one', 'two', 'three'],
            array_map(static fn ($packet): string => $packet->decoded['payload'], $replayedAliasPublishes)
        );
        $this->assertSame('events/alias', $peer->resolveClientTopicAlias(1));

        // The replayed full-topic publish re-establishes the mapping for alias-only publishes.
        $client->publishWithOptions('', 'four', 0, false, $alias);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $last      = $publishes[count($publishes) - 1];

        $this->assertSame(2, $last->connectionIndex);
        $this->assertSame('', $last->decoded['topic']);
        $this->assertSame('events/alias', $last->decoded['resolvedTopic'] ?? null);
    }

    public function testAliasOnlyPublishWithoutEstablishedAliasIsRejectedEvenAfterReconnect(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $client = $this->createClient($peer);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)));

        $alias = new PublishOptions(topicAlias: 1);

        try {
            $client->publishWithOptions('', 'unmapped', 0, false, $alias);
            $this->fail('Expected a protocol violation exception for an unmapped topic alias.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('has not been established', $e->getMessage());
        }

        $client->publishWithOptions('events/alias', 'one', 0, false, $alias);
        $client->publishWithOptions('', 'two', 0, false, $alias);

        $peer->dropConnection();
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());

        $publishedBeforeReconnect = count($peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        try {
            $client->publishWithOptions('', 'unmapped', 0, false, $alias);
            $this->fail('Expected a protocol violation exception for a connection-scoped topic alias.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('has not been established', $e->getMessage());
        }

        $this->assertCount($publishedBeforeReconnect, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
    }

    private function createClient(
        ScriptedPeer $peer,
        ?MemoryRepository $repository = null,
        ?FakeClock $clock = null,
    ): Mqtt5Client
    {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'limits-client',
            repository: $repository ?? new MemoryRepository(),
            transport: new FakePeerTransport($peer),
            clock: $clock ?? new FakeClock(1_700_000_000.0)
        );
    }

    private function connectClient(Mqtt5Client $client, ?Mqtt5ConnectionOptions $options = null): void
    {
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            $options ?? new Mqtt5ConnectionOptions(cleanStart: true)
        ));
    }
}
