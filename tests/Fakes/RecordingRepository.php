<?php

declare(strict_types=1);

namespace Tests\Fakes;

use DateTimeImmutable;
use PhpMqtt\Client\Contracts\Repository;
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
 * Repository decorator that records successful state transitions into a shared event log.
 *
 * Used to assert that durable transitions are committed before the wire packets relying on them
 * are written (write-ordering tests).
 *
 * @package Tests\Fakes
 */
final class RecordingRepository implements Repository
{
    public function __construct(
        private readonly Repository $repository,
        private readonly RepositoryEventLog $log,
    )
    {
    }

    /**
     * {@inheritDoc}
     */
    public function initializeSession(SessionDescriptor $descriptor): SessionMetadata
    {
        $result = $this->repository->initializeSession($descriptor);
        $this->log->record('repository.initializeSession');

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function getSessionMetadata(): ?SessionMetadata
    {
        return $this->repository->getSessionMetadata();
    }

    /**
     * {@inheritDoc}
     */
    public function saveSessionMetadata(SessionMetadata $metadata): void
    {
        $this->repository->saveSessionMetadata($metadata);
        $this->log->record('repository.saveSessionMetadata');
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->repository->reset();
        $this->log->record('repository.reset');
    }

    /**
     * {@inheritDoc}
     */
    public function discardSessionState(bool $keepSubscriptions, array $removeTopicFilters = []): void
    {
        $this->repository->discardSessionState($keepSubscriptions, $removeTopicFilters);
        $this->log->record('repository.discardSessionState');
    }

    /**
     * {@inheritDoc}
     */
    public function clearPendingIncoming(): void
    {
        $this->repository->clearPendingIncoming();
        $this->log->record('repository.clearPendingIncoming');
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
        $record = $this->repository->createPendingPublish($topicName, $payload, $qualityOfService, $retain, $publishOptions, $expiresAt);
        $this->log->record('repository.createPendingPublish#' . $record->messageId);

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingSubscribe(array $subscriptions): PendingSubscribe
    {
        $record = $this->repository->createPendingSubscribe($subscriptions);
        $this->log->record('repository.createPendingSubscribe#' . $record->messageId);

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingUnsubscribe(array $topicFilters, array $userProperties = []): PendingUnsubscribe
    {
        $record = $this->repository->createPendingUnsubscribe($topicFilters, $userProperties);
        $this->log->record('repository.createPendingUnsubscribe#' . $record->messageId);

        return $record;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoing(int $messageId): ?PendingOutgoing
    {
        return $this->repository->getPendingOutgoing($messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingMessages(): array
    {
        return $this->repository->getPendingOutgoingMessages();
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingLastSentBefore(DateTimeImmutable $cutoff): array
    {
        return $this->repository->getPendingOutgoingLastSentBefore($cutoff);
    }

    /**
     * {@inheritDoc}
     */
    public function recordOutgoingTransmission(int $messageId, DateTimeImmutable $at): ?PendingOutgoing
    {
        $result = $this->repository->recordOutgoingTransmission($messageId, $at);

        if ($result !== null) {
            $this->log->record('repository.recordOutgoingTransmission#' . $messageId);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function markOutgoingPublishReceived(int $messageId, DateTimeImmutable $at): ?PendingPublish
    {
        $result = $this->repository->markOutgoingPublishReceived($messageId, $at);

        if ($result !== null) {
            $this->log->record('repository.markOutgoingPublishReceived#' . $messageId);
        }

        return $result;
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
        $result = $this->repository->removePendingOutgoing($messageId, $expectedKind, $expectedState);

        if ($result !== null) {
            $this->log->record('repository.removePendingOutgoing#' . $messageId);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function completeSubscribe(int $messageId, array $acceptedSubscriptions): ?PendingSubscribe
    {
        $result = $this->repository->completeSubscribe($messageId, $acceptedSubscriptions);

        if ($result !== null) {
            $this->log->record('repository.completeSubscribe#' . $messageId);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function completeUnsubscribe(int $messageId, array $keepTopicFilters = []): ?PendingUnsubscribe
    {
        $result = $this->repository->completeUnsubscribe($messageId, $keepTopicFilters);

        if ($result !== null) {
            $this->log->record('repository.completeUnsubscribe#' . $messageId);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingOutgoing(): int
    {
        return $this->repository->countPendingOutgoing();
    }

    /**
     * {@inheritDoc}
     */
    public function insertPendingIncoming(PendingIncomingPublish $incoming): bool
    {
        $inserted = $this->repository->insertPendingIncoming($incoming);
        $this->log->record('repository.insertPendingIncoming#' . $incoming->messageId . ($inserted ? '' : ':duplicate'));

        return $inserted;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        return $this->repository->getPendingIncoming($messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        $result = $this->repository->removePendingIncoming($messageId);

        if ($result !== null) {
            $this->log->record('repository.removePendingIncoming#' . $messageId);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingIncoming(): int
    {
        return $this->repository->countPendingIncoming();
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptions(): array
    {
        return $this->repository->getSubscriptions();
    }

    /**
     * {@inheritDoc}
     */
    public function upsertSubscription(SubscriptionRecord $subscription): void
    {
        $this->repository->upsertSubscription($subscription);
        $this->log->record('repository.upsertSubscription:' . $subscription->topicFilter);
    }

    /**
     * {@inheritDoc}
     */
    public function removeSubscription(string $topicFilter): bool
    {
        $removed = $this->repository->removeSubscription($topicFilter);

        if ($removed) {
            $this->log->record('repository.removeSubscription:' . $topicFilter);
        }

        return $removed;
    }

    /**
     * {@inheritDoc}
     */
    public function countSubscriptions(): int
    {
        return $this->repository->countSubscriptions();
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptionSourceSequence(string $topicFilter): ?int
    {
        return $this->repository->getSubscriptionSourceSequence($topicFilter);
    }

    /**
     * {@inheritDoc}
     */
    public function setSubscriptionProvisional(string $topicFilter, bool $provisional): void
    {
        $this->repository->setSubscriptionProvisional($topicFilter, $provisional);
    }

    /**
     * {@inheritDoc}
     */
    public function isSubscriptionProvisional(string $topicFilter): bool
    {
        return $this->repository->isSubscriptionProvisional($topicFilter);
    }
}
