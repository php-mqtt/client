<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 DISCONNECT packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class DisconnectPacket implements Packet
{
    /**
     * Creates a new DISCONNECT packet.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ReasonCode $reasonCode = ReasonCode::SUCCESS,
        public readonly ?int $sessionExpiryInterval = null,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
        public readonly ?string $serverReference = null,
    )
    {
    }

    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::DISCONNECT;
    }
}
