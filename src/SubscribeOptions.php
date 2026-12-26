<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Immutable options for an MQTT 5 SUBSCRIBE operation.
 *
 * A single SUBSCRIBE packet may contain multiple topic filters. Each entry is
 * described by its own {@see SubscriptionOptions} instance.
 *
 * @package PhpMqtt\Client
 */
final class SubscribeOptions
{
    /**
     * The subscriptions included in this request.
     *
     * @var SubscriptionOptions[]
     */
    public readonly array $subscriptions;

    /**
     * Creates new subscribe options.
     *
     * @param SubscriptionOptions[] $subscriptions
     */
    public function __construct(array $subscriptions)
    {
        $subscriptions = array_values($subscriptions);

        if ($subscriptions === []) {
            throw new \InvalidArgumentException('At least one subscription is required to subscribe to a topic.');
        }

        foreach ($subscriptions as $index => $subscription) {
            if (!$subscription instanceof SubscriptionOptions) {
                throw new \InvalidArgumentException(sprintf(
                    'The subscription at index [%s] must be an instance of %s.',
                    (string) $index,
                    SubscriptionOptions::class
                ));
            }
        }

        $this->subscriptions = $subscriptions;
    }

    /**
     * Creates subscribe options containing a single subscription.
     */
    public static function single(SubscriptionOptions $subscription): self
    {
        return new self([$subscription]);
    }

    /**
     * Returns the number of subscriptions in this request.
     */
    public function count(): int
    {
        return count($this->subscriptions);
    }
}
