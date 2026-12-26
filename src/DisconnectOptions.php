<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable MQTT 5 options for a DISCONNECT packet.
 *
 * @package PhpMqtt\Client
 */
final class DisconnectOptions
{
    use ValidatesMqtt5Options;

    /**
     * Creates new disconnect options.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ReasonCode $reasonCode = ReasonCode::SUCCESS,
        public readonly ?int $sessionExpiryInterval = null,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
    )
    {
        if (!$this->reasonCode->isValidForClientDisconnect()) {
            throw new \InvalidArgumentException(sprintf(
                'The reason code [%s] is not valid in a DISCONNECT packet sent by the client.',
                $this->reasonCode->name
            ));
        }

        if ($this->sessionExpiryInterval !== null) {
            self::validateRange(field: 'session expiry interval', value: $this->sessionExpiryInterval, minimum: 0, maximum: 4_294_967_295);
        }

        if ($this->reasonString !== null) {
            self::validateMqttString(field: 'reason string', value: $this->reasonString);
        }

        self::validateUserProperties($this->userProperties);
    }
}
