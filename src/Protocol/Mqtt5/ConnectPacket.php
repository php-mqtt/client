<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;

/**
 * Typed MQTT 5 CONNECT packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class ConnectPacket implements Packet
{
    /**
     * Creates a new CONNECT packet.
     */
    public function __construct(
        public readonly string $clientId,
        public readonly bool $cleanStart = false,
        public readonly int $keepAlive = 0,
        public readonly ConnectProperties $properties = new ConnectProperties(),
        public readonly ?WillMessage $will = null,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
    )
    {
    }

    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::CONNECT;
    }
}
