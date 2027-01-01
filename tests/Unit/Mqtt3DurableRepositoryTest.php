<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

/**
 * Tests MQTT 3 durable repository integration: declarative subscribe reconciliation, session present
 * handling and reconstructed client instances sharing one repository.
 *
 * @package Tests\Unit
 */
class Mqtt3DurableRepositoryTest extends TestCase
{
    private function connack31(bool $sessionPresent = false): string
    {
        return "\x20\x02" . chr($sessionPresent ? 1 : 0) . "\x00";
    }

    private function connack311(bool $sessionPresent = false): string
    {
        return "\x20\x02" . chr($sessionPresent ? 1 : 0) . "\x00";
    }

    private function createClient(
        MemoryRepository $repository,
        FakeTransport $transport,
        FakeClock $clock,
        Mqtt3ProtocolVersion $protocol = Mqtt3ProtocolVersion::MQTT_3_1_1,
        string $clientId = 'durable-client',
    ): Mqtt3ClientDouble {
        return new Mqtt3ClientDouble($repository, $transport, $clock, $protocol, $clientId);
    }

    private function prepareConnack(FakeTransport $transport, string $connack): void
    {
        $transport->reads = [substr($connack, 0, 1), substr($connack, 1)];
    }

    public function testMqtt31UnverifiedSessionSendsReconcilingSubscribeAndNullCallbackClearsBinding(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 0));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack31(false));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0), Mqtt3ProtocolVersion::MQTT_3_1);
        $client->connect();
        $transport->written = [];

        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        }, 0);

        $this->assertCount(1, $transport->written);
        $this->assertSame(0x82, ord($transport->written[0][0]));

        $pending = $repository->getPendingOutgoingMessages();
        $this->assertCount(1, $pending);
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId($pending[0]->messageId)->setAcknowledgedQualityOfServices([0]));

        $transport->written = [];
        $delivered          = [];

        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('one'));
        $this->assertSame([['events/a', 'one']], $delivered);

        // Null callback clears the process-local binding without sending another SUBSCRIBE on a verified filter.
        $client->subscribe('events/#', null, 0);
        $this->assertSame([], $transport->written);

        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('two'));
        $this->assertSame([['events/a', 'one']], $delivered);
    }

    public function testSessionPresentMatchingRecordBindsCallbackWithoutWireSubscribe(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();
        $transport->written = [];

        $delivered = [];
        $callback  = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        };

        $client->subscribe('events/#', $callback, 1);

        $this->assertSame([], $transport->written);
        $this->assertSame(0, $repository->countPendingOutgoing());

        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('payload'));
        $this->assertSame([['events/a', 'payload']], $delivered);
    }

    public function testChangedQosSubAckRejectionRetainsPriorRecordAndCallback(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 0));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $delivered = [];
        $oldCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['old', $message];
        };
        $newCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['new', $message];
        };

        $client->subscribe('events/#', $oldCb, 0);
        $this->assertSame([], array_slice($transport->written, 1));

        $transport->written = [];
        $client->subscribe('events/#', $newCb, 1);
        $this->assertCount(1, $transport->written);
        $this->assertSame(0x82, ord($transport->written[0][0]));

        $pending = $repository->getPendingOutgoingMessages();
        $this->assertCount(1, $pending);
        $this->assertSame(1, $pending[0]->subscriptions[0]->qualityOfService);

        // Before SUBACK, the prior callback stays active; repeating the changed subscribe
        // must not bind the new callback early or send a duplicate request.
        $transport->written = [];
        $client->subscribe('events/#', $newCb, 1);
        $this->assertSame([], $transport->written);

        $delivered = [];
        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('early'));
        $this->assertSame([['old', 'early']], $delivered);

        // Reject the changed subscription: prior record and callback stay in place.
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId($pending[0]->messageId)->setAcknowledgedQualityOfServices([128]));

        $subscriptions = $repository->getSubscriptions();
        $this->assertCount(1, $subscriptions);
        $this->assertSame(0, $subscriptions[0]->qualityOfService);

        $delivered = [];
        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('value'));
        $this->assertSame([['old', 'value']], $delivered);
    }

    public function testSessionPresentZeroAcceptedSubAckVerifiesFilterAndPendingQosMismatchSendsRequest(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(false));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $subscribeRequest = null;
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof \PhpMqtt\Client\Persistence\PendingSubscribe) {
                $subscribeRequest = $pending;
            }
        }
        $this->assertNotNull($subscribeRequest);

        $transport->written = [];
        $client->subscribe('events/#', static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        }, 1);
        $this->assertSame([], $transport->written);

        // After Session Present 0, a successful SUBACK makes the filter verified for this connection.
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($subscribeRequest->messageId)
            ->setAcknowledgedQualityOfServices([1]));

        $transport->written = [];
        $client->subscribe('events/#', static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        }, 1);
        $this->assertSame([], $transport->written);

        // A pending request with a different QoS is not equivalent and must trigger a new request.
        $client->subscribe('alerts/#', static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        }, 1);
        $transport->written = [];
        $client->subscribe('alerts/#', static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        }, 2);

        $this->assertCount(1, $transport->written);
        $pending = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof \PhpMqtt\Client\Persistence\PendingSubscribe
        ));
        $this->assertCount(2, $pending);
    }

    public function testWriteFailureAutoReconnectReplaysPendingPublishExactlyOnce(): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect((new ConnectionSettings())->setReconnectAutomatically(true));
        $transport->written = [];

        // The first PUBLISH write fails; reconnect recovery replays the pending PUBLISH
        // with DUP=1. The stale original PUBLISH bytes must not be retried a second time.
        $this->prepareConnack($transport, $this->connack311(true));
        $transport->failWriteAttempts = 1;

        $client->publish('events/out', 'payload', QualityOfService::AT_LEAST_ONCE);

        $publishes = array_values(array_filter(
            $transport->written,
            static fn (string $packet): bool => (ord($packet[0]) & 0xF0) === 0x30
        ));

        $this->assertCount(1, $publishes);
        $this->assertSame(0x3a, ord($publishes[0][0]));
        $this->assertCount(1, $repository->getPendingOutgoingMessages());
    }

    public function testLateOlderSubscribeAckDoesNotOverwriteNewerSubscriptionOrCallback(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 0));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $delivered = [];
        $oldCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['old', $message];
        };
        $midCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['mid', $message];
        };
        $newCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['new', $message];
        };

        $client->subscribe('events/#', $oldCb, 0);
        $transport->written = [];
        $client->subscribe('events/#', $midCb, 1);
        $client->subscribe('events/#', $newCb, 2);

        $pending = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof \PhpMqtt\Client\Persistence\PendingSubscribe
        ));
        $this->assertCount(2, $pending);

        // Acknowledge the newest request first, then deliver the late older SUBACK.
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pending[1]->messageId)
            ->setAcknowledgedQualityOfServices([2]));
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pending[0]->messageId)
            ->setAcknowledgedQualityOfServices([1]));

        $subscriptions = $repository->getSubscriptions();
        $this->assertCount(1, $subscriptions);
        $this->assertSame(2, $subscriptions[0]->qualityOfService);

        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('value'));
        $this->assertSame([['new', 'value']], $delivered);
    }

    public function testLateOlderIdenticalSubscribeAckAfterUnsubscribeKeepsNewestCallback(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(false));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $delivered = [];
        $oldCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['old', $message];
        };
        $newCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['new', $message];
        };

        $client->subscribe('events/#', $oldCb, 1);
        $client->unsubscribe('events/#');
        $client->subscribe('events/#', $newCb, 1);

        $pending = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof \PhpMqtt\Client\Persistence\PendingSubscribe
        ));
        $this->assertCount(2, $pending);

        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pending[1]->messageId)
            ->setAcknowledgedQualityOfServices([1]));
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pending[0]->messageId)
            ->setAcknowledgedQualityOfServices([1]));

        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('value'));
        $this->assertSame([['new', 'value']], $delivered);
    }

    public function testOlderUnsubAckKeepsNewerSubscriptionAndCallback(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $delivered = [];
        $oldCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['old', $message];
        };
        $newCb     = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = ['new', $message];
        };

        $client->subscribe('events/#', $oldCb, 1);
        $client->unsubscribe('events/#');
        $client->subscribe('events/#', $newCb, 1);

        $pendingSubscribe = null;
        $pendingUnsubscribe = null;
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof \PhpMqtt\Client\Persistence\PendingSubscribe) {
                $pendingSubscribe = $pending;
            } elseif ($pending instanceof \PhpMqtt\Client\Persistence\PendingUnsubscribe) {
                $pendingUnsubscribe = $pending;
            }
        }
        $this->assertNotNull($pendingSubscribe);
        $this->assertNotNull($pendingUnsubscribe);

        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([1]));
        $client->receive((new Message(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingUnsubscribe->messageId));

        $this->assertCount(1, $repository->getSubscriptions());

        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/a')->setContent('value'));
        $this->assertSame([['new', 'value']], $delivered);
    }

    public function testRejectedResubscribeAfterUnsubAckRemovesActiveSubscription(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $callback = static function (): void {
            // Intentionally empty callback for subscription bookkeeping assertions.
        };

        $client->subscribe('events/#', $callback, 1);
        $client->unsubscribe('events/#');
        $client->subscribe('events/#', $callback, 1);

        $pendingSubscribe   = null;
        $pendingUnsubscribe = null;
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof \PhpMqtt\Client\Persistence\PendingSubscribe) {
                $pendingSubscribe = $pending;
            } elseif ($pending instanceof \PhpMqtt\Client\Persistence\PendingUnsubscribe) {
                $pendingUnsubscribe = $pending;
            }
        }
        $this->assertNotNull($pendingSubscribe);
        $this->assertNotNull($pendingUnsubscribe);

        $client->receive((new Message(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingUnsubscribe->messageId));
        $this->assertCount(0, $repository->getSubscriptions());

        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([128]));
        $this->assertCount(0, $repository->getSubscriptions());

        $client->subscribe('events/#', $callback, 1);
        $pending = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof \PhpMqtt\Client\Persistence\PendingSubscribe
        ));
        $this->assertCount(1, $pending);
    }

    public function testQoS2SnapshotIncludesActiveAndLatestPendingSubscribeMatches(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/data', 1));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $activeDelivered   = [];
        $wildcardDelivered = [];

        $client->subscribe('events/data', static function (string $topic, string $message) use (&$activeDelivered): void {
            $activeDelivered[] = [$topic, $message];
        }, 1);
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$wildcardDelivered): void {
            $wildcardDelivered[] = [$topic, $message];
        }, 1);

        $pendingSubscribe = null;
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof \PhpMqtt\Client\Persistence\PendingSubscribe) {
                $pendingSubscribe = $pending;
            }
        }
        $this->assertNotNull($pendingSubscribe);

        // QoS 2 PUBLISH arrives before the overlapping pending SUBSCRIBE is acknowledged.
        $client->receive((new Message(MessageType::PUBLISH, 2))->setMessageId(77)->setTopic('events/data')->setContent('value'));

        $pendingIncoming = $repository->getPendingIncoming(77);
        $this->assertNotNull($pendingIncoming);
        $filters = array_map(
            static fn (SubscriptionRecord $record): string => $record->topicFilter,
            $pendingIncoming->matchingSubscriptions
        );
        sort($filters);
        $this->assertSame(['events/#', 'events/data'], $filters);

        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([1]));
        $client->receive((new Message(MessageType::PUBLISH_RELEASE))->setMessageId(77));

        $this->assertSame([['events/data', 'value']], $activeDelivered);
        $this->assertSame([['events/data', 'value']], $wildcardDelivered);
    }

    public function testCleanSessionStateIsDiscardedWhenSessionEnds(): void
    {
        $repository = new MemoryRepository();

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(false));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect(useCleanSession: true);
        $client->publish('events/pending', 'value', QualityOfService::AT_LEAST_ONCE);

        $this->assertSame(1, $repository->countPendingOutgoing());
        $this->assertNotNull($repository->getSessionMetadata());

        $client->disconnect();

        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertNull($repository->getSessionMetadata());

        // A subsequent default Clean Session = 0 connection must start a fresh session and
        // must not replay state from the discarded clean session.
        $transport2 = new FakeTransport();
        $this->prepareConnack($transport2, $this->connack311(false));

        $client2 = $this->createClient($repository, $transport2, new FakeClock(1001.0));
        $client2->connect();
        $transport2->written = [];

        $client2->publish('events/next', 'value', QualityOfService::AT_LEAST_ONCE);
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testMqtt31DuplicatePubRecMarksPubRelAsDuplicate(): void
    {
        $repository = new MemoryRepository();

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack31(false));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0), Mqtt3ProtocolVersion::MQTT_3_1);
        $client->connect();
        $transport->written = [];

        $pending = $repository->createPendingPublish('events/qos2', 'value', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($pending->messageId, new \DateTimeImmutable('@1000'));

        $client->receive((new Message(MessageType::PUBLISH_RECEIPT))->setMessageId($pending->messageId));
        $client->receive((new Message(MessageType::PUBLISH_RECEIPT))->setMessageId($pending->messageId));

        $expectedId = sprintf('%04x', $pending->messageId);
        $this->assertSame(['6202' . $expectedId, '6a02' . $expectedId], array_map('bin2hex', $transport->written));
    }

    public function testMqtt31ReplaySetsDuplicateFlagOnSubscribeAndPubRel(): void
    {
        $repository = new MemoryRepository();
        $subscribe  = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $publish    = $repository->createPendingPublish('events/qos2', 'value', QualityOfService::EXACTLY_ONCE, false);
        $time       = new \DateTimeImmutable('@999');

        $repository->recordOutgoingTransmission($subscribe->messageId, $time);
        $repository->recordOutgoingTransmission($publish->messageId, $time);
        $repository->markOutgoingPublishReceived($publish->messageId, $time);
        $repository->recordOutgoingTransmission($publish->messageId, $time);

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack31(false));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0), Mqtt3ProtocolVersion::MQTT_3_1);
        $client->connect();

        $replayed = array_values(array_filter(
            $transport->written,
            static fn (string $packet): bool => ord($packet[0]) !== 0x10
        ));
        $this->assertCount(2, $replayed);
        $this->assertSame(0x8a, ord($replayed[0][0]));
        $this->assertSame(0x6a, ord($replayed[1][0]));
    }

    public function testMqtt311ReplayOrdersPubRelByPubRecReceiptOrder(): void
    {
        $repository = new MemoryRepository();
        $first      = $repository->createPendingPublish('events/first', 'one', QualityOfService::EXACTLY_ONCE, false);
        $second     = $repository->createPendingPublish('events/second', 'two', QualityOfService::EXACTLY_ONCE, false);
        $time       = new \DateTimeImmutable('@999');

        foreach ([$first, $second] as $publish) {
            $repository->recordOutgoingTransmission($publish->messageId, $time);
        }

        // PUBREC arrives for the second publish first, then for the first.
        $repository->markOutgoingPublishReceived($second->messageId, $time);
        $repository->markOutgoingPublishReceived($first->messageId, $time);
        $this->assertGreaterThan(
            $repository->getPendingOutgoing($second->messageId)?->pubRecSequence,
            $repository->getPendingOutgoing($first->messageId)?->pubRecSequence
        );

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(true));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $pubRels = array_values(array_filter(
            $transport->written,
            static fn (string $packet): bool => ord($packet[0]) === 0x62
        ));
        $this->assertCount(2, $pubRels);
        $this->assertSame(substr($pubRels[0], 2), substr(pack('n', $second->messageId), 0));
        $this->assertSame(substr($pubRels[1], 2), substr(pack('n', $first->messageId), 0));
    }

    public function testSessionPresentZeroClearsPendingIncomingReplaysOutgoingAndResubscribes(): void
    {
        $repository = new MemoryRepository();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            9,
            new \PhpMqtt\Client\ReceivedMessage('events/stale', 'stale', QualityOfService::EXACTLY_ONCE, false, false, 9),
            null,
            [new SubscriptionRecord('events/#', 1)],
            new \DateTimeImmutable('@1000')
        ));
        $pending = $repository->createPendingPublish('events/out', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $repository->recordOutgoingTransmission($pending->messageId, new \DateTimeImmutable('@990'));

        $transport = new FakeTransport();
        $this->prepareConnack($transport, $this->connack311(false));

        $client = $this->createClient($repository, $transport, new FakeClock(1000.0));
        $client->connect();

        $this->assertSame(0, $repository->countPendingIncoming());

        $writtenWithoutConnect = array_slice($transport->written, 1);
        $this->assertCount(2, $writtenWithoutConnect);

        // Replayed PUBLISH is a duplicate, followed by the automatic re-SUBSCRIBE.
        $this->assertSame(0x3a, ord($writtenWithoutConnect[0][0]));
        $this->assertSame(0x82, ord($writtenWithoutConnect[1][0]));

        $pendingAfterConnect = $repository->getPendingOutgoingMessages();
        $this->assertCount(2, $pendingAfterConnect);

        $subscribeRequest = null;
        foreach ($pendingAfterConnect as $record) {
            if ($record instanceof \PhpMqtt\Client\Persistence\PendingSubscribe) {
                $subscribeRequest = $record;
            }
        }
        $this->assertNotNull($subscribeRequest);

        $transport->written = [];
        $delivered          = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        }, 1);

        // The automatic re-subscribe already covers the filter: no duplicate wire request.
        $this->assertSame([], $transport->written);

        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId($subscribeRequest->messageId)->setAcknowledgedQualityOfServices([1]));

        $client->receive((new Message(MessageType::PUBLISH, 0))->setTopic('events/new')->setContent('value'));
        $this->assertSame([['events/new', 'value']], $delivered);

        // Stale inbound QoS 2 state was discarded: PUBREL must not deliver or fail.
        $transport->written = [];
        $client->receive((new Message(MessageType::PUBLISH_RELEASE))->setMessageId(9));
        $this->assertSame(['70020009'], array_map('bin2hex', $transport->written));
    }

    public function testReconstructedClientReplaysPendingOutgoingAndDeliversPendingIncomingAfterCallbackBinding(): void
    {
        $repository = new MemoryRepository();
        $clock      = new FakeClock(1000.0);
        $transport1 = new FakeTransport();
        $this->prepareConnack($transport1, $this->connack311(true));

        $client1 = $this->createClient($repository, $transport1, $clock);
        $client1->connect();

        // Capture a durable recipient snapshot for an incoming QoS 2 PUBLISH.
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 2));
        $client1->receive((new Message(MessageType::PUBLISH, 2))->setMessageId(9)->setTopic('events/a')->setContent('hello'));

        $this->assertSame(1, $repository->countPendingIncoming());

        // Create a pending QoS 1 publish and a pending QoS 2 publish which already received PUBREC.
        $client1->publish('events/out1', 'one', QualityOfService::AT_LEAST_ONCE);
        $client1->publish('events/out2', 'two', QualityOfService::EXACTLY_ONCE);

        $pendingOutgoing = $repository->getPendingOutgoingMessages();
        $this->assertCount(2, $pendingOutgoing);

        $qos2Id = $pendingOutgoing[1]->messageId;
        $client1->receive((new Message(MessageType::PUBLISH_RECEIPT))->setMessageId($qos2Id));

        $record = $repository->getPendingOutgoing($qos2Id);
        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $record->state);

        // Reconstruct a new client process over the same repository/session namespace.
        $transport2 = new FakeTransport();
        $this->prepareConnack($transport2, $this->connack311(true));

        $client2 = $this->createClient($repository, $transport2, $clock);
        $client2->connect();

        $replayed = array_slice($transport2->written, 1);
        $this->assertCount(2, $replayed);

        $this->assertSame(0x3a, ord($replayed[0][0]));
        $this->assertStringContainsString('events/out1', $replayed[0]);
        $this->assertSame(0x62, ord($replayed[1][0]));
        $this->assertSame(1, $repository->countPendingIncoming());

        // Bind the callback via declarative subscribe() after connect and before loop/PUBREL handling.
        $transport2->written = [];
        $delivered           = [];
        $client2->subscribe('events/#', static function (string $topic, string $message, bool $retained, array $wildcards) use (&$delivered): void {
            $delivered[] = [$topic, $message, $retained, $wildcards];
        }, 2);

        $this->assertSame([], $transport2->written);

        $client2->receive((new Message(MessageType::PUBLISH_RELEASE))->setMessageId(9));

        $this->assertSame([['events/a', 'hello', false, ['a']]], $delivered);
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame(['70020009'], array_map('bin2hex', $transport2->written));
    }
}

/**
 * MQTT 3 client double which uses the real connection handshake over a fake transport.
 */
final class Mqtt3ClientDouble extends Mqtt3Client
{
    public function __construct(
        MemoryRepository $repository,
        FakeTransport $transport,
        FakeClock $clock,
        Mqtt3ProtocolVersion $protocol,
        string $clientId,
    ) {
        parent::__construct(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            $protocol,
            $repository,
            transport: $transport,
            clock: $clock
        );
    }

    public function receive(Message $message): void
    {
        $this->handleMessage($message);
    }
}
