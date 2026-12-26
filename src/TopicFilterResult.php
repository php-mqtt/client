<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable per-topic-filter result of an MQTT 5 SUBACK or UNSUBACK acknowledgement.
 *
 * @package PhpMqtt\Client
 */
final class TopicFilterResult
{
    use ValidatesMqtt5Options;

    /**
     * Creates a new per-topic-filter acknowledgement result.
     */
    public function __construct(
        public readonly string $topicFilter,
        public readonly ReasonCode $reasonCode,
    )
    {
        self::validateTopicFilter(field: 'topic filter', topicFilter: $this->topicFilter);
    }

    /**
     * Determines whether the topic filter was acknowledged successfully.
     */
    public function isSuccess(): bool
    {
        return $this->reasonCode->isSuccess();
    }

    /**
     * Determines whether the topic filter was rejected with an error reason code.
     */
    public function isError(): bool
    {
        return $this->reasonCode->isError();
    }
}
