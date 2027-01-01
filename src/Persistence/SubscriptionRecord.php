<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use PhpMqtt\Client\Concerns\TopicFilterMatcher;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;

/**
 * Immutable durable subscription data without any runtime callback.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class SubscriptionRecord
{
    private string $regexifiedTopicFilter;

    /**
     * Creates a new durable subscription record.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public string $topicFilter,
        public int $qualityOfService,
        public ?int $subscriptionIdentifier = null,
        public array $userProperties = [],
        public bool $noLocal = false,
        public bool $retainAsPublished = false,
        public RetainHandling $retainHandling = RetainHandling::SEND_ALWAYS,
    )
    {
        $this->regexifiedTopicFilter = TopicFilterMatcher::regexify($topicFilter);
    }

    /**
     * Determines whether the given topic name matches this subscription's topic filter.
     */
    public function matchesTopic(string $topicName): bool
    {
        return (bool) preg_match($this->regexifiedTopicFilter, $topicName);
    }

    /**
     * Returns all matched wildcards for the given topic name.
     *
     * @return string[]
     */
    public function getMatchedWildcards(string $topicName): array
    {
        if (!preg_match($this->regexifiedTopicFilter, $topicName, $matches)) {
            return [];
        }

        return array_slice(array: $matches, offset: 1);
    }

    /**
     * Returns a copy with the given quality of service level.
     */
    public function withQualityOfService(int $qualityOfService): self
    {
        return new self(
            topicFilter: $this->topicFilter,
            qualityOfService: $qualityOfService,
            subscriptionIdentifier: $this->subscriptionIdentifier,
            userProperties: $this->userProperties,
            noLocal: $this->noLocal,
            retainAsPublished: $this->retainAsPublished,
            retainHandling: $this->retainHandling
        );
    }

    /**
     * Determines whether this record matches the requested subscription data and options.
     */
    public function matchesRequest(self $requested): bool
    {
        return $this->topicFilter === $requested->topicFilter
            && $this->qualityOfService === $requested->qualityOfService
            && $this->subscriptionIdentifier === $requested->subscriptionIdentifier
            && $this->noLocal === $requested->noLocal
            && $this->retainAsPublished === $requested->retainAsPublished
            && $this->retainHandling === $requested->retainHandling
            && self::userPropertiesMatch($this->userProperties, $requested->userProperties);
    }

    /**
     * Compares two user property lists for equality.
     *
     * @param UserProperty[] $left
     * @param UserProperty[] $right
     */
    private static function userPropertiesMatch(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $index => $property) {
            $other = $right[$index] ?? null;

            if ($other === null || $property->name !== $other->name || $property->value !== $other->value) {
                return false;
            }
        }

        return true;
    }
}
