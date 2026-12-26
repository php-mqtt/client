<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 properties of a will message in a CONNECT packet.
 *
 * A null value means the property is absent from the packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class WillProperties
{
    /**
     * Creates new will properties.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ?int $willDelayInterval = null,
        public readonly ?PayloadFormatIndicator $payloadFormatIndicator = null,
        public readonly ?int $messageExpiryInterval = null,
        public readonly ?string $contentType = null,
        public readonly ?string $responseTopic = null,
        public readonly ?string $correlationData = null,
        public readonly array $userProperties = [],
    )
    {
    }
}
