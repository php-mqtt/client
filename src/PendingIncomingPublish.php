<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Represents an incoming MQTT 5 QoS 2 PUBLISH which has been acknowledged with
 * PUBREC but not yet released by the broker.
 *
 * @package PhpMqtt\Client
 */
class PendingIncomingPublish extends PendingMessage
{
    /**
     * Creates a new pending incoming publish object.
     *
     * @param Subscription[] $matchingSubscriptions Local subscriptions resolved when the PUBLISH was accepted
     */
    public function __construct(
        int $messageId,
        private ReceivedMessage $message,
        private ?float $expiresAt = null,
        private array $matchingSubscriptions = [],
    )
    {
        parent::__construct($messageId);
    }

    /**
     * Returns the local subscriptions that matched when the PUBLISH was accepted.
     *
     * @return Subscription[]
     */
    public function getMatchingSubscriptions(): array
    {
        return $this->matchingSubscriptions;
    }

    /**
     * Returns the received message awaiting release.
     */
    public function getMessage(): ReceivedMessage
    {
        return $this->message;
    }

    /**
     * Returns the absolute message-expiry deadline as Unix timestamp with microseconds, if any.
     */
    public function getExpiresAt(): ?float
    {
        return $this->expiresAt;
    }

    /**
     * Sets the absolute message-expiry deadline as Unix timestamp with microseconds.
     */
    public function setExpiresAt(?float $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
    }

    /**
     * Determines whether the message expiry deadline has passed at the given time.
     */
    public function isExpiredAt(float $now): bool
    {
        return $this->expiresAt !== null && $now >= $this->expiresAt;
    }
}
