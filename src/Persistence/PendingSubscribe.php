<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use DateTimeImmutable;

/**
 * Immutable durable record for a pending outgoing SUBSCRIBE.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class PendingSubscribe extends PendingOutgoing
{
    /**
     * Creates a new pending subscribe record.
     *
     * @param SubscriptionRecord[] $subscriptions
     */
    public function __construct(
        int $messageId,
        OutgoingState $state,
        int $sequence,
        int $sendAttempts = 0,
        ?DateTimeImmutable $lastSentAt = null,
        public array $subscriptions = [],
    )
    {
        parent::__construct(
            messageId: $messageId,
            kind: OutgoingKind::SUBSCRIBE,
            state: $state,
            sequence: $sequence,
            sendAttempts: $sendAttempts,
            lastSentAt: $lastSentAt,
            pubRecSequence: null
        );
    }

    /**
     * {@inheritDoc}
     */
    public function transition(
        OutgoingState $state,
        int $sendAttempts,
        DateTimeImmutable $at,
        ?int $pubRecSequence = null,
    ): self
    {
        return new self(
            messageId: $this->messageId,
            state: $state,
            sequence: $this->sequence,
            sendAttempts: $sendAttempts,
            lastSentAt: $at,
            subscriptions: $this->subscriptions
        );
    }

    /**
     * Returns the topic filter of the first subscription in this request, if any.
     */
    public function getFirstTopicFilter(): ?string
    {
        return $this->subscriptions[0]->topicFilter ?? null;
    }
}
