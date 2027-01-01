<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

/**
 * Tests MQTT 3 ordering, packet identifier reuse, clean session reset and lifecycle edges.
 *
 * @package Tests\Unit
 */
class Mqtt3OrderingAndSessionTest extends TestCase
{
    /**
     * @return array<string, array{Mqtt3ProtocolVersion}>
     */
    public function protocolProvider(): array
    {
        return [
            'MQTT 3.1' => [Mqtt3ProtocolVersion::MQTT_3_1],
            'MQTT 3.1.1' => [Mqtt3ProtocolVersion::MQTT_3_1_1],
        ];
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testCleanSessionConnectResetsSeededStateBeforeConnectWithoutReplayOrResubscribe(
        Mqtt3ProtocolVersion $protocol
    ): void {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $clock      = new FakeClock(1000.0);
        $client     = new Mqtt3OrderingTestClient($repository, $transport, $clock, $protocol);

        $client->prepareConnack(false);
        $client->connect();
        $transport->written = [];

        $delivered   = [];
        $oldCallback = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        };

        $client->subscribe('events/#', $oldCallback, 0);
        $pendingSubscribe = $this->lastPendingSubscribe($repository);
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([0]));
        $transport->written = [];

        // Seed every durable state family that a clean session must discard before CONNECT.
        $oldTime = new \DateTimeImmutable('@900');

        $pendingPublish = $repository->createPendingPublish('events/pending', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $repository->recordOutgoingTransmission($pendingPublish->messageId, $oldTime);

        $pendingPubRel = $repository->createPendingPublish('events/pubrel', 'payload', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($pendingPubRel->messageId, $oldTime);
        $repository->markOutgoingPublishReceived($pendingPubRel->messageId, $oldTime);
        $repository->recordOutgoingTransmission($pendingPubRel->messageId, $oldTime);

        $repository->createPendingSubscribe([new SubscriptionRecord('seeded/#', 1)]);
        $repository->createPendingUnsubscribe(['seeded/#']);

        $repository->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage('events/stale', 'stale', QualityOfService::EXACTLY_ONCE, false, false, 9),
            expiresAt: null,
            matchingSubscriptions: [new SubscriptionRecord('events/#', 0)],
            receivedAt: $oldTime
        ));

        $client->prepareConnack(false);
        $client->connect(useCleanSession: true);

        $written = $transport->written;
        $this->assertCount(1, $written);
        $this->assertSame(0x10, ord($written[0][0]));
        $this->assertSame(0x02, ord($written[0][$this->connectFlagsOffset($protocol)]) & 0x02);

        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertNotNull($repository->getSessionMetadata());

