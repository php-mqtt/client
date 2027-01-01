<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;
use Tests\Helpers\RepositoryTestHelpers;

/**
 * Tests MQTT 5 durable repository integration: declarative subscribe reconciliation, session present
 * handling and reconstructed client instances sharing one repository/session namespace.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5DurableRepositoryTest extends TestCase
{
    use RepositoryTestHelpers;

    private function createClient(ScriptedPeer $peer, MemoryRepository $repository, ?FakeClock $clock = null, string $clientId = 'durable-mqtt5-client'): Mqtt5Client
    {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            repository: $repository,
            transport: new FakePeerTransport($peer),
            clock: $clock ?? new FakeClock(1_700_000_000.0)
        );
    }

    private function settings(): ConnectionSettings
    {
        return (new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)
        );
    }

    public function testReconstructedClientReplaysPendingOutgoingAndDeliversPendingIncomingAfterSubscribe(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $clock                = new FakeClock(1_700_000_000.0);
        $repository           = new MemoryRepository();

        $client1 = $this->createClient($peer, $repository, $clock);
        $client1->connect($this->settings());

        $client1->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/#', 1)));
        $client1->loopOnce(0.0);

        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());

        $qos1Handle = $client1->publishWithOptions('events/out1', 'one', QualityOfService::AT_LEAST_ONCE);
        $qos2Handle = $client1->publishWithOptions('events/out2', 'two', QualityOfService::EXACTLY_ONCE);

        $this->assertNotNull($qos1Handle);
        $this->assertNotNull($qos2Handle);

        $peer->sendPubRec($qos2Handle->packetIdentifier);
        $client1->loopOnce(0.0);

        $qos2Record = $repository->getPendingOutgoing($qos2Handle->packetIdentifier);
        $this->assertNotNull($qos2Record);

        // Incoming QoS 2 PUBLISH, then a duplicate with different payload which must not replace state.
        $peer->sendPublish('events/a', 'hello', qos: 2, packetId: 9);
        $client1->loopOnce(0.0);

        $peer->sendPublish('events/a', 'changed', qos: 2, dup: true, packetId: 9);
        $client1->loopOnce(0.0);

        $pendingIncoming = $repository->getPendingIncoming(9);
        $this->assertInstanceOf(PendingIncomingPublish::class, $pendingIncoming);
        $this->assertSame('hello', $pendingIncoming->message->payload);
        $this->assertSame(1, $repository->countPendingIncoming());

        // Reconstruct the client process over the same repository/session namespace.
        $peer->connackSessionPresent = true;

        $client2 = $this->createClient($peer, $repository, $clock);
        $client2->connect($this->settings());

        $connection2Packets = array_values(array_filter(
            $peer->receivedPackets(),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));

        $types = array_map(static fn ($packet): int => $packet->decoded['type'], $connection2Packets);
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::PUBREL, Mqtt5Wire::PUBLISH], $types);

        $replayedPublish = $connection2Packets[2]->decoded;
        $this->assertSame('events/out1', $replayedPublish['topic']);
        $this->assertTrue($replayedPublish['dup']);
        $this->assertSame(1, $repository->countPendingIncoming());

        // Bind the callback via declarative subscribe() after connect and before loop()/PUBREL delivery.
        $delivered = [];
        $callback  = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        };

        $client2->subscribe('events/#', $callback, 1);

        $subscribePacketsAfterBinding = array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE),
            static fn ($packet): bool => $packet->connectionIndex === 2
        );
        $this->assertSame([], array_values($subscribePacketsAfterBinding));

        $peer->sendPubRel(9);
        $client2->loopOnce(0.0);

        $this->assertSame([['events/a', 'hello']], $delivered);
        $this->assertSame(0, $repository->countPendingIncoming());

        $pubComps = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));
        $this->assertCount(1, $pubComps);
        $this->assertSame(9, $pubComps[0]->decoded['packetId']);
        $this->assertSame(ReasonCode::SUCCESS->value, $pubComps[0]->decoded['reasonCode']);

        $pendingRecords = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof PendingPublish
        ));
        $this->assertCount(2, $pendingRecords);
    }

    public function testSessionPresentZeroDiscardsWireStateAndReconcilesAutoResubscribeWithSubscribe(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = false;
        $peer->autoAckSubscribe      = false;

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            5,
            new ReceivedMessage('events/stale', 'stale', QualityOfService::EXACTLY_ONCE, false, false, 5),
            null,
            [new SubscriptionRecord('events/#', 1)],
            new \DateTimeImmutable('@1700000000')
        ));
        $repository->createPendingPublish('events/pending', 'old', QualityOfService::AT_LEAST_ONCE, false);

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings());

        $this->assertSame(0, $repository->countPendingIncoming());

        $pending = $repository->getPendingOutgoingMessages();
        $this->assertCount(1, $pending);
        $this->assertInstanceOf(PendingSubscribe::class, $pending[0]);
        $this->assertSame(1, $pending[0]->messageId);
        $this->assertSame('events/#', $pending[0]->subscriptions[0]->topicFilter);

        $subscribes = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);
        $this->assertCount(1, $subscribes);

        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        }, 1);

        // The automatic re-subscribe is an equivalent pending SUBSCRIBE: no duplicate packet.
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));

        $peer->sendSubAck($pending[0]->messageId, [ReasonCode::GRANTED_QOS_1->value]);
        $client->loopOnce(0.0);

        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertCount(1, $this->subscriptionsMatching($repository, 'events/a'));

        $peer->sendPublish('events/a', 'new', qos: 0);
        $client->loopOnce(0.0);

        $this->assertSame([['events/a', 'new']], $delivered);
    }

    public function testSubscribeWithOptionsReconcilesMixedFiltersAndReturnsNullWhenNothingNeedsWireTraffic(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe      = false;

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('sync/#', 1));
        $repository->upsertSubscription(new SubscriptionRecord('changed/#', 0));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings());

        $oldDeliveries = [];
        $oldCallback   = static function (string $topic, string $message) use (&$oldDeliveries): void {
            $oldDeliveries[] = ['old', $topic, $message];
        };
        $this->bindSubscriptionCallback($client, 'changed/#', $oldCallback);

        $delivered    = [];
        $selected     = [];
        $makeCallback = static function (string $name) use (&$delivered, &$selected): \Closure {
            return static function (string $topic, string $message) use (&$delivered, &$selected, $name): void {
                $selected[]  = $name;
                $delivered[] = [$name, $topic, $message];
            };
        };

        $ackResults = [];
        $handle     = $client->subscribeWithOptions(new SubscribeOptions([
            new SubscriptionOptions('sync/#', 1, callback: $makeCallback('sync')),
            new SubscriptionOptions('changed/#', 1, callback: $makeCallback('changed')),
            new SubscriptionOptions('new/#', 1, callback: $makeCallback('new')),
        ]), static function ($result) use (&$ackResults): void {
            $ackResults[] = $result;
        });

        $this->assertNotNull($handle);
        $this->assertSame(0, count($ackResults));

        $subscribes = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);
        $this->assertCount(1, $subscribes);
        $this->assertSame(
            ['changed/#', 'new/#'],
            array_map(static fn (array $entry): string => $entry['filter'], $subscribes[0]->decoded['subscriptions'])
        );

        // Before SUBACK a publish to the changed filter still uses the prior working callback.
        $peer->sendPublish('changed/a', 'early', qos: 0);
        $client->loopOnce(0.0);
        $this->assertSame([['old', 'changed/a', 'early']], $oldDeliveries);

        $peer->sendSubAck($subscribes[0]->decoded['packetId'], [
            ReasonCode::GRANTED_QOS_1->value,
            ReasonCode::NOT_AUTHORIZED->value,
        ]);
        $client->loopOnce(0.0);

        $this->assertCount(1, $ackResults);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $ackResults[0]->reasonCode);
        $this->assertCount(2, $ackResults[0]->filterResults);
        $this->assertSame('changed/#', $ackResults[0]->filterResults[0]->topicFilter);
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $ackResults[0]->filterResults[0]->reasonCode);
        $this->assertSame('new/#', $ackResults[0]->filterResults[1]->topicFilter);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $ackResults[0]->filterResults[1]->reasonCode);

        $this->assertCount(1, $this->subscriptionsMatching($repository, 'changed/a'));
        $this->assertSame(1, $this->subscriptionsMatching($repository, 'changed/a')[0]->qualityOfService);
        $this->assertSame([], $this->subscriptionsMatching($repository, 'new/a'));

        $oldDeliveries = [];
        $peer->sendPublish('sync/a', 'sync', qos: 0);
        $peer->sendPublish('changed/a', 'changed', qos: 0);
        $peer->sendPublish('new/a', 'rejected', qos: 0);
        $client->loopOnce(0.0);

        $this->assertSame([
            ['sync', 'sync/a', 'sync'],
            ['changed', 'changed/a', 'changed'],
        ], $delivered);
        $this->assertSame([], $oldDeliveries);

        // Nothing left to reconcile: no handle, no onAcknowledged invocation, no SUBSCRIBE packet.
        $noopInvoked = false;
        $noopHandle  = $client->subscribeWithOptions(
            SubscribeOptions::single(new SubscriptionOptions('sync/#', 1, callback: $makeCallback('sync-again'))),
            static function () use (&$noopInvoked): void {
                $noopInvoked = true;
            }
        );

        $this->assertNull($noopHandle);
        $this->assertFalse($noopInvoked);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
    }

    public function testChangedOptionsSubAckRejectionKeepsPriorRecordAndNullCallbackClearsBinding(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe      = false;

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings());

        $oldDeliveries = [];
        $newDeliveries = [];
        $oldCallback   = static function (string $topic, string $message) use (&$oldDeliveries): void {
            $oldDeliveries[] = [$topic, $message];
        };
        $newCallback   = static function (string $topic, string $message) use (&$newDeliveries): void {
            $newDeliveries[] = [$topic, $message];
        };
        $this->bindSubscriptionCallback($client, 'events/#', $oldCallback);

        $handle = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            'events/#',
            2,
            callback: $newCallback
        )));

        $this->assertNotNull($handle);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));

        // Repeating the changed subscribe while pending must not bind the new callback early
        // or send a duplicate wire request.
        $repeated = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            'events/#',
            2,
            callback: $newCallback
        )));
        $this->assertNull($repeated);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));

        // Prior working callback is retained until SUBACK accepts the changed request.
        $peer->sendPublish('events/a', 'before', qos: 0);
        $client->loopOnce(0.0);
        $this->assertSame([['events/a', 'before']], $oldDeliveries);
        $this->assertSame([], $newDeliveries);

        $peer->sendSubAck($handle->packetIdentifier, [ReasonCode::NOT_AUTHORIZED->value]);
        $client->loopOnce(0.0);

        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $handle->getResult()?->reasonCode);
        $active = $this->subscriptionsMatching($repository, 'events/a');
        $this->assertCount(1, $active);
        $this->assertSame(1, $active[0]->qualityOfService);

        $peer->sendPublish('events/a', 'after', qos: 0);
        $client->loopOnce(0.0);
        $this->assertSame([['events/a', 'before'], ['events/a', 'after']], $oldDeliveries);
        $this->assertSame([], $newDeliveries);

        // subscribe(..., null) clears the callback binding without wire traffic on a verified matching record.
        $subscribesBefore = count($peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
        $client->subscribe('events/#', null, 1);
        $this->assertCount($subscribesBefore, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));

        $peer->sendPublish('events/a', 'silent', qos: 0);
        $client->loopOnce(0.0);
        $this->assertSame([['events/a', 'before'], ['events/a', 'after']], $oldDeliveries);
    }

    public function testExpiredLocalSessionDiscardsWireStateAndForcesCleanStartWithResubscribe(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $clock                = new FakeClock(1_700_000_000.0);
        $repository           = new MemoryRepository();

        $client1 = $this->createClient($peer, $repository, $clock);
        $client1->connect($this->settings());

        $client1->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/#', 1)));
        $client1->loopOnce(0.0);

        $repository->createPendingPublish('events/pending', 'old', QualityOfService::AT_LEAST_ONCE, false);
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            7,
            new ReceivedMessage('events/stale', 'stale', QualityOfService::EXACTLY_ONCE, false, false, 7),
            null,
            [new SubscriptionRecord('events/#', 1)],
            new \DateTimeImmutable('@1700000000')
        ));

        $this->assertSame(1, $repository->countPendingIncoming());
        $this->assertGreaterThanOrEqual(1, $repository->countPendingOutgoing());

        // Disconnect cleanly (session expiry starts when the network connection ends), then
        // advance past the negotiated 60 second session expiry and reconstruct the client process.
        $client1->disconnectWithOptions();
        $clock->advance(61.0);
        $peer->connackSessionPresent = false;

        $client2 = $this->createClient($peer, $repository, $clock);
        $client2->connect($this->settings());

        $connects = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT);
        $this->assertCount(2, $connects);
        $this->assertTrue($connects[1]->decoded['cleanStart']);

        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame([], array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof PendingPublish
        )));

        $connection2Subscribes = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));
        $this->assertCount(1, $connection2Subscribes);
        $this->assertSame('events/#', $connection2Subscribes[0]->decoded['subscriptions'][0]['filter']);

        $metadata = $repository->getSessionMetadata();
        $this->assertNotNull($metadata);
        $this->assertSame(60, $metadata->sessionExpiryInterval);
        $this->assertNull($metadata->sessionExpiresAt);

        $client2->disconnectWithOptions();
        $metadataAfterDisconnect = $repository->getSessionMetadata();
        $this->assertNotNull($metadataAfterDisconnect?->sessionExpiresAt);
        $this->assertGreaterThan($clock->now(), (float) $metadataAfterDisconnect->sessionExpiresAt->format('U.u'));
    }

    public function testConnectedSessionDoesNotExpireWhileConnectionRemainsLive(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->autoAckPublish        = false;
        $peer->connackSessionPresent = false;

        $clock      = new FakeClock(1_700_000_000.0);
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository, $clock);

        $client->connect($this->settings());

        $handle = $client->publishWithOptions('events/live', 'payload', QualityOfService::AT_LEAST_ONCE);
        $this->assertNotNull($handle);
        $this->assertFalse($handle->isSettled());

        // While the connection remained live, the negotiated expiry interval has not started.
        $clock->advance(61.0);
        $peer->connackSessionPresent = true;
        $client->connect($this->settings());

        $connects = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT);
        $this->assertCount(2, $connects);
        $this->assertFalse($connects[1]->decoded['cleanStart']);
        $this->assertFalse($handle->isSettled());
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testReplayOrdersPendingRecordsBySequenceAfterPubRelPendingRecords(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;

        $repository = new MemoryRepository();
        $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $repository->createPendingPublish('events/out', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $client = $this->createClient($peer, $repository);
        $peer->clearReceivedPackets();
        $client->connect($this->settings());

        $this->assertSame(
            [Mqtt5Wire::CONNECT, Mqtt5Wire::SUBSCRIBE, Mqtt5Wire::PUBLISH],
            $peer->receivedTypes()
        );
    }

    public function testReplaySendsPubRelPendingRecordsBeforeEarlierSequenceRecords(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;

        $repository = new MemoryRepository();
        $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $publish = $repository->createPendingPublish('events/q2', 'payload', QualityOfService::EXACTLY_ONCE, false);
        $time    = new \DateTimeImmutable('@1700000000');
        $repository->recordOutgoingTransmission($publish->messageId, $time);
        $repository->markOutgoingPublishReceived($publish->messageId, $time);

        $client = $this->createClient($peer, $repository);
        $peer->clearReceivedPackets();
        $client->connect($this->settings());

        $this->assertSame(
            [Mqtt5Wire::CONNECT, Mqtt5Wire::PUBREL, Mqtt5Wire::SUBSCRIBE],
            $peer->receivedTypes()
        );
    }

    public function testOversizedInFlightReplayAbortsAndKeepsPendingRecord(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->connackProperties     = ['maximumPacketSize' => 32];

        $repository = new MemoryRepository();
        $publish    = $repository->createPendingPublish('events/big', str_repeat('x', 100), QualityOfService::AT_LEAST_ONCE, false);
        $repository->recordOutgoingTransmission($publish->messageId, new \DateTimeImmutable('@1700000000'));

        $client = $this->createClient($peer, $repository);

        try {
            $client->connect($this->settings());
            $this->fail('Expected replay to abort for an oversized already-transmitted publish.');
        } catch (ConnectingToBrokerFailedException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertInstanceOf(PendingPublish::class, $repository->getPendingOutgoing($publish->messageId));
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testAbruptProcessRestartDoesNotForceCleanStartBeforeRecordedDisconnectExpiry(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->autoAckPublish        = false;
        $peer->connackSessionPresent = false;
        $clock                       = new FakeClock(1_700_000_000.0);
        $repository                  = new MemoryRepository();

        $client1 = $this->createClient($peer, $repository, $clock);
        $client1->connect($this->settings());
        $client1->publishWithOptions('events/pending', 'old', QualityOfService::AT_LEAST_ONCE);

        $this->assertSame(1, $repository->countPendingOutgoing());

        // Simulate a crash without disconnect. The crash time is unknown; the CONNACK time
        // must not start the session-expiry interval. The broker remains authoritative:
        // with Session Present=1 the existing session and pending publish are resumed.
        $clock->advance(120.0);
        $peer->connackSessionPresent = true;

        $client2 = $this->createClient($peer, $repository, $clock);
        $client2->connect($this->settings());

        $connects = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT);
        $this->assertCount(2, $connects);
        $this->assertFalse($connects[1]->decoded['cleanStart']);
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testReplaySendsAllPubRelPendingRecordsBeforeSequenceOrderedRecordsAtReceiveMaximumOne(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->connackProperties     = ['receiveMaximum' => 1];

        $repository = new MemoryRepository();
        $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $time     = new \DateTimeImmutable('@1700000000');
        $publish1 = $repository->createPendingPublish('events/q2a', 'one', QualityOfService::EXACTLY_ONCE, false);
        $publish2 = $repository->createPendingPublish('events/q2b', 'two', QualityOfService::EXACTLY_ONCE, false);
        $queued   = $repository->createPendingPublish('events/q1', 'three', QualityOfService::AT_LEAST_ONCE, false);

        foreach ([$publish1, $publish2] as $publish) {
            $repository->recordOutgoingTransmission($publish->messageId, $time);
            $repository->markOutgoingPublishReceived($publish->messageId, $time);
        }

        $client = $this->createClient($peer, $repository);
        $peer->clearReceivedPackets();
        $client->connect($this->settings());

        $this->assertSame(
            [Mqtt5Wire::CONNECT, Mqtt5Wire::PUBREL, Mqtt5Wire::PUBREL, Mqtt5Wire::SUBSCRIBE, Mqtt5Wire::PUBLISH],
            $peer->receivedTypes()
        );

        $pubRelIds = array_map(
            static fn ($packet): int => $packet->decoded['packetId'],
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL)
        );
        $this->assertSame([$publish1->messageId, $publish2->messageId], $pubRelIds);
        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertSame($queued->messageId, $publishes[0]->decoded['packetId']);
    }

    public function testFreshRestartDuringSessionLossKeepsSubscriptionReplacedByNewerPendingSubscribe(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
        $repository->createPendingUnsubscribe(['events/#']);
        $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);

        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = false;

        $client = $this->createClient($peer, $repository);
        $peer->clearReceivedPackets();
        $client->connect($this->settings());

        $this->assertSame(1, $repository->countSubscriptions());
        $pending = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof PendingSubscribe
        ));
        $this->assertCount(1, $pending);
        $this->assertSame('events/#', $pending[0]->subscriptions[0]->topicFilter);

        // Also cover a newer subscription that was already acknowledged before the restart.
        $repository2 = new MemoryRepository();
        $repository2->upsertSubscription(new SubscriptionRecord('events/#', 1));
        $repository2->createPendingUnsubscribe(['events/#']);
        $newerSubscribe = $repository2->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $repository2->completeSubscribe($newerSubscribe->messageId, [new SubscriptionRecord('events/#', 1)]);

        $client2 = $this->createClient($peer, $repository2);
        $peer->clearReceivedPackets();
        $client2->connect($this->settings());

        $this->assertSame(1, $repository2->countSubscriptions());
        $pending2 = array_values(array_filter(
            $repository2->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof PendingSubscribe
        ));
        $this->assertCount(1, $pending2);
        $this->assertSame('events/#', $pending2[0]->subscriptions[0]->topicFilter);
    }

    public function testRejectedResubscribeAfterUnsubAckRequiresWireSubscribeAgain(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe      = false;

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings());

        $callback = static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        };

        $client->subscribe('events/#', $callback, 1);
        $client->unsubscribe('events/#');
        $client->subscribe('events/#', $callback, 1);

        $pendingSubscribe   = null;
        $pendingUnsubscribe = null;
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingSubscribe) {
                $pendingSubscribe = $pending;
            } elseif ($pending instanceof PendingUnsubscribe) {
                $pendingUnsubscribe = $pending;
            }
        }
        $this->assertNotNull($pendingSubscribe);
        $this->assertNotNull($pendingUnsubscribe);

        $peer->sendUnsubAck($pendingUnsubscribe->messageId, [ReasonCode::SUCCESS->value]);
        $client->loopOnce(0.0);

        $peer->sendSubAck($pendingSubscribe->messageId, [ReasonCode::NOT_AUTHORIZED->value]);
        $client->loopOnce(0.0);
        $this->assertSame(0, $repository->countSubscriptions());

        $before = count($peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
        $client->subscribe('events/#', $callback, 1);
        $this->assertSame($before + 1, count($peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE)));
    }

    public function testOlderAcceptedSubAckAfterUnsubAckDoesNotClearProvisionalState(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe      = false;

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings());

        $callback = static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        };

        // S1 (QoS 2), U (unsubscribe), S2 (QoS 1 back to the active QoS).
        $client->subscribe('events/#', $callback, 2);
        $client->unsubscribe('events/#');
        $client->subscribe('events/#', $callback, 1);

        $pendingSubscribes  = [];
        $pendingUnsubscribe = null;
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingSubscribe) {
                $pendingSubscribes[] = $pending;
            } elseif ($pending instanceof PendingUnsubscribe) {
                $pendingUnsubscribe = $pending;
            }
        }
        $this->assertCount(2, $pendingSubscribes);
        $this->assertNotNull($pendingUnsubscribe);

        $peer->sendUnsubAck($pendingUnsubscribe->messageId, [ReasonCode::SUCCESS->value]);
        $client->loopOnce(0.0);
        $this->assertTrue($repository->isSubscriptionProvisional('events/#'));

        $peer->sendSubAck($pendingSubscribes[0]->messageId, [ReasonCode::GRANTED_QOS_2->value]);
        $client->loopOnce(0.0);
        $this->assertTrue($repository->isSubscriptionProvisional('events/#'));

        $peer->sendSubAck($pendingSubscribes[1]->messageId, [ReasonCode::NOT_AUTHORIZED->value]);
        $client->loopOnce(0.0);
        $this->assertSame(0, $repository->countSubscriptions());
    }

    public function testProvisionalSubscriptionAfterRestartIsRemovedWhenReplacementSubAckIsRejected(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe      = false;

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $client1 = $this->createClient($peer, $repository);
        $client1->connect($this->settings());

        $callback = static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        };

        $client1->subscribe('events/#', $callback, 1);
        $client1->unsubscribe('events/#');
        $client1->subscribe('events/#', $callback, 1);

        $pendingSubscribe   = null;
        $pendingUnsubscribe = null;
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingSubscribe) {
                $pendingSubscribe = $pending;
            } elseif ($pending instanceof PendingUnsubscribe) {
                $pendingUnsubscribe = $pending;
            }
        }
        $this->assertNotNull($pendingSubscribe);
        $this->assertNotNull($pendingUnsubscribe);

        $peer->sendUnsubAck($pendingUnsubscribe->messageId, [ReasonCode::SUCCESS->value]);
        $client1->loopOnce(0.0);

        $this->assertTrue($repository->isSubscriptionProvisional('events/#'));

        // Reconstruct the client over the same repository; Session Present 1 must not
        // turn the provisional record into verified state.
        $client2 = $this->createClient($peer, $repository);
        $client2->connect($this->settings());

        $peer->sendSubAck($pendingSubscribe->messageId, [ReasonCode::NOT_AUTHORIZED->value]);
        $client2->loopOnce(0.0);

        $this->assertSame(0, $repository->countSubscriptions());

        $before = count($peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
        $client2->subscribe('events/#', $callback, 1);
        $this->assertSame($before + 1, count($peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE)));
    }

    public function testReconstructedEmptyUnexpiredSessionAcceptsSessionPresent(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = false;

        $clock      = new FakeClock(1_700_000_000.0);
        $repository = new MemoryRepository();

        $client1 = $this->createClient($peer, $repository, $clock);
        $client1->connect($this->settings());
        $client1->disconnect();

        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countPendingIncoming());

        $peer->connackSessionPresent = true;

        $client2 = $this->createClient($peer, $repository, $clock);
        $client2->connect($this->settings());

        $this->assertTrue($client2->isConnected());
        $this->assertSame(2, $peer->connectionCount());
    }

    public function testLateOlderSubAckAfterRestartDoesNotClearNewerCallback(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe      = false;

        $repository = new MemoryRepository();
        $older      = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $newer      = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 2)]);
        $repository->completeSubscribe($newer->messageId, [new SubscriptionRecord('events/#', 2)]);

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings());

        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        }, 2);

        // The older pending request was replayed after restart; its late SUBACK must not
        // replace the active QoS 2 subscription or clear the callback bound by subscribe().
        $peer->sendSubAck($older->messageId, [1]);
        $client->loopOnce(0.0);

        $active = $this->subscriptionsMatching($repository, 'events/a');
        $this->assertCount(1, $active);
        $this->assertSame(2, $active[0]->qualityOfService);

        $peer->sendPublish('events/a', 'value', qos: 0);
        $client->loopOnce(0.0);
        $this->assertSame([['events/a', 'value']], $delivered);
    }
}
