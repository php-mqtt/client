<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 AUTH packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class AuthPacket implements Packet
{
    /**
     * Creates a new AUTH packet.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ReasonCode $reasonCode = ReasonCode::SUCCESS,
        public readonly ?string $authenticationMethod = null,
        public readonly ?string $authenticationData = null,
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
        return MessageType::AUTH;
    }
}
