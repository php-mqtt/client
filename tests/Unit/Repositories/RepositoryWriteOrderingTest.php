<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\SqliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;
use Tests\Fakes\RecordingRepository;
use Tests\Fakes\RecordingTransport;
use Tests\Fakes\RepositoryEventLog;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\ScriptedPeer;

/**
 * Write-ordering tests (RFC §12.4 X1): durable transitions must be committed before the wire
 * packets relying on them are written, for both the MQTT 3 and MQTT 5 clients.
 *
 * @package Tests\Unit\Repositories
 */
class RepositoryWriteOrderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite repository tests.');
        }
    }

    /**
     * Asserts that all given events were recorded and appear in strictly increasing order.
     *
     * @param string[] $events
     */
    private function assertEventsInOrder(RepositoryEventLog $log, array $events): void
    {
        $previousIndex = -1;

        foreach ($events as $event) {
            $index = $log->requireIndex($event);

            $this->assertGreaterThan(
                $previousIndex,
                $index,
                sprintf('Expected event [%s] after the previous event. Recorded events: %s', $event, implode(', ', $log->events))
            );

            $previousIndex = $index;
        }
    }

    private function createMqtt3Client(RepositoryEventLog $log, Repository $repository, FakeClock $clock, string $clientId): Mqtt3WriteOrderingClient
    {
        $fake      = new FakeTransport();
        $connack   = "\x20\x02\x01\x00";
        $fake->reads = [substr($connack, 0, 1), substr($connack, 1)];

        $transport = new RecordingTransport($fake, $log);

        return new Mqtt3WriteOrderingClient($repository, $transport, $clock, $clientId);
    }

    public function testMqtt3CommitsRepositoryTransitionsBeforeWritingPackets(): void
    {
        $log        = new RepositoryEventLog();
        $repository = new RecordingRepository(SqliteRepository::createForFile(':memory:', 'ordering-mqtt3'), $log);
        $client     = $this->createMqtt3Client($log, $repository, new FakeClock(1000.0), 'ordering-mqtt3');

        $client->connect();
        $log->events = [];

        // Outgoing QoS 1 PUBLISH: pending insert + transmission commit before the packet is written.
        $client->publish('events/q1', 'payload', QualityOfService::AT_LEAST_ONCE);
        $this->assertEventsInOrder($log, [
            'repository.createPendingPublish#1',
            'repository.recordOutgoingTransmission#1',
            'wire.PUBLISH#1',
        ]);
        $this->assertSame(OutgoingState::AWAITING_ACK, $repository->getPendingOutgoing(1)?->state);

        $log->events = [];
        $client->receive((new Message(MessageType::PUBLISH_ACKNOWLEDGEMENT))->setMessageId(1));
        $this->assertNotNull($log->indexOf('repository.removePendingOutgoing#1'));
        $this->assertNull($repository->getPendingOutgoing(1));

        // Outgoing QoS 2 PUBLISH: PUBREC transition commits before PUBREL is written.
        $log->events = [];
        $client->publish('events/q2', 'two', QualityOfService::EXACTLY_ONCE);
        $this->assertEventsInOrder($log, [
            'repository.createPendingPublish#2',
            'repository.recordOutgoingTransmission#2',
            'wire.PUBLISH#2',
        ]);

        $log->events = [];
        $client->receive((new Message(MessageType::PUBLISH_RECEIPT))->setMessageId(2));
        $this->assertEventsInOrder($log, [
            'repository.markOutgoingPublishReceived#2',
            'wire.PUBREL#2',
        ]);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $repository->getPendingOutgoing(2)?->state);

        $log->events = [];
        $client->receive((new Message(MessageType::PUBLISH_COMPLETE))->setMessageId(2));
        $this->assertNotNull($log->indexOf('repository.removePendingOutgoing#2'));
        $this->assertNull($repository->getPendingOutgoing(2));

        // Outgoing SUBSCRIBE: pending insert + transmission commit before the packet is written.
        $log->events = [];
        $client->subscribe('events/#', static function (): void {
            // Intentionally empty callback for write-ordering assertions.
        }, 1);
        $this->assertEventsInOrder($log, [
            'repository.createPendingSubscribe#3',
            'repository.recordOutgoingTransmission#3',
            'wire.SUBSCRIBE#3',
        ]);

        $log->events = [];
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId(3)->setAcknowledgedQualityOfServices([1]));
        $this->assertNotNull($log->indexOf('repository.completeSubscribe#3'));
        $this->assertSame(1, $repository->countSubscriptions());

        // Outgoing UNSUBSCRIBE: pending insert + transmission commit before the packet is written.
        $log->events = [];
        $client->unsubscribe('events/#');
        $this->assertEventsInOrder($log, [
            'repository.createPendingUnsubscribe#4',
            'repository.recordOutgoingTransmission#4',
            'wire.UNSUBSCRIBE#4',
        ]);

        $log->events = [];
        $client->receive((new Message(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId(4));
        $this->assertNotNull($log->indexOf('repository.completeUnsubscribe#4'));
        $this->assertSame(0, $repository->countSubscriptions());

        // Incoming QoS 2: pending incoming insert commits before PUBREC; callback, then delete, then PUBCOMP.
        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered, $log): void {
            $delivered[] = [$topic, $message];
            $log->record('callback:' . $topic);
        }, 2);
        $log->events = [];
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId(5)->setAcknowledgedQualityOfServices([2]));

        $log->events = [];
        $client->receive((new Message(MessageType::PUBLISH, 2))->setMessageId(9)->setTopic('events/a')->setContent('hello'));
        $this->assertEventsInOrder($log, [
            'repository.insertPendingIncoming#9',
            'wire.PUBREC#9',
        ]);
        $this->assertSame(1, $repository->countPendingIncoming());

        $log->events = [];
        $client->receive((new Message(MessageType::PUBLISH_RELEASE))->setMessageId(9));
        $this->assertEventsInOrder($log, [
            'callback:events/a',
            'repository.removePendingIncoming#9',
            'wire.PUBCOMP#9',
        ]);
        $this->assertSame([['events/a', 'hello']], $delivered);
        $this->assertSame(0, $repository->countPendingIncoming());
    }

    public function testMqtt5CommitsRepositoryTransitionsBeforeWritingPackets(): void
    {
        $log   = new RepositoryEventLog();
        $peer  = new ScriptedPeer();
        $peer->autoAckPublish     = false;
        $peer->autoAckSubscribe   = false;
        $peer->autoAckUnsubscribe = false;

        $repository = new RecordingRepository(SqliteRepository::createForFile(':memory:', 'ordering-mqtt5'), $log);
        $transport  = new RecordingTransport(new FakePeerTransport($peer), $log);
        $client     = new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'ordering-mqtt5',
            repository: $repository,
            transport: $transport,
            clock: new FakeClock(1_700_000_000.0)
        );

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60)
        ));
        $log->events = [];

        // Outgoing QoS 1 PUBLISH.
        $qos1 = $client->publishWithOptions('events/q1', 'payload', QualityOfService::AT_LEAST_ONCE);
        $this->assertNotNull($qos1);
        $this->assertSame(1, $qos1->packetIdentifier);
        $this->assertEventsInOrder($log, [
            'repository.createPendingPublish#1',
            'repository.recordOutgoingTransmission#1',
            'wire.PUBLISH#1',
        ]);
        $this->assertSame(OutgoingState::AWAITING_ACK, $repository->getPendingOutgoing(1)?->state);

        $log->events = [];
        $peer->sendPubAck(1);
        $client->loopOnce(0.0);
        $this->assertNotNull($log->indexOf('repository.removePendingOutgoing#1'));
        $this->assertNull($repository->getPendingOutgoing(1));

        // Outgoing QoS 2 PUBLISH: PUBREC transition commits before PUBREL is written.
        $log->events = [];
        $qos2 = $client->publishWithOptions('events/q2', 'two', QualityOfService::EXACTLY_ONCE);
        $this->assertNotNull($qos2);
        $this->assertSame(2, $qos2->packetIdentifier);
        $this->assertEventsInOrder($log, [
            'repository.createPendingPublish#2',
            'repository.recordOutgoingTransmission#2',
            'wire.PUBLISH#2',
        ]);

        $log->events = [];
        $peer->sendPubRec(2);
        $client->loopOnce(0.0);
        $this->assertEventsInOrder($log, [
            'repository.markOutgoingPublishReceived#2',
            'wire.PUBREL#2',
        ]);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $repository->getPendingOutgoing(2)?->state);

        $log->events = [];
        $peer->sendPubComp(2);
        $client->loopOnce(0.0);
        $this->assertNotNull($log->indexOf('repository.removePendingOutgoing#2'));
        $this->assertNull($repository->getPendingOutgoing(2));

        // Outgoing SUBSCRIBE.
        $log->events = [];
        $client->subscribe('events/#', static function (): void {
            // Intentionally empty callback for write-ordering assertions.
        }, 1);
        $this->assertEventsInOrder($log, [
            'repository.createPendingSubscribe#3',
            'repository.recordOutgoingTransmission#3',
            'wire.SUBSCRIBE#3',
        ]);

        $log->events = [];
        $peer->sendSubAck(3, [1]);
        $client->loopOnce(0.0);
        $this->assertNotNull($log->indexOf('repository.completeSubscribe#3'));
        $this->assertSame(1, $repository->countSubscriptions());

        // Outgoing UNSUBSCRIBE.
        $log->events = [];
        $client->unsubscribe('events/#');
        $this->assertEventsInOrder($log, [
            'repository.createPendingUnsubscribe#4',
            'repository.recordOutgoingTransmission#4',
            'wire.UNSUBSCRIBE#4',
        ]);

        $log->events = [];
        $peer->sendUnsubAck(4, [0]);
        $client->loopOnce(0.0);
        $this->assertNotNull($log->indexOf('repository.completeUnsubscribe#4'));
        $this->assertSame(0, $repository->countSubscriptions());

        // Incoming QoS 2: pending incoming insert commits before PUBREC; callback, then delete, then PUBCOMP.
        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered, $log): void {
            $delivered[] = [$topic, $message];
            $log->record('callback:' . $topic);
        }, 2);
        $log->events = [];
        $peer->sendSubAck(5, [2]);
        $client->loopOnce(0.0);

        $log->events = [];
        $peer->sendPublish('events/a', 'hello', qos: 2, packetId: 9);
        $client->loopOnce(0.0);
        $this->assertEventsInOrder($log, [
            'repository.insertPendingIncoming#9',
            'wire.PUBREC#9',
        ]);
        $this->assertSame(1, $repository->countPendingIncoming());

        $log->events = [];
        $peer->sendPubRel(9);
        $client->loopOnce(0.0);
        $this->assertEventsInOrder($log, [
            'callback:events/a',
            'repository.removePendingIncoming#9',
            'wire.PUBCOMP#9',
        ]);
        $this->assertSame([['events/a', 'hello']], $delivered);
        $this->assertSame(0, $repository->countPendingIncoming());
    }
}

/**
 * MQTT 3 client double exposing inbound packet handling over the real handshake and recording transport.
 */
final class Mqtt3WriteOrderingClient extends Mqtt3Client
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