        // Re-add a matching record and deliver a PUBLISH: the old runtime callback must be gone.
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 0));
        $transport->reads = [$this->publishPacket('events/a', 'value', 0)];

        $client->loopOnce(0.0);

        $this->assertSame([], $delivered);

        // A filter that was verified on the previous connection must need a fresh SUBSCRIBE.
        $transport->written = [];
        $client->subscribe('events/#', static function (): void {
            // Intentionally empty callback for subscription verification assertions.
        }, 0);

        $this->assertCount(1, $transport->written);
        $this->assertSame(0x82, ord($transport->written[0][0]));
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testCleanSessionResetDiscardsUnacknowledgedSubscribeRuntimeState(Mqtt3ProtocolVersion $protocol): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), $protocol);

        $client->prepareConnack(false);
        $client->connect();
        $transport->written = [];

        $client->subscribe('events/unacked', static function (): void {
            // Intentionally empty callback for clean-session reset assertions.
        }, 0);
        $staleSubscribe = $this->lastPendingSubscribe($repository);

        $pendingOperations = new \ReflectionProperty(Mqtt3Client::class, 'pendingSubscribeOperations');
        $this->assertNotSame([], $pendingOperations->getValue($client));

        $client->prepareConnack(false);
        $client->connect(useCleanSession: true);

        $this->assertSame([], $pendingOperations->getValue($client));
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countSubscriptions());

        // A late SUBACK for the discarded request must not restore durable or runtime subscription state.
        $transport->written = [];
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($staleSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([0]));

        $this->assertSame(0, $repository->countSubscriptions());

        // Later subscriptions must send a fresh SUBSCRIBE rather than reuse discarded runtime bookkeeping.
        $client->subscribe('events/fresh', static function (): void {
            // Intentionally empty callback for clean-session reset assertions.
        }, 0);

        $this->assertCount(1, $transport->written);
        $this->assertSame(0x82, ord($transport->written[0][0]));
    }

    public function testCleanSessionConnectionLossDiscardsStateAndRegistry(): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0));

        $client->prepareConnack(false);
        $client->connect(useCleanSession: true);

        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        }, 0);
        $pendingSubscribe = $this->lastPendingSubscribe($repository);
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([0]));

        $client->publish('events/pending', 'value', QualityOfService::AT_LEAST_ONCE);
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage('events/stale', 'stale', QualityOfService::EXACTLY_ONCE, false, false, 9),
            expiresAt: null,
            matchingSubscriptions: [new SubscriptionRecord('events/#', 0)],
            receivedAt: new \DateTimeImmutable('@1000')
        ));

        $transport->reads = ["\x40\x02\x00\x00"];

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a protocol violation to close the connection.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $this->assertFalse($client->isConnected());
        $this->assertFalse($transport->isConnected());
        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertNull($repository->getSessionMetadata());

        // Reconnecting must not resurrect the process-local callback from the discarded session.
        $transport->written = [];
        $client->prepareConnack(false);
        $client->connect();
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 0));
        $transport->reads = [$this->publishPacket('events/a', 'value', 0)];

        $client->loopOnce(0.0);

        $this->assertSame([], $delivered);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testReconnectReplayPreservesOriginalPublishOrder(Mqtt3ProtocolVersion $protocol): void
    {
        $repository = new MemoryRepository();
        $oldTime    = new \DateTimeImmutable('@900');

        $first  = $repository->createPendingPublish('events/first', 'one', QualityOfService::AT_LEAST_ONCE, false);
        $second = $repository->createPendingPublish('events/second', 'two', QualityOfService::EXACTLY_ONCE, false);
        $third  = $repository->createPendingPublish('events/third', 'three', QualityOfService::AT_LEAST_ONCE, false);

        foreach ([$first, $second, $third] as $pending) {
            $repository->recordOutgoingTransmission($pending->messageId, $oldTime);
        }

        $transport = new FakeTransport();
        $client    = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), $protocol);
        $client->prepareConnack(true);
        $client->connect();

        $publishes = $this->publishPackets($transport->written);

        $this->assertCount(3, $publishes);
        $this->assertSame(
            ['events/first', 'events/second', 'events/third'],
            array_map(fn (string $packet): string => $this->packetTopic($packet), $publishes)
        );
        $this->assertSame(
            [$first->messageId, $second->messageId, $third->messageId],
            array_map(fn (string $packet): int => $this->packetIdentifier($packet), $publishes)
        );
        $this->assertSame([0x3a, 0x3c, 0x3a], array_map(static fn (string $packet): int => ord($packet[0]), $publishes));
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testActiveConnectionRetryPreservesOriginalPublishOrder(Mqtt3ProtocolVersion $protocol): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), $protocol);

        $client->prepareConnack(false);
        $client->connect();

        $oldTime = new \DateTimeImmutable('@900');
        $first   = $repository->createPendingPublish('events/first', 'one', QualityOfService::AT_LEAST_ONCE, false);
        $second  = $repository->createPendingPublish('events/second', 'two', QualityOfService::EXACTLY_ONCE, false);
        $third   = $repository->createPendingPublish('events/third', 'three', QualityOfService::AT_LEAST_ONCE, false);

        foreach ([$first, $second, $third] as $pending) {
            $repository->recordOutgoingTransmission($pending->messageId, $oldTime);
        }

        $transport->written = [];
        $client->retry();

        $publishes = $this->publishPackets($transport->written);

        $this->assertCount(3, $publishes);
        $this->assertSame(
            ['events/first', 'events/second', 'events/third'],
            array_map(fn (string $packet): string => $this->packetTopic($packet), $publishes)
        );
        $this->assertSame(
            [$first->messageId, $second->messageId, $third->messageId],
            array_map(fn (string $packet): int => $this->packetIdentifier($packet), $publishes)
        );
        $this->assertSame([0x3a, 0x3c, 0x3a], array_map(static fn (string $packet): int => ord($packet[0]), $publishes));
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, int}>
     */
    public function coalescedAckProvider(): array
    {
        return [
            'MQTT 3.1 QoS 1 PUBACK' => [Mqtt3ProtocolVersion::MQTT_3_1, QualityOfService::AT_LEAST_ONCE],
            'MQTT 3.1 QoS 2 PUBREC' => [Mqtt3ProtocolVersion::MQTT_3_1, QualityOfService::EXACTLY_ONCE],
            'MQTT 3.1.1 QoS 1 PUBACK' => [Mqtt3ProtocolVersion::MQTT_3_1_1, QualityOfService::AT_LEAST_ONCE],
            'MQTT 3.1.1 QoS 2 PUBREC' => [Mqtt3ProtocolVersion::MQTT_3_1_1, QualityOfService::EXACTLY_ONCE],
        ];
    }

    /**
     * @dataProvider coalescedAckProvider
     */
    public function testCoalescedInboundPublishesAreAcknowledgedInReceiptOrder(
        Mqtt3ProtocolVersion $protocol,
        int $qualityOfService
    ): void {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), $protocol);

        $client->prepareConnack(false);
        $client->connect();
        $transport->written = [];

        $transport->reads = [
            $this->publishPacket('events/one', 'one', $qualityOfService, 11)
            . $this->publishPacket('events/two', 'two', $qualityOfService, 12)
            . $this->publishPacket('events/three', 'three', $qualityOfService, 13),
        ];

        $client->loopOnce(0.0);

        $expectedCommand = $qualityOfService === QualityOfService::AT_LEAST_ONCE ? 0x40 : 0x50;

        $this->assertSame(
            [
                sprintf('%02x', $expectedCommand) . '02000b',
                sprintf('%02x', $expectedCommand) . '02000c',
                sprintf('%02x', $expectedCommand) . '02000d',
            ],
            array_map(
                static fn (string $packet): string => sprintf('%02x', ord($packet[0]))
                    . sprintf('%02x', strlen($packet) - 2)
                    . bin2hex(substr($packet, -2)),
                $transport->written
            )
        );
        $this->assertSame(
            [11, 12, 13],
            array_map(fn (string $packet): int => unpack('n', substr($packet, -2))[1], $transport->written)
        );
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testInboundPacketIdentifierReuseAfterPubAckIsNewPublicationRegardlessOfDup(Mqtt3ProtocolVersion $protocol): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), $protocol);

        $client->prepareConnack(false);
        $client->connect();

        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = $message;
        }, 0);
        $pendingSubscribe = $this->lastPendingSubscribe($repository);
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([0]));
        $transport->written = [];

        foreach ([false, false, true] as $index => $duplicate) {
            $transport->reads = [$this->publishPacket('events/reuse', 'message-' . $index, QualityOfService::AT_LEAST_ONCE, 42, $duplicate)];
            $client->loopOnce(0.0);
        }

        $this->assertSame(['message-0', 'message-1', 'message-2'], $delivered);
        $this->assertSame(['4002002a', '4002002a', '4002002a'], array_map('bin2hex', $transport->written));

        // Receiving a duplicate inbound PUBLISH must not set DUP on a new outbound PUBLISH.
        $transport->written = [];
        $client->publish('events/out', 'outgoing', QualityOfService::AT_LEAST_ONCE);
        $this->assertSame(0x32, ord($transport->written[0][0]));
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testInboundPacketIdentifierReuseAfterPubCompIsNewPublicationRegardlessOfDup(Mqtt3ProtocolVersion $protocol): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), $protocol);

        $client->prepareConnack(false);
        $client->connect();

        $delivered = [];
        $client->subscribe('events/#', static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = $message;
        }, 0);
        $pendingSubscribe = $this->lastPendingSubscribe($repository);
        $client->receive((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($pendingSubscribe->messageId)
            ->setAcknowledgedQualityOfServices([0]));
        $transport->written = [];

        foreach ([false, false, true] as $index => $duplicate) {
            $transport->reads = [
                $this->publishPacket('events/reuse', 'message-' . $index, QualityOfService::EXACTLY_ONCE, 43, $duplicate)
                . "\x62\x02\x00\x2b",
            ];
            $client->loopOnce(0.0);
        }

        $this->assertSame(['message-0', 'message-1', 'message-2'], $delivered);
        $this->assertSame(
            ['5002002b', '7002002b', '5002002b', '7002002b', '5002002b', '7002002b'],
            array_map('bin2hex', $transport->written)
        );
    }

    public function testMqtt31MultiFlowPubRelOrderFollowsOriginalPublishOrder(): void
    {
        $repository = new MemoryRepository();
        $oldTime    = new \DateTimeImmutable('@900');

        $first  = $repository->createPendingPublish('events/first', 'one', QualityOfService::EXACTLY_ONCE, false);
        $second = $repository->createPendingPublish('events/second', 'two', QualityOfService::EXACTLY_ONCE, false);

        foreach ([$first, $second] as $pending) {
            $repository->recordOutgoingTransmission($pending->messageId, $oldTime);
        }

        // PUBREC arrives for the second publish first; MQTT 3.1 still sends PUBREL in PUBLISH order.
        $repository->markOutgoingPublishReceived($second->messageId, $oldTime);
        $repository->markOutgoingPublishReceived($first->messageId, $oldTime);

        $transport = new FakeTransport();
        $client    = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), Mqtt3ProtocolVersion::MQTT_3_1);
        $client->prepareConnack(false);
        $client->connect();

        $pubRels = array_values(array_filter(
            $transport->written,
            static fn (string $packet): bool => (ord($packet[0]) & 0xF0) === 0x60
        ));

        $this->assertCount(2, $pubRels);
        $this->assertSame(
            [$first->messageId, $second->messageId],
            array_map(static fn (string $packet): int => unpack('n', substr($packet, -2))[1], $pubRels)
        );
    }

    public function testDisconnectClosesTransportAndRejectsFurtherWrites(): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0));

        $client->prepareConnack(false);
        $client->connect();
        $transport->written = [];

        $client->disconnect();

        $this->assertFalse($client->isConnected());
        $this->assertFalse($transport->isConnected());
        $this->assertSame(['e000'], array_map('bin2hex', $transport->written));

        $writtenBefore = count($transport->written);
        $sentBefore    = $client->getSentBytes();

        try {
            $client->publish('events/after', 'payload');
            $this->fail('Expected publishing after disconnect to be rejected.');
        } catch (ClientNotConnectedToBrokerException) {
            // Expected.
        }

        $this->assertCount($writtenBefore, $transport->written);
        $this->assertSame($sentBefore, $client->getSentBytes());
    }

    public function testProtocolViolationWhileHandlingPacketClosesConnection(): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0));

        $client->prepareConnack(false);
        $client->connect();

        $client->subscribe('events/#', static function (): void {
            // Intentionally empty callback for connection lifecycle assertions.
        }, 0);
        $pendingSubscribe = $this->lastPendingSubscribe($repository);

        $transport->written = [];
        $transport->reads   = ["\x90\x04" . pack('n', $pendingSubscribe->messageId) . "\x00\x00"];

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a mismatched SUBACK acknowledgement count to close the connection.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $this->assertFalse($client->isConnected());
        $this->assertFalse($transport->isConnected());
        $this->assertSame([], $transport->written);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testActiveConnectionRetryResendsSubscribeUnsubscribeAndPubRel(Mqtt3ProtocolVersion $protocol): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $client     = new Mqtt3OrderingTestClient($repository, $transport, new FakeClock(1000.0), $protocol);

        $client->prepareConnack(false);
        $client->connect();

        $oldTime = new \DateTimeImmutable('@900');

        $subscribe   = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $unsubscribe = $repository->createPendingUnsubscribe(['topics/#']);
        $publish     = $repository->createPendingPublish('events/qos2', 'payload', QualityOfService::EXACTLY_ONCE, false);

        $repository->recordOutgoingTransmission($subscribe->messageId, $oldTime);
        $repository->recordOutgoingTransmission($unsubscribe->messageId, $oldTime);
        $repository->recordOutgoingTransmission($publish->messageId, $oldTime);
        $repository->markOutgoingPublishReceived($publish->messageId, $oldTime);
        $repository->recordOutgoingTransmission($publish->messageId, $oldTime);

        $transport->written = [];
        $client->retry();

        $expectedCommands = $protocol === Mqtt3ProtocolVersion::MQTT_3_1
            ? [0x8a, 0xaa, 0x6a]
            : [0x82, 0xa2, 0x62];

        $this->assertSame($expectedCommands, array_map(static fn (string $packet): int => ord($packet[0]), $transport->written));
        $this->assertSame(
            [
                pack('n', $subscribe->messageId),
                pack('n', $unsubscribe->messageId),
                pack('n', $publish->messageId),
            ],
            array_map(static fn (string $packet): string => substr($packet, 2, 2), $transport->written)
        );
        $this->assertTrue($client->isConnected());
    }

    private function connectFlagsOffset(Mqtt3ProtocolVersion $protocol): int
    {
        return $protocol === Mqtt3ProtocolVersion::MQTT_3_1 ? 11 : 9;
    }

    private function lastPendingSubscribe(MemoryRepository $repository): PendingSubscribe
    {
        $pending = array_values(array_filter(
            $repository->getPendingOutgoingMessages(),
            static fn ($record): bool => $record instanceof PendingSubscribe
        ));

        $this->assertNotEmpty($pending);

        return $pending[count($pending) - 1];
    }

    /**
     * @param string[] $packets
     *
     * @return string[]
     */
    private function publishPackets(array $packets): array
    {
        return array_values(array_filter(
            $packets,
            static fn (string $packet): bool => (ord($packet[0]) & 0xF0) === 0x30
        ));
    }

    private function publishPacket(
        string $topic,
        string $payload,
        int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        ?int $messageId = null,
        bool $duplicate = false,
    ): string {
        $body = pack('n', strlen($topic)) . $topic;

        if ($qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $body .= pack('n', $messageId ?? 1);
        }

        $body .= $payload;

        $command = 0x30 | ($qualityOfService << 1) | ($duplicate ? 0x08 : 0);

        return chr($command) . $this->encodeRemainingLength(strlen($body)) . $body;
    }

    private function encodeRemainingLength(int $length): string
    {
        $result = '';

        do {
            $digit  = $length % 128;
            $length = intdiv($length, 128);

            if ($length > 0) {
                $digit |= 0x80;
            }

            $result .= chr($digit);
        } while ($length > 0);

        return $result;
    }

    private function packetTopic(string $packet): string
    {
        $offset = $this->variableHeaderOffset($packet);
        $length = unpack('n', substr($packet, $offset, 2))[1];

        return substr($packet, $offset + 2, $length);
    }

    private function packetIdentifier(string $packet): int
    {
        $offset = $this->variableHeaderOffset($packet);
        $length = unpack('n', substr($packet, $offset, 2))[1];

        return unpack('n', substr($packet, $offset + 2 + $length, 2))[1];
    }

    private function variableHeaderOffset(string $packet): int
    {
        $offset = 1;

        while ((ord($packet[$offset]) & 0x80) !== 0) {
            $offset++;
        }

        return $offset + 1;
    }
}

/**
 * MQTT 3 client double exposing message handling and timer retries over a fake transport.
 *
 * @package Tests\Unit
 */
final class Mqtt3OrderingTestClient extends Mqtt3Client
{
    private FakeTransport $testTransport;
    private FakeClock $testClock;

    public function __construct(
        MemoryRepository $repository,
        FakeTransport $transport,
        FakeClock $clock,
        Mqtt3ProtocolVersion $protocol = Mqtt3ProtocolVersion::MQTT_3_1_1,
        string $clientId = 'ordering-client',
    ) {
        $this->testTransport = $transport;
        $this->testClock     = $clock;

        parent::__construct(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            $protocol,
            $repository,
            transport: $transport,
            clock: $clock
        );
    }

    public function prepareConnack(bool $sessionPresent = false): void
    {
        $connack = "\x20\x02" . chr($sessionPresent ? 1 : 0) . "\x00";

        $this->testTransport->reads = [substr($connack, 0, 1), substr($connack, 1)];
    }

    public function receive(Message $message): void
    {
        $this->handleMessage($message);
    }

    public function retry(): void
    {
        $this->resendPendingMessages();
    }
}
