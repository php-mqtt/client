<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Contracts;

use DateTimeImmutable;
use PhpMqtt\Client\Exceptions\RepositoryException;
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
 * Durable wire-state repository contract for MQTT clients.
 *
 * A repository is scoped to exactly one logical MQTT session. It stores only immutable,
 * serializable value objects and exposes explicit atomic state transitions. Runtime state
 * such as callbacks, acknowledgement handles, hooks, driver queues, topic aliases and
 * receive credits is never passed to or stored by a repository.
 *
 * @package PhpMqtt\Client\Contracts
 */
interface Repository
{
    /**
     * Validates and initializes the session descriptor.
     *
     * Stores the descriptor when the repository is empty. Throws
     * {@see \PhpMqtt\Client\Exceptions\RepositorySessionMismatchException} when an existing descriptor differs.
     *
     * @throws RepositoryException
     */
    public function initializeSession(SessionDescriptor $descriptor): SessionMetadata;

    /**
     * Returns the stored session metadata, if any.
     */
    public function getSessionMetadata(): ?SessionMetadata;

    /**
     * Persists updated session metadata for the bound session.
     *
     * The session descriptor must remain identical to the descriptor bound by
     * {@see self::initializeSession()}. The only permitted descriptor change is a
     * broker-assigned client identifier on an otherwise empty session (no pending
     * outgoing/incoming records, no subscriptions and untouched ID/sequence state).
     *
     * @throws RepositoryException
     * @throws \PhpMqtt\Client\Exceptions\RepositorySessionMismatchException
     */
    public function saveSessionMetadata(SessionMetadata $metadata): void;

    /**
     * Performs a full destructive reset of pending outgoing/incoming state, subscriptions,
     * packet identifier cursor, sequences and the stored session descriptor.
     */
    public function reset(): void;

    /**
     * Atomically discards session wire state when the broker session is gone or has ended.
     *
     * Clears pending outgoing and pending incoming records and resets the packet identifier cursor
     * and sequences. When `$keepSubscriptions` is true, active local subscription records are retained
     * for re-subscription, except topic filters listed in `$removeTopicFilters` which are removed
     * atomically in the same transition (used to finish in-flight UNSUBSCRIBE requests before
     * settling runtime handles). Session metadata and descriptor are retained.
     *
     * @param string[] $removeTopicFilters
     */
    public function discardSessionState(bool $keepSubscriptions, array $removeTopicFilters = []): void;

    /**
     * Clears only pending incoming QoS 2 state.
     */
    public function clearPendingIncoming(): void;

    /**
     * Atomically allocates the next free packet identifier and inserts a pending PUBLISH record.
     *
     * @throws RepositoryException When 65535 pending outgoing operations already exist.
     */
    public function createPendingPublish(
        string $topicName,
        string $payload,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $publishOptions = null,
        ?DateTimeImmutable $expiresAt = null,
    ): PendingPublish;

    /**
     * Atomically allocates the next free packet identifier and inserts a pending SUBSCRIBE record.
     *
     * @param SubscriptionRecord[] $subscriptions
     *
     * @throws RepositoryException
     */
    public function createPendingSubscribe(array $subscriptions): PendingSubscribe;

    /**
     * Atomically allocates the next free packet identifier and inserts a pending UNSUBSCRIBE record.
     *
     * @param string[] $topicFilters
     * @param UserProperty[] $userProperties
     *
     * @throws RepositoryException
     */
    public function createPendingUnsubscribe(array $topicFilters, array $userProperties = []): PendingUnsubscribe;

    /**
     * Gets a pending outgoing record with the given packet identifier, if found.
     */
    public function getPendingOutgoing(int $messageId): ?PendingOutgoing;

    /**
     * Gets all pending outgoing records in ascending sequence order.
     *
     * @return PendingOutgoing[]
     */
    public function getPendingOutgoingMessages(): array;

    /**
     * Gets pending outgoing records whose last transmission is at or before the cutoff, in ascending sequence order.
     * Records which have never been transmitted (null lastSentAt) are excluded.
     *
     * @return PendingOutgoing[]
     */
    public function getPendingOutgoingLastSentBefore(DateTimeImmutable $cutoff): array;

