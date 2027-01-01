<?php

declare(strict_types=1);

namespace Tests\Contract;

use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositorySessionMismatchException;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SessionMetadata;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;

/**
 * Shared conformance suite for durable wire-state repository implementations.
 *
 * Concrete implementations (MemoryRepository, SqliteRepository, ...) only need to provide a fresh repository instance.
 *
 * @package Tests\Contract
 */
abstract class RepositoryContractTestCase extends TestCase
{
    /**
     * Creates a fresh, empty repository bound to one logical session namespace.
     */
    abstract protected function createRepository(): Repository;

    /**
     * Creates the canonical test session descriptor.
     */
    protected function descriptor(
        ProtocolFamily $family = ProtocolFamily::MQTT5,
        string $version = '5.0',
        string $clientId = 'contract-client',
        string $server = 'tcp://localhost:1883',
    ): SessionDescriptor {
        return new SessionDescriptor($family, $version, $clientId, $server);
    }

    /**
     * Creates a UTC DateTimeImmutable with exact microseconds from a Unix timestamp.
     */
    protected function utc(float|int $timestamp): \DateTimeImmutable
    {
        return UtcTime::fromUnixTimestamp($timestamp)->toDateTimeImmutable();
    }

    public function testC1SessionDescriptorValidationAndReset(): void
    {
        $repository = $this->createRepository();

        $this->assertNull($repository->getSessionMetadata());

        $descriptor = $this->descriptor();
        $metadata   = $repository->initializeSession($descriptor);

        $this->assertTrue($metadata->descriptor->equals($descriptor));
        $this->assertEquals($metadata, $repository->initializeSession($descriptor));
        $this->assertNotNull($repository->getSessionMetadata());

        $variants = [
            $this->descriptor(family: ProtocolFamily::MQTT3, version: '3.1.1'),
            $this->descriptor(version: '5.1'),
            $this->descriptor(clientId: 'other-client'),
            $this->descriptor(server: 'tcp://other-host:1883'),
        ];

        foreach ($variants as $variant) {
            $fresh = $this->createRepository();
            $fresh->initializeSession($descriptor);

            try {
                $fresh->initializeSession($variant);
                $this->fail('Expected a session mismatch exception.');
            } catch (RepositorySessionMismatchException) {
                $this->assertTrue($fresh->getSessionMetadata()?->descriptor->equals($descriptor));
            }
        }

        $repository->reset();

        $this->assertNull($repository->getSessionMetadata());
        $otherDescriptor = $this->descriptor(family: ProtocolFamily::MQTT3, version: '3.1.1', clientId: 'other-client');
        $this->assertTrue($repository->initializeSession($otherDescriptor)->descriptor->equals($otherDescriptor));
    }

    /**
     * @large The full-queue scenario allocates all 65535 packet identifiers, which takes longer on file-backed repositories.
     */
    public function testC2AtomicPacketIdAllocationAndFullQueue(): void
    {
        $repository = $this->createRepository();

        $first  = $repository->createPendingPublish('events/a', '1', QualityOfService::AT_LEAST_ONCE, false);
        $second = $repository->createPendingPublish('events/b', '2', QualityOfService::EXACTLY_ONCE, true);
        $third  = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $fourth = $repository->createPendingUnsubscribe(['events/a']);

        $this->assertSame(1, $first->messageId);
        $this->assertSame(2, $second->messageId);
        $this->assertSame(3, $third->messageId);
        $this->assertSame(4, $fourth->messageId);
        $this->assertSame(4, $repository->countPendingOutgoing());

        // Guarded deletion frees only the matching record and the allocator continues sequentially.
        $this->assertNotNull($repository->removePendingOutgoing(2, OutgoingKind::PUBLISH, OutgoingState::QUEUED));
        $next = $repository->createPendingUnsubscribe(['events/c']);
        $this->assertSame(5, $next->messageId);

        // Full queue rejects allocation without changing existing records.
        $full = $this->createRepository();

        for ($identifier = 1; $identifier <= 65535; $identifier++) {
            $full->createPendingUnsubscribe(['f']);
        }

        $this->assertSame(65535, $full->countPendingOutgoing());

        try {
            $full->createPendingUnsubscribe(['overflow']);
            $this->fail('Expected the repository to reject a full pending outgoing queue.');
        } catch (RepositoryException) {
            $this->assertSame(65535, $full->countPendingOutgoing());
        }

        // Freeing a record allows the wrapped cursor to reuse it.
        $this->assertNotNull($full->removePendingOutgoing(2));
        $reused = $full->createPendingUnsubscribe(['reuse']);
        $this->assertSame(2, $reused->messageId);
    }

