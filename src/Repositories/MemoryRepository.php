<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories;

use DateTimeImmutable;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositorySessionMismatchException;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingOutgoing;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SessionMetadata;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\UserProperty;

/**
 * In-memory implementation of the durable wire-state repository contract.
 *
 * The implementation stores immutable records only and mirrors the transition, ordering and
 * packet identifier allocation semantics expected from persistent backends. It is single-process
 * and does not persist data beyond the lifetime of the repository instance.
 *
 * @package PhpMqtt\Client\Repositories
 */
class MemoryRepository implements Repository
{
    private ?SessionMetadata $metadata = null;

    private int $packetIdCursor = 0;

    private int $nextSequence = 0;

    /** @var array<int, PendingOutgoing> */
    private array $pendingOutgoing = [];

    /** @var array<int, PendingIncomingPublish> */
    private array $pendingIncoming = [];

    /** @var array<string, SubscriptionRecord> */
    private array $subscriptions = [];

    /** @var array<string, int> */
    private array $subscriptionSequences = [];

    /** @var array<string, int> Sequence of the pending SUBSCRIBE request that established the active record. */
    private array $subscriptionSourceSequences = [];

    /** @var array<string, true> */
    private array $provisionalSubscriptions = [];

    /**
     * {@inheritDoc}
     */
    public function initializeSession(SessionDescriptor $descriptor): SessionMetadata
    {
        if ($this->metadata !== null) {
            if (!$this->metadata->descriptor->equals($descriptor)) {
                throw new RepositorySessionMismatchException($this->metadata->descriptor, $descriptor);
            }

            return $this->metadata;
        }

        $this->metadata = new SessionMetadata($descriptor);

        return $this->metadata;
    }

    /**
     * {@inheritDoc}
     */
    public function getSessionMetadata(): ?SessionMetadata
    {
        return $this->metadata;
    }

    /**
     * {@inheritDoc}
     */
    public function saveSessionMetadata(SessionMetadata $metadata): void
    {
        if ($this->metadata !== null && !$this->metadata->descriptor->equals($metadata->descriptor)) {
            $existing    = $this->metadata->descriptor;
            $incoming    = $metadata->descriptor;
            $sameBinding = $existing->protocolFamily === $incoming->protocolFamily
                && $existing->protocolVersion === $incoming->protocolVersion
                && $existing->serverIdentity === $incoming->serverIdentity;

            // MQTT 5 brokers may assign a client identifier during CONNECT. Allow only that
            // narrow descriptor update, and only while no session-scoped state exists; any
            // pending state or subscription would otherwise become bound to a foreign session.
            if (!$sameBinding || !$this->hasEmptySessionState()) {
                throw new RepositorySessionMismatchException($existing, $incoming);
            }
        }

        $this->metadata = $metadata;
    }

    /**
     * Determines whether no durable wire state has been created in this session.
     */
    private function hasEmptySessionState(): bool
    {
        return $this->packetIdCursor === 0
            && $this->nextSequence === 0
            && $this->pendingOutgoing === []
            && $this->pendingIncoming === []
            && $this->subscriptions === [];
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->metadata                    = null;
        $this->packetIdCursor              = 0;
        $this->nextSequence                = 0;
        $this->pendingOutgoing             = [];
        $this->pendingIncoming             = [];
        $this->subscriptions               = [];
        $this->subscriptionSequences       = [];
        $this->subscriptionSourceSequences = [];
        $this->provisionalSubscriptions    = [];
    }

    /**
     * {@inheritDoc}
     */
    public function discardSessionState(bool $keepSubscriptions, array $removeTopicFilters = []): void
    {
        $this->pendingOutgoing = [];
        $this->pendingIncoming = [];
        $this->packetIdCursor  = 0;

        if (!$keepSubscriptions) {
            $this->subscriptions               = [];
            $this->subscriptionSequences       = [];
            $this->subscriptionSourceSequences = [];
            $this->provisionalSubscriptions    = [];
            $this->nextSequence                = 0;

            return;
        }

        foreach ($removeTopicFilters as $topicFilter) {
            unset(
                $this->subscriptions[$topicFilter],
                $this->subscriptionSequences[$topicFilter],
                $this->subscriptionSourceSequences[$topicFilter],
                $this->provisionalSubscriptions[$topicFilter]
            );
        }

        // Pending outgoing requests were discarded, so retained active subscriptions have no
        // in-flight origin or provisional replacement state any more; future subscribe requests
        // must be able to update them.
        $this->subscriptionSourceSequences = [];
        $this->provisionalSubscriptions    = [];

        $sequence = 0;

        foreach (array_keys($this->subscriptions) as $topicFilter) {
            $this->subscriptionSequences[$topicFilter] = ++$sequence;
        }

        $this->nextSequence = $sequence;
    }

