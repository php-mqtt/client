<?php

declare(strict_types=1);

namespace Tests\Fakes;

use DateTimeImmutable;
use PhpMqtt\Client\Contracts\Repository;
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
 * Repository decorator that throws a {@see RepositoryException} for configured transition methods.
 *
 * Failure is raised before the inner repository is called, simulating a failed pre-write commit.
 *
 * @package Tests\Fakes
 */
final class ThrowingRepository implements Repository
{
    /** @var array<string, true> */
    private array $failingMethods = [];

    public function __construct(
        private readonly Repository $repository,
    )
    {
    }

    /**
     * Makes the given repository method throw a RepositoryException until it is cleared again.
     */
    public function failOn(string ...$methods): void
    {
        foreach ($methods as $method) {
            $this->failingMethods[$method] = true;
        }
    }

    /**
     * Clears all configured failures.
     */
    public function clearFailures(): void
    {
        $this->failingMethods = [];
    }

    /**
     * Throws when the given method is configured to fail.
     */
    private function guard(string $method): void
    {
        if (isset($this->failingMethods[$method])) {
            throw new RepositoryException(sprintf('Injected persistence failure in [%s].', $method));
        }
    }

    /**
     * {@inheritDoc}
     */
    public function initializeSession(SessionDescriptor $descriptor): SessionMetadata
    {
        $this->guard(__FUNCTION__);

        return $this->repository->initializeSession($descriptor);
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
        $this->guard(__FUNCTION__);
        $this->repository->saveSessionMetadata($metadata);
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->guard(__FUNCTION__);
        $this->repository->reset();
    }

    /**
     * {@inheritDoc}
     */
    public function discardSessionState(bool $keepSubscriptions, array $removeTopicFilters = []): void
    {
        $this->guard(__FUNCTION__);
        $this->repository->discardSessionState($keepSubscriptions, $removeTopicFilters);
    }

    /**
     * {@inheritDoc}
     */
    public function clearPendingIncoming(): void
    {
        $this->guard(__FUNCTION__);
        $this->repository->clearPendingIncoming();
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
        $this->guard(__FUNCTION__);

        return $this->repository->createPendingPublish($topicName, $payload, $qualityOfService, $retain, $publishOptions, $expiresAt);
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingSubscribe(array $subscriptions): PendingSubscribe
    {
        $this->guard(__FUNCTION__);

        return $this->repository->createPendingSubscribe($subscriptions);
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingUnsubscribe(array $topicFilters, array $userProperties = []): PendingUnsubscribe
    {
        $this->guard(__FUNCTION__);

        return $this->repository->createPendingUnsubscribe($topicFilters, $userProperties);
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
        $this->guard(__FUNCTION__);

        return $this->repository->recordOutgoingTransmission($messageId, $at);
    }

    /**
     * {@inheritDoc}
     */
    public function markOutgoingPublishReceived(int $messageId, DateTimeImmutable $at): ?PendingPublish
    {
        $this->guard(__FUNCTION__);

        return $this->repository->markOutgoingPublishReceived($messageId, $at);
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
        $this->guard(__FUNCTION__);

        return $this->repository->removePendingOutgoing($messageId, $expectedKind, $expectedState);
    }

    /**
     * {@inheritDoc}
     */
    public function completeSubscribe(int $messageId, array $acceptedSubscriptions): ?PendingSubscribe
    {
        $this->guard(__FUNCTION__);

        return $this->repository->completeSubscribe($messageId, $acceptedSubscriptions);
    }

    /**
     * {@inheritDoc}
     */
    public function completeUnsubscribe(int $messageId, array $keepTopicFilters = []): ?PendingUnsubscribe
    {
        $this->guard(__FUNCTION__);

        return $this->repository->completeUnsubscribe($messageId, $keepTopicFilters);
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
        $this->guard(__FUNCTION__);

        return $this->repository->insertPendingIncoming($incoming);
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
        $this->guard(__FUNCTION__);

        return $this->repository->removePendingIncoming($messageId);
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
        $this->guard(__FUNCTION__);
        $this->repository->upsertSubscription($subscription);
    }

    /**
     * {@inheritDoc}
     */
    public function removeSubscription(string $topicFilter): bool
    {
        $this->guard(__FUNCTION__);

        return $this->repository->removeSubscription($topicFilter);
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
        $this->guard(__FUNCTION__);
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
