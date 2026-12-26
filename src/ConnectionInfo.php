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
            self::validateMqttString(field: 'assigned client identifier', value: $this->assignedClientIdentifier, allowEmpty: false);
        }

        if ($this->serverKeepAlive !== null) {
            self::validateRange(field: 'server keep alive', value: $this->serverKeepAlive, minimum: 0, maximum: 65535);
        }

        self::validateRange(field: 'receive maximum', value: $this->receiveMaximum, minimum: 1, maximum: 65535);
        self::validateRange(field: 'maximum packet size', value: $this->maximumPacketSize, minimum: 1, maximum: 4_294_967_295);
        self::validateRange(
            field: 'maximum QoS',
            value: $this->maximumQos,
            minimum: QualityOfService::AT_MOST_ONCE,
            maximum: QualityOfService::EXACTLY_ONCE
        );
        self::validateRange(field: 'topic alias maximum', value: $this->topicAliasMaximum, minimum: 0, maximum: 65535);

        if ($this->sessionExpiryInterval !== null) {
            self::validateRange(field: 'session expiry interval', value: $this->sessionExpiryInterval, minimum: 0, maximum: 4_294_967_295);
        }

        if ($this->responseInformation !== null) {
            self::validateMqttString(field: 'response information', value: $this->responseInformation);
        }

        if ($this->serverReference !== null) {
            self::validateMqttString(field: 'server reference', value: $this->serverReference);
        }

        if ($this->authenticationMethod !== null) {
            self::validateMqttString(field: 'authentication method', value: $this->authenticationMethod, allowEmpty: false);
        }

        if ($this->reasonString !== null) {
            self::validateMqttString(field: 'reason string', value: $this->reasonString);
        }

        self::validateUserProperties($this->userProperties);
    }
}
