<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 UNSUBSCRIBE packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class UnsubscribePacket implements Packet
{
    /**
     * Creates a new UNSUBSCRIBE packet.
     *
     * @param string[] $topicFilters
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly int $packetId,
        public readonly array $topicFilters,
        public readonly array $userProperties = [],
    )
    {
    }

    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::UNSUBSCRIBE;
    }
}
