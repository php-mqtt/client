<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 SUBSCRIBE packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class SubscribePacket implements Packet
{
    /**
     * Creates a new SUBSCRIBE packet.
     *
     * @param SubscriptionTopic[] $subscriptions
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly int $packetId,
        public readonly array $subscriptions,
        public readonly ?int $subscriptionIdentifier = null,
        public readonly array $userProperties = [],
    )
    {
    }

    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::SUBSCRIBE;
    }
}
