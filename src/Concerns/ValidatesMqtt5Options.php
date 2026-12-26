<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Concerns;

use PhpMqtt\Client\UserProperty;

/**
 * Shared validation helpers for immutable MQTT 5 option and message value objects.
 *
 * @package PhpMqtt\Client\Concerns
 */
trait ValidatesMqtt5Options
{
    /**
     * Ensures an integer option is within the given inclusive range.
     */
    protected static function validateRange(string $field, int $value, int $minimum, int $maximum): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new \InvalidArgumentException(sprintf(
                'The %s must be in the range of %d to %d, got %d.',
                $field,
                $minimum,
                $maximum,
                $value
            ));
        }
    }

    /**
     * Ensures the given value is a valid MQTT UTF-8 string for the purposes of the value objects.
     * Empty strings are rejected when requested. NUL characters are never valid in MQTT UTF-8 strings.
     */
    protected static function validateMqttString(string $field, string $value, bool $allowEmpty = true): void
    {
        if (!$allowEmpty && $value === '') {
            throw new \InvalidArgumentException(sprintf('The %s may not be empty.', $field));
        }

        if (str_contains(haystack: $value, needle: "\0")) {
            throw new \InvalidArgumentException(sprintf('The %s may not contain NUL characters.', $field));
        }
    }

    /**
     * Ensures the given value is a valid MQTT topic name, which may not contain wildcards.
     */
    protected static function validateTopicName(string $field, string $topic): void
    {
        self::validateMqttString($field, $topic, false);

        if (str_contains(haystack: $topic, needle: '+') || str_contains(haystack: $topic, needle: '#')) {
            throw new \InvalidArgumentException(sprintf('The %s may not contain wildcard characters.', $field));
        }
    }

    /**
     * Ensures the given value is a syntactically valid MQTT topic filter.
     */
    protected static function validateTopicFilter(string $field, string $topicFilter): void
    {
        self::validateMqttString($field, $topicFilter, false);

        $levels    = explode(separator: '/', string: $topicFilter);
        $lastIndex = array_key_last($levels);

        foreach ($levels as $index => $level) {
            if (str_contains(haystack: $level, needle: '#') && ($level !== '#' || $index !== $lastIndex)) {
                throw new \InvalidArgumentException(sprintf('The %s contains an invalid multi-level wildcard.', $field));
            }

            if (str_contains(haystack: $level, needle: '+') && $level !== '+') {
                throw new \InvalidArgumentException(sprintf('The %s contains an invalid single-level wildcard.', $field));
            }
        }
    }

    /**
     * Ensures all entries in the given array are user property value objects.
     *
     * @param mixed[] $userProperties
     */
    protected static function validateUserProperties(array $userProperties): void
    {
        foreach ($userProperties as $index => $userProperty) {
            if (!$userProperty instanceof UserProperty) {
                throw new \InvalidArgumentException(sprintf(
                    'The user property at index [%s] must be an instance of %s.',
                    (string) $index,
                    UserProperty::class
                ));
            }
        }
    }

    /**
     * Ensures the given subscription identifier (if present) is within the MQTT 5 range.
     */
    protected static function validateSubscriptionIdentifier(?int $subscriptionIdentifier): void
    {
        if ($subscriptionIdentifier !== null) {
            self::validateRange(field: 'subscription identifier', value: $subscriptionIdentifier, minimum: 1, maximum: 268_435_455);
        }
    }

    /**
     * Ensures the given packet identifier (if present) is within the MQTT 5 range.
     */
    protected static function validatePacketIdentifier(?int $packetIdentifier): void
    {
        if ($packetIdentifier !== null) {
            self::validateRange(field: 'packet identifier', value: $packetIdentifier, minimum: 1, maximum: 65535);
        }
    }
}