    public function testC2SequentialAllocationAfterResetStartsAtOne(): void
    {
        $repository = $this->createRepository();

        $repository->createPendingPublish('events/a', '1', 1, false);
        $repository->createPendingPublish('events/b', '2', 1, false);
        $this->assertSame(3, $repository->createPendingPublish('events/c', '3', 1, false)->messageId);

        $repository->reset();
        $this->assertSame(1, $repository->createPendingPublish('events/a', '1', 1, false)->messageId);
    }

    public function testC3FifoOrderingCutoffsSubscriptionsAndPubRecSequence(): void
    {
        $repository = $this->createRepository();

        $first  = $repository->createPendingPublish('events/1', '1', QualityOfService::EXACTLY_ONCE, false);
        $second = $repository->createPendingPublish('events/2', '2', QualityOfService::AT_LEAST_ONCE, false);
        $third  = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);

        $ordered = $repository->getPendingOutgoingMessages();
        $this->assertSame([$first->messageId, $second->messageId, $third->messageId], array_map(static fn ($r) => $r->messageId, $ordered));
        $this->assertSame([1, 2, 3], array_map(static fn ($r) => $r->sequence, $ordered));

        $this->assertSame([], $repository->getPendingOutgoingLastSentBefore($this->utc(1000)));

        $repository->recordOutgoingTransmission($first->messageId, $this->utc(1000.000001));
        $repository->recordOutgoingTransmission($second->messageId, $this->utc(1000.000002));

        $this->assertSame([], $repository->getPendingOutgoingLastSentBefore($this->utc(999.999999)));
        $before = $repository->getPendingOutgoingLastSentBefore($this->utc(1000.000001));
        $this->assertCount(1, $before);
        $this->assertSame($first->messageId, $before[0]->messageId);
        $both = $repository->getPendingOutgoingLastSentBefore($this->utc(1000.000002));
        $this->assertSame([$first->messageId, $second->messageId], array_map(static fn ($r) => $r->messageId, $both));

