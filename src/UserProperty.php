<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * An MQTT 5 user property consisting of a name and a value.
 *
 * User properties may appear multiple times with the same name, therefore
 * properties are modeled as a list of value objects instead of an associative array.
 *
 * @package PhpMqtt\Client
 */
final class UserProperty
{
    /**
     * Creates a new user property.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $value,
    )
    {
        if (str_contains(haystack: $this->name, needle: "\0")) {
            throw new \InvalidArgumentException('A user property name may not contain NUL characters.');
        }

        if (str_contains(haystack: $this->value, needle: "\0")) {
            throw new \InvalidArgumentException('A user property value may not contain NUL characters.');
        }
    }
}
