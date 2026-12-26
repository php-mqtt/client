<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable options for an MQTT 5 UNSUBSCRIBE operation.
 *
 * @package PhpMqtt\Client
 */
final class UnsubscribeOptions
{
    use ValidatesMqtt5Options;

    /**
     * The topic filters included in this request.
     *
     * @var string[]
     */
    public readonly array $topicFilters;

    /**
     * The user properties sent with the UNSUBSCRIBE packet.
     *
     * @var UserProperty[]
     */
    public readonly array $userProperties;

    /**
     * Creates new unsubscribe options.
     *
     * @param string[] $topicFilters
     * @param UserProperty[] $userProperties
     */
    public function __construct(array $topicFilters, array $userProperties = [])
    {
        $topicFilters = array_values($topicFilters);

        if ($topicFilters === []) {
            throw new \InvalidArgumentException('At least one topic filter is required to unsubscribe.');
        }

        foreach ($topicFilters as $index => $topicFilter) {
            if (!is_string($topicFilter)) {
                throw new \InvalidArgumentException(sprintf(
                    'The topic filter at index [%s] must be a string.',
                    (string) $index
                ));
            }

            self::validateTopicFilter(field: 'topic filter', topicFilter: $topicFilter);
        }

        self::validateUserProperties($userProperties);

        $this->topicFilters   = $topicFilters;
        $this->userProperties = $userProperties;
    }

    /**
     * Creates unsubscribe options containing a single topic filter.
     *
     * @param UserProperty[] $userProperties
     */
    public static function single(string $topicFilter, array $userProperties = []): self
    {
        return new self([$topicFilter], $userProperties);
    }

    /**
     * Returns the number of topic filters in this request.
     */
    public function count(): int
    {
        return count($this->topicFilters);
    }
}