        $receivedFirst = $repository->markOutgoingPublishReceived($first->messageId, $this->utc(1001));
        $this->assertNotNull($receivedFirst);
        $this->assertSame($first->sequence, $receivedFirst->sequence);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $receivedFirst->state);
        $this->assertNotNull($receivedFirst->pubRecSequence);

        $thirdPublish = $repository->createPendingPublish('events/3', '3', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($thirdPublish->messageId, $this->utc(1002));
        $receivedThird = $repository->markOutgoingPublishReceived($thirdPublish->messageId, $this->utc(1003));
        $this->assertGreaterThan($receivedFirst->pubRecSequence, $receivedThird?->pubRecSequence);

        // PUBREC keeps the publish sequence ordering intact.
        $ordered = $repository->getPendingOutgoingMessages();
        $this->assertSame([$first->messageId, $second->messageId, $third->messageId, $thirdPublish->messageId], array_map(static fn ($r) => $r->messageId, $ordered));

        // Subscription upsert replaces an existing filter and assigns a new sequence at the end.
        $repository->upsertSubscription(new SubscriptionRecord('a/#', 0));
        $repository->upsertSubscription(new SubscriptionRecord('b/#', 1));
        $repository->upsertSubscription(new SubscriptionRecord('a/#', 2));

        $subscriptions = $repository->getSubscriptions();
        $this->assertSame(['b/#', 'a/#'], array_map(static fn (SubscriptionRecord $r) => $r->topicFilter, $subscriptions));
        $this->assertSame(2, $subscriptions[1]->qualityOfService);
    }

    public function testC4ExplicitTransitionsAndGuardedDeletes(): void
    {
        $repository = $this->createRepository();

        $qos1 = $repository->createPendingPublish('events/qos1', '1', QualityOfService::AT_LEAST_ONCE, false);
        $qos2 = $repository->createPendingPublish('events/qos2', '2', QualityOfService::EXACTLY_ONCE, false);
        $sub  = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $unsub = $repository->createPendingUnsubscribe(['events/#']);

        $this->assertSame(OutgoingState::QUEUED, $qos1->state);
        $this->assertSame(0, $qos1->sendAttempts);
        $this->assertNull($qos1->lastSentAt);

        $sent1 = $repository->recordOutgoingTransmission($qos1->messageId, $this->utc(10.000001));
        $this->assertInstanceOf(PendingPublish::class, $sent1);
        $this->assertSame(OutgoingState::AWAITING_ACK, $sent1->state);
        $this->assertSame(1, $sent1->sendAttempts);
        $this->assertSame('10.000001', $sent1->lastSentAt?->format('s.u'));

        $resent1 = $repository->recordOutgoingTransmission($qos1->messageId, $this->utc(11));
        $this->assertSame(OutgoingState::AWAITING_ACK, $resent1?->state);
        $this->assertSame(2, $resent1?->sendAttempts);

        $sent2 = $repository->recordOutgoingTransmission($qos2->messageId, $this->utc(12));
        $this->assertSame(OutgoingState::AWAITING_PUBREC, $sent2?->state);

        $this->assertNull($repository->recordOutgoingTransmission(9999, $this->utc(12)));
        $this->assertNull($repository->markOutgoingPublishReceived($qos1->messageId, $this->utc(12)));
        $this->assertNull($repository->markOutgoingPublishReceived($sub->messageId, $this->utc(12)));
        $queuedQos2 = $repository->createPendingPublish('events/queued', 'q', QualityOfService::EXACTLY_ONCE, false);
        $this->assertNull($repository->markOutgoingPublishReceived($queuedQos2->messageId, $this->utc(12)));
        $this->assertNotNull($repository->removePendingOutgoing($queuedQos2->messageId));

        $received = $repository->markOutgoingPublishReceived($qos2->messageId, $this->utc(12.5));
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $received?->state);
        $duplicateReceipt = $repository->markOutgoingPublishReceived($qos2->messageId, $this->utc(13));
        $this->assertSame($received?->pubRecSequence, $duplicateReceipt?->pubRecSequence);
        $this->assertEquals($received, $duplicateReceipt);

        $pubrel = $repository->recordOutgoingTransmission($qos2->messageId, $this->utc(14));
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $pubrel?->state);
        $this->assertSame(2, $pubrel?->sendAttempts);
        $this->assertSame($received?->pubRecSequence, $pubrel?->pubRecSequence);

        $this->assertSame(OutgoingState::AWAITING_ACK, $repository->recordOutgoingTransmission($sub->messageId, $this->utc(14))?->state);
        $this->assertSame(OutgoingState::AWAITING_ACK, $repository->recordOutgoingTransmission($unsub->messageId, $this->utc(14))?->state);

        // Guarded deletes never remove mismatching kinds or states.
        $this->assertNull($repository->removePendingOutgoing($qos1->messageId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_PUBCOMP));
        $this->assertNull($repository->removePendingOutgoing($qos1->messageId, OutgoingKind::SUBSCRIBE));
        $this->assertNotNull($repository->getPendingOutgoing($qos1->messageId));

        $removed1 = $repository->removePendingOutgoing($qos1->messageId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_ACK);
        $this->assertSame($qos1->messageId, $removed1?->messageId);
        $this->assertNull($repository->getPendingOutgoing($qos1->messageId));
        $this->assertNull($repository->removePendingOutgoing($qos1->messageId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_ACK));

        // completeSubscribe deletes the pending request and upserts accepted records atomically.
        $accepted = [new SubscriptionRecord('events/a', 1), new SubscriptionRecord('events/b', 2)];
        $removedSub = $repository->completeSubscribe($sub->messageId, $accepted);
        $this->assertInstanceOf(PendingSubscribe::class, $removedSub);
        $this->assertNull($repository->getPendingOutgoing($sub->messageId));
        $this->assertSame(['events/a', 'events/b'], array_map(static fn (SubscriptionRecord $r) => $r->topicFilter, $repository->getSubscriptions()));
        $this->assertNull($repository->completeSubscribe($sub->messageId, $accepted));

        // completeUnsubscribe deletes the pending request and only its filters' active subscriptions.
        $repository->upsertSubscription(new SubscriptionRecord('events/c', 0));
        $completeUnsubscribePending = $repository->createPendingUnsubscribe(['events/a', 'events/c']);
        $removedUnsub = $repository->completeUnsubscribe($completeUnsubscribePending->messageId);
        $this->assertInstanceOf(PendingUnsubscribe::class, $removedUnsub);
        $this->assertNull($repository->completeUnsubscribe($completeUnsubscribePending->messageId));
        $this->assertSame(['events/b'], array_map(static fn (SubscriptionRecord $r) => $r->topicFilter, $repository->getSubscriptions()));
    }

    public function testC5PendingIncomingDuplicateAndExpiry(): void
    {
        $repository = $this->createRepository();
        $message    = new ReceivedMessage('events/a', 'payload', QualityOfService::EXACTLY_ONCE, true, false, 7);
        $expiresAt  = $this->utc(100.000123);
        $first      = new PendingIncomingPublish(
            messageId: 7,
            message: $message,
            expiresAt: $expiresAt,
            matchingSubscriptions: [new SubscriptionRecord('events/#', 2)],
            receivedAt: $this->utc(50.000001)
        );

        $this->assertTrue($repository->insertPendingIncoming($first));
        $this->assertSame(1, $repository->countPendingIncoming());

        $duplicate = new PendingIncomingPublish(7, new ReceivedMessage('events/b', 'other', QualityOfService::EXACTLY_ONCE, false, false, 7));
        $this->assertFalse($repository->insertPendingIncoming($duplicate));
        $this->assertSame(1, $repository->countPendingIncoming());

        $stored = $repository->getPendingIncoming(7);
        $this->assertEquals($first, $stored);
        $this->assertSame('payload', $stored?->message->payload);
        $this->assertSame(100_000_123, $stored?->expiresAt !== null ? UtcTime::fromDateTimeImmutable($stored->expiresAt)->toMicroseconds() : null);
        $this->assertSame('events/#', $stored?->matchingSubscriptions[0]->topicFilter);

        $removed = $repository->removePendingIncoming(7);
        $this->assertEquals($first, $removed);
        $this->assertNull($repository->getPendingIncoming(7));
        $this->assertNull($repository->removePendingIncoming(7));
        $this->assertSame(0, $repository->countPendingIncoming());
    }

    public function testC6BinaryAndMetadataRoundTrip(): void
    {
        $repository = $this->createRepository();

        $binaryPayload = "\x00\xff\xfeinvalid-utf8\x80\x81\x00";
        $binaryCorrelation = "\x00\x01\xfe\xffcorrelation\x00";
        $options = new PublishOptions(
            payloadFormatIndicator: PayloadFormatIndicator::UTF8,
            messageExpiryInterval: 120,
            contentType: 'application/octet-stream',
            responseTopic: 'responses/topic',
            correlationData: $binaryCorrelation,
            userProperties: [new UserProperty('trace', 'abc'), new UserProperty('trace', 'def')],
            topicAlias: 3
        );

        $publish = $repository->createPendingPublish(
            topicName: 'sensors/temp',
            payload: $binaryPayload,
            qualityOfService: QualityOfService::EXACTLY_ONCE,
            retain: true,
            publishOptions: $options,
            expiresAt: $this->utc(200.000007)
        );

        $storedPublish = $repository->getPendingOutgoing($publish->messageId);
        $this->assertInstanceOf(PendingPublish::class, $storedPublish);
        $this->assertSame($binaryPayload, $storedPublish->payload);
        $this->assertEquals($options, $storedPublish->publishOptions);
        $this->assertSame($binaryCorrelation, $storedPublish->publishOptions?->correlationData);
        $this->assertSame(200_000_007, $storedPublish->expiresAt !== null ? UtcTime::fromDateTimeImmutable($storedPublish->expiresAt)->toMicroseconds() : null);
        $this->assertSame('sensors/temp', $storedPublish->topicName);
        $this->assertSame(2, $storedPublish->qualityOfService);
        $this->assertTrue($storedPublish->retain);

        $subscribeRecord = new SubscriptionRecord(
            topicFilter: 'sensors/+/temp',
            qualityOfService: 2,
            subscriptionIdentifier: 42,
            userProperties: [new UserProperty('region', 'eu')],
            noLocal: true,
            retainAsPublished: true,
            retainHandling: RetainHandling::SEND_IF_NEW
        );
        $subscribe = $repository->createPendingSubscribe([$subscribeRecord]);
        $storedSubscribe = $repository->getPendingOutgoing($subscribe->messageId);
        $this->assertInstanceOf(PendingSubscribe::class, $storedSubscribe);
        $this->assertEquals($subscribeRecord, $storedSubscribe->subscriptions[0]);

        $unsubscribe = $repository->createPendingUnsubscribe(['a/#', 'b/#'], [new UserProperty('trace', 'unsub')]);
        $storedUnsubscribe = $repository->getPendingOutgoing($unsubscribe->messageId);
        $this->assertInstanceOf(PendingUnsubscribe::class, $storedUnsubscribe);
        $this->assertSame(['a/#', 'b/#'], $storedUnsubscribe->topicFilters);
        $this->assertSame('unsub', $storedUnsubscribe->userProperties[0]->value);

        $properties = new PublishProperties(
            payloadFormatIndicator: PayloadFormatIndicator::UTF8,
            messageExpiryInterval: 30,
            contentType: 'text/plain',
            responseTopic: 'responses/r',
            correlationData: $binaryCorrelation,
            userProperties: [new UserProperty('k', 'v')],
            subscriptionIdentifiers: [42],
            topicAlias: 2
        );
        $incoming = new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage('sensors/a/temp', $binaryPayload, QualityOfService::EXACTLY_ONCE, false, true, 9, $properties),
            expiresAt: $this->utc(300.000009),
            matchingSubscriptions: [$subscribeRecord],
            receivedAt: $this->utc(299.000001)
        );
        $this->assertTrue($repository->insertPendingIncoming($incoming));
        $storedIncoming = $repository->getPendingIncoming(9);
        $this->assertEquals($incoming, $storedIncoming);
        $this->assertSame($binaryPayload, $storedIncoming?->message->payload);
        $this->assertSame($binaryCorrelation, $storedIncoming?->message->properties->correlationData);
        $this->assertSame([42], $storedIncoming?->message->properties->subscriptionIdentifiers);
        $this->assertEquals($subscribeRecord, $storedIncoming?->matchingSubscriptions[0]);

        // Empty payload round-trips as an empty string.
        $empty = $repository->createPendingPublish('events/empty', '', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame('', $repository->getPendingOutgoing($empty->messageId)?->payload);
    }

    public function testC7UtcTimeMicrosecondRoundTripAndNormalization(): void
    {
        $local = new \DateTimeImmutable('2026-01-02T03:04:05.123456+02:00');
        $utc   = UtcTime::fromDateTimeImmutable($local);

        $this->assertSame('2026-01-02T01:04:05.123456+00:00', $utc->toDateTimeImmutable()->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame($utc->toMicroseconds(), UtcTime::fromDateTimeImmutable($utc->toDateTimeImmutable())->toMicroseconds());

        $fromFloat = UtcTime::fromUnixTimestamp(1700000000.123456);
        $this->assertSame(1700000000123456, $fromFloat->toMicroseconds());
        $this->assertSame('1700000000.123456', $fromFloat->toDateTimeImmutable()->format('U.u'));

        $this->assertTrue(UtcTime::fromMicroseconds(1)->isBefore(UtcTime::fromMicroseconds(2)));
        $this->assertTrue(UtcTime::fromMicroseconds(2)->isAfter(UtcTime::fromMicroseconds(1)));
        $this->assertTrue(UtcTime::fromMicroseconds(1)->isAtOrBefore(UtcTime::fromMicroseconds(1)));
        $this->assertTrue(UtcTime::fromUnixTimestamp(10)->plusSeconds(5)->hasPassed(UtcTime::fromUnixTimestamp(15)));
        $this->assertFalse(UtcTime::fromUnixTimestamp(10)->plusSeconds(5)->hasPassed(UtcTime::fromUnixTimestamp(14)));
        $this->assertSame(-1_000_000, UtcTime::fromMicroseconds(0)->plusSeconds(-1)->toMicroseconds());

        $repository = $this->createRepository();
        $incoming   = new PendingIncomingPublish(
            messageId: 1,
            message: new ReceivedMessage('events/a', 'x', QualityOfService::EXACTLY_ONCE, false, false, 1),
            expiresAt: $local,
            receivedAt: $local
        );
        $this->assertSame('+00:00', $incoming->expiresAt?->format('P'));
        $this->assertSame('2026-01-02T01:04:05.123456+00:00', $incoming->expiresAt?->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('+00:00', $incoming->receivedAt->format('P'));

        $publish = $repository->createPendingPublish('events/a', 'x', 1, false);
        $repository->recordOutgoingTransmission($publish->messageId, new \DateTimeImmutable('1970-01-01T01:00:00.000001+01:00'));
        $stored = $repository->getPendingOutgoing($publish->messageId);
        $this->assertSame('+00:00', $stored?->lastSentAt?->format('P'));
        $this->assertSame(1, UtcTime::fromDateTimeImmutable($stored->lastSentAt)->toMicroseconds());
    }

    public function testC8SessionDiscardAndClearPendingIncoming(): void
    {
        $repository = $this->createRepository();
        $descriptor = $this->descriptor();
        $metadata   = $repository->initializeSession($descriptor)->withSessionExpiry(60, $this->utc(500));
        $repository->saveSessionMetadata($metadata);

        $repository->createPendingPublish('events/a', '1', 1, false);
        $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            5,
            new ReceivedMessage('events/a', 'in', QualityOfService::EXACTLY_ONCE, false, false, 5),
            null,
            [],
            $this->utc(10)
        ));
        $repository->upsertSubscription(new SubscriptionRecord('a/#', 0));
        $repository->upsertSubscription(new SubscriptionRecord('b/#', 1));

        $repository->clearPendingIncoming();

        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame(2, $repository->countPendingOutgoing());
        $this->assertSame(2, $repository->countSubscriptions());
        $this->assertEquals($metadata->sessionExpiresAt, $repository->getSessionMetadata()?->sessionExpiresAt);

        $repository->discardSessionState(true);

        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame(1, $repository->createPendingPublish('events/new', 'new', 1, false)->messageId);
        $this->assertSame(['a/#', 'b/#'], array_map(static fn (SubscriptionRecord $r) => $r->topicFilter, $repository->getSubscriptions()));
        $this->assertSame(2, $repository->countSubscriptions());
        $this->assertTrue($repository->getSessionMetadata()?->descriptor->equals($descriptor));
        $this->assertSame(60, $repository->getSessionMetadata()?->sessionExpiryInterval);

        // New subscriptions get sequence positions after the retained ones.
        $repository->upsertSubscription(new SubscriptionRecord('c/#', 0));
        $this->assertSame(['a/#', 'b/#', 'c/#'], array_map(static fn (SubscriptionRecord $r) => $r->topicFilter, $repository->getSubscriptions()));

        $repository->discardSessionState(false);

        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertTrue($repository->getSessionMetadata()?->descriptor->equals($descriptor));
        $this->assertSame(1, $repository->createPendingPublish('events/after', 'after', 1, false)->messageId);

        $repository->reset();
        $this->assertNull($repository->getSessionMetadata());
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testC9SessionMetadataDescriptorProtectionAndAtomicRemovalHelpers(): void
    {
        $repository = $this->createRepository();
        $descriptor = $this->descriptor();
        $repository->initializeSession($descriptor);

        $repository->saveSessionMetadata((new SessionMetadata($descriptor))->withSessionExpiry(30, $this->utc(100)));

        $repository->upsertSubscription(new SubscriptionRecord('a/#', 0));
        $repository->upsertSubscription(new SubscriptionRecord('b/#', 1));

        try {
            $repository->saveSessionMetadata(new SessionMetadata($this->descriptor(clientId: 'other-client')));
            $this->fail('Expected descriptor mismatch to be rejected while durable state exists.');
        } catch (RepositorySessionMismatchException) {
            $this->assertTrue($repository->getSessionMetadata()?->descriptor->equals($descriptor));
        }

        $pending = $repository->createPendingUnsubscribe(['a/#', 'b/#']);
        $removed = $repository->completeUnsubscribe($pending->messageId, ['b/#']);

        $this->assertInstanceOf(PendingUnsubscribe::class, $removed);
        $this->assertSame(['b/#'], array_map(static fn (SubscriptionRecord $r) => $r->topicFilter, $repository->getSubscriptions()));

        $repository->upsertSubscription(new SubscriptionRecord('c/#', 2));
        $repository->discardSessionState(true, ['c/#']);
        $this->assertSame(['b/#'], array_map(static fn (SubscriptionRecord $r) => $r->topicFilter, $repository->getSubscriptions()));

        // An otherwise empty session may absorb a broker-assigned client identifier, but
        // a later descriptor change must fail once durable state exists.
        $fresh = $this->createRepository();
        $fresh->initializeSession($descriptor);

        $assigned = $this->descriptor(clientId: 'assigned-client');
        $fresh->saveSessionMetadata(new SessionMetadata($assigned));
        $this->assertTrue($fresh->getSessionMetadata()?->descriptor->equals($assigned));

        $fresh->createPendingPublish('x/y', 'payload', 1, false);

        try {
            $fresh->saveSessionMetadata(new SessionMetadata($this->descriptor(clientId: 'third-client')));
            $this->fail('Expected descriptor mismatch to be rejected after pending state exists.');
        } catch (RepositorySessionMismatchException) {
            $this->assertTrue($fresh->getSessionMetadata()?->descriptor->equals($assigned));
        }

        // A late SUBACK for an older request must not overwrite a newer active subscription.
        $race = $this->createRepository();
        $race->initializeSession($descriptor);
        $older = $race->createPendingSubscribe([new SubscriptionRecord('race/#', 1)]);
        $newer = $race->createPendingSubscribe([new SubscriptionRecord('race/#', 2)]);
        $race->completeSubscribe($newer->messageId, [new SubscriptionRecord('race/#', 2)]);
        $race->completeSubscribe($older->messageId, [new SubscriptionRecord('race/#', 1)]);

        $raceSubscriptions = $race->getSubscriptions();
        $this->assertCount(1, $raceSubscriptions);
        $this->assertSame(2, $raceSubscriptions[0]->qualityOfService);
        $this->assertSame($newer->sequence, $race->getSubscriptionSourceSequence('race/#'));

        // Requests completed in their original order must still update the active subscription.
        $inOrder = $this->createRepository();
        $inOrder->initializeSession($descriptor);
        $first  = $inOrder->createPendingSubscribe([new SubscriptionRecord('race/#', 1)]);
        $second = $inOrder->createPendingSubscribe([new SubscriptionRecord('race/#', 2)]);
        $inOrder->completeSubscribe($first->messageId, [new SubscriptionRecord('race/#', 1)]);
        $inOrder->completeSubscribe($second->messageId, [new SubscriptionRecord('race/#', 2)]);

        $orderedSubscriptions = $inOrder->getSubscriptions();
        $this->assertCount(1, $orderedSubscriptions);
        $this->assertSame(2, $orderedSubscriptions[0]->qualityOfService);
        $this->assertSame($second->sequence, $inOrder->getSubscriptionSourceSequence('race/#'));
    }
}