    /**
     * {@inheritDoc}
     */
    public function clearPendingIncoming(): void
    {
        $this->pendingIncoming = [];
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingPublish(
        string $topicName,
        string $payload,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $publishOptions = null,
        ?DateTimeImmutable $expiresAt = null,
    ): PendingPublish
    {
        $messageId = $this->allocateMessageId();
        $record    = new PendingPublish(
            messageId: $messageId,
            state: OutgoingState::QUEUED,
            sequence: ++$this->nextSequence,
            sendAttempts: 0,
            lastSentAt: null,
            pubRecSequence: null,
            topicName: $topicName,
            payload: $payload,
            qualityOfService: $qualityOfService,
            retain: $retain,
            publishOptions: $publishOptions,
            expiresAt: $expiresAt
        );

        $this->pendingOutgoing[$messageId] = $record;

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingSubscribe(array $subscriptions): PendingSubscribe
    {
        $messageId = $this->allocateMessageId();
        $record    = new PendingSubscribe(
            messageId: $messageId,
            state: OutgoingState::QUEUED,
            sequence: ++$this->nextSequence,
            sendAttempts: 0,
            lastSentAt: null,
            subscriptions: array_values($subscriptions)
        );

        $this->pendingOutgoing[$messageId] = $record;

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingUnsubscribe(array $topicFilters, array $userProperties = []): PendingUnsubscribe
    {
        $messageId = $this->allocateMessageId();
        $record    = new PendingUnsubscribe(
            messageId: $messageId,
            state: OutgoingState::QUEUED,
            sequence: ++$this->nextSequence,
            sendAttempts: 0,
            lastSentAt: null,
            topicFilters: array_values($topicFilters),
            userProperties: array_values($userProperties)
        );

        $this->pendingOutgoing[$messageId] = $record;

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoing(int $messageId): ?PendingOutgoing
    {
        return $this->pendingOutgoing[$messageId] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingMessages(): array
    {
        if ($this->pendingOutgoing === []) {
            return [];
        }

        $records = array_values($this->pendingOutgoing);

        if (count($records) > 1) {
            usort($records, static fn (PendingOutgoing $left, PendingOutgoing $right): int => $left->sequence <=> $right->sequence);
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingLastSentBefore(DateTimeImmutable $cutoff): array
    {
        if ($this->pendingOutgoing === []) {
            return [];
        }

        $cutoffMicros = \PhpMqtt\Client\Persistence\UtcTime::fromDateTimeImmutable($cutoff)->toMicroseconds();

        return array_values(array_filter(
            $this->getPendingOutgoingMessages(),
            static function (PendingOutgoing $record) use ($cutoffMicros): bool {
                if ($record->lastSentAt === null) {
                    return false;
                }

                return \PhpMqtt\Client\Persistence\UtcTime::fromDateTimeImmutable($record->lastSentAt)->toMicroseconds() <= $cutoffMicros;
            }
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function recordOutgoingTransmission(int $messageId, DateTimeImmutable $at): ?PendingOutgoing
    {
        $record = $this->pendingOutgoing[$messageId] ?? null;

        if ($record === null) {
            return null;
        }

        $newState       = $record->state;
        $pubRecSequence = $record->pubRecSequence;

        if ($record->kind === OutgoingKind::PUBLISH) {
            if ($record->state === OutgoingState::QUEUED) {
                $newState = $record instanceof PendingPublish && $record->qualityOfService === 2
                    ? OutgoingState::AWAITING_PUBREC
                    : OutgoingState::AWAITING_ACK;
            } elseif ($record->state === OutgoingState::AWAITING_PUBCOMP) {
                $newState = OutgoingState::AWAITING_PUBCOMP;
            }
        } else {
            if ($record->state === OutgoingState::QUEUED) {
                $newState = OutgoingState::AWAITING_ACK;
            }
        }

        $updated                           = $record->transition($newState, $record->sendAttempts + 1, $at, $pubRecSequence);
        $this->pendingOutgoing[$messageId] = $updated;

        return $updated;
    }

    /**
     * {@inheritDoc}
     */
    public function markOutgoingPublishReceived(int $messageId, DateTimeImmutable $at): ?PendingPublish
    {
        $record = $this->pendingOutgoing[$messageId] ?? null;

        if (!$record instanceof PendingPublish || $record->qualityOfService !== 2) {
            return null;
        }

        if ($record->state === OutgoingState::AWAITING_PUBCOMP) {
            return $record;
        }

        if ($record->state !== OutgoingState::AWAITING_PUBREC) {
            return null;
        }

        $updated = $record->withPublishReceived(++$this->nextSequence);

        $this->pendingOutgoing[$messageId] = $updated;

        return $updated;
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingOutgoing(
        int $messageId,
        ?OutgoingKind $expectedKind = null,
        ?OutgoingState $expectedState = null,
    ): ?PendingOutgoing
    {
        $record = $this->pendingOutgoing[$messageId] ?? null;

        if ($record === null) {
            return null;
        }

        if ($expectedKind !== null && $record->kind !== $expectedKind) {
            return null;
        }

        if ($expectedState !== null && $record->state !== $expectedState) {
            return null;
        }

        unset($this->pendingOutgoing[$messageId]);

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function completeSubscribe(int $messageId, array $acceptedSubscriptions): ?PendingSubscribe
    {
        $record = $this->pendingOutgoing[$messageId] ?? null;

        if (!$record instanceof PendingSubscribe) {
            return null;
        }

        unset($this->pendingOutgoing[$messageId]);

        foreach ($acceptedSubscriptions as $subscription) {
            $filter = $subscription->topicFilter;
            $source = $this->subscriptionSourceSequences[$filter] ?? 0;

            // Compare request sequences (not active ordering sequences). A late SUBACK for
            // an older request must not overwrite a record established by a newer request.
            if ($source > $record->sequence) {
                continue;
            }

            $this->upsertSubscription($subscription);
            $this->subscriptionSourceSequences[$filter] = $record->sequence;
        }

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function completeUnsubscribe(int $messageId, array $keepTopicFilters = []): ?PendingUnsubscribe
    {
        $record = $this->pendingOutgoing[$messageId] ?? null;

        if (!$record instanceof PendingUnsubscribe) {
            return null;
        }

        unset($this->pendingOutgoing[$messageId]);

        foreach ($record->topicFilters as $topicFilter) {
            if (in_array($topicFilter, $keepTopicFilters, true)) {
                continue;
            }

            $this->removeSubscription($topicFilter);
        }

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingOutgoing(): int
    {
        return count($this->pendingOutgoing);
    }

    /**
     * {@inheritDoc}
     */
    public function insertPendingIncoming(PendingIncomingPublish $incoming): bool
    {
        if (isset($this->pendingIncoming[$incoming->messageId])) {
            return false;
        }

        $this->pendingIncoming[$incoming->messageId] = $incoming;

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        return $this->pendingIncoming[$messageId] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        $record = $this->pendingIncoming[$messageId] ?? null;

        if ($record === null) {
            return null;
        }

        unset($this->pendingIncoming[$messageId]);

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingIncoming(): int
    {
        return count($this->pendingIncoming);
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptions(): array
    {
        if ($this->subscriptions === []) {
            return [];
        }

        $records = array_values($this->subscriptions);

        if (count($records) > 1) {
            usort($records, fn (SubscriptionRecord $left, SubscriptionRecord $right): int => $this->subscriptionSequences[$left->topicFilter]
                <=> $this->subscriptionSequences[$right->topicFilter]);
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    public function upsertSubscription(SubscriptionRecord $subscription): void
    {
        unset(
            $this->subscriptions[$subscription->topicFilter],
            $this->subscriptionSequences[$subscription->topicFilter],
            $this->subscriptionSourceSequences[$subscription->topicFilter]
        );

        $this->subscriptions[$subscription->topicFilter]         = $subscription;
        $this->subscriptionSequences[$subscription->topicFilter] = ++$this->nextSequence;
    }

    /**
     * {@inheritDoc}
     */
    public function removeSubscription(string $topicFilter): bool
    {
        if (!isset($this->subscriptions[$topicFilter])) {
            return false;
        }

        unset(
            $this->subscriptions[$topicFilter],
            $this->subscriptionSequences[$topicFilter],
            $this->subscriptionSourceSequences[$topicFilter],
            $this->provisionalSubscriptions[$topicFilter]
        );

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptionSourceSequence(string $topicFilter): ?int
    {
        return $this->subscriptionSourceSequences[$topicFilter] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function setSubscriptionProvisional(string $topicFilter, bool $provisional): void
    {
        if (!isset($this->subscriptions[$topicFilter])) {
            return;
        }

        if ($provisional) {
            $this->provisionalSubscriptions[$topicFilter] = true;

            return;
        }

        unset($this->provisionalSubscriptions[$topicFilter]);
    }

    /**
     * {@inheritDoc}
     */
    public function isSubscriptionProvisional(string $topicFilter): bool
    {
        return isset($this->provisionalSubscriptions[$topicFilter]);
    }

    /**
     * {@inheritDoc}
     */
    public function countSubscriptions(): int
    {
        return count($this->subscriptions);
    }

    /**
     * Allocates the next free packet identifier and advances the persisted cursor.
     *
     * @throws RepositoryException
     */
    private function allocateMessageId(): int
    {
        if (count($this->pendingOutgoing) >= 65535) {
            throw new RepositoryException('No more message identifiers available. The queue is full.');
        }

        $candidate = $this->packetIdCursor;

        for ($attempt = 0; $attempt < 65535; $attempt++) {
            $candidate = $candidate >= 65535 ? 1 : $candidate + 1;

            if (!isset($this->pendingOutgoing[$candidate])) {
                $this->packetIdCursor = $candidate;

                return $candidate;
            }
        }

        throw new RepositoryException('No more message identifiers available. The queue is full.');
    }
}
