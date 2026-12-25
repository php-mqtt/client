<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\UserProperty;

/**
 * Shared typed representation of the MQTT 5 acknowledgement packets
 * PUBACK, PUBREC, PUBREL and PUBCOMP.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
abstract class AcknowledgementPacket implements Packet
{
    /**
     * Creates a new acknowledgement packet.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly int $packetId,
        public readonly ReasonCode $reasonCode = ReasonCode::SUCCESS,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
    )
    {
    }
}
