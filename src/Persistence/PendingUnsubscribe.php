<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use DateTimeImmutable;
use PhpMqtt\Client\UserProperty;

/**
 * Immutable durable record for a pending outgoing UNSUBSCRIBE.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class PendingUnsubscribe extends PendingOutgoing
{
    /**
     * Creates a new pending unsubscribe record.
     *
     * @param string[] $topicFilters
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        int $messageId,
        OutgoingState $state,
        int $sequence,
        int $sendAttempts = 0,
        ?DateTimeImmutable $lastSentAt = null,
        public array $topicFilters = [],
        public array $userProperties = [],
    )
    {
        parent::__construct(
            messageId: $messageId,
            kind: OutgoingKind::UNSUBSCRIBE,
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
            topicFilters: $this->topicFilters,
            userProperties: $this->userProperties
        );
    }
}
