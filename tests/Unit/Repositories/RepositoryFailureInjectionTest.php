<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\SqliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;
use Tests\Fakes\RecordingTransport;
use Tests\Fakes\RepositoryEventLog;
use Tests\Fakes\ThrowingRepository;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Persistence failure injection tests (RFC §12.4 X3): a failing repository transition must not
 * result in a wire packet being sent when the pre-write commit fails, and state must stay consistent.
 *
 * @package Tests\Unit\Repositories
 */
class RepositoryFailureInjectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite repository tests.');
        }
    }

    /**
     * Asserts that the given callback throws a RepositoryException.
     */
    private function assertRepositoryFailure(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected a RepositoryException from the injected persistence failure.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Injected persistence failure', $exception->getMessage());
        }
    }

    /**
     * Counts wire events of the given packet name in the log.
     */
    private function countWireEvents(RepositoryEventLog $log, string $packetName): int
    {
        return count(array_filter(
            $log->events,
            static fn (string $event): bool => str_starts_with($event, 'wire.' . $packetName . '#')
        ));
    }

    /**
     * Returns the last pending outgoing record of the given class from the underlying repository.
     *
     * @template T of \PhpMqtt\Client\Persistence\PendingOutgoing
     * @param class-string<T> $class
     * @return T|null
     */
    private function lastPending(SqliteRepository $repository, string $class): ?object
    {
        $matches = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof $class
        ));

        return $matches === [] ? null : $matches[count($matches) - 1];
    }

    public function testMqtt3PreWriteCommitFailuresDoNotWritePacketsAndKeepConsistentState(): void
    {
        $log        = new RepositoryEventLog();
        $inner      = SqliteRepository::createForFile(':memory:', 'failure-mqtt3');
        $repository = new ThrowingRepository($inner);
        $fake       = new FakeTransport();
        $connack    = "\x20\x02\x01\x00";
        $fake->reads = [substr($connack, 0, 1), substr($connack, 1)];

        $delivered = [];
        $callback  = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        };

        $client = new Mqtt3FailureInjectionClient($repository, new RecordingTransport($fake, $log), new FakeClock(1000.0), 'failure-mqtt3');
        $client->connect();
        $log->events = [];

        // Failed pending insert: nothing was sent and no pending record exists.
        $repository->failOn('createPendingPublish');
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->publish('events/fail', 'payload', QualityOfService::AT_LEAST_ONCE);
        });
        $this->assertSame(0, $this->countWireEvents($log, 'PUBLISH'));
        $this->assertSame(0, $inner->countPendingOutgoing());

        // Failed transmission commit: the pending record remains QUEUED and no packet was written.
        $repository->clearFailures();
        $repository->failOn('recordOutgoingTransmission');
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->publish('events/fail', 'payload', QualityOfService::AT_LEAST_ONCE);
        });
        $this->assertSame(0, $this->countWireEvents($log, 'PUBLISH'));
        $pending = $this->lastPending($inner, PendingPublish::class);
        $this->assertInstanceOf(PendingPublish::class, $pending);
        $this->assertSame(OutgoingState::QUEUED, $pending->state);
        $this->assertSame(0, $pending->sendAttempts);
        $this->assertNull($pending->lastSentAt);
        $inner->removePendingOutgoing($pending->messageId);

        // Failed SUBSCRIBE transmission commit: no SUBSCRIBE packet was written.
        $repository->clearFailures();
        $log->events = [];
        $repository->failOn('recordOutgoingTransmission');
        $this->assertRepositoryFailure(static function () use ($client, $callback): void {
            $client->subscribe('events/#', $callback, 1);
        });
        $this->assertSame(0, $this->countWireEvents($log, 'SUBSCRIBE'));
        $pendingSubscribe = $this->lastPending($inner, PendingSubscribe::class);
        $this->assertInstanceOf(PendingSubscribe::class, $pendingSubscribe);
        $this->assertSame(OutgoingState::QUEUED, $pendingSubscribe->state);
        $inner->removePendingOutgoing($pendingSubscribe->messageId);

        // Failed incoming insert: no PUBREC was sent and nothing was stored.
        $repository->clearFailures();
        $inner->upsertSubscription(new SubscriptionRecord('events/#', 2));
        $log->events = [];
        $repository->failOn('insertPendingIncoming');
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->receive((new Message(MessageType::PUBLISH, 2))->setMessageId(9)->setTopic('events/a')->setContent('hello'));
        });
        $this->assertSame(0, $this->countWireEvents($log, 'PUBREC'));
        $this->assertSame(0, $inner->countPendingIncoming());

        // Failed PUBREC transition: no PUBREL was sent and the record stays AWAITING_PUBREC.
        $repository->clearFailures();
        $log->events = [];
        $client->publish('events/q2', 'two', QualityOfService::EXACTLY_ONCE);
        $qos2 = $this->lastPending($inner, PendingPublish::class);
        $this->assertInstanceOf(PendingPublish::class, $qos2);
        $this->assertSame(1, $this->countWireEvents($log, 'PUBLISH'));

        $repository->failOn('markOutgoingPublishReceived');
        $this->assertRepositoryFailure(static function () use ($client, $qos2): void {
            $client->receive((new Message(MessageType::PUBLISH_RECEIPT))->setMessageId($qos2->messageId));
        });
        $this->assertSame(0, $this->countWireEvents($log, 'PUBREL'));
        $this->assertSame(OutgoingState::AWAITING_PUBREC, $inner->getPendingOutgoing($qos2->messageId)?->state);

        // Failed completeSubscribe: the pending SUBSCRIBE and active subscriptions remain untouched.
        $repository->clearFailures();
        $client->subscribe('events/#', $callback, 1);
        $pendingSubscribe = $this->lastPending($inner, PendingSubscribe::class);
        $this->assertInstanceOf(PendingSubscribe::class, $pendingSubscribe);
        $subscriptionsBefore = $inner->countSubscriptions();

        $repository->failOn('completeSubscribe');
        $this->assertRepositoryFailure(static function () use ($client, $pendingSubscribe): void {
            $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId($pendingSubscribe->messageId)->setAcknowledgedQualityOfServices([1]));
        });
        $this->assertNotNull($inner->getPendingOutgoing($pendingSubscribe->messageId));
        $this->assertSame($subscriptionsBefore, $inner->countSubscriptions());

        // Failed delete after PUBREL: the callback ran, no PUBCOMP was sent, the record remains for duplicate delivery.
        $repository->clearFailures();
        $client->subscribe('delivery/#', $callback, 1);
        $log->events = [];
        $client->receive((new Message(MessageType::PUBLISH, 2))->setMessageId(10)->setTopic('delivery/a')->setContent('again'));
        $this->assertSame(1, $this->countWireEvents($log, 'PUBREC'));
        $this->assertSame(1, $inner->countPendingIncoming());

        $repository->failOn('removePendingIncoming');
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->receive((new Message(MessageType::PUBLISH_RELEASE))->setMessageId(10));
        });
        $this->assertSame(0, $this->countWireEvents($log, 'PUBCOMP'));
        $this->assertSame(1, $inner->countPendingIncoming());
        $this->assertSame([['delivery/a', 'again']], $delivered);
    }

    public function testMqtt5PreWriteCommitFailuresDoNotWritePacketsAndKeepConsistentState(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoAckPublish     = false;
        $peer->autoAckSubscribe   = false;
        $peer->autoAckUnsubscribe = false;

        $inner      = SqliteRepository::createForFile(':memory:', 'failure-mqtt5');
        $repository = new ThrowingRepository($inner);
        $client     = new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'failure-mqtt5',
            repository: $repository,
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(1_700_000_000.0)
        );

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)
        ));

        $countWire = static fn (int $type): int => count($peer->receivedPacketsOfType($type));

        $delivered = [];
        $callback  = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        };

        // Failed pending insert: no PUBLISH packet was written.
        $repository->failOn('createPendingPublish');
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->publishWithOptions('events/fail', 'payload', QualityOfService::AT_LEAST_ONCE);
        });
        $this->assertSame(0, $countWire(Mqtt5Wire::PUBLISH));
        $this->assertSame(0, $inner->countPendingOutgoing());

        // Failed transmission commit: no PUBLISH packet, pending record stays QUEUED.
        $repository->clearFailures();
        $repository->failOn('recordOutgoingTransmission');
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->publishWithOptions('events/fail', 'payload', QualityOfService::AT_LEAST_ONCE);
        });
        $this->assertSame(0, $countWire(Mqtt5Wire::PUBLISH));
        $pending = $this->lastPending($inner, PendingPublish::class);
        $this->assertInstanceOf(PendingPublish::class, $pending);
        $this->assertSame(OutgoingState::QUEUED, $pending->state);
        $inner->removePendingOutgoing($pending->messageId);

        // Failed PUBREC transition: no PUBREL was written and the record stays AWAITING_PUBREC.
        $repository->clearFailures();
        $handle = $client->publishWithOptions('events/q2', 'two', QualityOfService::EXACTLY_ONCE);
        $this->assertNotNull($handle);
        $this->assertSame(1, $countWire(Mqtt5Wire::PUBLISH));

        $repository->failOn('markOutgoingPublishReceived');
        $peer->sendPubRec($handle->packetIdentifier);
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->loopOnce(0.0);
        });
        $this->assertSame(0, $countWire(Mqtt5Wire::PUBREL));
        $this->assertSame(OutgoingState::AWAITING_PUBREC, $inner->getPendingOutgoing($handle->packetIdentifier)?->state);

        // Failed completeSubscribe: no active subscription was added, pending request remains.
        $repository->clearFailures();
        $client->subscribe('events/#', $callback, 1);
        $pendingSubscribe = $this->lastPending($inner, PendingSubscribe::class);
        $this->assertInstanceOf(PendingSubscribe::class, $pendingSubscribe);
        $subscriptionsBefore = $inner->countSubscriptions();

        $repository->failOn('completeSubscribe');
        $peer->sendSubAck($pendingSubscribe->messageId, [1]);
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->loopOnce(0.0);
        });
        $this->assertNotNull($inner->getPendingOutgoing($pendingSubscribe->messageId));
        $this->assertSame($subscriptionsBefore, $inner->countSubscriptions());

        // Failed incoming insert: no PUBREC was sent.
        $repository->clearFailures();
        $pubRecBefore = $countWire(Mqtt5Wire::PUBREC);
        $repository->failOn('insertPendingIncoming');
        $peer->sendPublish('events/a', 'hello', qos: 2, packetId: 9);
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->loopOnce(0.0);
        });
        $this->assertSame($pubRecBefore, $countWire(Mqtt5Wire::PUBREC));
        $this->assertSame(0, $inner->countPendingIncoming());

        // Failed delete after PUBREL: no PUBCOMP was sent and the record remains.
        $repository->clearFailures();
        $peer->sendPublish('events/a', 'again', qos: 2, packetId: 10);
        $client->loopOnce(0.0);
        $this->assertSame(1, $inner->countPendingIncoming());
        $pubCompsBefore = $countWire(Mqtt5Wire::PUBCOMP);

        $repository->failOn('removePendingIncoming');
        $peer->sendPubRel(10);
        $this->assertRepositoryFailure(static function () use ($client): void {
            $client->loopOnce(0.0);
        });
        $this->assertSame($pubCompsBefore, $countWire(Mqtt5Wire::PUBCOMP));
        $this->assertSame(1, $inner->countPendingIncoming());
        $this->assertSame([['events/a', 'again']], $delivered);
    }
}

/**
 * MQTT 3 client double exposing inbound packet handling for failure injection tests.
 */
final class Mqtt3FailureInjectionClient extends Mqtt3Client
{
    public function __construct(
        Repository $repository,
        Transport $transport,
        Clock $clock,
        string $clientId,
    )
    {
        parent::__construct(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            Mqtt3ProtocolVersion::MQTT_3_1_1,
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
