<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;

/**
 * Typed MQTT 5 PUBCOMP packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PubCompPacket extends AcknowledgementPacket
{
    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::PUBLISH_COMPLETE;
    }
}
