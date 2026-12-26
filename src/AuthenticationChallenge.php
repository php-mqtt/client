<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable context passed to an enhanced MQTT 5 authentication handler.
 *
 * The authentication data is binary data as defined by the negotiated
 * authentication method. It is never interpreted as UTF-8 and is never logged
 * by the client. The `round` is 1-based for broker challenges during the
 * handshake or re-authentication and 0 for the initial re-authentication request.
 *
 * @package PhpMqtt\Client
 */
final class AuthenticationChallenge
{
    use ValidatesMqtt5Options;

    /**
     * Creates a new authentication challenge.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly string $authenticationMethod,
        public readonly ?string $authenticationData = null,
        public readonly ReasonCode $reasonCode = ReasonCode::CONTINUE_AUTHENTICATION,
        public readonly bool $reauthentication = false,
        public readonly int $round = 1,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
    )
    {
        self::validateMqttString(field: 'authentication method', value: $this->authenticationMethod, allowEmpty: false);

        if ($this->reasonCode !== ReasonCode::CONTINUE_AUTHENTICATION
            && $this->reasonCode !== ReasonCode::REAUTHENTICATE
        ) {
            throw new \InvalidArgumentException(sprintf(
                'The reason code [%s] is not valid for an authentication challenge.',
                $this->reasonCode->name
            ));
        }

        self::validateRange(field: 'authentication round', value: $this->round, minimum: 0, maximum: PHP_INT_MAX);

        if ($this->reasonString !== null) {
            self::validateMqttString(field: 'reason string', value: $this->reasonString);
        }

        self::validateUserProperties($this->userProperties);
    }
}
