<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable MQTT 5 specific connection and session options.
 *
 * These options are composed into the shared {@see ConnectionSettings} via
 * {@see ConnectionSettings::setMqtt5Options()} and used by the MQTT 5 client
 * to build the CONNECT packet and negotiate the session.
 *
 * @package PhpMqtt\Client
 */
final class Mqtt5ConnectionOptions
{
    use ValidatesMqtt5Options;

    /**
     * Creates new MQTT 5 connection options.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly bool $cleanStart = false,
        public readonly int $sessionExpiryInterval = 0,
        public readonly int $receiveMaximum = 65535,
        public readonly int $maximumPacketSize = 268_435_455,
        public readonly int $topicAliasMaximum = 0,
        public readonly bool $requestResponseInformation = false,
        public readonly bool $requestProblemInformation = true,
        public readonly array $userProperties = [],
        public readonly ?string $authenticationMethod = null,
        public readonly ?string $authenticationData = null,
        public readonly ?WillOptions $will = null,
        public readonly ?OutboundTopicAliasPolicy $outboundTopicAliasPolicy = null,
    )
    {
        self::validateRange(field: 'session expiry interval', value: $this->sessionExpiryInterval, minimum: 0, maximum: 4_294_967_295);
        self::validateRange(field: 'receive maximum', value: $this->receiveMaximum, minimum: 1, maximum: 65535);
        self::validateRange(field: 'maximum packet size', value: $this->maximumPacketSize, minimum: 1, maximum: 4_294_967_295);
        self::validateRange(field: 'topic alias maximum', value: $this->topicAliasMaximum, minimum: 0, maximum: 65535);
        self::validateUserProperties($this->userProperties);

        if ($this->authenticationMethod !== null) {
            self::validateMqttString(field: 'authentication method', value: $this->authenticationMethod, allowEmpty: false);
        }

        if ($this->authenticationData !== null && $this->authenticationMethod === null) {
            throw new \InvalidArgumentException('Authentication data cannot be set without an authentication method.');
        }
    }

    /**
     * Returns MQTT 5 connection options using the MQTT 5 defaults.
     */
    public static function defaults(): self
    {
        return new self();
    }

    /**
     * Returns a copy with the clean start flag set to the given value.
     */
    public function withCleanStart(bool $cleanStart): self
    {
        return new self(
            cleanStart: $cleanStart,
            sessionExpiryInterval: $this->sessionExpiryInterval,
            receiveMaximum: $this->receiveMaximum,
            maximumPacketSize: $this->maximumPacketSize,
            topicAliasMaximum: $this->topicAliasMaximum,
            requestResponseInformation: $this->requestResponseInformation,
            requestProblemInformation: $this->requestProblemInformation,
            userProperties: $this->userProperties,
            authenticationMethod: $this->authenticationMethod,
            authenticationData: $this->authenticationData,
            will: $this->will,
            outboundTopicAliasPolicy: $this->outboundTopicAliasPolicy
        );
    }

    /**
     * Returns options for an automatic reconnect attempt.
     *
     * Automatic reconnects always use Clean Start 0 so that a non-expired session can be
     * resumed and pending state can be replayed. If the broker overrode the session expiry
     * interval in its CONNACK, that negotiated value is preserved for the reconnect attempt.
     */
    public function forReconnect(?int $negotiatedSessionExpiryInterval = null): self
    {
        return new self(
            cleanStart: false,
            sessionExpiryInterval: $negotiatedSessionExpiryInterval ?? $this->sessionExpiryInterval,
            receiveMaximum: $this->receiveMaximum,
            maximumPacketSize: $this->maximumPacketSize,
            topicAliasMaximum: $this->topicAliasMaximum,
            requestResponseInformation: $this->requestResponseInformation,
            requestProblemInformation: $this->requestProblemInformation,
            userProperties: $this->userProperties,
            authenticationMethod: $this->authenticationMethod,
            authenticationData: $this->authenticationData,
            will: $this->will,
            outboundTopicAliasPolicy: $this->outboundTopicAliasPolicy
        );
    }
}
