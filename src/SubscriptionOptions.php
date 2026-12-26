<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable options for a single MQTT 5 subscription (per-subscription options).
 *
 * @package PhpMqtt\Client
 */
final class SubscriptionOptions
{
    use ValidatesMqtt5Options;

    public readonly ?\Closure $callback;

    /**
     * Creates new subscription options for the given topic filter.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly string $topicFilter,
        public readonly int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        public readonly bool $noLocal = false,
        public readonly bool $retainAsPublished = false,
        public readonly RetainHandling $retainHandling = RetainHandling::SEND_ALWAYS,
        public readonly ?int $subscriptionIdentifier = null,
        public readonly array $userProperties = [],
        ?callable $callback = null,
    )
    {
        self::validateTopicFilter('topic filter', $this->topicFilter);
        self::validateRange('quality of service', $this->qualityOfService, QualityOfService::AT_MOST_ONCE, QualityOfService::EXACTLY_ONCE);
        self::validateSubscriptionIdentifier($this->subscriptionIdentifier);
        self::validateUserProperties($this->userProperties);

        if ($this->noLocal && str_starts_with($this->topicFilter, '$share/')) {
            throw new \InvalidArgumentException('The no local option cannot be used with a shared subscription.');
        }

        $this->callback = $callback === null ? null : \Closure::fromCallable($callback);
    }
}
