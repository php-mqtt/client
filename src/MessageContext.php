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
    )
    {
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

        if ($this->topicFilter !== null && str_contains($this->topicFilter, "\0")) {
            throw new \InvalidArgumentException('The topic filter may not contain NUL characters.');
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
