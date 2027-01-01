<?php

declare(strict_types=1);

namespace Tests\Helpers;

use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\Subscription;

/**
 * Shared helpers for tests that inspect or seed durable repository state.
 *
 * @package Tests\Helpers
 */
trait RepositoryTestHelpers
{
    /**
     * Returns active durable subscription records matching the given topic name.
     *
     * @return SubscriptionRecord[]
     */
    protected function subscriptionsMatching(MemoryRepository $repository, string $topic): array
    {
        return array_values(array_filter(
            $repository->getSubscriptions(),
            static fn (SubscriptionRecord $subscription): bool => $subscription->matchesTopic($topic)
        ));
    }

    /**
     * Seeds a durable active subscription record and binds its callback in the client runtime registry.
     */
    protected function seedSubscription(Mqtt5Client $client, MemoryRepository $repository, Subscription $subscription): void
    {
        $repository->upsertSubscription($subscription->toRecord());
        $this->bindSubscriptionCallback($client, $subscription->getTopicFilter(), $subscription->getCallback());
    }

    /**
     * Binds a process-local subscription callback on the client runtime without touching durable state.
     */
    protected function bindSubscriptionCallback(Mqtt5Client $client, string $topicFilter, ?callable $callback): void
    {
        $property = new \ReflectionProperty(Mqtt5Client::class, 'runtime');
        $property->setAccessible(true);

        /** @var ClientRuntime $runtime */
        $runtime = $property->getValue($client);
        $runtime->getSubscriptionRegistry()->bind($topicFilter, $callback);
    }
}
