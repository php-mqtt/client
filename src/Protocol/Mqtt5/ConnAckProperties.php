<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\UserProperty;

/**
 * Typed MQTT 5 properties of a CONNACK packet.
 *
 * A null value means the property is absent from the packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class ConnAckProperties
{
    /**
     * Creates new CONNACK properties.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ?int $sessionExpiryInterval = null,
        public readonly ?int $receiveMaximum = null,
        public readonly ?int $maximumQos = null,
        public readonly ?bool $retainAvailable = null,
        public readonly ?int $maximumPacketSize = null,
        public readonly ?string $assignedClientIdentifier = null,
        public readonly ?int $topicAliasMaximum = null,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
        public readonly ?bool $wildcardSubscriptionAvailable = null,
        public readonly ?bool $subscriptionIdentifiersAvailable = null,
        public readonly ?bool $sharedSubscriptionAvailable = null,
        public readonly ?int $serverKeepAlive = null,
        public readonly ?string $responseInformation = null,
        public readonly ?string $serverReference = null,
        public readonly ?string $authenticationMethod = null,
        public readonly ?string $authenticationData = null,
    )
    {
    }
}
