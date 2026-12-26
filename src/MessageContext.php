<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Immutable context passed to MQTT 5 subscription callbacks and message received hooks.
 *
 * It combines the received message with the matching subscription information,
 * including the subscription identifiers that caused the delivery and the
 * wildcards matched by the subscription topic filter.
 *
 * @package PhpMqtt\Client
 */
final class MessageContext
{
    /**
     * The raw RETAIN flag of the received PUBLISH packet as seen on the wire.
     */
    public readonly bool $rawRetained;

    /**
     * Whether this delivery is unambiguously a retained-message delivery.
     *
     * With Retain As Published disabled the broker clears the RETAIN flag for live
     * messages, so a set raw flag means the message was delivered because of a
     * retained message. With Retain As Published enabled the broker preserves the
     * publisher's retain flag, which makes retained-on-subscribe and live retained
     * publishes indistinguishable on the wire; in that case this flag is only true
     * when explicitly supplied.
     */
    public readonly bool $deliveredRetained;

    /**
     * Creates a new message context.
     *
     * @param int[] $subscriptionIdentifiers
     * @param string[] $matchedWildcards
     */
    public function __construct(
        public readonly ReceivedMessage $message,
        public readonly array $subscriptionIdentifiers = [],
        public readonly array $matchedWildcards = [],
        public readonly ?string $topicFilter = null,
        ?bool $deliveredRetained = null,
        public readonly bool $retainAsPublished = false,
        public readonly ?RetainHandling $retainHandling = null,
        public readonly ?int $subscriptionIdentifier = null,
    )
    {
        $this->rawRetained       = $this->message->retain;
        $this->deliveredRetained = $deliveredRetained ?? ($this->rawRetained && !$this->retainAsPublished);

        foreach ($this->subscriptionIdentifiers as $index => $subscriptionIdentifier) {
            if (!is_int($subscriptionIdentifier) || $subscriptionIdentifier < 1 || $subscriptionIdentifier > 268_435_455) {
                throw new \InvalidArgumentException(sprintf(
                    'The subscription identifier at index [%s] must be in the range of 1 to 268435455.',
                    (string) $index
                ));
            }
        }

        foreach ($this->matchedWildcards as $index => $wildcard) {
            if (!is_string($wildcard)) {
                throw new \InvalidArgumentException(sprintf(
                    'The matched wildcard at index [%s] must be a string.',
                    (string) $index
                ));
            }
        }

        if ($this->topicFilter !== null && str_contains(haystack: $this->topicFilter, needle: "\0")) {
            throw new \InvalidArgumentException('The topic filter may not contain NUL characters.');
        }

        if ($this->subscriptionIdentifier !== null
            && ($this->subscriptionIdentifier < 1 || $this->subscriptionIdentifier > 268_435_455)
        ) {
            throw new \InvalidArgumentException('The subscription identifier must be in the range of 1 to 268435455.');
        }
    }

    /**
     * Returns the topic of the received message.
     */
    public function getTopic(): string
    {
        return $this->message->topic;
    }

    /**
     * Returns the payload of the received message.
     */
    public function getPayload(): string
    {
        return $this->message->payload;
    }

    /**
     * Returns the QoS level of the received message.
     */
    public function getQualityOfService(): int
    {
        return $this->message->qualityOfService;
    }

    /**
     * Returns whether the duplicate flag of the received message is set.
     */
    public function isDuplicate(): bool
    {
        return $this->message->duplicate;
    }

    /**
     * Returns whether the retain flag of the received message is set.
     */
    public function isRetained(): bool
    {
        return $this->message->retain;
    }

    /**
     * Returns the raw RETAIN flag of the received PUBLISH packet.
     */
    public function isRawRetained(): bool
    {
        return $this->rawRetained;
    }

    /**
     * Returns whether this delivery is unambiguously a retained-message delivery.
     */
    public function isDeliveredRetained(): bool
    {
        return $this->deliveredRetained;
    }

    /**
     * Returns whether the matching subscription requested Retain As Published.
     */
    public function isRetainAsPublished(): bool
    {
        return $this->retainAsPublished;
    }

    /**
     * Returns the retain handling option of the matching subscription, if known.
     */
    public function getRetainHandling(): ?RetainHandling
    {
        return $this->retainHandling;
    }

    /**
     * Returns the subscription identifier of the matching subscription, if any.
     */
    public function getSubscriptionIdentifier(): ?int
    {
        return $this->subscriptionIdentifier;
    }

    /**
     * Returns the subscription identifiers attributed to this delivery.
     *
     * @return int[]
     */
    public function getSubscriptionIdentifiers(): array
    {
        return $this->subscriptionIdentifiers;
    }

    /**
     * Returns the wildcards matched by the subscription topic filter.
     *
     * @return string[]
     */
    public function getMatchedWildcards(): array
    {
        return $this->matchedWildcards;
    }

    /**
     * Returns the topic filter of the matching subscription, if known.
     */
    public function getTopicFilter(): ?string
    {
        return $this->topicFilter;
    }

    /**
     * Returns the packet identifier of the received message, if any.
     */
    public function getPacketId(): ?int
    {
        return $this->message->packetId;
    }

    /**
     * Returns the typed MQTT 5 properties of the received message.
     */
    public function getProperties(): PublishProperties
    {
        return $this->message->properties;
    }
}
