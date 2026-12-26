<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\UserProperty;

/**
 * Typed container for the decoded properties of one MQTT 5 property section.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PropertyBag
{
    /**
     * Decoded values indexed by property identifier value.
     *
     * @var array<int, array<int, int|string|UserProperty>>
     */
    private array $values = [];

    /**
     * Adds a decoded property value.
     */
    public function add(PropertyIdentifier $identifier, int|string|UserProperty $value): void
    {
        $this->values[$identifier->value][] = $value;
    }

    /**
     * Determines whether the given property is present.
     */
    public function has(PropertyIdentifier $identifier): bool
    {
        return isset($this->values[$identifier->value]) && $this->values[$identifier->value] !== [];
    }

    /**
     * Returns the first value of the given property, if present.
     */
    public function get(PropertyIdentifier $identifier): int|string|UserProperty|null
    {
        return $this->values[$identifier->value][0] ?? null;
    }

    /**
     * Returns the first value of the given property as an integer.
     */
    public function getInt(PropertyIdentifier $identifier): ?int
    {
        $value = $this->get($identifier);

        return is_int($value) ? $value : null;
    }

    /**
     * Returns the first value of the given property as a string.
     */
    public function getString(PropertyIdentifier $identifier): ?string
    {
        $value = $this->get($identifier);

        return is_string($value) ? $value : null;
    }

    /**
     * Returns all decoded user properties.
     *
     * @return UserProperty[]
     */
    public function getUserProperties(): array
    {
        return $this->values[PropertyIdentifier::USER_PROPERTY->value] ?? [];
    }

    /**
     * Returns all decoded subscription identifiers.
     *
     * @return int[]
     */
    public function getSubscriptionIdentifiers(): array
    {
        return $this->values[PropertyIdentifier::SUBSCRIPTION_IDENTIFIER->value] ?? [];
    }
}
