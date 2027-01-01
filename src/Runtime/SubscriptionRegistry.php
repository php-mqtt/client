<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Runtime;

/**
 * Process-local registry of subscription callbacks keyed by exact topic filter.
 *
 * Callbacks are runtime state and are never persisted. On reconnect the registry survives on
 * the same client instance; after a process restart applications bind callbacks again through
 * declarative subscribe() calls.
 *
 * @package PhpMqtt\Client\Runtime
 */
final class SubscriptionRegistry
{
    /** @var array<string, ?\Closure> */
    private array $callbacks = [];

    /**
     * Binds or replaces the callback for the exact topic filter, clearing it when null is given.
     *
     * @param callable|null $callback
     */
    public function bind(string $topicFilter, ?callable $callback): void
    {
        $this->callbacks[$topicFilter] = $callback === null ? null : \Closure::fromCallable($callback);
    }

    /**
     * Returns the callback for the exact topic filter, if any.
     */
    public function getCallback(string $topicFilter): ?\Closure
    {
        return $this->callbacks[$topicFilter] ?? null;
    }

    /**
     * Determines whether a binding entry exists for the exact topic filter.
     */
    public function has(string $topicFilter): bool
    {
        return array_key_exists($topicFilter, $this->callbacks);
    }

    /**
     * Removes any binding entry for the exact topic filter.
     */
    public function remove(string $topicFilter): void
    {
        unset($this->callbacks[$topicFilter]);
    }

    /**
     * Clears all callback bindings.
     */
    public function clear(): void
    {
        $this->callbacks = [];
    }
}
