<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;

/**
 * Typed MQTT 5 PUBACK packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PubAckPacket extends AcknowledgementPacket
{
    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::PUBLISH_ACKNOWLEDGEMENT;
    }
}
