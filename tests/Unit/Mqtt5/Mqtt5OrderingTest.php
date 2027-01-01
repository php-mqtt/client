<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UnsubscribeOptions;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests MQTT 5 retransmission restrictions, receive-order acknowledgements and packet identifier reuse.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5OrderingTest extends TestCase
{
    public function testActiveConnectionDoesNotResendPendingSubscribeUnsubscribeAndPubRelAfterResendTimeout(): void
    {
        $peer                     = new ScriptedPeer();
        $peer->autoAckPublish     = false;
        $peer->autoAckSubscribe   = false;
        $peer->autoAckUnsubscribe = false;

        $repository = new MemoryRepository();
        $clock      = new FakeClock(1_700_000_000.0);
        $client     = $this->createClient($peer, $repository, $clock);

        $client->connect((new ConnectionSettings())
            ->setKeepAliveInterval(1000)
            ->setResendTimeout(1)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $repository->upsertSubscription((new Subscription('stale/#', 0))->toRecord());

        $subscribeHandle   = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            'events/#',
            1,
            subscriptionIdentifier: 7
        )));
        $unsubscribeHandle = $client->unsubscribeWithOptions(new UnsubscribeOptions(['stale/#']));
        $publishHandle     = $client->publishWithOptions('events/qos2', 'payload', 2);

        $this->assertNotNull($subscribeHandle);
        $this->assertNotNull($unsubscribeHandle);
        $this->assertNotNull($publishHandle);

        $peer->sendPubRec($publishHandle->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $clock->advance(60.0);
        $client->loopOnce(0.0);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $this->assertFalse($subscribeHandle->isSettled());
        $this->assertFalse($unsubscribeHandle->isSettled());
        $this->assertFalse($publishHandle->isSettled());
        $this->assertSame(3, $repository->countPendingOutgoing());
        $this->assertTrue($client->isConnected());
    }

    public function testReconnectReplayPreservesOrderPacketIdsAndDuplicateFlagForMultiplePublishes(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)));

        $first  = $client->publishWithOptions('events/one', '1', 1);
        $second = $client->publishWithOptions('events/two', '2', 2);
        $third  = $client->publishWithOptions('events/three', '3', 1);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($third);

        $initial = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 1
        ));

        $this->assertCount(3, $initial);
        $this->assertSame(['events/one', 'events/two', 'events/three'], array_map(
            static fn ($packet): string => $packet->decoded['topic'],
            $initial
        ));
        $this->assertSame([$first->packetIdentifier, $second->packetIdentifier, $third->packetIdentifier], array_map(
            static fn ($packet): int => $packet->decoded['packetId'],
            $initial
        ));
        $this->assertSame([false, false, false], array_map(
            static fn ($packet): bool => $packet->decoded['dup'],
            $initial
        ));

        $peer->dropConnection();

        // A QoS 0 publish triggers the automatic reconnect without being replayed itself.
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());
        $this->assertTrue($client->isConnected());

        $replayed = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(3, $replayed);
        $this->assertSame(['events/one', 'events/two', 'events/three'], array_map(
            static fn ($packet): string => $packet->decoded['topic'],
            $replayed
        ));
        $this->assertSame(['1', '2', '3'], array_map(
            static fn ($packet): string => $packet->decoded['payload'],
            $replayed
        ));
        $this->assertSame([1, 2, 3], array_map(
            static fn ($packet): int => $packet->decoded['packetId'],
            $replayed
        ));
        $this->assertSame([true, true, true], array_map(
            static fn ($packet): bool => $packet->decoded['dup'],
            $replayed
        ));
    }

    public function testCoalescedInboundQoS1BurstSendsPubAckInReceiveOrder(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $deliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService
        ) use (&$deliveries): void {
            $deliveries[] = [$topic, $message, $qualityOfService];
        });

        $client->connect();

        $burst = Mqtt5Wire::publish('events/one', '1', qos: 1, packetId: 21)
            . Mqtt5Wire::publish('events/two', '2', qos: 1, packetId: 22)
            . Mqtt5Wire::publish('events/three', '3', qos: 1, packetId: 23);

        $peer->sendRaw($burst);
        $client->loopOnce(0.0);

        $this->assertSame([
            ['events/one', '1', 1],
            ['events/two', '2', 1],
            ['events/three', '3', 1],
        ], $deliveries);
        $this->assertSame([21, 22, 23], array_map(
            static fn ($packet): int => $packet->decoded['packetId'],
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK)
        ));
    }

    public function testCoalescedInboundQoS2BurstSendsPubRecInReceiveOrder(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);
        $client->connect();

        $burst = Mqtt5Wire::publish('events/one', '1', qos: 2, packetId: 31)
            . Mqtt5Wire::publish('events/two', '2', qos: 2, packetId: 32)
            . Mqtt5Wire::publish('events/three', '3', qos: 2, packetId: 33);

        $peer->sendRaw($burst);
        $client->loopOnce(0.0);

        $this->assertSame([31, 32, 33], array_map(
            static fn ($packet): int => $packet->decoded['packetId'],
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBREC)
        ));
        $this->assertSame(3, $repository->countPendingIncoming());
    }

    public function testSamePacketIdAfterPubAckIsTreatedAsNewPublicationRegardlessOfDupFlag(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $deliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService
        ) use (&$deliveries): void {
            $deliveries[] = [$topic, $message, $qualityOfService];
        });

        $client->connect();

        $peer->sendPublish('events/qos1', 'first', qos: 1, packetId: 5);
        $client->loopOnce(0.0);

        $peer->sendPublish('events/qos1', 'second', qos: 1, dup: false, packetId: 5);
        $client->loopOnce(0.0);

        $peer->sendPublish('events/qos1', 'third', qos: 1, dup: true, packetId: 5);
        $client->loopOnce(0.0);

        $this->assertSame([
            ['events/qos1', 'first', 1],
            ['events/qos1', 'second', 1],
            ['events/qos1', 'third', 1],
        ], $deliveries);
        $this->assertSame([5, 5, 5], array_map(
            static fn ($packet): int => $packet->decoded['packetId'],
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK)
        ));
        $this->assertTrue($client->isConnected());
    }

    public function testSamePacketIdAfterPubCompIsTreatedAsNewPublication(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $deliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message
        ) use (&$deliveries): void {
            $deliveries[] = [$topic, $message];
        });

        $client->connect();

        $peer->sendPublish('events/qos2', 'first', qos: 2, packetId: 9);
        $client->loopOnce(0.0);

        $this->assertSame([], $deliveries);
        $this->assertSame(1, $repository->countPendingIncoming());

        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $this->assertSame([['events/qos2', 'first']], $deliveries);
        $this->assertSame(0, $repository->countPendingIncoming());

        $peer->sendPublish('events/qos2', 'second', qos: 2, packetId: 9);
        $client->loopOnce(0.0);

        $this->assertSame([['events/qos2', 'first']], $deliveries);
        $this->assertSame(1, $repository->countPendingIncoming());

        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $this->assertSame([
            ['events/qos2', 'first'],
            ['events/qos2', 'second'],
        ], $deliveries);
        $this->assertSame(0, $repository->countPendingIncoming());

        $pubRecs = $peer->receivedPacketsOfType(Mqtt5Wire::PUBREC);
        $this->assertSame([9, 9], array_map(static fn ($packet): int => $packet->decoded['packetId'], $pubRecs));

        $pubComps = $peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP);
        $this->assertSame([9, 9], array_map(static fn ($packet): int => $packet->decoded['packetId'], $pubComps));
        $this->assertSame([
            ReasonCode::SUCCESS->value,
            ReasonCode::SUCCESS->value,
        ], array_map(static fn ($packet): int => $packet->decoded['reasonCode'], $pubComps));
    }

    private function createClient(
        ScriptedPeer $peer,
        ?MemoryRepository $repository = null,
        ?FakeClock $clock = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'ordering-client',
            repository: $repository ?? new MemoryRepository(),
            transport: new FakePeerTransport($peer),
            clock: $clock ?? new FakeClock(1_700_000_000.0)
        );
    }
}
