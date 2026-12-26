<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable description of a DISCONNECT packet received from the broker.
 *
 * The broker may close an established connection with a reason code and
 * optional properties. The client never follows a Server Reference
 * automatically; the reference is exposed here so applications can decide
 * whether and where to reconnect manually.
 *
 * @package PhpMqtt\Client
 */
final class ServerDisconnect
{
    use ValidatesMqtt5Options;

    /**
     * Creates a new server disconnect description.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ReasonCode $reasonCode = ReasonCode::SUCCESS,
        public readonly ?int $sessionExpiryInterval = null,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
        public readonly ?string $serverReference = null,
    )
    {
        if (!$this->reasonCode->isValidForServerDisconnect()) {
            throw new \InvalidArgumentException(sprintf(
                'The reason code [%s] is not valid in a DISCONNECT packet sent by the server.',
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

        if ($this->serverReference !== null) {
            self::validateMqttString(field: 'server reference', value: $this->serverReference);
        }
    }

    /**
     * Determines whether the broker asked the client to use another server.
     *
     * Automatic redirection is intentionally unsupported. This helper only
     * identifies the redirect reason codes so callers and logs can react to
     * them explicitly.
     */
    public function isRedirection(): bool
    {
        return $this->reasonCode === ReasonCode::USE_ANOTHER_SERVER
            || $this->reasonCode === ReasonCode::SERVER_MOVED;
    }
}