    /**
     * Commits a transmission attempt before the corresponding packet is written to the socket.
     *
     * Transitions QUEUED to AWAITING_ACK (QoS 1 / SUBSCRIBE / UNSUBSCRIBE) or AWAITING_PUBREC (QoS 2 publish),
     * keeps AWAITING_PUBCOMP in that state for PUBREL transmissions, increments sendAttempts and sets lastSentAt.
     * Returns null when the operation is missing or must not be transmitted in its current state.
     */
    public function recordOutgoingTransmission(int $messageId, DateTimeImmutable $at): ?PendingOutgoing;

    /**
     * Commits the PUBREC transition for an outgoing QoS 2 publish.
     *
     * Transitions AWAITING_PUBREC to AWAITING_PUBCOMP and assigns a new pubRecSequence. Idempotent for
     * records already in AWAITING_PUBCOMP. Returns null when the record is missing, is not a QoS 2 publish
     * or is in an incompatible state.
     */
    public function markOutgoingPublishReceived(int $messageId, DateTimeImmutable $at): ?PendingPublish;

    /**
     * Atomically deletes a pending outgoing record when its kind and state match the expectations.
     *
     * Returns the removed record, or null without deleting when the record is absent or does not match.
     */
    public function removePendingOutgoing(
        int $messageId,
        ?OutgoingKind $expectedKind = null,
        ?OutgoingState $expectedState = null,
    ): ?PendingOutgoing;

    /**
     * Atomically verifies and deletes a pending SUBSCRIBE and upserts all accepted subscription records.
     *
     * @param SubscriptionRecord[] $acceptedSubscriptions
     */
    public function completeSubscribe(int $messageId, array $acceptedSubscriptions): ?PendingSubscribe;

    /**
     * Atomically verifies and deletes a pending UNSUBSCRIBE and removes the matching active subscriptions
     * except topic filters listed in `$keepTopicFilters` (rejected filters or filters replaced by a newer
     * SUBSCRIBE while the UNSUBSCRIBE was pending).
     *
     * @param string[] $keepTopicFilters
     */
    public function completeUnsubscribe(int $messageId, array $keepTopicFilters = []): ?PendingUnsubscribe;

    /**
     * Returns the number of pending outgoing records.
     */
    public function countPendingOutgoing(): int;

    /**
     * Inserts a pending incoming record atomically if absent.
     *
     * Returns true when inserted, or false when a record with the same packet identifier already exists.
     */
    public function insertPendingIncoming(PendingIncomingPublish $incoming): bool;

    /**
     * Gets a pending incoming record with the given packet identifier, if found.
     */
    public function getPendingIncoming(int $messageId): ?PendingIncomingPublish;

    /**
     * Atomically deletes and returns a pending incoming record, or null when absent.
     */
    public function removePendingIncoming(int $messageId): ?PendingIncomingPublish;

    /**
     * Returns the number of pending incoming records.
     */
    public function countPendingIncoming(): int;

    /**
     * Gets all active subscriptions in ascending sequence order.
     *
     * @return SubscriptionRecord[]
     */
    public function getSubscriptions(): array;

    /**
     * Replaces any existing subscription record with the same topic filter and assigns a new sequence position.
     */
    public function upsertSubscription(SubscriptionRecord $subscription): void;

    /**
     * Removes the active subscription with the given topic filter. Returns true when removed.
     */
    public function removeSubscription(string $topicFilter): bool;

    /**
     * Returns the number of active subscriptions.
     */
    public function countSubscriptions(): int;

    /**
     * Returns the sequence of the pending SUBSCRIBE request that established the active
     * subscription for the exact topic filter, or null when it was not established from
     * a pending request (or no active subscription exists).
     */
    public function getSubscriptionSourceSequence(string $topicFilter): ?int;

    /**
     * Marks an active subscription as provisional.
     *
     * A provisional subscription is retained only for early delivery after a successful UNSUBACK
     * while a newer SUBSCRIBE for the same filter is still pending. It is not treated as
     * broker-verified after reconnect and is removed if that newer SUBSCRIBE is rejected.
     */
    public function setSubscriptionProvisional(string $topicFilter, bool $provisional): void;

    /**
     * Determines whether the active subscription for the exact topic filter is provisional.
     */
    public function isSubscriptionProvisional(string $topicFilter): bool;
}
