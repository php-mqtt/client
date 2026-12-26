<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;

/**
 * Typed MQTT 5 PINGREQ packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PingReqPacket implements Packet
{
    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::PING_REQUEST;
    }
}
