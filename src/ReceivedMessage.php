<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable representation of a received MQTT 5 PUBLISH packet.
 *
 * The message contains all wire-level fields including DUP, RETAIN, the packet
 * identifier and the typed PUBLISH properties. Subscription matching data is
 * exposed through {@see MessageContext}.
 *
 * @package PhpMqtt\Client
 */
final class ReceivedMessage
{
    use ValidatesMqtt5Options;

    /**
     * Creates a new received message.
     */
    public function __construct(
        public readonly string $topic,
        public readonly string $payload,
        public readonly int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        public readonly bool $duplicate = false,
        public readonly bool $retain = false,
        public readonly ?int $packetId = null,
        public readonly PublishProperties $properties = new PublishProperties(),
    )
    {
        self::validateTopicName(field: 'topic', topic: $this->topic);
        self::validateRange(
            field: 'quality of service',
            value: $this->qualityOfService,
            minimum: QualityOfService::AT_MOST_ONCE,
            maximum: QualityOfService::EXACTLY_ONCE
        );
        self::validatePacketIdentifier($this->packetId);

        if ($this->qualityOfService === QualityOfService::AT_MOST_ONCE && $this->packetId !== null) {
            throw new \InvalidArgumentException('A QoS 0 message cannot have a packet identifier.');
        }

        if ($this->qualityOfService === QualityOfService::AT_MOST_ONCE && $this->duplicate) {
            throw new \InvalidArgumentException('A QoS 0 message cannot have the duplicate flag set.');
        }
    }

    /**
     * Returns the subscription identifiers attached to the message properties.
     *
     * @return int[]
     */
    public function getSubscriptionIdentifiers(): array
    {
        return $this->properties->subscriptionIdentifiers;
    }
}
