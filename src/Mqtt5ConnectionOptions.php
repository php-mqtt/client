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
    )
    {
        self::validateRange('session expiry interval', $this->sessionExpiryInterval, 0, 4_294_967_295);
        self::validateRange('receive maximum', $this->receiveMaximum, 1, 65535);
        self::validateRange('maximum packet size', $this->maximumPacketSize, 1, 4_294_967_295);
        self::validateRange('topic alias maximum', $this->topicAliasMaximum, 0, 65535);
        self::validateUserProperties($this->userProperties);

        if ($this->authenticationMethod !== null) {
            self::validateMqttString('authentication method', $this->authenticationMethod, false);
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
     * Returns options for an automatic reconnect attempt.
     *
     * Automatic reconnects always use Clean Start 0 so that a non-expired session can be
     * resumed and pending state can be replayed. If the broker overrode the session expiry
     * interval in its CONNACK, that negotiated value is preserved for the reconnect attempt.
     */
    public function forReconnect(?int $negotiatedSessionExpiryInterval = null): self
    {
        return new self(
            false,
            $negotiatedSessionExpiryInterval ?? $this->sessionExpiryInterval,
            $this->receiveMaximum,
            $this->maximumPacketSize,
            $this->topicAliasMaximum,
            $this->requestResponseInformation,
            $this->requestProblemInformation,
            $this->userProperties,
            $this->authenticationMethod,
            $this->authenticationData,
            $this->will
        );
    }
}
