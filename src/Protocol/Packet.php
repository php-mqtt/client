<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol;

use PhpMqtt\Client\MessageType;

/**
 * Internal marker interface for typed protocol packet representations exchanged between
 * a {@see ProtocolDriver} and a {@see PacketCodec}.
 *
 * Packet implementations are internal to the protocol layer and intentionally not part
 * of the public MQTT 5 API. Each packet exposes its control packet type so the codec
 * and driver can route it without relying on raw arrays.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol
 */
interface Packet
{
    /**
     * Returns the MQTT control packet type of this packet.
     */
    public function getType(): MessageType;
}
