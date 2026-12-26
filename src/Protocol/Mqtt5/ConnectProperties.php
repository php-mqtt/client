<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 properties of a CONNECT packet.
 *
 * A null value means the property is absent from the packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class ConnectProperties
{
    /**
     * Creates new CONNECT properties.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ?int $sessionExpiryInterval = null,
        public readonly ?int $receiveMaximum = null,
        public readonly ?int $maximumPacketSize = null,
        public readonly ?int $topicAliasMaximum = null,
        public readonly ?bool $requestResponseInformation = null,
        public readonly ?bool $requestProblemInformation = null,
        public readonly array $userProperties = [],
        public readonly ?string $authenticationMethod = null,
        public readonly ?string $authenticationData = null,
    )
    {
    }
}
