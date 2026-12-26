<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\QualityOfService;

/**
 * Typed MQTT 5 will message carried by a CONNECT packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class WillMessage
{
    /**
     * Creates a new will message.
     */
    public function __construct(
        public readonly string $topic,
        public readonly string $payload,
        public readonly int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        public readonly bool $retain = false,
        public readonly WillProperties $properties = new WillProperties(),
    )
    {
    }
}
