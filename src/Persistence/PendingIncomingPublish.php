<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use DateTimeImmutable;
use PhpMqtt\Client\ReceivedMessage;

/**
 * Immutable durable record for an incoming QoS 2 PUBLISH awaiting PUBREL.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class PendingIncomingPublish
{
    public readonly ?DateTimeImmutable $expiresAt;

    public readonly DateTimeImmutable $receivedAt;

    /**
     * Creates a new pending incoming publish record.
     *
     * @param SubscriptionRecord[] $matchingSubscriptions
     */
    public function __construct(
        public int $messageId,
        public ReceivedMessage $message,
        ?DateTimeImmutable $expiresAt = null,
        public array $matchingSubscriptions = [],
        ?DateTimeImmutable $receivedAt = null,
    )
    {
        $this->expiresAt  = UtcTime::normalize($expiresAt);
        $this->receivedAt = UtcTime::normalize($receivedAt) ?? new DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * Determines whether the message expiry deadline has passed at the given time.
     */
    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return UtcTime::fromDateTimeImmutable($this->expiresAt)
            ->isAtOrBefore(UtcTime::fromDateTimeImmutable($now));
    }
}
