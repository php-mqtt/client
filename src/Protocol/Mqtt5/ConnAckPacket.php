<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\ReasonCode;

/**
 * Typed MQTT 5 CONNACK packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class ConnAckPacket implements Packet
{
    /**
     * Creates a new CONNACK packet.
     */
    public function __construct(
        public readonly bool $sessionPresent = false,
        public readonly ReasonCode $reasonCode = ReasonCode::SUCCESS,
        public readonly ConnAckProperties $properties = new ConnAckProperties(),
    )
    {
    }

    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::CONNECT_ACKNOWLEDGEMENT;
    }
}
