<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Immutable base record for a pending outgoing MQTT operation.
 *
 * @package PhpMqtt\Client\Persistence
 */
abstract readonly class PendingOutgoing
{
    public readonly ?DateTimeImmutable $lastSentAt;

    /**
     * Creates a new pending outgoing record.
     */
    public function __construct(
        public int $messageId,
        public OutgoingKind $kind,
        public OutgoingState $state,
        public int $sequence,
        public int $sendAttempts = 0,
        ?DateTimeImmutable $lastSentAt = null,
        public ?int $pubRecSequence = null,
    )
    {
        $this->lastSentAt = $lastSentAt === null || $lastSentAt->getTimezone()->getName() === 'UTC'
            ? $lastSentAt
            : $lastSentAt->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Returns a copy transitioned to the given state with updated transmission counters.
     */
    abstract public function transition(
        OutgoingState $state,
        int $sendAttempts,
        DateTimeImmutable $at,
        ?int $pubRecSequence = null,
    ): self;
}
