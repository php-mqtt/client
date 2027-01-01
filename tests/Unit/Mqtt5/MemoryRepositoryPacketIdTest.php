<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PHPUnit\Framework\TestCase;

/**
 * Tests the repository packet identifier allocator used by production publish/subscribe flows.
 *
 * @package Tests\Unit\Mqtt5
 */
class MemoryRepositoryPacketIdTest extends TestCase
{
    public function testAllocatorSkipsPendingIdentifiersAndWrapsAround(): void
    {
        $repository = new MemoryRepository();

        $first = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $this->assertSame(1, $first->messageId);

        $second = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $this->assertSame(2, $second->messageId);

        $property = new \ReflectionProperty(MemoryRepository::class, 'packetIdCursor');
        $property->setValue($repository, 65534);

        $third = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $this->assertSame(65535, $third->messageId);

        $fourth = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $this->assertSame(3, $fourth->messageId);
    }

    public function testAllocatorRejectsFullQueue(): void
    {
        $repository = new MemoryRepository();

        $property = new \ReflectionProperty(MemoryRepository::class, 'pendingOutgoing');
        $property->setValue($repository, array_fill(1, 65535, new \stdClass()));

        $this->expectException(RepositoryException::class);

        $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
    }
}
