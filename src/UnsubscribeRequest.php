<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Represents an unsubscribe request.
 *
 * @package PhpMqtt\Client
 */
class UnsubscribeRequest extends PendingMessage
{
    private UnsubscribeOptions $options;

    /**
     * Creates a new unsubscribe request object.
     *
     * @param string[]|UnsubscribeOptions $topicFilters
     * @param UserProperty[] $userProperties
     */
    public function __construct(int $messageId, array|UnsubscribeOptions $topicFilters, array $userProperties = [])
    {
        parent::__construct($messageId);

        $this->options = $topicFilters instanceof UnsubscribeOptions
            ? $topicFilters
            : new UnsubscribeOptions($topicFilters, $userProperties);
    }

    /**
     * Returns the options of this unsubscribe request.
     */
    public function getOptions(): UnsubscribeOptions
    {
        return $this->options;
    }

    /**
     * Returns the topic filters in this request.
     *
     * @return string[]
     */
    public function getTopicFilters(): array
    {
        return $this->options->topicFilters;
    }

    /**
     * Returns the user properties sent with this unsubscribe request.
     *
     * @return UserProperty[]
     */
    public function getUserProperties(): array
    {
        return $this->options->userProperties;
    }
}
