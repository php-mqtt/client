<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 UNSUBACK packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class UnsubAckPacket implements Packet
{
    /**
     * Creates a new UNSUBACK packet.
     *
     * @param ReasonCode[] $reasonCodes
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly int $packetId,
        public readonly array $reasonCodes,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
    )
    {
    }

    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT;
    }
}
