<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable result of an acknowledged MQTT 5 operation.
 *
 * Used for PUBACK, PUBREC, PUBCOMP, SUBACK and UNSUBACK results, including
 * negative acknowledgements carrying an error reason code.
 *
 * @package PhpMqtt\Client
 */
final class AcknowledgementResult
{
    use ValidatesMqtt5Options;

    /**
     * Creates a new acknowledgement result.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ReasonCode $reasonCode,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
        public readonly ?int $packetId = null,
    )
    {
        if ($this->reasonString !== null) {
            self::validateMqttString('reason string', $this->reasonString);
        }

        self::validateUserProperties($this->userProperties);
        self::validatePacketIdentifier($this->packetId);
    }

    /**
     * Determines whether the acknowledged operation succeeded.
     */
    public function isSuccess(): bool
    {
        return $this->reasonCode->isSuccess();
    }

    /**
     * Determines whether the acknowledged operation failed with an error reason code.
     */
    public function isError(): bool
    {
        return $this->reasonCode->isError();
    }
}
