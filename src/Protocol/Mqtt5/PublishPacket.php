<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\PublishProperties;

/**
 * Typed MQTT 5 PUBLISH packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PublishPacket implements Packet
{
    /**
     * Creates a new PUBLISH packet.
     */
    public function __construct(
        public readonly string $topic,
        public readonly string $payload,
        public readonly int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        public readonly bool $duplicate = false,
        public readonly bool $retain = false,
        public readonly ?int $packetId = null,
        public readonly PublishProperties $properties = new PublishProperties(),
    )
    {
    }

    /**
     * @inheritDoc
     */
    public function getType(): MessageType
    {
        return MessageType::PUBLISH;
    }
}
