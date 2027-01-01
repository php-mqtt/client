<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\TopicFilterMatcher;
use PhpMqtt\Client\Persistence\SubscriptionRecord;

/**
 * Runtime DTO for a subscription combining durable subscription data with a process-local callback.
 *
 * @package PhpMqtt\Client
 */
class Subscription
{
    private string $regexifiedTopicFilter;

    /**
     * Creates a new subscription object.
     *
     * The optional MQTT 5 parameters carry the per-subscription metadata negotiated through
     * SUBSCRIBE so inbound deliveries can expose it through {@see MessageContext}.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        private string $topicFilter,
        private int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        private ?\Closure $callback = null,
        private ?int $subscriptionIdentifier = null,
        private array $userProperties = [],
        private bool $noLocal = false,
        private bool $retainAsPublished = false,
        private RetainHandling $retainHandling = RetainHandling::SEND_ALWAYS,
    )
    {
        $this->regexifyTopicFilter();
    }

    /**
     * Converts the topic filter into a regular expression.
     */
    private function regexifyTopicFilter(): void
    {
        $this->regexifiedTopicFilter = TopicFilterMatcher::regexify($this->topicFilter);
    }

    /**
     * Returns the topic of the subscription.
     */
    public function getTopicFilter(): string
    {
        return $this->topicFilter;
    }

    /**
     * Matches the given topic name matches to the subscription's topic filter.
     */
    public function matchesTopic(string $topicName): bool
    {
        return (bool) preg_match($this->regexifiedTopicFilter, $topicName);
    }

    /**
     * Returns an array which contains all matched wildcards of this subscription, taken from the given topic name.
     * One entry is returned per wildcard. A wildcard spanning multiple levels of a topic returns all parts as one string.
     *
     * Example:
     *   Subscription topic filter: foo/+/bar/+/baz/#
     *   Result for 'foo/1/bar/2/baz': ['1', '2']
     *   Result for 'foo/my/bar/subscription/baz/42': ['my', 'subscription', '42']
     *   Result for 'foo/my/bar/subscription/baz/hello/world/123': ['my', 'subscription', 'hello/world/123']
     *   Result for invalid topic 'some/topic': []
     *
     * Note: This method should only be called if {@see matchesTopic} returned true. An empty array will be returned otherwise.
     */
    public function getMatchedWildcards(string $topicName): array
    {
        if (!preg_match($this->regexifiedTopicFilter, $topicName, $matches)) {
            return [];
        }

        return array_slice(array: $matches, offset: 1);
    }

    /**
     * Returns the durable subscription record without the runtime callback.
     */
    public function toRecord(): SubscriptionRecord
    {
        return new SubscriptionRecord(
            topicFilter: $this->topicFilter,
            qualityOfService: $this->qualityOfService,
            subscriptionIdentifier: $this->subscriptionIdentifier,
            userProperties: $this->userProperties,
            noLocal: $this->noLocal,
            retainAsPublished: $this->retainAsPublished,
            retainHandling: $this->retainHandling
        );
    }

    /**
     * Returns the callback for this subscription.
     */
    public function getCallback(): ?\Closure
    {
        return $this->callback;
    }

    /**
     * Returns the requested quality of service level.
     */
    public function getQualityOfServiceLevel(): int
    {
        return $this->qualityOfService;
    }

    /**
     * Sets the actual quality of service level.
     */
    public function setQualityOfServiceLevel(int $qualityOfService): void
    {
        $this->qualityOfService = $qualityOfService;
    }

    /**
     * Returns the MQTT 5 subscription identifier or null if none was requested.
     */
    public function getSubscriptionIdentifier(): ?int
    {
        return $this->subscriptionIdentifier;
    }

    /**
     * Returns the user properties sent with the MQTT 5 SUBSCRIBE packet.
     *
     * @return UserProperty[]
     */
    public function getUserProperties(): array
    {
        return $this->userProperties;
    }

    /**
     * Determines whether the MQTT 5 No Local subscription option was requested.
     */
    public function isNoLocal(): bool
    {
        return $this->noLocal;
    }

    /**
     * Determines whether the MQTT 5 Retain As Published subscription option was requested.
     */
    public function isRetainAsPublished(): bool
    {
        return $this->retainAsPublished;
    }

    /**
     * Returns the MQTT 5 retain handling option requested for this subscription.
     */
    public function getRetainHandling(): RetainHandling
    {
        return $this->retainHandling;
    }
}
