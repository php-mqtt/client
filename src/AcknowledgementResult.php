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
     * For SUBACK and UNSUBACK results, the per-topic-filter outcomes are exposed through
     * {@see $filterResults}, while {@see $reasonCode} carries the aggregate outcome.
     *
     * @param UserProperty[]    $userProperties
     * @param TopicFilterResult[] $filterResults
     */
    public function __construct(
        public readonly ReasonCode $reasonCode,
        public readonly ?string $reasonString = null,
        public readonly array $userProperties = [],
        public readonly ?int $packetId = null,
        public readonly array $filterResults = [],
    )
    {
        if ($this->reasonString !== null) {
            self::validateMqttString(field: 'reason string', value: $this->reasonString);
        }

        self::validateUserProperties($this->userProperties);
        self::validatePacketIdentifier($this->packetId);

        foreach ($this->filterResults as $index => $filterResult) {
            if (!$filterResult instanceof TopicFilterResult) {
                throw new \InvalidArgumentException(sprintf(
                    'The filter result at index [%s] must be an instance of %s.',
                    (string) $index,
                    TopicFilterResult::class
                ));
            }
        }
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

    /**
     * Returns the per-topic-filter result for the given topic filter, if present.
     */
    public function getFilterResult(string $topicFilter): ?TopicFilterResult
    {
        foreach ($this->filterResults as $filterResult) {
            if ($filterResult->topicFilter === $topicFilter) {
                return $filterResult;
            }
        }

        return null;
    }

    /**
     * Determines whether any per-topic-filter result failed with an error reason code.
     */
    public function hasFilterErrors(): bool
    {
        foreach ($this->filterResults as $filterResult) {
            if ($filterResult->isError()) {
                return true;
            }
        }

        return false;
    }
}
