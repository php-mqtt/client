<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable negotiated MQTT 5 connection information derived from the CONNACK packet.
 *
 * Defaults reflect the effective MQTT 5 behaviour when the corresponding CONNACK
 * property is absent from the packet.
 *
 * @package PhpMqtt\Client
 */
final class ConnectionInfo
{
    use ValidatesMqtt5Options;

    /**
     * Creates new connection information.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly bool $sessionPresent = false,
        public readonly ReasonCode $reasonCode = ReasonCode::SUCCESS,
        public readonly ?string $assignedClientIdentifier = null,
        public readonly ?int $serverKeepAlive = null,
        public readonly int $receiveMaximum = 65535,
        public readonly int $maximumPacketSize = 268_435_455,
        public readonly int $maximumQos = QualityOfService::EXACTLY_ONCE,
        public readonly bool $retainAvailable = true,
        public readonly int $topicAliasMaximum = 0,
        public readonly bool $wildcardSubscriptionAvailable = true,
        public readonly bool $subscriptionIdentifiersAvailable = true,
        public readonly bool $sharedSubscriptionAvailable = true,
        public readonly ?int $sessionExpiryInterval = null,
        public readonly ?string $responseInformation = null,
        public readonly ?string $serverReference = null,
        public readonly ?string $authenticationMethod = null,
        public readonly ?string $authenticationData = null,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
    )
    {
        if ($this->assignedClientIdentifier !== null) {
            self::validateMqttString('assigned client identifier', $this->assignedClientIdentifier, false);
        }

        if ($this->serverKeepAlive !== null) {
            self::validateRange('server keep alive', $this->serverKeepAlive, 0, 65535);
        }

        self::validateRange('receive maximum', $this->receiveMaximum, 1, 65535);
        self::validateRange('maximum packet size', $this->maximumPacketSize, 1, 4_294_967_295);
        self::validateRange('maximum QoS', $this->maximumQos, QualityOfService::AT_MOST_ONCE, QualityOfService::EXACTLY_ONCE);
        self::validateRange('topic alias maximum', $this->topicAliasMaximum, 0, 65535);

        if ($this->sessionExpiryInterval !== null) {
            self::validateRange('session expiry interval', $this->sessionExpiryInterval, 0, 4_294_967_295);
        }

        if ($this->responseInformation !== null) {
            self::validateMqttString('response information', $this->responseInformation);
        }

        if ($this->serverReference !== null) {
            self::validateMqttString('server reference', $this->serverReference);
        }

        if ($this->authenticationMethod !== null) {
            self::validateMqttString('authentication method', $this->authenticationMethod, false);
        }

        if ($this->reasonString !== null) {
            self::validateMqttString('reason string', $this->reasonString);
        }

        self::validateUserProperties($this->userProperties);
    }
}
