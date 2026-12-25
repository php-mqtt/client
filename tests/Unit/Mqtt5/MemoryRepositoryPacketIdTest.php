<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\SubscribeRequest;
use PhpMqtt\Client\Subscription;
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

        $this->assertSame(1, $repository->newMessageId());

        $repository->addPendingOutgoingMessage(new SubscribeRequest(1, [new Subscription('events/#')]));

        $this->assertSame(2, $repository->newMessageId());

        $repository->addPendingOutgoingMessage(new SubscribeRequest(2, [new Subscription('events/#')]));

        $property = new \ReflectionProperty(MemoryRepository::class, 'nextMessageId');
        $property->setAccessible(true);
        $property->setValue($repository, 65535);

        $this->assertSame(65535, $repository->newMessageId());

        $repository->addPendingOutgoingMessage(new SubscribeRequest(65535, [new Subscription('events/#')]));

        $this->assertSame(3, $repository->newMessageId());
    }

    public function testAllocatorRejectsFullQueue(): void
    {
        $repository = new MemoryRepository();

        $property = new \ReflectionProperty(MemoryRepository::class, 'pendingOutgoingMessages');
        $property->setAccessible(true);
        $property->setValue($repository, array_fill(1, 65535, new \stdClass()));

        $this->expectException(RepositoryException::class);

        $repository->newMessageId();
    }
}
