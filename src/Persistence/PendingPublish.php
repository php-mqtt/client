<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use PhpMqtt\Client\PublishOptions;

/**
 * Immutable durable record for a pending outgoing PUBLISH.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class PendingPublish extends PendingOutgoing
{
    public readonly ?DateTimeImmutable $expiresAt;

    /**
     * Creates a new pending publish record.
     */
    public function __construct(
        int $messageId,
        OutgoingState $state,
        int $sequence,
        int $sendAttempts = 0,
        ?DateTimeImmutable $lastSentAt = null,
        ?int $pubRecSequence = null,
        public string $topicName = '',
        public string $payload = '',
        public int $qualityOfService = 1,
        public bool $retain = false,
        public ?PublishOptions $publishOptions = null,
        ?DateTimeImmutable $expiresAt = null,
    )
    {
        parent::__construct(
            messageId: $messageId,
            kind: OutgoingKind::PUBLISH,
            state: $state,
            sequence: $sequence,
            sendAttempts: $sendAttempts,
            lastSentAt: $lastSentAt,
            pubRecSequence: $pubRecSequence
        );

        $this->expiresAt = $expiresAt === null || $expiresAt->getTimezone()->getName() === 'UTC'
            ? $expiresAt
            : $expiresAt->setTimezone(new DateTimeZone('UTC'));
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
            pubRecSequence: $pubRecSequence ?? $this->pubRecSequence,
            topicName: $this->topicName,
            payload: $this->payload,
            qualityOfService: $this->qualityOfService,
            retain: $this->retain,
            publishOptions: $this->publishOptions,
            expiresAt: $this->expiresAt
        );
    }

    /**
     * Returns a copy in AWAITING_PUBCOMP with the given PUBREC sequence.
     */
    public function withPublishReceived(int $pubRecSequence): self
    {
        return new self(
            messageId: $this->messageId,
            state: OutgoingState::AWAITING_PUBCOMP,
            sequence: $this->sequence,
            sendAttempts: $this->sendAttempts,
            lastSentAt: $this->lastSentAt,
            pubRecSequence: $pubRecSequence,
            topicName: $this->topicName,
            payload: $this->payload,
            qualityOfService: $this->qualityOfService,
            retain: $this->retain,
            publishOptions: $this->publishOptions,
            expiresAt: $this->expiresAt
        );
    }

    /**
     * Determines whether this publish has already been transmitted at least once.
     */
    public function hasBeenSent(): bool
    {
        return $this->state !== OutgoingState::QUEUED;
    }

    /**
     * Determines whether this publish is an outgoing QoS 2 publish awaiting PUBCOMP.
     */
    public function isAwaitingPubComp(): bool
    {
        return $this->qualityOfService === 2 && $this->state === OutgoingState::AWAITING_PUBCOMP;
    }
}
